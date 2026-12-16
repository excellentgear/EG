<?php
if (!defined('RF_PR_JOIN_COND')) define('RF_PR_JOIN_COND', '((pr.position_id = m.position_id AND (pr.department_id = 0 OR pr.department_id = m.department_id)) OR (pr.position_id = 0 AND pr.department_id = m.department_id))');   // 部門＋職稱／部門全員(position_id=0) 的 JOIN 條件（唯一定義，見 role_features_helper.php）
/**
 * src/common/acc_lib.php — 會計模組共用函式庫
 *
 * 第一階段：客戶發票資料維護（統編／發票全名／發票地址／發票 email）。
 * 背景：925 家有效客戶只有 15 家有統編、近一年有出貨的 175 家只有 5 家有，
 *       沒有買方統編就開不出電子發票，這是應收/發票模組的資料前置條件。
 *
 * 後續階段會在此檔擴充：帳款月份計算、應收對帳、發票主檔、收款沖帳、應付。
 * 權限 roles module='accounting'。
 */

if (!defined('ACC_MODULE')) define('ACC_MODULE', 'accounting');

/* ============================================================
 * 資料表建立（比照 vendor_audit_ensure_schema，頁面載入時確保存在）
 *
 * 設計原則：發票／折讓／收款是「會計層」，來源憑證（is_list 出貨、ir_track 退貨）
 * 一律只用 src_type+src_id 參照，不複製金額以外的資料，也不回寫來源表。
 * 客戶統編與抬頭在開立當下做快照，避免事後客戶改名導致舊發票內容變動。
 * ============================================================ */
function acc_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    try {
        // 發票主檔（含銷貨折讓證明單，用 doc_type 區分）
        $db->exec("CREATE TABLE IF NOT EXISTS acc_invoice (
            invoice_id     INT NOT NULL AUTO_INCREMENT,
            doc_type       VARCHAR(10)  NOT NULL DEFAULT 'INVOICE' COMMENT 'INVOICE=發票 ALLOWANCE=銷貨折讓證明單',
            invoice_no     VARCHAR(20)  DEFAULT NULL COMMENT '實際開立的發票號碼（外部平台開立後回填）',
            invoice_date   DATE         DEFAULT NULL COMMENT '實際開立日期（回填）',
            customer_id    VARCHAR(11)  DEFAULT NULL COMMENT '對應 customer_list.customer_id',
            customer_name  VARCHAR(60)  NOT NULL COMMENT '客戶簡稱（開立當下快照）',
            customer_full  VARCHAR(100) DEFAULT NULL COMMENT '發票抬頭（開立當下快照）',
            tax_id         VARCHAR(20)  DEFAULT NULL COMMENT '買方統一編號（開立當下快照）',
            billing_month  VARCHAR(7)   NOT NULL COMMENT '帳款月份 YYYY-MM',
            tax_type       TINYINT      NOT NULL DEFAULT 1 COMMENT '1=應稅 2=零稅率 3=免稅',
            tax_rate       DECIMAL(6,4) NOT NULL DEFAULT 0.0500,
            sales_amount   DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '未稅金額',
            tax_amount     DECIMAL(14,2) NOT NULL DEFAULT 0,
            total_amount   DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '含稅金額',
            status         VARCHAR(10)  NOT NULL DEFAULT 'draft' COMMENT 'draft/exported/issued/void',
            export_batch   VARCHAR(30)  DEFAULT NULL,
            exported_at    DATETIME     DEFAULT NULL,
            ref_invoice_id INT          DEFAULT NULL COMMENT '折讓單所對應的原發票 invoice_id',
            note           VARCHAR(200) DEFAULT NULL,
            void_reason    VARCHAR(200) DEFAULT NULL,
            Created_By     VARCHAR(11)  DEFAULT NULL,
            Created_At     DATETIME     DEFAULT CURRENT_TIMESTAMP,
            Modified_By    VARCHAR(11)  DEFAULT NULL,
            Modified_At    DATETIME     DEFAULT NULL,
            PRIMARY KEY (invoice_id),
            UNIQUE KEY uq_inv_no (invoice_no),
            KEY idx_inv_cust_bm (customer_id, billing_month),
            KEY idx_inv_status  (status),
            KEY idx_inv_bm      (billing_month),
            KEY idx_inv_ref     (ref_invoice_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-發票/折讓單主檔'");

        // 發票明細：src_type+src_id 唯一，防同一張出貨被開兩次發票
        $db->exec("CREATE TABLE IF NOT EXISTS acc_invoice_item (
            item_id    INT NOT NULL AUTO_INCREMENT,
            invoice_id INT NOT NULL,
            src_type   VARCHAR(4)   NOT NULL COMMENT 'IS=出貨(is_list) IR=退貨(ir_track)',
            src_id     INT          NOT NULL COMMENT 'IS_id 或 IR_id',
            src_no     VARCHAR(20)  DEFAULT NULL COMMENT '來源單號（顯示用快照）',
            src_date   DATE         DEFAULT NULL,
            product_id VARCHAR(30)  DEFAULT NULL,
            spec       VARCHAR(120) DEFAULT NULL,
            qty        INT          NOT NULL DEFAULT 0,
            unit_price DECIMAL(12,4) NOT NULL DEFAULT 0,
            amount     DECIMAL(14,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (item_id),
            UNIQUE KEY uq_item_src (src_type, src_id),
            KEY idx_item_inv (invoice_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-發票明細（參照出貨/退貨憑證）'");

        // 作廢發票的明細要釋放來源憑證才能重開：唯一鍵改成 (src_type,src_id,live_key)，作廢時 live_key 設 NULL（MySQL 唯一鍵允許多個 NULL），明細列仍保留供查閱
        $hv = [];
        foreach ($db->query("SHOW COLUMNS FROM acc_invoice_item")->fetchAll(PDO::FETCH_ASSOC) as $c) $hv[$c['Field']] = 1;
        if (!isset($hv['live_key'])) {
            $db->exec("ALTER TABLE acc_invoice_item ADD COLUMN live_key TINYINT NULL DEFAULT 1 COMMENT '1=有效，NULL=所屬發票已作廢（釋放唯一鍵）'");
            $db->exec("UPDATE acc_invoice_item ii JOIN acc_invoice i ON i.invoice_id=ii.invoice_id SET ii.live_key=NULL WHERE i.status='void'");
            $db->exec("ALTER TABLE acc_invoice_item DROP INDEX uq_item_src, ADD UNIQUE KEY uq_item_src (src_type, src_id, live_key)");
        }

        // 預收發票的商品備註（可人工修改）存在 src_no，欄位由 20 放寬到 60
        try {
            $sc = $db->query("SHOW COLUMNS FROM acc_invoice_item LIKE 'src_no'")->fetch(PDO::FETCH_ASSOC);
            if ($sc && stripos((string)$sc['Type'], 'varchar(20)') !== false) $db->exec("ALTER TABLE acc_invoice_item MODIFY src_no VARCHAR(60) DEFAULT NULL COMMENT '來源單號（顯示用快照）；預收發票為商品備註'");
        } catch (Throwable $e) {}

        // 預收沖用：出貨發票扣除已開過預收發票的訂單預收（未稅），只開差額
        $db->exec("CREATE TABLE IF NOT EXISTS acc_prepay_deduct (
            id         INT NOT NULL AUTO_INCREMENT,
            invoice_id INT NOT NULL COMMENT '出貨發票',
            voucher_id INT NOT NULL COMMENT '預收傳票',
            order_id   INT NOT NULL,
            net_amount DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '本次扣除的未稅預收',
            PRIMARY KEY (id),
            KEY idx_pd_inv (invoice_id), KEY idx_pd_vo (voucher_id, order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-出貨發票扣除預收明細'");

        // 收款單
        $db->exec("CREATE TABLE IF NOT EXISTS acc_receipt (
            receipt_id    INT NOT NULL AUTO_INCREMENT,
            receipt_no    VARCHAR(20)  NOT NULL,
            customer_id   VARCHAR(11)  DEFAULT NULL,
            customer_name VARCHAR(60)  NOT NULL,
            receipt_date  DATE         NOT NULL COMMENT '入帳日',
            method        VARCHAR(20)  DEFAULT '匯款' COMMENT '匯款/支票/現金/其他',
            amount        DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '實收金額',
            fee           DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '匯費/手續費（由我方負擔的扣款）',
            bank          VARCHAR(50)  DEFAULT NULL,
            check_no      VARCHAR(30)  DEFAULT NULL COMMENT '支票號碼',
            check_due     DATE         DEFAULT NULL COMMENT '票期',
            note          VARCHAR(200) DEFAULT NULL,
            Created_By    VARCHAR(11)  DEFAULT NULL,
            Created_At    DATETIME     DEFAULT CURRENT_TIMESTAMP,
            Modified_By   VARCHAR(11)  DEFAULT NULL,
            Modified_At   DATETIME     DEFAULT NULL,
            PRIMARY KEY (receipt_id),
            UNIQUE KEY uq_rcpt_no (receipt_no),
            KEY idx_rcpt_cust (customer_id),
            KEY idx_rcpt_date (receipt_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-收款單'");

        // 沖帳明細：多對多，一筆收款可沖多張發票、一張發票可被多筆收款分次沖
        $db->exec("CREATE TABLE IF NOT EXISTS acc_receipt_alloc (
            alloc_id   INT NOT NULL AUTO_INCREMENT,
            receipt_id INT NOT NULL,
            invoice_id INT NOT NULL,
            amount     DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '本次沖銷金額',
            Created_By VARCHAR(11) DEFAULT NULL,
            Created_At DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (alloc_id),
            KEY idx_alloc_rcpt (receipt_id),
            KEY idx_alloc_inv  (invoice_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-收款沖帳明細（支援部分沖帳與一筆對多張）'");

        /* 付款單（應付側，與收款單對稱）。
           為什麼要有這一層：purchase_request.pay_status／pay_date 是單頭單一欄位，
           表達不了「月結廠商一次匯款付掉五張採購單」或「先付一半」。
           付款單＋沖帳明細才做得到一對多與部分付款。 */
        $db->exec("CREATE TABLE IF NOT EXISTS acc_payment (
            payment_id   INT NOT NULL AUTO_INCREMENT,
            payment_no   VARCHAR(20)  NOT NULL,
            vendor_id    VARCHAR(11)  DEFAULT NULL COMMENT 'maker_list.maker_id_no',
            vendor_name  VARCHAR(120) NOT NULL,
            pay_date     DATE         NOT NULL COMMENT '出帳日',
            method       VARCHAR(20)  DEFAULT '匯款' COMMENT '匯款/支票/現金/其他',
            amount       DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '實付金額',
            fee          DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '匯費/手續費（我方另付的）',
            bank         VARCHAR(50)  DEFAULT NULL,
            check_no     VARCHAR(30)  DEFAULT NULL COMMENT '支票號碼',
            check_due    DATE         DEFAULT NULL COMMENT '票期',
            note         VARCHAR(200) DEFAULT NULL,
            Created_By   VARCHAR(11)  DEFAULT NULL,
            Created_At   DATETIME     DEFAULT CURRENT_TIMESTAMP,
            Modified_By  VARCHAR(11)  DEFAULT NULL,
            Modified_At  DATETIME     DEFAULT NULL,
            PRIMARY KEY (payment_id),
            UNIQUE KEY uq_pay_no (payment_no),
            KEY idx_pay_vendor (vendor_id),
            KEY idx_pay_date (pay_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-付款單（應付）'");

        // 付款沖帳明細：一筆付款可沖多張採購單、一張採購單可被多次部分付款
        $db->exec("CREATE TABLE IF NOT EXISTS acc_payment_alloc (
            alloc_id   INT NOT NULL AUTO_INCREMENT,
            payment_id INT NOT NULL,
            src_type   VARCHAR(6) NOT NULL DEFAULT 'PURC' COMMENT 'PURC=採購單 purchase_request',
            src_id     INT NOT NULL COMMENT 'PURC 時為 purchase_request.req_id',
            amount     DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '本次沖銷金額（含稅）',
            Created_By VARCHAR(11) DEFAULT NULL,
            Created_At DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (alloc_id),
            KEY idx_palloc_pay (payment_id),
            KEY idx_palloc_src (src_type, src_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-付款沖帳明細（支援部分付款與一筆對多張）'");

        /* 採購單的結帳方式（現金／月結）——會計端的判定與覆寫。
           現場採購分兩種：現金(零用金，採購自己簡單記帳，不經會計) 與 月結(要經會計)。
           purchase_request 目前沒有結帳方式欄位（pay_method 是自由文字），
           所以預設用規則判（見 acc_purc_settle_mode），判錯時會計可在應付頁逐單覆寫。
           覆寫存在會計自己的表，不動採購模組的資料表與檔案。 */
        $db->exec("CREATE TABLE IF NOT EXISTS acc_purc_flag (
            req_id      INT NOT NULL COMMENT 'purchase_request.req_id',
            settle_mode VARCHAR(10) NOT NULL COMMENT 'CREDIT=月結(進應付) CASH=現金/零用金(不進應付)',
            reason      VARCHAR(200) DEFAULT NULL,
            set_by      INT          DEFAULT NULL,
            set_by_name VARCHAR(50)  DEFAULT NULL,
            set_at      DATETIME     DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (req_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-採購單結帳方式覆寫（現金不進應付）'");

        // 對帳狀態：業務(應收)／生管(應付)對完帳後標記，會計據此判斷可不可以開票／付款。
        // 刻意獨立成表而不加欄位到 is_list / ir_track / bom_ing_transfer_log——
        // 那三張是全系統重度使用的表，加欄位風險高；用 (src_type, src_id) 對應即可。
        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon (
            recon_id     INT NOT NULL AUTO_INCREMENT,
            src_type     VARCHAR(6)   NOT NULL COMMENT 'IS=出貨 IR=退貨 TLOG=加工移轉單',
            src_id       INT          NOT NULL,
            side         VARCHAR(2)   NOT NULL DEFAULT 'ar' COMMENT 'ar=應收 ap=應付',
            status       VARCHAR(10)  NOT NULL DEFAULT 'pending' COMMENT 'pending=未對 ok=已對完 issue=有異常',
            note         VARCHAR(300) DEFAULT NULL COMMENT '對帳註記（如客戶說這筆下月才付）',
            recon_by     INT          DEFAULT NULL,
            recon_by_name VARCHAR(50) DEFAULT NULL,
            recon_at     DATETIME     DEFAULT NULL,
            Created_At   DATETIME     DEFAULT CURRENT_TIMESTAMP,
            Modified_At  DATETIME     DEFAULT NULL,
            PRIMARY KEY (recon_id),
            UNIQUE KEY uq_recon_src (src_type, src_id),
            KEY idx_recon_status (status),
            KEY idx_recon_side (side)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-對帳狀態與註記（不動來源表）'");

        /* 對帳工作底稿：一份底稿 = 客戶或廠商 × 帳款月份 × 側別。
           為什麼要有底稿而不是直接改原始憑證：
           實務上我方一筆可能對到廠商多筆（廠商拆批甚至拆月請款），
           我方多筆也可能對到廠商一筆（廠商把分批送的加工合併成一列）。
           這種「加總／拆分」只是對帳當下的算法，不該去動原始出貨/加工紀錄，
           但必須留下來讓會計與稽核看得懂當初是怎麼對的。
           每個 (側別, 對象, 帳款月份) 只能有一份底稿——落實「一個客戶/廠商×月份只能一筆暫存」。 */
        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_sheet (
            sheet_id       INT NOT NULL AUTO_INCREMENT,
            side           VARCHAR(2)   NOT NULL COMMENT 'ar=應收 ap=應付',
            party_id       VARCHAR(20)  NOT NULL COMMENT '客戶 customer_id 或廠商 maker_id_no',
            party_name     VARCHAR(60)  DEFAULT NULL,
            billing_month  VARCHAR(7)   NOT NULL COMMENT 'YYYY-MM',
            status         VARCHAR(10)  NOT NULL DEFAULT 'draft' COMMENT 'draft=暫存 confirmed=已確認鎖帳 reopened=退回重對',
            our_total      DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '我方合計(未稅,含加總拆分調整後)',
            their_total    DECIMAL(14,2) DEFAULT NULL COMMENT '對方紙本合計(人工輸入,用來核對)',
            tax_amount     DECIMAL(14,2) NOT NULL DEFAULT 0,
            total_amount   DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '含稅',
            memo           VARCHAR(500) DEFAULT NULL,
            saved_by       INT          DEFAULT NULL,
            saved_by_name  VARCHAR(50)  DEFAULT NULL,
            saved_at       DATETIME     DEFAULT NULL,
            confirmed_by   INT          DEFAULT NULL,
            confirmed_by_name VARCHAR(50) DEFAULT NULL,
            confirmed_at   DATETIME     DEFAULT NULL,
            reopen_by      INT          DEFAULT NULL,
            reopen_by_name VARCHAR(50)  DEFAULT NULL,
            reopen_at      DATETIME     DEFAULT NULL,
            reopen_reason  VARCHAR(300) DEFAULT NULL,
            Created_At     DATETIME     DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (sheet_id),
            UNIQUE KEY uq_sheet (side, party_id, billing_month),
            KEY idx_sheet_status (status),
            KEY idx_sheet_month (billing_month)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-對帳工作底稿'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_line (
            line_id      INT NOT NULL AUTO_INCREMENT,
            sheet_id     INT NOT NULL,
            sort_order   INT NOT NULL DEFAULT 0 COMMENT '拖移排序後的順序（對照紙本順序）',
            src_type     VARCHAR(6)   NOT NULL COMMENT 'IS/IR/TLOG=來源憑證 SPLIT=拆分出來的子列 MANUAL=手動加列',
            src_id       INT          NOT NULL DEFAULT 0,
            doc_no       VARCHAR(30)  DEFAULT NULL,
            doc_date     DATE         DEFAULT NULL,
            bom          VARCHAR(30)  DEFAULT NULL,
            product_id   VARCHAR(30)  DEFAULT NULL,
            spec         VARCHAR(120) DEFAULT NULL,
            orig_qty     INT          DEFAULT NULL COMMENT '原始數量（來源憑證的值，永久保留供比對）',
            orig_price   DECIMAL(12,4) DEFAULT NULL,
            orig_amount  DECIMAL(14,2) DEFAULT NULL,
            adj_qty      INT          DEFAULT NULL COMMENT '對帳調整值；NULL=沿用原始',
            adj_price    DECIMAL(12,4) DEFAULT NULL,
            adj_amount   DECIMAL(14,2) DEFAULT NULL,
            adj_month    VARCHAR(7)   DEFAULT NULL COMMENT '拆分可跨月：這一段算哪個月的帳',
            checked      TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1=已對到本筆（畫面轉暖淺綠）',
            group_no     INT          DEFAULT NULL COMMENT '同組＝多項加總（我方多筆對廠商一筆）',
            split_parent INT          DEFAULT NULL COMMENT '拆分來源 line_id（我方一筆對廠商多筆）',
            split_seq    INT          DEFAULT NULL,
            memo         VARCHAR(300) DEFAULT NULL,
            PRIMARY KEY (line_id),
            KEY idx_line_sheet (sheet_id, sort_order),
            KEY idx_line_src (src_type, src_id),
            KEY idx_line_group (sheet_id, group_no),
            KEY idx_line_split (split_parent)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-對帳底稿明細（加總/拆分/排序/勾選都存這裡，不動來源憑證）'");

        /* 對帳對象選項：部分客戶不提供對帳單（我方直接以出貨單認列待收金額），
           這種對象不會有「對方紙本合計」，畫面上不該一直顯示差額與未輸入提醒。
           刻意不加欄位到 customer_list / maker_list——那兩張是全系統重度使用的主檔，
           而這是「會計對帳」單一模組的設定，收在自己的表即可（同 acc_recon 的理由）。 */
        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_party_opt (
            side            VARCHAR(2)  NOT NULL COMMENT 'ar=應收 ap=應付',
            party_id        VARCHAR(20) NOT NULL COMMENT '客戶簡稱／廠商 maker_id_no',
            no_statement    TINYINT(1)  NOT NULL DEFAULT 0 COMMENT '1=對方不提供對帳單，直接以我方出貨單認列',
            note            VARCHAR(200) DEFAULT NULL,
            updated_by      INT          DEFAULT NULL,
            updated_by_name VARCHAR(50)  DEFAULT NULL,
            updated_at      DATETIME     DEFAULT NULL,
            PRIMARY KEY (side, party_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-對帳對象選項（是否提供對帳單）'");

        /* 出貨單上的客戶簡稱 ↔ 客戶主檔（ERP 寫「高鋒工業」、主檔是「高鋒」這種）。
           一筆別名同時涵蓋歷史與往後匯入的新資料，比逐列改 is_list 安全得多。 */
        $db->exec("CREATE TABLE IF NOT EXISTS acc_customer_alias (
            alias_name      VARCHAR(100) NOT NULL COMMENT '出貨/退貨單上的客戶簡稱（is_list.Client_name）',
            customer_id     CHAR(11)     NOT NULL COMMENT 'customer_list.customer_id',
            created_by      INT          DEFAULT NULL,
            created_by_name VARCHAR(50)  DEFAULT NULL,
            created_at      DATETIME     DEFAULT NULL,
            PRIMARY KEY (alias_name),
            KEY idx_alias_cust (customer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-客戶簡稱別名（出貨單簡稱對不到主檔時的對照）'");

        foreach (['vendor_inv_no' => "VARCHAR(30) DEFAULT NULL COMMENT '廠商開來的發票號碼(應付)'",
                  'vendor_inv_date' => "DATE DEFAULT NULL COMMENT '廠商發票日期(應付)'"] as $col => $def) {
            $q = $db->prepare("SHOW COLUMNS FROM acc_recon_sheet LIKE ?"); $q->execute([$col]);
            if (!$q->fetch()) $db->exec("ALTER TABLE acc_recon_sheet ADD COLUMN $col $def");
        }

        /* 應付對帳單可登錄多張廠商發票（每張自己的含稅金額）；acc_recon_sheet.vendor_inv_no/date 維持存第一張供舊程式使用 */
        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_sheet_vinv (
            vinv_id   INT AUTO_INCREMENT PRIMARY KEY,
            sheet_id  INT NOT NULL,
            seq       INT NOT NULL DEFAULT 1,
            inv_no    VARCHAR(30) NOT NULL COMMENT '廠商發票號碼',
            inv_date  DATE NOT NULL COMMENT '發票日期',
            amount    DECIMAL(14,2) DEFAULT NULL COMMENT '該張發票含稅金額（空＝未填）',
            KEY idx_vinv_sheet (sheet_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-應付對帳單的廠商發票（可多張）'");

        foreach (['discount_pct' => "DECIMAL(6,3) DEFAULT NULL COMMENT '客戶折扣%（開立當下快照）'",
                  'discount_amt' => "DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '折扣金額（正數，已含在未稅金額的扣除中）'",
                  'discount_mode' => "VARCHAR(8) NOT NULL DEFAULT 'net' COMMENT '折扣計算方式：net＝未稅×折扣%（原方式）／incl＝含稅總額維持原金額'",
                  'is_prepay' => "TINYINT NOT NULL DEFAULT 0 COMMENT '無單據發票是否為預收貨款（補傳票改用預收貨款科目並綁定訂單）'"] as $col => $def) {
            $q = $db->prepare("SHOW COLUMNS FROM acc_invoice LIKE ?"); $q->execute([$col]);
            if (!$q->fetch()) $db->exec("ALTER TABLE acc_invoice ADD COLUMN $col $def");
        }
        // 預收貨款類無單據發票綁定的訂單（可多筆；金額為含稅，合計須等於發票含稅金額）
        $db->exec("CREATE TABLE IF NOT EXISTS acc_invoice_order (
            id         INT NOT NULL AUTO_INCREMENT,
            invoice_id INT NOT NULL,
            order_id   INT NOT NULL,
            amount     DECIMAL(16,2) NOT NULL DEFAULT 0 COMMENT '此訂單分得的預收金額（含稅）',
            PRIMARY KEY (id), KEY idx_io_inv (invoice_id), KEY idx_io_ord (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-預收貨款無單據發票綁定的訂單'");

        /* 對帳批次：同一客戶同一帳款月份可以對好幾次（每週／每兩週對帳），每按一次「確認正確」＝一個批次，
           只鎖那一次勾選的明細；退回重對時選的是「哪一次對帳」。 */
        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_batch (
            batch_id          INT NOT NULL AUTO_INCREMENT,
            sheet_id          INT NOT NULL,
            seq               INT NOT NULL DEFAULT 1 COMMENT '第幾次對帳',
            status            VARCHAR(10) NOT NULL DEFAULT 'active' COMMENT 'active=有效 reopened=已退回',
            our_total         DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '這一次對帳的未稅合計',
            their_total       DECIMAL(14,2) DEFAULT NULL COMMENT '這一次對方紙本合計',
            line_cnt          INT NOT NULL DEFAULT 0,
            confirmed_by      INT DEFAULT NULL,
            confirmed_by_name VARCHAR(50) DEFAULT NULL,
            confirmed_at      DATETIME DEFAULT NULL,
            reopen_by         INT DEFAULT NULL,
            reopen_by_name    VARCHAR(50) DEFAULT NULL,
            reopen_at         DATETIME DEFAULT NULL,
            reopen_reason     VARCHAR(300) DEFAULT NULL,
            PRIMARY KEY (batch_id),
            KEY idx_batch_sheet (sheet_id, seq)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計-對帳批次（每次確認正確一筆）'");
        $q = $db->prepare("SHOW COLUMNS FROM acc_recon_line LIKE 'batch_id'"); $q->execute();
        if (!$q->fetch()) $db->exec("ALTER TABLE acc_recon_line ADD COLUMN batch_id INT DEFAULT NULL COMMENT '所屬對帳批次（空＝尚未鎖）', ADD KEY idx_line_batch (batch_id)");
        // 舊資料：已鎖帳的底稿視為第 1 次對帳（只補一次）
        foreach ($db->query("SELECT s.* FROM acc_recon_sheet s WHERE s.status='confirmed'
                             AND NOT EXISTS (SELECT 1 FROM acc_recon_batch b WHERE b.sheet_id=s.sheet_id)")->fetchAll(PDO::FETCH_ASSOC) as $s0) {
            $db->prepare("INSERT INTO acc_recon_batch (sheet_id,seq,status,our_total,their_total,line_cnt,confirmed_by,confirmed_by_name,confirmed_at)
                          VALUES (?,?,?,?,?,(SELECT COUNT(*) FROM acc_recon_line WHERE sheet_id=? AND split_parent IS NULL),?,?,?)")
               ->execute([(int)$s0['sheet_id'], 1, 'active', (float)$s0['our_total'], $s0['their_total'], (int)$s0['sheet_id'],
                          $s0['confirmed_by'], $s0['confirmed_by_name'], $s0['confirmed_at']]);
            $bid = (int)$db->lastInsertId();
            $db->prepare("UPDATE acc_recon_line SET batch_id=? WHERE sheet_id=? AND batch_id IS NULL")->execute([$bid, (int)$s0['sheet_id']]);
        }

        $done = true;
    } catch (Throwable $e) {
        error_log('acc_ensure_schema 失敗: ' . $e->getMessage());
    }
}

/* ============================================================
 * 對帳工作底稿
 *
 * 設計要點（對應使用者實務）：
 *  - 加總／拆分只影響底稿，永不寫回 is_list / bom_ing_transfer_log。
 *    orig_* 永久保留原始值，adj_* 是對帳當下的算法，會計與稽核兩邊都看得到。
 *  - 拆分驗證：子列金額合計必須等於父列金額，避免對帳把錢對掉。
 *  - 一個 (側別, 對象, 帳款月份) 只有一份底稿；確認送出後暫存即成為已確認紀錄。
 *  - 確認鎖帳後，該底稿涵蓋的憑證不可再用 acc_edit_doc 修改，
 *    要改必須由會計管理員先退回（reopen），全程留稽核。
 * ============================================================ */

/** 取得底稿（含明細）；沒有暫存時回 null */
function acc_sheet_get(PDO $db, string $side, string $partyId, string $bm): ?array
{
    acc_ensure_schema($db);
    $st = $db->prepare("SELECT * FROM acc_recon_sheet WHERE side=? AND party_id=? AND billing_month=? LIMIT 1");
    $st->execute([$side, $partyId, $bm]);
    $sheet = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sheet) return null;

    $sl = $db->prepare("SELECT * FROM acc_recon_line WHERE sheet_id=? ORDER BY sort_order, line_id");
    $sl->execute([(int)$sheet['sheet_id']]);
    $sheet['lines'] = $sl->fetchAll(PDO::FETCH_ASSOC);

    // 哪些列是拆分父列（有子列指向它）——父列不計入合計，只是容器
    $isParent = [];
    foreach ($sheet['lines'] as $l) {
        if ($l['split_parent'] !== null) $isParent[(int)$l['split_parent']] = true;
    }

    foreach ($sheet['lines'] as &$l) {
        $l['eff_qty']    = ($l['adj_qty']    !== null) ? (int)$l['adj_qty']      : (int)$l['orig_qty'];
        $l['eff_price']  = ($l['adj_price']  !== null) ? (float)$l['adj_price']  : (float)$l['orig_price'];
        $l['eff_amount'] = ($l['adj_amount'] !== null) ? (float)$l['adj_amount'] : (float)$l['orig_amount'];
        $l['adjusted']   = ($l['adj_qty'] !== null || $l['adj_price'] !== null
                            || $l['adj_amount'] !== null || $l['adj_month'] !== null);
        $l['is_split_parent'] = isset($isParent[(int)$l['line_id']]);
        $l['counts_in_total'] = !$l['is_split_parent'];
    }
    unset($l);
    $sheet['vendor_invs'] = acc_sheet_vendor_invs($db, (int)$sheet['sheet_id'], $sheet);
    return $sheet;
}

/** 應付對帳單的廠商發票清單；新表沒有資料時退回舊欄位（單張、無金額） */
function acc_sheet_vendor_invs(PDO $db, int $sheetId, ?array $sheet = null): array
{
    $q = $db->prepare("SELECT inv_no, inv_date, amount FROM acc_recon_sheet_vinv WHERE sheet_id=? ORDER BY seq, vinv_id");
    $q->execute([$sheetId]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows && $sheet && trim((string)($sheet['vendor_inv_no'] ?? '')) !== '')
        $rows = [['inv_no' => (string)$sheet['vendor_inv_no'], 'inv_date' => (string)($sheet['vendor_inv_date'] ?? ''), 'amount' => null]];
    foreach ($rows as &$r) $r['amount'] = ($r['amount'] === null || $r['amount'] === '') ? null : (float)$r['amount'];
    unset($r);
    return $rows;
}

/** 登錄多張廠商發票（整批取代）。$rows＝[{inv_no,inv_date,amount}]；至少一張。金額為含稅，可留空 */
function acc_sheet_vendor_invs_save(PDO $db, int $sheetId, array $rows): array
{
    acc_ensure_schema($db);
    $st = $db->prepare("SELECT side,status FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sheetId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['success' => false, 'message' => '找不到對帳單'];
    if ($r['side'] !== 'ap') return ['success' => false, 'message' => '只有應付對帳單可登錄廠商發票'];
    if ($r['status'] !== 'confirmed') return ['success' => false, 'message' => '請先確認鎖帳後再登錄廠商發票'];
    if (!$rows) return ['success' => false, 'message' => '請至少輸入一張發票'];
    if (count($rows) > 30) return ['success' => false, 'message' => '一份對帳單最多登錄 30 張發票'];
    $clean = []; $seen = [];
    foreach (array_values($rows) as $i => $x) {
        $n = $i + 1;
        $no = str_replace('-', '', strtoupper(trim((string)($x['inv_no'] ?? ''))));
        $dt = trim((string)($x['inv_date'] ?? ''));
        if (!preg_match('/^[A-Z]{2}\d{8}$/', $no)) return ['success' => false, 'message' => "第 {$n} 張：發票號碼格式應為 2 碼英文＋8 碼數字（如 AB12345678）"];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt) || !strtotime($dt)) return ['success' => false, 'message' => "第 {$n} 張：發票日期格式錯誤"];
        if (isset($seen[$no])) return ['success' => false, 'message' => "第 {$n} 張：發票號碼 {$no} 重複輸入"];
        $seen[$no] = true;
        $am = trim(str_replace(',', '', (string)($x['amount'] ?? '')));
        if ($am !== '' && (!is_numeric($am) || (float)$am <= 0)) return ['success' => false, 'message' => "第 {$n} 張：金額須為大於 0 的數字"];
        $clean[] = [$no, $dt, $am === '' ? null : round((float)$am, 2)];
    }
    $withAmt = count(array_filter($clean, fn($c) => $c[2] !== null));
    if (count($clean) > 1 && $withAmt > 0 && $withAmt < count($clean)) return ['success' => false, 'message' => '多張發票時，請每一張都輸入金額（或全部留空）'];
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM acc_recon_sheet_vinv WHERE sheet_id=?")->execute([$sheetId]);
        $ins = $db->prepare("INSERT INTO acc_recon_sheet_vinv (sheet_id,seq,inv_no,inv_date,amount) VALUES (?,?,?,?,?)");
        foreach ($clean as $i => $c) $ins->execute([$sheetId, $i + 1, $c[0], $c[1], $c[2]]);
        $db->prepare("UPDATE acc_recon_sheet SET vendor_inv_no=?, vendor_inv_date=? WHERE sheet_id=?")->execute([$clean[0][0], $clean[0][1], $sheetId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '儲存失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'vendor_inv_no' => $clean[0][0], 'vendor_invs' => acc_sheet_vendor_invs($db, $sheetId),
            'message' => '已登錄 ' . count($clean) . ' 張廠商發票'];
}

/** 底稿是否已鎖（confirmed）。給 acc_edit_doc 用來擋修改。 */
function acc_sheet_locked_src(PDO $db, string $srcType, int $srcId): ?array
{
    try {
        $st = $db->prepare("SELECT s.sheet_id, s.side, s.party_name, s.billing_month, s.status,
                                   s.confirmed_by_name, s.confirmed_at
                            FROM acc_recon_line l
                            JOIN acc_recon_sheet s ON s.sheet_id = l.sheet_id
                            WHERE l.src_type = ? AND l.src_id = ? AND s.status = 'confirmed'
                            LIMIT 1");
        $st->execute([strtoupper($srcType), $srcId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { return null; }
}

/**
 * 從來源憑證組出一份新底稿的明細（不寫入資料庫）。
 * 已有暫存時前端應改用 acc_sheet_get 的內容，避免蓋掉使用者對過的進度。
 */
/**
 * 組底稿明細（含「對帳區間」）。
 *   opt.with_prior  true＝把本帳款月份「以前」還沒對完的憑證一併帶進來（避免前面有遺漏）：
 *                   往前最多 6 個帳款月份（起始日更早則往前延伸、上限 24 個月），
 *                   已被其他底稿（任何狀態）佔用的、以及已開進發票（應收）的不重複帶。
 *   opt.date_from / date_to  人工指定的起訖日（YYYY-MM-DD，空＝不限）；有指定才會過濾，
 *                   沒指定時本月份自己的單據一律保留（含手動改月份進來的）。
 * 回傳多一個 range：結帳日說明、預設截止日、目前套用的起訖日。
 */
function acc_sheet_build(PDO $db, string $side, string $partyId, string $bm, array $opt = []): array
{
    $b = acc_sheet_build_core($db, $side, $partyId, $bm);
    $isD = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false;
    $from = $isD($opt['date_from'] ?? '') ? $opt['date_from'] : '';
    $to   = $isD($opt['date_to']   ?? '') ? $opt['date_to']   : '';
    if ($from !== '' && $to !== '' && $from > $to) { $t = $from; $from = $to; $to = $t; }

    $b['range'] = acc_recon_range_info($db, $side, $partyId, $bm, $b['head'] ?? null);
    $b['range']['from'] = $from;
    $b['range']['to']   = $to;

    if (!empty($opt['with_prior'])) {
        $excl = [];
        try {
            $st = $db->prepare("SELECT l.src_type, l.src_id
                                FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id = l.sheet_id
                                WHERE s.side = ? AND s.party_id = ? AND s.billing_month <> ?
                                  AND s.status <> 'reopened'   /* 已退回重對的底稿＝上次鎖錯，明細不再佔用，否則退回後在正確月份永遠找不到 */
                                  AND l.src_id > 0 AND l.src_type <> 'SPLIT'");
            $st->execute([$side, $partyId, $bm]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $excl[$r['src_type'] . '-' . (int)$r['src_id']] = true;
        } catch (Throwable $e) {}
        if ($side === 'ar') {
            try { foreach (acc_invoiced_src_map($db) as $k => $_) $excl[$k] = true; } catch (Throwable $e) {}
        }
        $have = [];
        foreach ($b['lines'] as $l) $have[$l['src_type'] . '-' . (int)$l['src_id']] = true;

        $back = 6;
        if ($from !== '') {
            $diff = (int)date('Y', strtotime($bm . '-01')) * 12 + (int)date('n', strtotime($bm . '-01'))
                  - ((int)date('Y', strtotime($from)) * 12 + (int)date('n', strtotime($from)));
            $back = max(6, min(24, $diff + 1));
        }
        $prior = 0;
        for ($k = 1; $k <= $back; $k++) {
            $pm = date('Y-m', strtotime($bm . '-01 -' . $k . ' month'));
            try { $pb = acc_sheet_build_core($db, $side, $partyId, $pm); } catch (Throwable $e) { continue; }
            foreach ($pb['lines'] as $l) {
                $key = $l['src_type'] . '-' . (int)$l['src_id'];
                if (isset($excl[$key]) || isset($have[$key])) continue;
                $have[$key] = true;
                $b['lines'][] = $l;
                $prior++;
            }
        }
        $b['range']['prior_count'] = $prior;
        $b['range']['prior_months'] = $back;
    }

    // 截止日晚於帳款月（例如 ERP 對帳單涵蓋到下個月）：把後面月份的明細也帶進來，否則會少撈
    if ($to !== '' && substr($to, 0, 7) > $bm) {
        $exF = [];
        try {
            $st = $db->prepare("SELECT l.src_type, l.src_id FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id = l.sheet_id
                                WHERE s.side = ? AND s.party_id = ? AND s.billing_month <> ? AND s.status <> 'reopened' AND l.src_id > 0 AND l.src_type <> 'SPLIT'");
            $st->execute([$side, $partyId, $bm]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $exF[$r['src_type'] . '-' . (int)$r['src_id']] = true;
        } catch (Throwable $e) {}
        if ($side === 'ar') { try { foreach (acc_invoiced_src_map($db) as $k => $_) $exF[$k] = true; } catch (Throwable $e) {} }
        $haveF = [];
        foreach ($b['lines'] as $l) $haveF[$l['src_type'] . '-' . (int)$l['src_id']] = true;
        for ($k = 1; $k <= 12; $k++) {
            $nm = date('Y-m', strtotime($bm . '-01 +' . $k . ' month'));
            if ($nm > substr($to, 0, 7)) break;
            try { $nb = acc_sheet_build_core($db, $side, $partyId, $nm); } catch (Throwable $e) { continue; }
            foreach ($nb['lines'] as $l) {
                $key = $l['src_type'] . '-' . (int)$l['src_id'];
                if (isset($exF[$key]) || isset($haveF[$key])) continue;
                $haveF[$key] = true;
                $b['lines'][] = $l;
            }
        }
    }

    // 指定要帶入的單據（ERP 對帳單涵蓋的）：帳款月份依單號日期／結帳日算到前後月份的，也要出現在這份底稿
    $wantSet = [];
    foreach ((array)($opt['want_keys'] ?? []) as $wk) if (is_string($wk) && $wk !== '') $wantSet[$wk] = true;
    if ($wantSet) {
        $haveW = [];
        foreach ($b['lines'] as $l) $haveW[$l['src_type'] . '-' . (int)$l['src_id']] = true;
        $miss = array_diff_key($wantSet, $haveW);
        if ($miss) {
            $exW = [];
            try {
                $st = $db->prepare("SELECT l.src_type, l.src_id FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id = l.sheet_id
                                    WHERE s.side = ? AND s.party_id = ? AND s.billing_month <> ? AND s.status <> 'reopened' AND l.src_id > 0 AND l.src_type <> 'SPLIT'");
                $st->execute([$side, $partyId, $bm]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $exW[$r['src_type'] . '-' . (int)$r['src_id']] = true;
            } catch (Throwable $e) {}
            foreach ([1, -1, 2, -2, 3, -3] as $k) {
                if (!$miss) break;
                $pm = date('Y-m', strtotime($bm . '-01 ' . ($k > 0 ? '+' : '') . $k . ' month'));
                try { $pb = acc_sheet_build_core($db, $side, $partyId, $pm); } catch (Throwable $e) { continue; }
                foreach ($pb['lines'] as $l) {
                    $key = $l['src_type'] . '-' . (int)$l['src_id'];
                    if (!isset($miss[$key]) || isset($exW[$key])) continue;
                    $b['lines'][] = $l; unset($miss[$key]);
                }
            }
        }
    }
    if ($from !== '' || $to !== '') {
        $b['lines'] = array_values(array_filter($b['lines'], function ($l) use ($from, $to, $wantSet) {
            if (isset($wantSet[$l['src_type'] . '-' . (int)$l['src_id']])) return true;
            $d = (string)($l['doc_date'] ?? '');
            if ($from !== '' && $d < $from) return false;
            if ($to   !== '' && $d > $to)   return false;
            return true;
        }));
    }
    if ($side === 'ar') {   // 出貨單依「出貨單號」排序（不依日期），同單號依明細 id 維持 ERP 原順序
        usort($b['lines'], fn($x, $y) => strcmp(preg_replace('/^[A-Za-z]+/', '', (string)$x['doc_no']), preg_replace('/^[A-Za-z]+/', '', (string)$y['doc_no'])) ?: ((int)$x['src_id'] <=> (int)$y['src_id']));
    } else {
        usort($b['lines'], fn($x, $y) => strcmp((string)$x['doc_date'], (string)$y['doc_date'])
                                       ?: strcmp((string)$x['doc_no'], (string)$y['doc_no']));
    }
    foreach ($b['lines'] as $i => &$l) $l['sort_order'] = ($i + 1) * 10;
    unset($l);
    return $b;
}

/** 結帳日說明與預設截止日（本次對帳預設只列到這一天以前）。畫面顯示用，不影響歸屬判定。 */
function acc_recon_range_info(PDO $db, string $side, string $partyId, string $bm, ?array $head): array
{
    $last = (int)date('t', strtotime($bm . '-01'));
    $cutDay = null; $label = ''; $exDate = null;
    if ($side === 'ar') {
        $c = acc_customer_of_name($db, $partyId);
        $cut = isset($head['cutoff']) ? (int)$head['cutoff'] : acc_cutoff_for($c, acc_global_cutoff($db));
        $mode = strtoupper(trim((string)($c['settlement_mode'] ?? '')));
        $cutDay = ($cut > 0) ? min($cut, $last) : $last;
        $label = ($cut > 0) ? ('每月 ' . $cut . ' 日') : (($mode === 'VARIABLE') ? '不固定（該月 1 日～月底）' : '月底');
        if ($mode !== 'FIXED' && $mode !== 'EOM' && $mode !== 'VARIABLE') $label .= '（客戶未設定，沿用全站預設）';
        $exDate = acc_settle_ex_of($db, $c)[$bm] ?? null;
    } else {
        $s = acc_settlement_for($db, 'ap', $partyId);
        $eom = (strtoupper((string)$s['mode']) === 'EOM');
        $cutDay = $eom ? $last : min((int)$s['day'], $last);
        $label = $eom ? '月底' : ('每月 ' . (int)$s['day'] . ' 日');
        if (($s['source'] ?? '') !== 'party') $label .= '（廠商未設定，沿用全站預設）';
    }
    $defTo = $exDate ?: sprintf('%s-%02d', $bm, $cutDay);
    return ['cut_label' => $label, 'cut_day' => $cutDay, 'default_to' => $defTo,
            'exception_date' => $exDate, 'from' => '', 'to' => ''];
}

function acc_sheet_build_core(PDO $db, string $side, string $partyId, string $bm): array
{
    $lines = [];
    $i = 0;
    if ($side === 'ap') {
        $d = acc_ap_detail($db, $partyId, $bm);
        foreach ($d['items'] as $it) {
            $lines[] = [
                'sort_order' => ++$i * 10,
                'src_type' => (string)($it['src'] ?? 'TLOG'),
                'src_id' => (int)($it['src_id'] ?? $it['transfer_id']),
                'doc_no' => $it['doc_no'] ?? $it['transfer_no'], 'doc_date' => $it['d'], 'bom' => $it['bom'],
                'product_id' => $it['product_id'], 'spec' => $it['process_name'],
                'orig_qty' => (int)$it['transfer_qty'], 'orig_price' => (float)$it['unit_price'],
                'orig_amount' => (float)$it['process_amount'],
                'adj_qty' => null, 'adj_price' => null, 'adj_amount' => null, 'adj_month' => null,
                'checked' => 0, 'group_no' => null, 'split_parent' => null, 'split_seq' => null,
                'memo' => $it['note'],
            ];
        }
        return ['party_name' => $d['head']['maker_name'], 'lines' => $lines, 'head' => $d['head']];
    }

    // 應收：partyId 傳的是客戶簡稱（is_list 以簡稱歸戶）
    $d = acc_ar_detail($db, $partyId, $bm, true);
    foreach ($d['items'] as $it) {
        $lines[] = [
            'sort_order' => ++$i * 10, 'src_type' => $it['src_type'], 'src_id' => (int)$it['src_id'],
            'doc_no' => $it['no'], 'doc_date' => $it['date'], 'bom' => null,
            'product_id' => $it['product_id'], 'spec' => $it['spec'],
            'orig_qty' => (int)$it['qty'], 'orig_price' => (float)$it['unit_price'],
            'orig_amount' => (float)$it['amount'],
            'adj_qty' => null, 'adj_price' => null, 'adj_amount' => null, 'adj_month' => null,
            'checked' => 0, 'group_no' => null, 'split_parent' => null, 'split_seq' => null,
            'memo' => $it['note'],
        ];
    }
    return ['party_name' => $d['head']['customer'], 'lines' => $lines, 'head' => $d['head']];
}

/** 一列的有效金額：有調整就用調整值，否則用原始值 */
function acc_line_amount(array $l): float
{
    if (array_key_exists('adj_amount', $l) && $l['adj_amount'] !== null && $l['adj_amount'] !== '') {
        return (float)$l['adj_amount'];
    }
    return (float)($l['orig_amount'] ?? 0);
}

/** 找出哪些列是「拆分父列」（有子列指向它）。前端用 client_key，資料庫用 line_id。 */
function acc_split_parent_keys(array $lines, string $keyField = 'client_key',
                               string $parentField = 'split_parent_key'): array
{
    $p = [];
    foreach ($lines as $l) {
        $pk = $l[$parentField] ?? null;
        if ($pk !== null && $pk !== '' && $pk !== 0) $p[(string)$pk] = true;
    }
    return $p;
}

/**
 * 依明細算合計。
 * 關鍵：**有子列的父列不計入合計**——它只是容器，金額由子列代表，
 * 否則同一筆錢會被算兩次。所以前端不需要（也不該）把父列金額歸零。
 */
function acc_sheet_totals(PDO $db, array $lines, string $keyField = 'client_key',
                          string $parentField = 'split_parent_key'): array
{
    $parents = acc_split_parent_keys($lines, $keyField, $parentField);
    $net = 0.0;
    foreach ($lines as $l) {
        $k = (string)($l[$keyField] ?? '');
        if ($k !== '' && isset($parents[$k])) continue;      // 拆分父列不計入
        $net += acc_line_amount($l);
    }
    $tax = round($net * acc_tax_rate($db));
    return ['our_total' => $net, 'tax_amount' => $tax, 'total_amount' => $net + $tax];
}

/**
 * 儲存底稿（暫存）。整批取代明細，並驗證拆分金額守恆。
 * @param array $sheet side, party_id, party_name, billing_month, their_total, memo
 * @param array $lines 前端目前畫面上的所有列
 */
function acc_sheet_save(PDO $db, array $sheet, array $lines, ?array $user): array
{
    acc_ensure_schema($db);
    $side = ($sheet['side'] ?? 'ar') === 'ap' ? 'ap' : 'ar';
    $pid  = trim((string)($sheet['party_id'] ?? ''));
    $bm   = trim((string)($sheet['billing_month'] ?? ''));
    if ($pid === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) {
        return ['success' => false, 'message' => '缺少對象或帳款月份'];
    }

    // 已確認鎖帳的底稿不可覆蓋
    $cur = acc_sheet_get($db, $side, $pid, $bm);
    if ($cur && $cur['status'] === 'confirmed') {
        return ['success' => false,
                'message' => '此對帳單已於 ' . $cur['confirmed_at'] . ' 由 ' . $cur['confirmed_by_name']
                           . ' 確認鎖帳，不可再存暫存。需修改請由會計管理員退回重對。'];
    }

    /* 拆分守恆：同一父列的子列金額合計必須等於父列的有效金額。
       比對基準是父列自己的金額（adj 優先、否則 orig），不是「被歸零後的 0」——
       父列只是容器，金額由子列代表，所以父列不必也不該被前端歸零。 */
    $byParent  = [];
    $parentAmt = [];
    $parentNo  = [];
    foreach ($lines as $idx => $l) {
        $key = (string)($l['client_key'] ?? ('idx' . $idx));
        $pk  = $l['split_parent_key'] ?? null;
        if ($pk !== null && $pk !== '') {
            $byParent[(string)$pk][] = acc_line_amount($l);
        }
        $parentAmt[$key] = acc_line_amount($l);
        $parentNo[$key]  = (string)($l['doc_no'] ?? $key);
    }
    foreach ($byParent as $pk => $childAmts) {
        if (!array_key_exists($pk, $parentAmt)) {
            return ['success' => false, 'message' => '拆分資料異常：找不到子列對應的原列'];
        }
        $sum = array_sum($childAmts);
        if (abs($sum - $parentAmt[$pk]) > 0.01) {
            return ['success' => false,
                    'message' => '拆分金額不符（' . $parentNo[$pk] . '）：拆出的 ' . count($childAmts)
                               . ' 段合計 ' . number_format($sum, 2)
                               . '，原列金額 ' . number_format($parentAmt[$pk], 2)
                               . '，兩者必須相等（對帳不可把錢對掉）'];
        }
    }

    // 已開傳票（已做帳）的明細：金額／數量不可在對帳底稿被調整（DDL 在交易外先跑）
    try {
        require_once __DIR__ . '/acc_voucher_lib.php';
        $vmap = acc_voucher_src_map($db);
        if ($vmap) {
            $old = [];
            if ($cur) {
                $q = $db->prepare("SELECT src_type, src_id, adj_qty, adj_price, adj_amount FROM acc_recon_line WHERE sheet_id=? AND split_parent IS NULL");
                $q->execute([(int)$cur['sheet_id']]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) $old[strtoupper($o['src_type']) . '-' . (int)$o['src_id']] = $o;
            }
            $nv = fn($v) => ($v === '' || $v === null) ? null : round((float)$v, 4);
            foreach ($lines as $l) {
                if (!empty($l['split_parent_key'])) continue;
                $k = strtoupper((string)($l['src_type'] ?? '')) . '-' . (int)($l['src_id'] ?? 0);
                if (!isset($vmap[$k])) continue;
                $o = $old[$k] ?? ['adj_qty' => null, 'adj_price' => null, 'adj_amount' => null];
                foreach (['adj_qty', 'adj_price', 'adj_amount'] as $f)
                    if ($nv($l[$f] ?? null) !== $nv($o[$f])) {
                        return ['success' => false, 'message' => (string)($l['doc_no'] ?? $k) . ' 已有傳票 '
                            . ($vmap[$k]['voucher_no'] ?: '(未填號碼)') . '，金額／數量已鎖定不可調整（需調整請先作廢該傳票）'];
                    }
            }
        }
    } catch (Throwable $e) { error_log('acc_sheet_save voucher guard: ' . $e->getMessage()); }

    // 已掛在有效發票（草稿也算）的明細：金額／數量／單價不可在對帳底稿被調整
    try {
        $invm = acc_invoiced_src_map($db);
        if ($invm) {
            $old = [];
            if ($cur) {
                $q = $db->prepare("SELECT src_type, src_id, adj_qty, adj_price, adj_amount FROM acc_recon_line WHERE sheet_id=? AND split_parent IS NULL");
                $q->execute([(int)$cur['sheet_id']]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) $old[strtoupper($o['src_type']) . '-' . (int)$o['src_id']] = $o;
            }
            $nv2 = fn($v) => ($v === '' || $v === null) ? null : round((float)$v, 4);
            foreach ($lines as $l) {
                if (!empty($l['split_parent_key'])) continue;
                $k = strtoupper((string)($l['src_type'] ?? '')) . '-' . (int)($l['src_id'] ?? 0);
                if (!isset($invm[$k])) continue;
                $o = $old[$k] ?? ['adj_qty' => null, 'adj_price' => null, 'adj_amount' => null];
                foreach (['adj_qty', 'adj_price', 'adj_amount'] as $f)
                    if ($nv2($l[$f] ?? null) !== $nv2($o[$f])) {
                        return ['success' => false, 'message' => (string)($l['doc_no'] ?? $k) . ' 已開在發票 '
                            . ($invm[$k]['invoice_no'] ?: '#' . $invm[$k]['invoice_id']) . ' 上，金額／數量已鎖定不可調整（需調整請先作廢該發票）'];
                    }
            }
        }
    } catch (Throwable $e) { error_log('acc_sheet_save invoice guard: ' . $e->getMessage()); }

    $t = acc_sheet_totals($db, $lines);
    try {
        $db->beginTransaction();
        if ($cur) {
            $sid = (int)$cur['sheet_id'];
            $db->prepare("UPDATE acc_recon_sheet SET party_name=?, our_total=?, their_total=?,
                          tax_amount=?, total_amount=?, memo=?, status='draft',
                          saved_by=?, saved_by_name=?, saved_at=NOW()
                          WHERE sheet_id=?")
               ->execute([$sheet['party_name'] ?? null, $t['our_total'],
                          ($sheet['their_total'] === '' || $sheet['their_total'] === null) ? null : (float)$sheet['their_total'],
                          $t['tax_amount'], $t['total_amount'],
                          mb_substr((string)($sheet['memo'] ?? ''), 0, 500) ?: null,
                          $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null, $sid]);
            $db->prepare("DELETE FROM acc_recon_line WHERE sheet_id=?")->execute([$sid]);
        } else {
            $db->prepare("INSERT INTO acc_recon_sheet
                          (side, party_id, party_name, billing_month, status, our_total, their_total,
                           tax_amount, total_amount, memo, saved_by, saved_by_name, saved_at)
                          VALUES (?,?,?,?,'draft',?,?,?,?,?,?,?,NOW())")
               ->execute([$side, $pid, $sheet['party_name'] ?? null, $bm, $t['our_total'],
                          ($sheet['their_total'] === '' || $sheet['their_total'] === null) ? null : (float)$sheet['their_total'],
                          $t['tax_amount'], $t['total_amount'],
                          mb_substr((string)($sheet['memo'] ?? ''), 0, 500) ?: null,
                          $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null]);
            $sid = (int)$db->lastInsertId();
        }

        // 先插入非拆分列，取得 line_id 後再插子列並接上 split_parent
        $ins = $db->prepare("INSERT INTO acc_recon_line
            (sheet_id, sort_order, src_type, src_id, doc_no, doc_date, bom, product_id, spec,
             orig_qty, orig_price, orig_amount, adj_qty, adj_price, adj_amount, adj_month,
             checked, group_no, split_parent, split_seq, memo)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");

        $keyToId = [];
        foreach ([false, true] as $pass) {                 // 第一輪父列、第二輪子列
            $seq = 0;
            foreach ($lines as $idx => $l) {
                $isChild = !empty($l['split_parent_key']);
                if ($isChild !== $pass) continue;
                $seq++;
                $nul = fn($v) => ($v === '' || $v === null) ? null : $v;
                $ins->execute([
                    $sid, (int)($l['sort_order'] ?? $seq * 10),
                    strtoupper((string)($l['src_type'] ?? 'MANUAL')), (int)($l['src_id'] ?? 0),
                    $nul($l['doc_no'] ?? null), $nul($l['doc_date'] ?? null), $nul($l['bom'] ?? null),
                    $nul($l['product_id'] ?? null), $nul($l['spec'] ?? null),
                    $nul($l['orig_qty'] ?? null), $nul($l['orig_price'] ?? null), $nul($l['orig_amount'] ?? null),
                    $nul($l['adj_qty'] ?? null), $nul($l['adj_price'] ?? null),
                    $nul($l['adj_amount'] ?? null), $nul($l['adj_month'] ?? null),
                    !empty($l['checked']) ? 1 : 0,
                    $nul($l['group_no'] ?? null),
                    $isChild ? ($keyToId[$l['split_parent_key']] ?? null) : null,
                    $nul($l['split_seq'] ?? null),
                    $nul($l['memo'] ?? null),
                ]);
                if (!empty($l['client_key'])) $keyToId[$l['client_key']] = (int)$db->lastInsertId();
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '暫存失敗：' . $e->getMessage()];
    }

    return ['success' => true, 'sheet_id' => $sid, 'totals' => $t,
            'message' => '已暫存對帳進度（' . count($lines) . ' 列）'];
}

/** 應付對帳單鎖帳後登錄廠商開來的發票號碼／日期 */
function acc_sheet_vendor_inv_save(PDO $db, int $sheetId, string $invNo, string $invDate): array
{
    acc_ensure_schema($db);
    $invNo = str_replace('-', '', strtoupper(trim($invNo)));
    if (!preg_match('/^[A-Z]{2}\d{8}$/', $invNo)) return ['success' => false, 'message' => '發票號碼格式應為 2 碼英文＋8 碼數字（如 AB12345678）'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $invDate) || !strtotime($invDate)) return ['success' => false, 'message' => '發票日期格式錯誤'];
    $st = $db->prepare("SELECT side,status FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sheetId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['success' => false, 'message' => '找不到對帳單'];
    if ($r['side'] !== 'ap') return ['success' => false, 'message' => '只有應付對帳單可登錄廠商發票'];
    if ($r['status'] !== 'confirmed') return ['success' => false, 'message' => '請先確認鎖帳後再登錄廠商發票'];
    $cnt = $db->prepare("SELECT COUNT(*) FROM acc_recon_sheet_vinv WHERE sheet_id=?"); $cnt->execute([$sheetId]);
    if ((int)$cnt->fetchColumn() > 1)      // 已登錄多張：單張介面（ERP批次、採購進貨發票）不覆蓋，請到對帳作業改
        return ['success' => false, 'message' => '這份對帳單已登錄多張廠商發票，請到對帳作業的發票區修改'];
    $db->prepare("UPDATE acc_recon_sheet SET vendor_inv_no=?, vendor_inv_date=? WHERE sheet_id=?")->execute([$invNo, $invDate, $sheetId]);
    $db->prepare("DELETE FROM acc_recon_sheet_vinv WHERE sheet_id=?")->execute([$sheetId]);
    $db->prepare("INSERT INTO acc_recon_sheet_vinv (sheet_id,seq,inv_no,inv_date,amount) VALUES (?,1,?,?,NULL)")->execute([$sheetId, $invNo, $invDate]);
    return ['success' => true, 'vendor_inv_no' => $invNo, 'message' => '已登錄廠商發票 ' . $invNo];
}

/** 建立一個對帳批次並把明細蓋上去（呼叫端已在交易中）。回傳 batch_id */
function acc_batch_create(PDO $db, int $sheetId, array $lineIds, float $our, ?float $their, ?array $user): int
{
    $q = $db->prepare("SELECT COALESCE(MAX(seq),0)+1 FROM acc_recon_batch WHERE sheet_id=?");
    $q->execute([$sheetId]);
    $seq = (int)$q->fetchColumn();
    $cnt = 0;
    if ($lineIds) {
        $ph = implode(',', array_fill(0, count($lineIds), '?'));
        $c = $db->prepare("SELECT COUNT(*) FROM acc_recon_line WHERE line_id IN ($ph) AND split_parent IS NULL");
        $c->execute($lineIds); $cnt = (int)$c->fetchColumn();
    }
    $db->prepare("INSERT INTO acc_recon_batch (sheet_id,seq,status,our_total,their_total,line_cnt,confirmed_by,confirmed_by_name,confirmed_at)
                  VALUES (?,?,'active',?,?,?,?,?,NOW())")
       ->execute([$sheetId, $seq, $our, $their, $cnt, $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null]);
    $bid = (int)$db->lastInsertId();
    if ($lineIds) {
        $ph = implode(',', array_fill(0, count($lineIds), '?'));
        $db->prepare("UPDATE acc_recon_line SET batch_id=? WHERE line_id IN ($ph)")->execute(array_merge([$bid], $lineIds));
    }
    return $bid;
}

/** 確認正確 → 鎖帳。涵蓋的憑證一併標為已對完，並寫稽核。 */
function acc_sheet_confirm(PDO $db, int $sheetId, ?array $user): array
{
    acc_ensure_schema($db);
    $st = $db->prepare("SELECT * FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sheetId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) return ['success' => false, 'message' => '找不到對帳單'];
    if ($s['status'] === 'confirmed') {
        return ['success' => false, 'message' => '此對帳單已經確認鎖帳（' . $s['confirmed_at'] . '）'];
    }

    $sl = $db->prepare("SELECT line_id, src_type, src_id, checked, split_parent, orig_qty, orig_price, adj_qty, adj_price, adj_amount FROM acc_recon_line WHERE sheet_id=?");
    $sl->execute([$sheetId]);
    $all = $sl->fetchAll(PDO::FETCH_ASSOC);
    if (!$all) return ['success' => false, 'message' => '此對帳單沒有明細，不能確認'];

    /* 只鎖「已勾選（已對到）」的明細：沒勾的代表這次沒對到，不鎖、從這份底稿移出，
       之後仍屬於可對帳的憑證，下個月（或重新開啟）會依「往前未對完」自動再帶入。
       拆分的父子要一起留（父列只是容器，金額在子列）。 */
    $keep = [];
    foreach ($all as $l) if (!empty($l['checked'])) $keep[(int)$l['line_id']] = true;
    foreach ($all as $l) {            // 有留下的子列→父列也留；有留下的父列→它的子列也留
        if (empty($keep[(int)$l['line_id']])) continue;
        if (!empty($l['split_parent'])) $keep[(int)$l['split_parent']] = true;
    }
    foreach ($all as $l) if (!empty($l['split_parent']) && !empty($keep[(int)$l['split_parent']])) $keep[(int)$l['line_id']] = true;
    if (!$keep) return ['success' => false, 'message' => '沒有任何已勾選（已對到）的明細，不能確認鎖帳'];
    $lines = []; $drop = []; $dropSrc = [];
    foreach ($all as $l) {
        if (!empty($keep[(int)$l['line_id']])) $lines[] = $l;
        else { $drop[] = (int)$l['line_id']; if (in_array(strtoupper((string)$l['src_type']), ['IS', 'IR'], true) && (int)$l['src_id'] > 0) $dropSrc[] = [strtoupper((string)$l['src_type']), (int)$l['src_id']]; }
    }
    $unchecked = count($drop);

    try {
        $db->beginTransaction();
        if ($drop) {
            $ph = implode(',', array_fill(0, count($drop), '?'));
            $db->prepare("DELETE FROM acc_recon_line WHERE sheet_id=? AND line_id IN ($ph)")->execute(array_merge([$sheetId], $drop));
            // 合計改以留下的明細重算（拆分父列不計入）
            $rl = $db->prepare("SELECT line_id, split_parent, orig_amount, adj_amount FROM acc_recon_line WHERE sheet_id=?");
            $rl->execute([$sheetId]);
            $rows = $rl->fetchAll(PDO::FETCH_ASSOC);
            $par = []; foreach ($rows as $r) if (!empty($r['split_parent'])) $par[(int)$r['split_parent']] = true;
            $net = 0.0;
            foreach ($rows as $r) { if (isset($par[(int)$r['line_id']])) continue; $net += ($r['adj_amount'] !== null) ? (float)$r['adj_amount'] : (float)$r['orig_amount']; }
            $tax = round($net * acc_tax_rate($db));
            $db->prepare("UPDATE acc_recon_sheet SET our_total=?, tax_amount=?, total_amount=? WHERE sheet_id=?")->execute([$net, $tax, $net + $tax, $sheetId]);
            $s['our_total'] = $net; $s['tax_amount'] = $tax; $s['total_amount'] = $net + $tax;
        }
        // 應收：這個客戶、這個月的「草稿發票」裡含有沒對到（被移出）的憑證，一併從草稿拿掉並重算（已轉出／已開立的發票不動）
        $invFix = 0;
        if ($dropSrc && (string)$s['side'] === 'ar') {
            $qi = $db->prepare("SELECT i.invoice_id FROM acc_invoice i JOIN acc_invoice_item it ON it.invoice_id=i.invoice_id
                                 WHERE i.status='draft' AND i.customer_name=? AND i.billing_month=? AND it.src_type=? AND it.src_id=? LIMIT 1");
            $touched = [];
            foreach ($dropSrc as [$t, $sid]) {
                $qi->execute([$s['party_id'], $s['billing_month'], $t, $sid]);
                $iid = (int)$qi->fetchColumn();
                if ($iid <= 0) continue;
                $db->prepare("DELETE FROM acc_invoice_item WHERE invoice_id=? AND src_type=? AND src_id=?")->execute([$iid, $t, $sid]);
                $touched[$iid] = 1; $invFix++;
            }
            foreach (array_keys($touched) as $iid) {
                $tq = $db->prepare("SELECT COUNT(*) FROM acc_invoice_item WHERE invoice_id=? AND src_type NOT IN ('DISC','PRP')");
                $tq->execute([$iid]);
                if ((int)$tq->fetchColumn() <= 0) {
                    $db->prepare("DELETE FROM acc_invoice_item WHERE invoice_id=?")->execute([$iid]);
                    $db->prepare("DELETE FROM acc_invoice WHERE invoice_id=? AND status='draft'")->execute([$iid]); continue;
                }
                acc_inv_recalc($db, $iid);
            }
        }
        $db->prepare("UPDATE acc_recon_sheet SET status='confirmed', confirmed_by=?, confirmed_by_name=?,
                      confirmed_at=NOW() WHERE sheet_id=?")
           ->execute([$user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null, $sheetId]);
        acc_batch_create($db, $sheetId, array_map(fn($x) => (int)$x['line_id'], $lines), (float)$s['our_total'],
                         $s['their_total'] === null ? null : (float)$s['their_total'], $user);

        // 對帳單上調整過的單價（含只改金額者反推的單價）鎖帳後回寫到原始出貨／退貨單，往後各處讀到的就是對完的價格。
        // 拆分列（同一憑證多列）不回寫；數量不回寫（會牽動出貨量／訂單未交量）。
        $priceFix = [];
        $splitKeys = [];
        foreach ($lines as $l) if (!empty($l['split_parent'])) $splitKeys[(int)$l['split_parent']] = 1;
        foreach ($lines as $l) {
            $t = strtoupper((string)$l['src_type']);
            if (!in_array($t, ['IS', 'IR'], true) || (int)$l['src_id'] <= 0) continue;
            if (!empty($l['split_parent']) || isset($splitKeys[(int)$l['line_id']])) continue;
            $np = null;
            if ($l['adj_price'] !== null) {
                $np = abs((float)$l['adj_price']);
            } elseif ($l['adj_amount'] !== null) {
                $q = abs((float)($l['adj_qty'] !== null ? $l['adj_qty'] : $l['orig_qty']));
                if ($q > 0) $np = round(abs((float)$l['adj_amount']) / $q, 4);
            }
            if ($np === null) continue;
            $tbl = $t === 'IS' ? 'is_list' : 'ir_track';
            $idc = $t === 'IS' ? 'IS_id' : 'IR_id';
            $oq = $db->prepare("SELECT Unit_price FROM {$tbl} WHERE {$idc}=?");
            $oq->execute([(int)$l['src_id']]);
            $old = $oq->fetchColumn();
            if ($old === false || abs((float)$old - $np) < 0.00005) continue;
            $db->prepare("UPDATE {$tbl} SET Unit_price=? WHERE {$idc}=?")->execute([$np, (int)$l['src_id']]);
            $priceFix[] = ['t' => $t, 'id' => (int)$l['src_id'], 'old' => (float)$old, 'new' => $np];
        }
        foreach ($priceFix as $pf) {
            acc_audit($db, 'ACC_RECON', $pf['t'] === 'IS' ? 'is_list' : 'ir_track', $pf['id'],
                      $s['party_name'] . ' ' . $s['billing_month'], ['Unit_price' => ['old' => $pf['old'], 'new' => $pf['new']]],
                      '對帳鎖帳：調整單價回寫原始單據', $user);
        }

        // 涵蓋的原始憑證標為已對完
        foreach ($lines as $l) {
            $t = strtoupper((string)$l['src_type']);
            if (!in_array($t, ['IS', 'IR', 'TLOG', 'PURC'], true) || (int)$l['src_id'] <= 0) continue;
            $side = in_array($t, ['TLOG', 'PURC'], true) ? 'ap' : 'ar';
            $db->prepare("INSERT INTO acc_recon (src_type, src_id, side, status, recon_by, recon_by_name, recon_at)
                          VALUES (?,?,?,'ok',?,?,NOW())
                          ON DUPLICATE KEY UPDATE status='ok', recon_by=VALUES(recon_by),
                            recon_by_name=VALUES(recon_by_name), recon_at=NOW(), Modified_At=NOW()")
               ->execute([$t, (int)$l['src_id'], $side,
                          $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null]);
        }

        acc_audit($db, 'ACC_RECON', 'acc_recon_sheet', $sheetId,
                  $s['party_name'] . ' ' . $s['billing_month'], [
                      'status'       => ['old' => $s['status'], 'new' => 'confirmed'],
                      'our_total'    => ['old' => null, 'new' => (float)$s['our_total']],
                      'their_total'  => ['old' => null, 'new' => $s['their_total'] === null ? null : (float)$s['their_total']],
                      'tax_amount'   => ['old' => null, 'new' => (float)$s['tax_amount']],
                      'total_amount' => ['old' => null, 'new' => (float)$s['total_amount']],
                      'line_count'   => ['old' => null, 'new' => count($lines)],
                  ], '對帳確認鎖帳', $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '確認失敗：' . $e->getMessage()];
    }

    return ['success' => true, 'locked' => count($lines), 'unchecked' => $unchecked,
            'message' => '已確認鎖帳，' . count($lines) . ' 筆憑證標記為已對完'
                       . ($unchecked ? "；未勾選的 {$unchecked} 筆沒有鎖定，已移出這份對帳單，之後仍可對帳" : '')
                       . (!empty($invFix) ? "；並已從草稿發票移除 {$invFix} 筆未對到的明細" : '')];
}

/**
 * 已鎖帳的底稿「追加」新一份對帳單的明細（每週／每兩週對帳，同一個月會鎖好幾次）。
 * 只新增明細並一併標為已對完，原本已鎖的列一個字都不動；與 acc_sheet_confirm 同樣只收已勾選的列。
 */
function acc_sheet_append_confirmed(PDO $db, int $sheetId, array $lines, ?array $user, ?float $their = null): array
{
    acc_ensure_schema($db);
    $st = $db->prepare("SELECT * FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sheetId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) return ['success' => false, 'message' => '找不到對帳單'];
    if ($s['status'] !== 'confirmed') return ['success' => false, 'message' => '底稿不是鎖帳狀態，不需追加'];
    $ex = $db->prepare("SELECT src_type, src_id FROM acc_recon_line WHERE sheet_id=? AND src_id>0");
    $ex->execute([$sheetId]);
    $have = [];
    foreach ($ex->fetchAll(PDO::FETCH_ASSOC) as $r) $have[strtoupper($r['src_type']) . '-' . (int)$r['src_id']] = true;
    $add = [];
    foreach ($lines as $l) {
        $t = strtoupper((string)($l['src_type'] ?? ''));
        if (!in_array($t, ['IS', 'IR', 'TLOG', 'PURC'], true) || (int)($l['src_id'] ?? 0) <= 0) continue;
        if (!empty($l['split_parent_key']) || empty($l['checked']) || isset($have[$t . '-' . (int)$l['src_id']])) continue;
        $add[] = $l;
    }
    if (!$add) return ['success' => true, 'added' => 0, 'message' => '沒有需要追加的明細'];
    try {
        $db->beginTransaction();
        $mx = $db->prepare("SELECT COALESCE(MAX(sort_order),0) FROM acc_recon_line WHERE sheet_id=?");
        $mx->execute([$sheetId]);
        $seq = (int)$mx->fetchColumn();
        $nul = fn($v) => ($v === '' || $v === null) ? null : $v;
        $ins = $db->prepare("INSERT INTO acc_recon_line
            (sheet_id, sort_order, src_type, src_id, doc_no, doc_date, bom, product_id, spec,
             orig_qty, orig_price, orig_amount, adj_qty, adj_price, adj_amount, adj_month, checked, group_no, split_parent, split_seq, memo)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NULL,NULL,NULL,?)");
        $mark = $db->prepare("INSERT INTO acc_recon (src_type, src_id, side, status, recon_by, recon_by_name, recon_at)
                              VALUES (?,?,?,'ok',?,?,NOW())
                              ON DUPLICATE KEY UPDATE status='ok', recon_by=VALUES(recon_by), recon_by_name=VALUES(recon_by_name), recon_at=NOW(), Modified_At=NOW()");
        $newIds = []; $addNet = 0.0;
        foreach ($add as $l) {
            $seq += 10;
            $t = strtoupper((string)$l['src_type']);
            $ins->execute([$sheetId, $seq, $t, (int)$l['src_id'], $nul($l['doc_no'] ?? null), $nul($l['doc_date'] ?? null), $nul($l['bom'] ?? null),
                           $nul($l['product_id'] ?? null), $nul($l['spec'] ?? null), $nul($l['orig_qty'] ?? null), $nul($l['orig_price'] ?? null),
                           $nul($l['orig_amount'] ?? null), $nul($l['adj_qty'] ?? null), $nul($l['adj_price'] ?? null), $nul($l['adj_amount'] ?? null),
                           $nul($l['adj_month'] ?? null), $nul($l['memo'] ?? null)]);
            $newIds[] = (int)$db->lastInsertId();
            $addNet += (($l['adj_amount'] ?? null) !== null && $l['adj_amount'] !== '') ? (float)$l['adj_amount'] : (float)($l['orig_amount'] ?? 0);
            $mark->execute([$t, (int)$l['src_id'], in_array($t, ['TLOG', 'PURC'], true) ? 'ap' : 'ar',
                            $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null]);
            // 與鎖帳相同：對帳時調整的單價回寫到原始出貨／退貨單
            if (in_array($t, ['IS', 'IR'], true) && ($l['adj_price'] ?? null) !== null && $l['adj_price'] !== '') {
                $tbl = $t === 'IS' ? 'is_list' : 'ir_track'; $idc = $t === 'IS' ? 'IS_id' : 'IR_id';
                $np = abs((float)$l['adj_price']);
                $oq = $db->prepare("SELECT Unit_price FROM {$tbl} WHERE {$idc}=?"); $oq->execute([(int)$l['src_id']]);
                $old = $oq->fetchColumn();
                if ($old !== false && abs((float)$old - $np) >= 0.00005) {
                    $db->prepare("UPDATE {$tbl} SET Unit_price=? WHERE {$idc}=?")->execute([$np, (int)$l['src_id']]);
                    acc_audit($db, 'ACC_RECON', $tbl, (int)$l['src_id'], $s['party_name'] . ' ' . $s['billing_month'],
                              ['Unit_price' => ['old' => (float)$old, 'new' => $np]], '對帳追加鎖帳：調整單價回寫原始單據', $user);
                }
            }
        }
        $rl = $db->prepare("SELECT line_id, split_parent, orig_amount, adj_amount FROM acc_recon_line WHERE sheet_id=?");
        $rl->execute([$sheetId]);
        $rows = $rl->fetchAll(PDO::FETCH_ASSOC);
        $par = []; foreach ($rows as $r) if (!empty($r['split_parent'])) $par[(int)$r['split_parent']] = true;
        $net = 0.0;
        foreach ($rows as $r) { if (isset($par[(int)$r['line_id']])) continue; $net += ($r['adj_amount'] !== null) ? (float)$r['adj_amount'] : (float)$r['orig_amount']; }
        $tax = round($net * acc_tax_rate($db));
        $db->prepare("UPDATE acc_recon_sheet SET our_total=?, tax_amount=?, total_amount=? WHERE sheet_id=?")->execute([$net, $tax, $net + $tax, $sheetId]);
        acc_batch_create($db, $sheetId, $newIds, round($addNet, 2), $their, $user);
        acc_sheet_their_sync($db, $sheetId);
        acc_audit($db, 'ACC_RECON', 'acc_recon_sheet', $sheetId, $s['party_name'] . ' ' . $s['billing_month'],
                  ['line_count' => ['old' => count($rows) - count($add), 'new' => count($rows)]], '對帳單追加鎖帳（同月另一份對帳單）', $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '追加失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'added' => count($add), 'message' => '已追加鎖帳 ' . count($add) . ' 筆'];
}

/** 底稿的「對方紙本合計」＝各次有效對帳的加總（沒有任何一次填過就維持空白） */
function acc_sheet_their_sync(PDO $db, int $sheetId): void
{
    $q = $db->prepare("SELECT COUNT(their_total), COALESCE(SUM(their_total),0) FROM acc_recon_batch WHERE sheet_id=? AND status='active'");
    $q->execute([$sheetId]);
    [$n, $sum] = $q->fetch(PDO::FETCH_NUM);
    $db->prepare("UPDATE acc_recon_sheet SET their_total=? WHERE sheet_id=?")->execute([(int)$n > 0 ? round((float)$sum, 2) : null, $sheetId]);
}

/** 某份底稿的各次對帳（含已退回的），由舊到新 */
function acc_sheet_batches(PDO $db, int $sheetId): array
{
    acc_ensure_schema($db);
    $q = $db->prepare("SELECT b.*, (SELECT COUNT(*) FROM acc_recon_line l WHERE l.batch_id=b.batch_id AND l.split_parent IS NULL) AS cnt_now
                       FROM acc_recon_batch b WHERE b.sheet_id=? ORDER BY b.seq");
    $q->execute([$sheetId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 退回某一次對帳（僅會計管理員；權限在 API 層檢查）。
 * 只把那一次鎖的明細移出底稿、解除對完標記，其他次對帳不動；那一次若已開發票／傳票則不給退（要先作廢）。
 * 底稿上只剩這一次時，等同整份退回重對（沿用 acc_sheet_reopen）。
 */
function acc_batch_reopen(PDO $db, int $batchId, string $reason, ?array $user): array
{
    acc_ensure_schema($db);
    $reason = trim($reason);
    if (mb_strlen($reason) < 2) return ['success' => false, 'message' => '請填寫退回原因（至少 2 個字）'];
    $q = $db->prepare("SELECT * FROM acc_recon_batch WHERE batch_id=?"); $q->execute([$batchId]);
    $b = $q->fetch(PDO::FETCH_ASSOC);
    if (!$b) return ['success' => false, 'message' => '找不到這一次對帳'];
    if ($b['status'] !== 'active') return ['success' => false, 'message' => '這一次對帳已經退回過了'];
    $sid = (int)$b['sheet_id'];
    $q = $db->prepare("SELECT * FROM acc_recon_sheet WHERE sheet_id=?"); $q->execute([$sid]);
    $s = $q->fetch(PDO::FETCH_ASSOC);
    if (!$s || $s['status'] !== 'confirmed') return ['success' => false, 'message' => '此對帳單並未處於鎖帳狀態'];

    $q = $db->prepare("SELECT COUNT(*) FROM acc_recon_batch WHERE sheet_id=? AND status='active'"); $q->execute([$sid]);
    if ((int)$q->fetchColumn() <= 1) {                       // 只剩這一次：整份退回
        $r = acc_sheet_reopen($db, $sid, $reason, $user);
        if (!empty($r['success'])) {
            $db->prepare("UPDATE acc_recon_batch SET status='reopened', reopen_by=?, reopen_by_name=?, reopen_at=NOW(), reopen_reason=? WHERE batch_id=?")
               ->execute([$user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null, mb_substr($reason, 0, 300), $batchId]);
            $db->prepare("UPDATE acc_recon_line SET batch_id=NULL WHERE batch_id=?")->execute([$batchId]);
        }
        return $r;
    }

    $q = $db->prepare("SELECT line_id, src_type, src_id, doc_no FROM acc_recon_line WHERE batch_id=?"); $q->execute([$batchId]);
    $lines = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$lines) return ['success' => false, 'message' => '這一次對帳已沒有明細'];
    // 已開發票／傳票的明細不可退
    $blk = [];
    try {
        require_once __DIR__ . '/acc_voucher_lib.php';
        $vm = acc_voucher_src_map($db); $im = ($s['side'] === 'ar') ? acc_invoiced_src_map($db) : [];
        foreach ($lines as $l) {
            if ((int)$l['src_id'] <= 0) continue;
            $k = strtoupper($l['src_type']) . '-' . (int)$l['src_id'];
            if (isset($im[$k])) $blk[] = $l['doc_no'] . '（已開發票）';
            elseif (isset($vm[$k])) $blk[] = $l['doc_no'] . '（已開傳票）';
        }
    } catch (Throwable $e) {}
    if ($blk) return ['success' => false, 'message' => '這一次對帳已有後續單據，不能退回：' . implode('、', array_slice($blk, 0, 6)) . (count($blk) > 6 ? '…' : '') . '。請先作廢發票／傳票'];

    try {
        $db->beginTransaction();
        $ids = array_map(fn($x) => (int)$x['line_id'], $lines);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("DELETE FROM acc_recon_line WHERE line_id IN ($ph)")->execute($ids);
        $del = $db->prepare("DELETE FROM acc_recon WHERE src_type=? AND src_id=?");
        foreach ($lines as $l) if ((int)$l['src_id'] > 0 && in_array(strtoupper($l['src_type']), ['IS', 'IR', 'TLOG', 'PURC'], true)) $del->execute([strtoupper($l['src_type']), (int)$l['src_id']]);
        $db->prepare("UPDATE acc_recon_batch SET status='reopened', reopen_by=?, reopen_by_name=?, reopen_at=NOW(), reopen_reason=? WHERE batch_id=?")
           ->execute([$user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null, mb_substr($reason, 0, 300), $batchId]);
        $rl = $db->prepare("SELECT line_id, split_parent, orig_amount, adj_amount FROM acc_recon_line WHERE sheet_id=?");
        $rl->execute([$sid]);
        $rows = $rl->fetchAll(PDO::FETCH_ASSOC);
        $par = []; foreach ($rows as $r) if (!empty($r['split_parent'])) $par[(int)$r['split_parent']] = true;
        $net = 0.0;
        foreach ($rows as $r) { if (isset($par[(int)$r['line_id']])) continue; $net += ($r['adj_amount'] !== null) ? (float)$r['adj_amount'] : (float)$r['orig_amount']; }
        $tax = round($net * acc_tax_rate($db));
        $db->prepare("UPDATE acc_recon_sheet SET our_total=?, tax_amount=?, total_amount=? WHERE sheet_id=?")->execute([$net, $tax, $net + $tax, $sid]);
        acc_sheet_their_sync($db, $sid);
        acc_audit($db, 'ACC_RECON', 'acc_recon_sheet', $sid, $s['party_name'] . ' ' . $s['billing_month'],
                  ['batch' => ['old' => '第' . (int)$b['seq'] . '次對帳（' . count($lines) . ' 筆）', 'new' => '已退回']], $reason, $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '退回失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'message' => '已退回第 ' . (int)$b['seq'] . ' 次對帳，這 ' . count($lines) . ' 筆回到未對帳，其他次對帳不受影響'];
}

/** 取消暫存：刪除尚未確認鎖帳的底稿（回到「尚未建立」，下次載入重新依單據組出）。已鎖帳／退回重對過的不可刪 */
function acc_sheet_discard(PDO $db, int $sheetId, ?array $user): array
{
    $st = $db->prepare("SELECT * FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sheetId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) return ['success' => false, 'message' => '找不到暫存的對帳單（可能已被取消，請重新整理）'];
    if ($s['status'] !== 'draft') return ['success' => false, 'message' => '只有「暫存中」的對帳單可以取消暫存；已鎖帳或退回重對者請用「退回重對」'];
    $bc = $db->prepare("SELECT COUNT(*) FROM acc_recon_batch WHERE sheet_id=?");
    $bc->execute([$sheetId]);
    if ((int)$bc->fetchColumn() > 0) return ['success' => false, 'message' => '此對帳單已有鎖帳紀錄，不可取消暫存'];
    acc_sheet_excl_ensure($db);   // DDL 先於交易
    try {
        $db->beginTransaction();
        foreach (['acc_recon_line', 'acc_recon_sheet_excl', 'acc_recon_sheet_vinv'] as $t)
            $db->prepare("DELETE FROM $t WHERE sheet_id=?")->execute([$sheetId]);
        $db->prepare("DELETE FROM acc_recon_sheet WHERE sheet_id=? AND status='draft'")->execute([$sheetId]);
        acc_audit($db, 'ACC_RECON', 'acc_recon_sheet', $sheetId,
                  $s['party_name'] . ' ' . $s['billing_month'],
                  ['status' => ['old' => 'draft', 'new' => '取消暫存']], '取消暫存', $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '取消暫存失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'message' => '已取消暫存，此對帳單回到尚未建立狀態'];
}

/** 退回重對（僅會計管理員；權限在 API 層檢查） */
function acc_sheet_reopen(PDO $db, int $sheetId, string $reason, ?array $user): array
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 2) return ['success' => false, 'message' => '請填寫退回原因（至少 2 個字）'];

    $st = $db->prepare("SELECT * FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sheetId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) return ['success' => false, 'message' => '找不到對帳單'];
    if ($s['status'] !== 'confirmed') return ['success' => false, 'message' => '此對帳單並未處於鎖帳狀態'];

    try {
        $db->beginTransaction();
        $db->prepare("UPDATE acc_recon_sheet SET status='reopened', reopen_by=?, reopen_by_name=?,
                      reopen_at=NOW(), reopen_reason=? WHERE sheet_id=?")
           ->execute([$user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null,
                      mb_substr($reason, 0, 300), $sheetId]);
        acc_audit($db, 'ACC_RECON', 'acc_recon_sheet', $sheetId,
                  $s['party_name'] . ' ' . $s['billing_month'],
                  ['status' => ['old' => 'confirmed', 'new' => 'reopened']], $reason, $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '退回失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'message' => '已退回重對，對帳人員可以繼續修改'];
}

/**
 * 底稿清單（會計／稽核看誰對完了、誰還卡著）
 *
 * 排序與統計一律對「全部符合條件」的資料算完才分頁（差額是運算欄位，
 * 只用當頁資料排會排錯）。per_page=0 或未給＝不分頁全部回傳，
 * recon_parties 等既有呼叫端靠這個預設值維持原行為。
 */
/**
 * 對帳底稿的後續進度（應收）：發票／傳票／收款，依底稿明細在各單據上的實際狀態推導，不另存。
 * 加進每列：inv_state(none|draft|exported|issued)、inv_partial、vch_state(none|done)、vch_partial、
 *          pay_state(none|wait|part|paid)。
 */
/** 應付底稿的付款摘要：底稿內採購單(PURC)的付款沖帳 → ap_pay（none／part／paid、付款方式、付款日、支票到期日） */
function acc_sheet_ap_pay(PDO $db, array &$rows): void
{
    $ids = [];
    foreach ($rows as $r) if (($r['side'] ?? '') === 'ap') $ids[(int)$r['sheet_id']] = 1;
    if (!$ids) return;
    $ids = array_keys($ids);
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $db->prepare("SELECT DISTINCT l.sheet_id, l.src_id FROM acc_recon_line l WHERE l.sheet_id IN ($ph) AND l.src_type='PURC' AND l.src_id>0");
        $q->execute($ids);
        $srcBy = []; $allSrc = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) { $srcBy[(int)$x['sheet_id']][] = (int)$x['src_id']; $allSrc[(int)$x['src_id']] = 1; }
        $paidBy = []; $payBy = [];
        if ($allSrc) {
            $sp = implode(',', array_fill(0, count($allSrc), '?'));
            $q = $db->prepare("SELECT a.src_id, a.amount, p.method, p.pay_date, p.check_due
                               FROM acc_payment_alloc a JOIN acc_payment p ON p.payment_id=a.payment_id
                               WHERE a.src_type='PURC' AND a.src_id IN ($sp)");
            $q->execute(array_keys($allSrc));
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $paidBy[(int)$x['src_id']] = ($paidBy[(int)$x['src_id']] ?? 0) + (float)$x['amount'];
                $payBy[(int)$x['src_id']][] = $x;
            }
        }
        foreach ($rows as &$r) {
            if (($r['side'] ?? '') !== 'ap') continue;
            $srcs = $srcBy[(int)$r['sheet_id']] ?? [];
            $paid = 0.0; $meth = []; $last = null; $due = null;
            foreach ($srcs as $sid) {
                $paid += $paidBy[$sid] ?? 0;
                foreach ($payBy[$sid] ?? [] as $x) {
                    $meth[(string)$x['method']] = 1;
                    if ($last === null || $x['pay_date'] > $last) $last = $x['pay_date'];
                    if ($x['method'] === '支票' && $x['check_due'] && ($due === null || $x['check_due'] > $due)) $due = $x['check_due'];
                }
            }
            $tot = (float)($r['total_amount'] ?? 0);
            $st = 'none';
            if ($paid > 0.005) $st = ($tot > 0 && $paid < $tot - 0.5) ? 'part' : 'paid';
            $r['ap_pay'] = ['state' => $st, 'methods' => array_keys($meth), 'date' => $last, 'check_due' => $due];
            if ($due) $r['due_date'] = $due;
        }
        unset($r);
    } catch (Throwable $e) {}
}

function acc_sheet_progress(PDO $db, array &$rows): void
{
    foreach ($rows as &$r) { $r['inv_state'] = 'none'; $r['inv_partial'] = false; $r['vch_state'] = 'none'; $r['vch_partial'] = false; $r['pay_state'] = 'none'; $r['docs'] = []; $r['vchs'] = []; $r['lock_cnt'] = 0; $r['flags'] = ['unrecon' => (($r['status'] ?? '') !== 'confirmed')]; $r['rc_methods'] = []; $r['rc_date'] = null; $r['in_date'] = null; $r['in_due'] = null; $r['in_state'] = 'none'; $r['inv_amount'] = null; $r['due_date'] = null; $r['due_unpaid'] = false; }
    unset($r);
    acc_sheet_ap_pay($db, $rows);
    $ids = [];
    foreach ($rows as $r) if (($r['side'] ?? '') === 'ar') $ids[] = (int)$r['sheet_id'];
    if (!$ids) return;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $tot = []; $invBy = []; $vchBy = []; $invs = []; $vchList = []; $lockCnt = []; $invVch = []; $invRc = [];
    try {
        $q = $db->prepare("SELECT sheet_id, COUNT(*) c FROM acc_recon_batch WHERE sheet_id IN ($ph) GROUP BY sheet_id");
        $q->execute($ids);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) $lockCnt[(int)$x['sheet_id']] = (int)$x['c'];

        $q = $db->prepare("SELECT sheet_id, COUNT(DISTINCT CONCAT(src_type,'-',src_id)) c FROM acc_recon_line WHERE sheet_id IN ($ph) AND src_id>0 AND ABS(COALESCE(orig_amount,0))>=0.0001 GROUP BY sheet_id");
        $q->execute($ids);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) $tot[(int)$x['sheet_id']] = (int)$x['c'];

        $q = $db->prepare("SELECT l.sheet_id, CONCAT(l.src_type,'-',l.src_id) k, i.invoice_id, i.invoice_no, i.invoice_date, i.billing_month, i.status, i.doc_type, i.total_amount,
                                  COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a WHERE a.invoice_id=i.invoice_id),0) paid
                           FROM acc_recon_line l
                           JOIN acc_invoice_item ii ON ii.src_type=l.src_type AND ii.src_id=l.src_id
                           JOIN acc_invoice i ON i.invoice_id=ii.invoice_id AND i.status<>'void'
                           WHERE l.sheet_id IN ($ph) AND l.src_id>0 AND ABS(COALESCE(l.orig_amount,0))>=0.0001");
        $q->execute($ids);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $sid = (int)$x['sheet_id'];
            $invBy[$sid]['keys'][$x['k']] = 1;
            $invs[$sid][(int)$x['invoice_id']] = $x;
        }
        // 每張發票的收款單（沖帳明細），收款／入帳欄用
        $allI = [];
        foreach ($invs as $m) foreach ($m as $iid => $_) $allI[$iid] = 1;
        $allI = array_keys($allI);
        for ($o = 0; $o < count($allI); $o += 500) {
            $part = array_slice($allI, $o, 500);
            $ph3 = implode(',', array_fill(0, count($part), '?'));
            $q = $db->prepare("SELECT a.invoice_id, r.receipt_id, r.receipt_no, r.receipt_date, SUM(a.amount) amt
                               FROM acc_receipt_alloc a JOIN acc_receipt r ON r.receipt_id=a.receipt_id
                               WHERE a.invoice_id IN ($ph3) GROUP BY a.invoice_id, r.receipt_id, r.receipt_no, r.receipt_date");
            $q->execute($part);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x)
                $invRc[(int)$x['invoice_id']][] = ['id' => (int)$x['receipt_id'], 'no' => (string)$x['receipt_no'], 'date' => (string)$x['receipt_date'], 'amount' => (float)$x['amt']];
        }
        // 每張發票各自的傳票（發票明細所屬傳票），發票下面直接顯示傳票號碼
        $allInv = [];
        foreach ($invs as $m) foreach ($m as $iid => $_) $allInv[$iid] = 1;
        $allInv = array_keys($allInv);
        for ($o = 0; $o < count($allInv); $o += 500) {
            $part = array_slice($allInv, $o, 500);
            $ph2 = implode(',', array_fill(0, count($part), '?'));
            $q = $db->prepare("SELECT DISTINCT ii.invoice_id, v.voucher_id, v.voucher_no, v.voucher_date
                               FROM acc_invoice_item ii
                               JOIN acc_voucher_item vi ON vi.src_type=ii.src_type AND vi.src_id=ii.src_id
                               JOIN acc_voucher v ON v.voucher_id=vi.voucher_id AND v.status<>'void'
                               WHERE ii.invoice_id IN ($ph2)");
            $q->execute($part);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x)
                $invVch[(int)$x['invoice_id']][(int)$x['voucher_id']] = ['id' => (int)$x['voucher_id'], 'no' => (string)$x['voucher_no'], 'date' => (string)$x['voucher_date']];
        }
        $q = $db->prepare("SELECT l.sheet_id, CONCAT(l.src_type,'-',l.src_id) k, v.voucher_id, v.voucher_no, v.voucher_date
                           FROM acc_recon_line l
                           JOIN acc_voucher_item vi ON vi.src_type=l.src_type AND vi.src_id=l.src_id
                           JOIN acc_voucher v ON v.voucher_id=vi.voucher_id AND v.status='open'
                           WHERE l.sheet_id IN ($ph) AND l.src_id>0");
        $q->execute($ids);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $vchBy[(int)$x['sheet_id']][$x['k']] = 1;
            $vchList[(int)$x['sheet_id']][(int)$x['voucher_id']] = ['id' => (int)$x['voucher_id'], 'no' => (string)$x['voucher_no'], 'date' => (string)$x['voucher_date']];
        }
    } catch (Throwable $e) { return; }

    require_once __DIR__ . '/acc_receipt_ext_lib.php';
    $termsCache = []; $today = date('Y-m-d');
    $rcInfo = [];
    try {
        require_once __DIR__ . '/acc_receipt_multi_lib.php';
        acc_rm_ensure($db);
        $rids = [];
        foreach ($invRc as $l) foreach ($l as $x) $rids[$x['id']] = 1;
        $rids = array_keys($rids);
        for ($o = 0; $o < count($rids); $o += 500) {
            $part = array_slice($rids, $o, 500); $ph4 = implode(',', array_fill(0, count($part), '?'));
            $q = $db->prepare("SELECT receipt_id, receipt_date, method, amount, check_due FROM acc_receipt WHERE receipt_id IN ($ph4)");
            $q->execute($part);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x)
                $rcInfo[(int)$x['receipt_id']] = ['date' => (string)$x['receipt_date'], 'rv' => false, 'lines' => [], 'hdr' => $x];
            $q = $db->prepare("SELECT line_id, receipt_id, method, amount, check_due, deposit_date FROM acc_receipt_line WHERE receipt_id IN ($ph4) ORDER BY seq");
            $q->execute($part);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x)
                $rcInfo[(int)$x['receipt_id']]['lines'][] = ['line_id' => (int)$x['line_id'], 'method' => (string)$x['method'], 'amount' => (float)$x['amount'],
                    'check_due' => $x['check_due'], 'deposit_date' => $x['deposit_date'], 'dep_vch' => false];
            $q = $db->prepare("SELECT receipt_id, kind, line_id FROM acc_rcpt_voucher WHERE receipt_id IN ($ph4) AND status='ok'");
            $q->execute($part);
            $vv = $q->fetchAll(PDO::FETCH_ASSOC);
            foreach ($vv as $x) if ($x['kind'] === 'RCPT') $rcInfo[(int)$x['receipt_id']]['rv'] = true;
            foreach ($rcInfo as $rid => &$in) {
                if (!$in['lines']) {   // 舊收款單沒有明細列：用表頭
                    $h = $in['hdr']; $in['lines'][] = ['line_id' => 0, 'method' => (string)$h['method'], 'amount' => (float)$h['amount'], 'check_due' => $h['check_due'], 'deposit_date' => null, 'dep_vch' => false];
                }
                foreach ($in['lines'] as &$l) foreach ($vv as $x) if ($x['kind'] === 'DEPOSIT' && (int)$x['receipt_id'] === $rid && (int)$x['line_id'] === $l['line_id']) $l['dep_vch'] = true;
                unset($l);
            }
            unset($in);
        }
    } catch (Throwable $e) { $rcInfo = []; }
    $listedSheets = []; foreach ($rows as $r0) $listedSheets[(int)$r0['sheet_id']] = true;
    foreach ($rows as &$r) {
        $sid = (int)$r['sheet_id']; $n = $tot[$sid] ?? 0;
        $r['lock_cnt'] = $lockCnt[$sid] ?? 0;
        if (!empty($invBy[$sid]['keys'])) {
            $r['inv_partial'] = count($invBy[$sid]['keys']) < $n;
            $st = array_column($invs[$sid], 'status');
            $r['inv_state'] = in_array('draft', $st, true) ? 'draft' : (in_array('exported', $st, true) ? 'exported' : 'issued');
            $sumT = 0.0; $sumP = 0.0; $anyPaid = false;
            foreach ($invs[$sid] as $iv) {
                if ($iv['status'] === 'draft' || $iv['doc_type'] !== 'INVOICE') continue;
                $sumT += (float)$iv['total_amount']; $sumP += (float)$iv['paid'];
                if ((float)$iv['paid'] > 0.005) $anyPaid = true;
            }
            if ($sumT > 0.005) $r['pay_state'] = $sumP >= $sumT - 0.5 ? 'paid' : ($anyPaid ? 'part' : 'wait');
        }
        // 底稿明細實際落在哪些發票／折讓／傳票（一份底稿的明細可能散在不同帳款月份的發票裡，所以逐張列出）
        $pn = (string)($r['party_name'] ?? '');
        if (!isset($termsCache[$pn]) && ($r['side'] ?? '') === 'ar') $termsCache[$pn] = acc_rcpt_cust_terms($db, $pn);
        $terms = $termsCache[$pn] ?? null;
        $invSum = 0.0; $hasInv = false; $dueMin = null; $dueUnpaid = false;
        foreach ($invs[$sid] ?? [] as $iv) {
            $isAl = ($iv['doc_type'] !== 'INVOICE');
            // 帳款月份一律以發票日期的月份認定（例：10/25 結帳，10/18 與 10/29 的發票都算 10 月帳）
            $ibm = preg_match('/^(\d{4}-\d{2})-\d{2}/', (string)($iv['invoice_date'] ?? ''), $mm) ? $mm[1] : (string)$iv['billing_month'];
            $amt = (float)$iv['total_amount'];
            $invSum += $isAl ? -abs($amt) : $amt; $hasInv = true;
            $vv = array_values($invVch[(int)$iv['invoice_id']] ?? []);
            $vd = null; foreach ($vv as $v) if ($v['date'] !== '' && ($vd === null || $v['date'] < $vd)) $vd = $v['date'];
            $due = null; $open = 0.0;
            if (!$isAl && $iv['status'] !== 'draft') {
                $open = round($amt - (float)$iv['paid'], 2);
                if ($terms) $due = acc_rcpt_due_date($terms, $ibm, null, $vd);
                if ($open > 0.5 && $due) {
                    if ($dueMin === null || $due < $dueMin) $dueMin = $due;
                    if ($due <= $today) $dueUnpaid = true;
                }
            }
            $r['docs'][] = ['id' => (int)$iv['invoice_id'], 'no' => (string)$iv['invoice_no'], 'type' => $iv['doc_type'], 'status' => $iv['status'], 'bm' => $ibm,
                            'amount' => $isAl ? -abs($amt) : $amt, 'paid' => (float)$iv['paid'], 'rcpts' => $invRc[(int)$iv['invoice_id']] ?? [], 'due' => $due, 'vchs' => $vv];
        }
        if ($hasInv) $r['inv_amount'] = round($invSum, 2);
        $r['due_date'] = $dueMin; $r['due_unpaid'] = $dueUnpaid;
        usort($r['docs'], fn($a, $b) => $a['id'] <=> $b['id']);
        $r['vchs'] = array_values($vchList[$sid] ?? []);
        if (!empty($vchBy[$sid])) { $r['vch_state'] = 'done'; $r['vch_partial'] = count($vchBy[$sid]) < $n; }
        acc_sheet_rc_flags($r, $rcInfo);
        // 一份底稿的發票若落在不同月份（以發票日期認定），另備各月份的分列資料，總覽畫面分開列出
        $bmSet = []; foreach ($r['docs'] as $d) if (!empty($d['bm'])) $bmSet[$d['bm']] = 1;
        if (($r['side'] ?? '') === 'ar' && count($bmSet) > 1) {
            ksort($bmSet); $r['splits'] = [];
            foreach (array_keys($bmSet) as $sbm) {
                $c = $r; unset($c['splits']);
                $c['docs'] = array_values(array_filter($r['docs'], fn($d) => ($d['bm'] ?? '') === $sbm));
                $c['split'] = true; $c['sheet_bm'] = $r['billing_month']; $c['billing_month'] = $sbm; $c['vchs'] = [];
                $sum = 0.0; $dm = null; $du = false;
                foreach ($c['docs'] as $d) {
                    $sum += (float)$d['amount'];
                    if ($d['type'] === 'INVOICE' && $d['status'] !== 'draft' && round((float)$d['amount'] - (float)$d['paid'], 2) > 0.5 && !empty($d['due'])) {
                        if ($dm === null || $d['due'] < $dm) $dm = $d['due'];
                        if ($d['due'] <= $today) $du = true;
                    }
                }
                $c['inv_amount'] = round($sum, 2); $c['due_date'] = $dm; $c['due_unpaid'] = $du;
                // 該月份本身就有一份對帳底稿時，這一列的對帳狀態與連結以那份底稿為準（不是借用現在這份底稿的狀態）
                try {
                    $sq = $db->prepare("SELECT sheet_id, status, confirmed_by_name, confirmed_at, reopen_by_name, reopen_at, reopen_reason FROM acc_recon_sheet WHERE side=? AND party_id=? AND billing_month=? LIMIT 1");
                    $sq->execute([$r['side'], $r['party_id'], $sbm]);
                    if ($sib = $sq->fetch(PDO::FETCH_ASSOC)) {
                        // 該月份的底稿本身已在清單中另列一列，這裡不再重複分列（否則同一月份會出現兩次）
                        if ((int)$sib['sheet_id'] !== $sid && isset($listedSheets[(int)$sib['sheet_id']])) continue;
                        foreach ($sib as $k => $v) $c[$k] = $v;
                        $c['sheet_bm'] = $sbm;
                        $c['lock_cnt'] = 0;
                    }
                } catch (Throwable $e) {}
                $c['inv_partial'] = false;   // 涵蓋與否是整份底稿的事，沒開票的明細另列一列
                acc_sheet_rc_flags($c, $rcInfo);
                $r['splits'][] = $c;
            }
            if (!empty($r['inv_partial'])) {
                $restN = max(0, $n - count($invBy[$sid]['keys'] ?? []));
                $c = $r; unset($c['splits']);
                $c['docs'] = []; $c['vchs'] = []; $c['split'] = true; $c['rest_n'] = $restN; $c['sheet_bm'] = $r['billing_month'];
                $c['inv_partial'] = false; $c['inv_state'] = 'none'; $c['inv_amount'] = null; $c['due_date'] = null; $c['due_unpaid'] = false;
                acc_sheet_rc_flags($c, $rcInfo);
                $r['splits'][] = $c;
            }
        }
    }
    unset($r);
}

/** 對帳底稿的收款／入帳摘要與卡片篩選旗標（依各收款單的收款明細、收款傳票、支票兌現入帳狀況推導） */
function acc_sheet_rc_flags(array &$r, array $info): void
{
    if (($r['side'] ?? '') !== 'ar') return;
    $r['rc_methods'] = []; $r['rc_date'] = null; $r['in_date'] = null; $r['in_due'] = null; $r['in_state'] = 'none';
    $ids = [];
    foreach ($r['docs'] as $d) foreach ($d['rcpts'] ?? [] as $x) $ids[$x['id']] = ($ids[$x['id']] ?? 0) + (float)$x['amount'];   // 本底稿發票沖到的金額
    $hasInv = !empty($r['docs']);
    $nonDraft = false; foreach ($r['docs'] as $d) if ($d['type'] === 'INVOICE' && $d['status'] !== 'draft') $nonDraft = true;
    $meth = []; $allRv = true; $nLines = 0; $nIn = 0; $depNoVch = false; $dueMin = null; $inMax = null; $rcMax = null;
    foreach ($ids as $rid => $allocHere) {
        $in = $info[$rid] ?? null; if (!$in) continue;
        // 一張收款單可能同時付了別張發票／無單據項目，這裡只顯示綁在本底稿發票上的份額（依各收款方式的比例攤）
        $tot = 0.0; foreach ($in['lines'] as $l) $tot += $l['amount'];
        $ratio = $tot > 0.005 ? min(1.0, $allocHere / $tot) : 1.0;
        if ($in['date'] && ($rcMax === null || $in['date'] > $rcMax)) $rcMax = $in['date'];
        if (!$in['rv']) $allRv = false;
        foreach ($in['lines'] as $l) {
            $m = $l['method'] ?: '其他'; $nLines++;
            if (!isset($meth[$m])) $meth[$m] = ['method' => $m, 'n' => 0, 'amount' => 0.0];
            $meth[$m]['n']++; $meth[$m]['amount'] += round($l['amount'] * $ratio, 2);
            $isChk = ($m === '支票');
            $dep = $isChk ? $l['deposit_date'] : ($in['date'] ?: null);   // 現金／匯款收款當天即入帳
            if ($dep) { $nIn++; if ($inMax === null || $dep > $inMax) $inMax = $dep; }
            elseif ($isChk && $l['check_due'] && ($dueMin === null || $l['check_due'] < $dueMin)) $dueMin = $l['check_due'];
            if ($isChk && $l['deposit_date'] && empty($l['dep_vch'])) $depNoVch = true;
        }
    }
    $r['rc_methods'] = array_values($meth); $r['rc_date'] = $rcMax; $r['in_date'] = $inMax; $r['in_due'] = $dueMin;
    $r['in_state'] = $nLines === 0 ? 'none' : ($nIn >= $nLines ? 'done' : ($nIn > 0 ? 'part' : 'wait'));
    $conf = (($r['status'] ?? '') === 'confirmed');
    $hasVch = false; foreach ($r['docs'] as $d) if (!empty($d['vchs'])) $hasVch = true;
    $r['flags'] = [
        'unrecon'   => !$conf,
        'noinv'     => $conf && !$hasInv,
        'noinvvch'  => $hasInv && !$hasVch && !$r['vchs'],
        'norcpt'    => $nonDraft && $nLines === 0,
        'norcptvch' => $nLines > 0 && !$allRv,
        'noin'      => $nonDraft && $r['in_state'] !== 'done',
        'nodepvch'  => $depNoVch,
    ];
}

/** 帳款月份區間內「有帳但還沒有任何對帳底稿」的對象，組成與底稿列同形的虛擬列；沒指定月份區間回 null */
function acc_sheet_unstarted(PDO $db, array $f): ?array
{
    $a = (string)($f['bm_from'] ?? ''); $b = (string)($f['bm_to'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $a) && !preg_match('/^\d{4}-\d{2}$/', $b)) return null;
    if (!preg_match('/^\d{4}-\d{2}$/', $a)) $a = $b;
    if (!preg_match('/^\d{4}-\d{2}$/', $b)) $b = $a;
    if ($a > $b) { $t = $a; $a = $b; $b = $t; }
    $months = [];
    for ($d = new DateTime($a . '-01'); $d->format('Y-m') <= $b && count($months) < 13; $d->modify('+1 month')) $months[] = $d->format('Y-m');
    if (count($months) > 12) return null;

    $stF = (string)($f['status'] ?? '');
    if ($stF !== '' && $stF !== 'all' && $stF !== 'none') return [];
    $sides = (!empty($f['side']) && $f['side'] !== 'all') ? [$f['side']] : ['ar', 'ap'];
    $kw = trim((string)($f['kw'] ?? ''));
    $out = [];
    foreach ($sides as $side) {
        $side = $side === 'ap' ? 'ap' : 'ar';
        foreach ($months as $bm) {
            $have = [];
            $st = $db->prepare("SELECT party_id FROM acc_recon_sheet WHERE side=? AND billing_month=?");
            $st->execute([$side, $bm]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) $have[(string)$p] = true;
            if ($side === 'ap') {
                $src = acc_ap_summary($db, ['ym_from' => $bm, 'ym_to' => $bm, 'per_page' => 0])['rows'];
            } else {
                $src = acc_ar_summary($db, ['bm_from' => $bm, 'bm_to' => $bm, 'per_page' => 0])['rows'];
            }
            foreach ($src as $r) {
                $pid  = $side === 'ap' ? (string)$r['maker_id_no'] : (string)$r['customer'];
                $name = $side === 'ap' ? (string)$r['maker_name']  : (string)$r['customer'];
                if (isset($have[$pid])) continue;
                if ($kw !== '' && stripos($name, $kw) === false && stripos($pid, $kw) === false) continue;
                $net = $side === 'ap' ? (float)$r['amount'] : (float)$r['net_amt'];
                $tot = $side === 'ap' ? (float)$r['total_amount'] : (float)$r['total_amt'];
                if (abs($net) < 0.5) continue;      // 金額為 0 的不算「要對的帳」
                $cnt = $side === 'ap' ? (int)$r['cnt'] : (int)$r['ship_cnt'] + (int)$r['ret_cnt'];
                $out[] = ['sheet_id' => 0, 'side' => $side, 'party_id' => $pid, 'party_name' => $name,
                          'billing_month' => $bm, 'status' => 'none', 'our_total' => $net, 'total_amount' => $tot,
                          'their_total' => null, 'diff' => null, 'line_cnt' => $cnt, 'checked_cnt' => 0, 'adj_cnt' => 0,
                          'saved_at' => null, 'confirmed_at' => null, 'saved_by_name' => null, 'confirmed_by_name' => null];
            }
        }
    }
    return $out;
}

function acc_sheet_list(PDO $db, array $f): array
{
    acc_ensure_schema($db);
    $where = []; $params = [];
    if (!empty($f['side']) && $f['side'] !== 'all') { $where[] = "s.side = ?"; $params[] = $f['side']; }
    if (!empty($f['status']) && $f['status'] !== 'all') { $where[] = "s.status = ?"; $params[] = $f['status']; }
    if (!empty($f['bm_from'])) { $where[] = "s.billing_month >= ?"; $params[] = $f['bm_from']; }
    if (!empty($f['bm_to']))   { $where[] = "s.billing_month <= ?"; $params[] = $f['bm_to']; }
    // 做帳月份＝實際做這份對帳的月份（確認鎖帳的月份，未確認則為最後暫存的月份），與「帳款月份」不同
    if (preg_match('/^\d{4}-\d{2}$/', (string)($f['made_from'] ?? ''))) { $where[] = "DATE_FORMAT(COALESCE(s.confirmed_at, s.saved_at),'%Y-%m') >= ?"; $params[] = $f['made_from']; }
    if (preg_match('/^\d{4}-\d{2}$/', (string)($f['made_to'] ?? '')))   { $where[] = "DATE_FORMAT(COALESCE(s.confirmed_at, s.saved_at),'%Y-%m') <= ?"; $params[] = $f['made_to']; }
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        // 底稿的 party_id 多半存的是簡稱，所以客戶／廠商「編號」要先到主檔換成簡稱再比對
        $idNames = [];
        try {
            $q = $db->prepare("SELECT customer FROM customer_list WHERE customer_id LIKE ? OR customer LIKE ? OR customer_full LIKE ? LIMIT 200");
            $q->execute(['%' . $kw . '%', '%' . $kw . '%', '%' . $kw . '%']);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) if ($n !== null && $n !== '') $idNames[$n] = 1;
        } catch (Throwable $e) {}
        try {
            $q = $db->prepare("SELECT maker_id FROM maker_list WHERE maker_id_no LIKE ? OR maker_id_all LIKE ? OR maker_id LIKE ? LIMIT 200");
            $q->execute(['%' . $kw . '%', '%' . $kw . '%', '%' . $kw . '%']);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) if ($n !== null && $n !== '') $idNames[$n] = 1;
        } catch (Throwable $e) {}
        $extra = '';
        if ($idNames) {
            $extra = ' OR s.party_name IN (' . implode(',', array_fill(0, count($idNames), '?')) . ') OR s.party_id IN (' . implode(',', array_fill(0, count($idNames), '?')) . ')';
        }
        $where[] = "(s.party_name LIKE ? OR s.party_id LIKE ? OR s.saved_by_name LIKE ? OR s.confirmed_by_name LIKE ?$extra)";
        for ($i = 0; $i < 4; $i++) $params[] = '%' . $kw . '%';
        foreach ([1, 2] as $_) foreach (array_keys($idNames) as $n) $params[] = (string)$n;
    }
    $ws = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $st = $db->prepare("SELECT s.*,
                          (SELECT COUNT(*) FROM acc_recon_line l WHERE l.sheet_id = s.sheet_id) AS line_cnt,
                          (SELECT COUNT(*) FROM acc_recon_line l2 WHERE l2.sheet_id = s.sheet_id AND l2.checked = 1) AS checked_cnt,
                          (SELECT COUNT(*) FROM acc_recon_line l3 WHERE l3.sheet_id = s.sheet_id
                             AND (l3.adj_qty IS NOT NULL OR l3.adj_price IS NOT NULL
                                  OR l3.adj_amount IS NOT NULL OR l3.adj_month IS NOT NULL)) AS adj_cnt
                        FROM acc_recon_sheet s $ws
                        ORDER BY s.billing_month DESC, s.side, s.party_name");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['our_total']    = (float)$r['our_total'];
        $r['their_total']  = $r['their_total'] === null ? null : (float)$r['their_total'];
        $r['total_amount'] = (float)$r['total_amount'];
        // 應收、應付一律以未稅比對（ERP 對帳單合計為未稅）
        $base              = $r['our_total'];
        $r['diff']         = ($r['their_total'] === null) ? null : round($r['their_total'] - $base, 2);
        $r['line_cnt']     = (int)$r['line_cnt'];
        $r['checked_cnt']  = (int)$r['checked_cnt'];
        $r['adj_cnt']      = (int)$r['adj_cnt'];
    }
    unset($r);
    acc_sheet_progress($db, $rows);

    /* only_diff／only_open 是後端篩選（不是前端只挑當頁），
       否則「有差額的共幾份」會隨當頁載到什麼而變動。 */
    if (!empty($f['only_diff'])) {
        $rows = array_values(array_filter($rows, function ($r) {
            return $r['diff'] !== null && abs($r['diff']) > 0.01;
        }));
    }
    /* 卡片篩選：每張卡的件數對「進度旗標」全部資料統計（含尚未開始對帳的對象），點卡片只留下該旗標成立的列 */
    $cardKeys = ['unrecon', 'noinv', 'noinvvch', 'norcpt', 'norcptvch', 'noin', 'nodepvch'];
    $unst = acc_sheet_unstarted($db, $f) ?: [];
    foreach ($unst as &$u) $u['flags'] = ['unrecon' => true];
    unset($u);
    $cardCnt = array_fill_keys($cardKeys, 0);
    foreach (array_merge($rows, $unst) as $x) foreach ($cardKeys as $k) if (!empty($x['flags'][$k])) $cardCnt[$k]++;
    $card = (string)($f['card'] ?? '');
    if (in_array($card, $cardKeys, true)) {
        if ($card === 'unrecon') $rows = array_merge($rows, $unst);
        $rows = array_values(array_filter($rows, fn($x) => !empty($x['flags'][$card])));
    } elseif (!empty($f['only_open'])) {
        $rows = array_values(array_filter($rows, function ($r) {
            return $r['status'] !== 'confirmed';
        }));
    }

    /* 「還沒對完」＝尚未確認鎖帳的底稿 ＋ 該帳款月份有帳、卻連底稿都還沒建的對象（status='none'）。
       沒有底稿的對象只能由來源資料推出來，所以一定要指定帳款月份區間（最多 12 個月）才列得出。 */
    $noneMsg = '';
    if (!empty($f['only_open']) && !in_array($card, $cardKeys, true)) {
        $v = acc_sheet_unstarted($db, $f);
        if ($v === null) $noneMsg = '要列出「尚未開始對帳」的對象，請先選帳款月份（最多 12 個月）。';
        else $rows = array_merge($rows, $v);
    }

    $summary = ['count' => count($rows), 'draft' => 0, 'confirmed' => 0, 'reopened' => 0, 'none' => 0, 'diff_cnt' => 0, 'none_msg' => $noneMsg, 'cards' => $cardCnt];
    foreach ($rows as $r) {
        if (isset($summary[$r['status']])) $summary[$r['status']]++;
        if ($r['diff'] !== null && abs($r['diff']) > 0.01) $summary['diff_cnt']++;
    }

    /* 排序（對全部資料排，不是只排當頁） */
    $sortable = ['billing_month', 'party_name', 'party_id', 'side', 'status',
                 'our_total', 'their_total', 'total_amount', 'diff', 'abs_diff',
                 'line_cnt', 'checked_cnt', 'adj_cnt', 'saved_at', 'confirmed_at'];
    $sort = (string)($f['sort'] ?? '');
    if (!in_array($sort, $sortable, true)) $sort = '';
    if ($sort !== '') {
        $dir     = (($f['dir'] ?? 'desc') === 'asc') ? 1 : -1;
        $numeric = ['our_total', 'their_total', 'total_amount', 'tax_amount',
                    'diff', 'abs_diff', 'line_cnt', 'checked_cnt', 'adj_cnt'];
        $stOrder = ['none' => -1, 'reopened' => 0, 'draft' => 1, 'confirmed' => 2];
        usort($rows, function ($a, $b) use ($sort, $dir, $numeric, $stOrder) {
            if ($sort === 'abs_diff') {
                // 差額為 null（對方紙本還沒填）一律排到最後，不論升冪降冪
                $x = ($a['diff'] === null) ? null : abs($a['diff']);
                $y = ($b['diff'] === null) ? null : abs($b['diff']);
            } elseif ($sort === 'status') {
                $x = $stOrder[$a['status']] ?? 9; $y = $stOrder[$b['status']] ?? 9;
            } else {
                $x = $a[$sort] ?? null; $y = $b[$sort] ?? null;
            }
            if ($x === null && $y === null) return 0;
            if ($x === null) return 1;      // null 永遠墊底
            if ($y === null) return -1;
            if (in_array($sort, $numeric, true) || $sort === 'status') {
                return ((float)$x <=> (float)$y) * $dir;
            }
            return strcmp((string)$x, (string)$y) * $dir;
        });
    }

    // 對象一律顯示基本資料（客戶／廠商主檔）的簡稱
    try {
        $cm = acc_customer_by_name($db); $mk = [];
        foreach ($db->query("SELECT maker_id_no, maker_id FROM maker_list")->fetchAll(PDO::FETCH_ASSOC) as $m) $mk[trim((string)$m['maker_id_no'])] = trim((string)$m['maker_id']);
        foreach ($rows as &$pr) {
            $nm = (string)($pr['party_name'] ?? '');
            if (($pr['side'] ?? '') === 'ap') $d = $mk[trim((string)($pr['party_id'] ?? ''))] ?? '';
            else $d = trim((string)($cm[$nm]['customer'] ?? ''));
            $pr['party_disp'] = $d !== '' ? $d : $nm;
            if (($pr['side'] ?? '') !== 'ap') $pr['party_code'] = trim((string)($cm[$nm]['customer_id'] ?? ''));
        }
        unset($pr);
    } catch (Throwable $e) {}
    // 應入帳日已到卻還沒入帳的置頂（PHP 8 usort 為穩定排序，其餘維持原排序）
    usort($rows, fn($a, $b) => (int)!empty($b['due_unpaid']) <=> (int)!empty($a['due_unpaid']));

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 0);
    if ($perPage > 0) {
        if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
        $page = max(1, (int)($f['page'] ?? 1));
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);
        return ['rows' => $rows, 'total' => $total, 'page' => $page,
                'per_page' => $perPage, 'summary' => $summary];
    }
    return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0, 'summary' => $summary];
}

/* ============================================================
 * 稽核紀錄
 *
 * 沿用全站既有的 audit_log 表（已有 2,120 筆、且有現成查詢頁
 * views/admin/audit_log_report.php），不另建一套會計專用稽核表——
 * 帳款出問題時只需要查一個地方。
 * action_type：ACC_EDIT=改單據金額/數量/備註、ACC_MONTH=改帳款月份、
 *              ACC_RECON=對帳狀態變更
 * ============================================================ */
function acc_audit(PDO $db, string $action, string $targetType, $targetId,
                   ?string $targetName, array $changes, ?string $reason, ?array $user): void
{
    try {
        $payload = ['changes' => $changes];
        if ($reason !== null && $reason !== '') $payload['reason'] = $reason;
        $st = $db->prepare("INSERT INTO audit_log
                            (action_type, target_type, target_id, target_name, changes,
                             user_id, operator, created_at)
                            VALUES (?,?,?,?,?,?,?,NOW())");
        $st->execute([$action, $targetType, (string)$targetId, $targetName,
                      json_encode($payload, JSON_UNESCAPED_UNICODE),
                      $user ? (int)$user['id'] : null,
                      $user ? (string)$user['user_cname'] : 'system']);
    } catch (Throwable $e) {
        // 稽核寫入失敗不可讓業務操作整批失敗，但一定要留在錯誤日誌裡
        error_log('acc_audit 寫入失敗: ' . $e->getMessage());
    }
}

/** 會計相關稽核紀錄查詢 */
function acc_audit_search(PDO $db, array $f): array
{
    $where  = ["a.action_type IN ('ACC_EDIT','ACC_MONTH','ACC_RECON')"];
    $params = [];

    if (!empty($f['action'])   && $f['action'] !== 'all') { $where[] = "a.action_type = ?"; $params[] = $f['action']; }
    if (!empty($f['date_from'])) { $where[] = "a.created_at >= ?"; $params[] = $f['date_from'] . ' 00:00:00'; }
    if (!empty($f['date_to']))   { $where[] = "a.created_at <= ?"; $params[] = $f['date_to']   . ' 23:59:59'; }
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $where[] = "(a.target_id LIKE ? OR a.target_name LIKE ? OR a.operator LIKE ? OR a.changes LIKE ?)";
        for ($i = 0; $i < 4; $i++) $params[] = '%' . $kw . '%';
    }
    $ws = 'WHERE ' . implode(' AND ', $where);

    $st = $db->prepare("SELECT a.id, a.action_type, a.target_type, a.target_id, a.target_name,
                               a.changes, a.user_id, a.operator, a.created_at
                        FROM audit_log a
                        $ws
                        ORDER BY a.id DESC
                        LIMIT 500");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $j = json_decode((string)$r['changes'], true);
        $r['parsed']  = is_array($j) ? ($j['changes'] ?? []) : [];
        $r['reason']  = is_array($j) ? ($j['reason'] ?? '') : '';
        $r['raw_len'] = strlen((string)$r['changes']);
    }
    unset($r);

    $summary = ['count' => count($rows), 'ACC_EDIT' => 0, 'ACC_MONTH' => 0, 'ACC_RECON' => 0];
    foreach ($rows as $r) if (isset($summary[$r['action_type']])) $summary[$r['action_type']]++;

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage === 0) return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0, 'summary' => $summary];
    if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
    $page = max(1, (int)($f['page'] ?? 1));
    return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => $total, 'page' => $page, 'per_page' => $perPage, 'summary' => $summary];
}

/* ============================================================
 * 對帳：線上修改單據 + 對帳狀態
 * ============================================================ */

/**
 * 各來源可線上修改的欄位白名單。應收單價為 decimal(14,4)（2026-11-12 起由 int 改），接受最多 4 位小數。
 *
 * PURC（採購單）刻意回空陣列＝**不可從會計端線上改金額**：
 * purchase_request 的 subtotal/tax_amount/grand_total 是由 purchase_item 明細算出來的，
 * 只改單頭會讓採購頁自己算的總額對不起來。要改請回採購頁改明細。
 * 對帳時仍可用底稿的「調整」欄位（那只寫底稿、不寫回來源），所以不影響對帳。
 */
function acc_editable_fields(string $srcType): array
{
    switch (strtoupper($srcType)) {
        case 'IS':   return ['Qty' => 'int', 'Unit_price' => 'dec4', 'Note' => 'text'];
        case 'IR':   return ['Qty' => 'int', 'Unit_price' => 'dec4', 'IR_ps' => 'text'];
        case 'TLOG': return ['transfer_qty' => 'int', 'modified_unit_price' => 'dec',
                             'process_amount' => 'dec', 'tax_amount' => 'dec', 'note' => 'text'];
        case 'PURC': return [];
        default:     return [];
    }
}

/** 單據所在的表與主鍵 */
function acc_src_table(string $srcType): array
{
    switch (strtoupper($srcType)) {
        case 'IS':   return ['is_list', 'IS_id', 'IS_number'];
        case 'IR':   return ['ir_track', 'IR_id', 'IR_no'];
        case 'TLOG': return ['bom_ing_transfer_log', 'transfer_id', 'transfer_no'];
        case 'PURC': return ['purchase_request', 'req_id', 'req_no'];
        default:     return [];
    }
}

/**
 * 線上修改單據欄位（對帳用）。每一次修改都寫 audit_log，不留紀錄就不寫入。
 * @param array  $fields 欄位=>新值（只認白名單）
 * @param string $reason 修改原因（必填，帳款爭議時要查得出為什麼改）
 */
function acc_edit_doc(PDO $db, string $srcType, int $id, array $fields, string $reason, ?array $user): array
{
    acc_ensure_schema($db);
    $srcType = strtoupper(trim($srcType));
    $meta    = acc_src_table($srcType);
    $allow   = acc_editable_fields($srcType);
    if (!$meta || !$allow) return ['success' => false, 'message' => '不支援的單據類型'];
    if ($id <= 0)          return ['success' => false, 'message' => '缺少單據'];
    $reason = trim($reason);
    if (mb_strlen($reason) < 2) {
        return ['success' => false, 'message' => '請填寫修改原因（至少 2 個字），帳款有爭議時要查得出為什麼改'];
    }
    [$tbl, $pk, $noCol] = $meta;

    // 對帳已確認鎖帳的憑證不可改——要改請會計管理員先退回重對
    $lockedBy = acc_sheet_locked_src($db, $srcType, $id);
    if ($lockedBy) {
        return ['success' => false,
                'message' => '此單據所在的對帳單（' . $lockedBy['party_name'] . ' ' . $lockedBy['billing_month']
                           . '）已於 ' . $lockedBy['confirmed_at'] . ' 由 ' . $lockedBy['confirmed_by_name']
                           . ' 確認鎖帳，不可修改。需修改請洽會計管理員退回重對。'];
    }

    // 應收側：已開發票的單據不可改金額（金額已在發票上）
    if ($srcType === 'IS' || $srcType === 'IR') {
        $used = acc_invoiced_src_map($db);
        $u = $used[$srcType . '-' . $id] ?? null;
        $touchMoney = array_intersect(array_keys($fields), ['Qty', 'Unit_price']);
        if ($u && $touchMoney) {
            return ['success' => false,
                    'message' => '此單據已開立在發票 ' . ($u['invoice_no'] ?: '#' . $u['invoice_id'])
                               . ' 上，不可修改數量或單價。若確定要改，請先作廢該發票。'];
        }
    }

    // 讀舊值
    $cols = implode(',', array_map(fn($c) => "`$c`", array_keys($allow)));
    $st = $db->prepare("SELECT $noCol AS doc_no, $cols FROM $tbl WHERE $pk = ? LIMIT 1");
    $st->execute([$id]);
    $old = $st->fetch(PDO::FETCH_ASSOC);
    if (!$old) return ['success' => false, 'message' => '找不到該單據'];

    $set = []; $vals = []; $changes = [];
    foreach ($fields as $col => $nv) {
        if (!isset($allow[$col])) continue;
        $type = $allow[$col];
        $ov   = $old[$col];

        if ($type === 'int') {
            $s = trim((string)$nv);
            if ($s === '') { $new = null; }
            else {
                if (!preg_match('/^-?\d+$/', str_replace(',', '', $s))) {
                    return ['success' => false,
                            'message' => "「{$col}」只能填整數（資料表欄位型別為 int，不接受小數）"];
                }
                $new = (int)str_replace(',', '', $s);
            }
        } elseif ($type === 'dec' || $type === 'dec4') {
            $s = trim((string)$nv);
            if ($s === '') { $new = null; }
            else {
                if (!is_numeric(str_replace(',', '', $s))) {
                    return ['success' => false, 'message' => "「{$col}」必須是數字"];
                }
                $new = round((float)str_replace(',', '', $s), $type === 'dec4' ? 4 : 2);
            }
        } else {
            $new = trim((string)$nv);
            if ($new === '') $new = null;
        }

        // 比較（數值用數值比，避免 "100" 與 100 被當成有變動）
        $same = ($type === 'text')
            ? ((string)$ov === (string)$new)
            : (($ov === null && $new === null) || (abs((float)$ov - (float)$new) < 0.0001));
        if ($same) continue;

        $set[]  = "`$col` = ?";
        $vals[] = $new;
        $changes[$col] = ['old' => $ov, 'new' => $new];
    }

    if (!$set) return ['success' => true, 'updated' => 0, 'message' => '沒有欄位變動'];

    // 加工單改了數量或單價時，加工費與稅額要跟著重算（除非使用者自己指定了金額）
    if ($srcType === 'TLOG' && !isset($changes['process_amount'])) {
        $q  = $changes['transfer_qty']['new']        ?? $old['transfer_qty'];
        $up = $changes['modified_unit_price']['new'] ?? $old['modified_unit_price'];
        if ($up !== null && $q !== null) {
            $amt = round((float)$q * (float)$up, 2);
            if (abs((float)$old['process_amount'] - $amt) > 0.0001) {
                $set[] = "`process_amount` = ?"; $vals[] = $amt;
                $changes['process_amount'] = ['old' => $old['process_amount'], 'new' => $amt];
                if (!isset($changes['tax_amount'])) {
                    $tax = round($amt * acc_tax_rate($db));
                    $set[] = "`tax_amount` = ?"; $vals[] = $tax;
                    $changes['tax_amount'] = ['old' => $old['tax_amount'], 'new' => $tax];
                }
            }
        }
    }

    try {
        $db->beginTransaction();
        // 各表的修改人欄位名稱不同，有就一起更新
        if ($srcType === 'IR')        { $set[] = "Modified_By = ?"; $vals[] = $user ? (string)$user['id'] : null;
                                        $set[] = "Modified_At = NOW()"; }
        elseif ($srcType === 'TLOG')  { $set[] = "changed_by = ?";  $vals[] = $user ? (string)$user['id'] : null;
                                        $set[] = "modified_at = NOW()"; }
        $vals[] = $id;
        $st = $db->prepare("UPDATE $tbl SET " . implode(', ', $set) . " WHERE $pk = ?");
        $st->execute($vals);
        $n = $st->rowCount();
        acc_audit($db, 'ACC_EDIT', $tbl, $id, (string)$old['doc_no'], $changes, $reason, $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '修改失敗：' . $e->getMessage()];
    }

    return ['success' => true, 'updated' => $n, 'changes' => $changes,
            'message' => '已修改 ' . count($changes) . ' 個欄位並寫入稽核紀錄'];
}

/** 設定對帳狀態／註記（業務對應收、生管對應付） */
function acc_recon_set(PDO $db, string $srcType, int $id, string $status,
                       ?string $note, ?array $user): array
{
    acc_ensure_schema($db);
    $srcType = strtoupper(trim($srcType));
    $meta = acc_src_table($srcType);
    if (!$meta) return ['success' => false, 'message' => '不支援的單據類型'];
    if ($id <= 0) return ['success' => false, 'message' => '缺少單據'];
    if (!in_array($status, ['pending', 'ok', 'issue'], true)) {
        return ['success' => false, 'message' => '對帳狀態只能是 未對／已對完／有異常'];
    }
    $side = in_array($srcType, ['TLOG', 'PURC'], true) ? 'ap' : 'ar';
    $note = ($note === null || trim($note) === '') ? null : mb_substr(trim($note), 0, 300);

    try {
        $db->beginTransaction();
        $st = $db->prepare("SELECT status, note FROM acc_recon WHERE src_type=? AND src_id=? LIMIT 1");
        $st->execute([$srcType, $id]);
        $old = $st->fetch(PDO::FETCH_ASSOC);

        if ($old) {
            $up = $db->prepare("UPDATE acc_recon SET status=?, note=?, side=?, recon_by=?, recon_by_name=?,
                                recon_at=NOW(), Modified_At=NOW() WHERE src_type=? AND src_id=?");
            $up->execute([$status, $note, $side, $user ? (int)$user['id'] : null,
                          $user ? (string)$user['user_cname'] : null, $srcType, $id]);
        } else {
            $ins = $db->prepare("INSERT INTO acc_recon
                                 (src_type, src_id, side, status, note, recon_by, recon_by_name, recon_at)
                                 VALUES (?,?,?,?,?,?,?,NOW())");
            $ins->execute([$srcType, $id, $side, $status, $note,
                           $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null]);
        }

        acc_audit($db, 'ACC_RECON', $meta[0], $id, null, [
            'status' => ['old' => $old['status'] ?? 'pending', 'new' => $status],
            'note'   => ['old' => $old['note'] ?? null,        'new' => $note],
        ], null, $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '對帳狀態儲存失敗：' . $e->getMessage()];
    }

    $lbl = ['pending' => '未對帳', 'ok' => '已對完', 'issue' => '有異常'];
    return ['success' => true, 'message' => '已標記為「' . $lbl[$status] . '」'];
}

/** 批次取對帳狀態：'IS-123' => row */
function acc_recon_map(PDO $db, string $srcType, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', array_filter($ids))));
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT * FROM acc_recon WHERE src_type = ? AND src_id IN ($ph)");
    $st->execute(array_merge([strtoupper($srcType)], $ids));
    $m = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $m[$r['src_type'] . '-' . (int)$r['src_id']] = $r;
    return $m;
}

/* ============================================================
 * 權限（RBAC，比照 shipping_lib.php / vendor_audit_lib.php）
 * ============================================================ */
function acc_current_user(PDO $db): ?array
{
    $uname = $_SESSION['userName'] ?? '';
    if ($uname === '') return null;
    $st = $db->prepare("SELECT id, user_cname, user_status FROM user WHERE user_uname = ?");
    $st->execute([$uname]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function acc_has_role(PDO $db, int $uid, array $codes): bool
{
    if (!$codes) return false;
    $in = implode(',', array_fill(0, count($codes), '?'));
    $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id = ur.role_id
                        WHERE ur.user_id = ? AND r.module = '" . ACC_MODULE . "' AND r.role_code IN ($in) LIMIT 1");
    $st->execute(array_merge([$uid], $codes));
    if ($st->fetchColumn()) return true;
    $st = $db->prepare("SELECT 1 FROM user_department_position_map m
                        JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                        JOIN roles r ON r.role_id = pr.role_id
                        WHERE m.user_id = ? AND r.module = '" . ACC_MODULE . "' AND r.role_code IN ($in) LIMIT 1");
    $st->execute(array_merge([$uid], $codes));
    return (bool)$st->fetchColumn();
}

function acc_perms(PDO $db, ?array $u): array
{
    if (!$u) return ['isAdmin' => false, 'canAdmin' => false, 'canEdit' => false, 'canView' => false];
    $uid = (int)$u['id'];
    $isAdmin = in_array((int)$u['user_status'], [9, 90], true);
    if (!$isAdmin) {
        $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id = ur.role_id
                            WHERE ur.user_id = ? AND r.role_code = 'admin' AND r.is_system = 1 LIMIT 1");
        $st->execute([$uid]);
        $isAdmin = (bool)$st->fetchColumn();
    }
    $canAdmin = $isAdmin  || acc_has_role($db, $uid, ['acc_admin']);
    $canEdit  = $canAdmin || acc_has_role($db, $uid, ['acc_edit']);

    /* 對帳角色：實務分工是「應收由業務對完帳給會計、應付由生管對完帳給會計」。
       這兩個角色只能做對帳（改單據、標對帳狀態），不能開發票、不能沖帳、不能付款；
       而且各自只碰自己那一側——業務不能改應付、生管不能改應收。 */
    $reconAr = acc_has_role($db, $uid, ['acc_ar_recon']);
    $reconAp = acc_has_role($db, $uid, ['acc_ap_recon']);

    $canReview = $isAdmin || acc_has_role($db, $uid, ['acc_reviewer']);   // 傳票覆核人員
    $canView = $canEdit || $reconAr || $reconAp || $canReview || acc_has_role($db, $uid, ['acc_view']);

    return [
        'isAdmin'    => $isAdmin,
        'canAdmin'   => $canAdmin,
        'canEdit'    => $canEdit,          // 會計本身：開票、沖帳、匯入
        'canView'    => $canView,
        'canReview'  => $canReview,
        'reconAr'    => $reconAr,          // 純業務對帳角色（不含會計權限）
        'reconAp'    => $reconAp,          // 純生管對帳角色
        'canReconAr' => $canEdit || $reconAr,   // 可修改應收單據與標對帳狀態
        'canReconAp' => $canEdit || $reconAp,   // 可修改應付單據與標對帳狀態
    ];
}

/* ============================================================
 * 統一編號驗證（財政部檢查碼規則）
 * ============================================================ */

/**
 * 台灣統一編號檢查：8 位數字 + 加權檢查碼。
 * 權重 1,2,1,2,1,2,4,1；各位數乘權重後「各自拆成十位+個位相加」再總和，
 * 總和能被 5 整除即有效；第 7 位為 7 時，總和 +1 亦視為有效（特例）。
 */
function acc_valid_tax_id(?string $t): bool
{
    $t = preg_replace('/\D/', '', (string)$t);
    if (strlen($t) !== 8) return false;
    if ($t === '00000000') return false;      // 全零雖能被 5 整除，但不是有效統編

    $w   = [1, 2, 1, 2, 1, 2, 4, 1];
    $sum = 0;
    for ($i = 0; $i < 8; $i++) {
        $p = ((int)$t[$i]) * $w[$i];
        $sum += intdiv($p, 10) + ($p % 10);
    }
    if ($sum % 5 === 0) return true;
    return ($t[6] === '7' && ($sum + 1) % 5 === 0);
}

/** 回傳客戶發票資料的完備狀態：ok / no_tax / bad_tax / no_full */
function acc_invoice_ready(array $c): string
{
    $tax  = trim((string)($c['tax_id'] ?? ''));
    $full = trim((string)($c['customer_full'] ?? ''));
    if ($tax === '')                  return 'no_tax';
    if (!acc_valid_tax_id($tax))      return 'bad_tax';
    if ($full === '')                 return 'no_full';
    return 'ok';
}

/* ============================================================
 * 客戶發票資料清單
 * ============================================================ */

/**
 * 客戶清單 + 近一年出貨統計（用來決定先補哪些客戶的統編）。
 * 出貨歸戶：is_list 近期 Client_id 幾乎為 NULL，只能用簡稱 Client_name 對 customer_list.customer。
 *
 * @param array $f kw, status(all|no_tax|bad_tax|no_full|ok|shipped), sort, dir, page, per_page, months
 * @return array ['rows'=>, 'total'=>, 'summary'=>]
 */
function acc_customer_invoice_list(PDO $db, array $f): array
{
    $months = (int)($f['months'] ?? 12);
    if ($months <= 0 || $months > 60) $months = 12;
    $since = date('Y-m-d', strtotime("-{$months} months"));

    $where  = ['(c.is_inactive = 0 OR c.is_inactive IS NULL)'];
    $params = [':since' => $since];

    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $where[] = "(c.customer LIKE :kw OR c.customer_full LIKE :kw
                     OR c.customer_id LIKE :kw OR c.tax_id LIKE :kw)";
        $params[':kw'] = '%' . $kw . '%';
    }

    $sql = "
        SELECT c.customer_id, c.customer, c.customer_full, c.tax_id, c.invoice_email,
               c.customer_address, c.billing_contact,
               COALESCE(s.cnt, 0) AS ship_cnt,
               COALESCE(s.amt, 0) AS ship_amt,
               s.last_date
        FROM customer_list c
        LEFT JOIN (
            -- 歸戶要走「簡稱或別名 → customer_id」，只比 c.customer 的話，
            -- ERP 寫「高鋒工業」而主檔是「高鋒」的那些客戶會顯示 0 筆出貨。
            SELECT COALESCE(a.customer_id, c2.customer_id) AS cid,
                   COUNT(*)                       AS cnt,
                   SUM(il.Qty * il.Unit_price)    AS amt,
                   DATE_FORMAT(MAX(il.Order_date), '%Y-%m-%d') AS last_date
            FROM is_list il
            LEFT JOIN acc_customer_alias a ON a.alias_name  = TRIM(il.Client_name)
            LEFT JOIN customer_list      c2 ON TRIM(c2.customer) = TRIM(il.Client_name)
            WHERE il.Order_date >= :since
            GROUP BY COALESCE(a.customer_id, c2.customer_id)
        ) s ON s.cid = c.customer_id
        WHERE " . implode(' AND ', $where);

    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // 完備狀態
    foreach ($rows as &$r) {
        $r['ship_cnt'] = (int)$r['ship_cnt'];
        $r['ship_amt'] = (float)$r['ship_amt'];
        $r['status']   = acc_invoice_ready($r);
        $r['tax_ok']   = ($r['tax_id'] !== null && trim($r['tax_id']) !== '')
                         ? acc_valid_tax_id($r['tax_id']) : null;
    }
    unset($r);

    // 全部符合條件先算合計（不可只用當頁）
    $summary = ['total' => count($rows), 'ok' => 0, 'no_tax' => 0, 'bad_tax' => 0,
                'no_full' => 0, 'shipped' => 0, 'shipped_no_tax' => 0];
    foreach ($rows as $r) {
        $summary[$r['status']]++;
        if ($r['ship_cnt'] > 0) {
            $summary['shipped']++;
            if ($r['status'] !== 'ok') $summary['shipped_no_tax']++;
        }
    }

    // 狀態篩選
    $status = $f['status'] ?? 'all';
    if ($status === 'shipped') {
        $rows = array_values(array_filter($rows, fn($r) => $r['ship_cnt'] > 0));
    } elseif ($status === 'shipped_gap') {
        $rows = array_values(array_filter($rows, fn($r) => $r['ship_cnt'] > 0 && $r['status'] !== 'ok'));
    } elseif ($status !== 'all') {
        $rows = array_values(array_filter($rows, fn($r) => $r['status'] === $status));
    }

    // 排序：預設「近一年出貨金額」由大到小 —— 先補最重要的客戶
    $sort = $f['sort'] ?? 'ship_amt';
    $dir  = (($f['dir'] ?? 'desc') === 'asc') ? 1 : -1;
    usort($rows, function ($a, $b) use ($sort, $dir) {
        switch ($sort) {
            case 'customer':    return $dir * strnatcasecmp($a['customer'] ?? '', $b['customer'] ?? '');
            case 'customer_id': return $dir * strnatcasecmp($a['customer_id'], $b['customer_id']);
            case 'ship_cnt':    return $dir * ($a['ship_cnt'] <=> $b['ship_cnt']);
            case 'last_date':   return $dir * strcmp($a['last_date'] ?? '', $b['last_date'] ?? '');
            case 'status':      return $dir * strcmp($a['status'], $b['status']);
            default:            return $dir * ($a['ship_amt'] <=> $b['ship_amt']);
        }
    });

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage === 0) {
        return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0, 'summary' => $summary];
    }
    if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
    $page = max(1, (int)($f['page'] ?? 1));

    return [
        'rows'     => array_slice($rows, ($page - 1) * $perPage, $perPage),
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
        'summary'  => $summary,
    ];
}

/* ============================================================
 * 更新／匯入
 * ============================================================ */

/** 可由本頁維護的欄位白名單（不開放改 customer_id / customer 本身） */
function acc_invoice_fields(): array
{
    return ['customer_full', 'tax_id', 'invoice_email', 'customer_address', 'billing_contact'];
}

/** 單筆就地編輯 */
function acc_update_customer(PDO $db, string $customerId, array $data, string $userId): array
{
    $allow = acc_invoice_fields();
    $set   = [];
    $vals  = [];
    foreach ($allow as $col) {
        if (!array_key_exists($col, $data)) continue;
        $v = trim((string)$data[$col]);
        if ($col === 'tax_id' && $v !== '') {
            $v = preg_replace('/\D/', '', $v);
            if (!acc_valid_tax_id($v)) {
                return ['success' => false, 'message' => "統一編號 {$v} 檢查碼不正確，請確認"];
            }
        }
        $set[]  = "$col = ?";
        $vals[] = ($v === '') ? null : $v;
    }
    if (!$set) return ['success' => false, 'message' => '沒有要更新的欄位'];

    $set[]  = "Modified_By = ?"; $vals[] = $userId;
    $set[]  = "Modified_At = NOW()";
    $vals[] = $customerId;

    try {
        $db->beginTransaction();
        $st = $db->prepare("UPDATE customer_list SET " . implode(', ', $set) . " WHERE customer_id = ?");
        $st->execute($vals);
        $n = $st->rowCount();
        $db->commit();
        return ['success' => true, 'updated' => $n,
                'message' => $n > 0 ? '已更新' : '資料未變更'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '更新失敗：' . $e->getMessage()];
    }
}

/**
 * CSV 匯入試算：把上傳的每一列比對到現有客戶，回傳可套用的變更（不寫入）。
 * 比對優先序：客戶編號 > 統編 > 客戶簡稱（完全相同）> 客戶全名（完全相同）。
 *
 * @param array $rows 已解析的 CSV 資料列（關聯陣列，鍵為對應後的欄位名）
 */
function acc_import_preview(PDO $db, array $rows): array
{
    $cust = $db->query("SELECT customer_id, customer, customer_full, tax_id, invoice_email,
                               customer_address, billing_contact
                        FROM customer_list")->fetchAll(PDO::FETCH_ASSOC);

    $byId = $byName = $byFull = $byTax = [];
    foreach ($cust as $c) {
        $byId[strtoupper(trim($c['customer_id']))] = $c;
        if (trim((string)$c['customer'])      !== '') $byName[trim($c['customer'])]      = $c;
        if (trim((string)$c['customer_full']) !== '') $byFull[trim($c['customer_full'])] = $c;
        $t = preg_replace('/\D/', '', (string)$c['tax_id']);
        if ($t !== '') $byTax[$t] = $c;
    }

    $out = ['matched' => [], 'unmatched' => [], 'summary' => [
        'total' => count($rows), 'matched' => 0, 'unmatched' => 0,
        'changed' => 0, 'same' => 0, 'bad_tax' => 0]];

    foreach ($rows as $i => $r) {
        $cid  = strtoupper(trim((string)($r['customer_id']    ?? '')));
        $name = trim((string)($r['customer']      ?? ''));
        $full = trim((string)($r['customer_full'] ?? ''));
        $tax  = preg_replace('/\D/', '', (string)($r['tax_id'] ?? ''));

        $hit = null; $how = '';
        if     ($cid  !== '' && isset($byId[$cid]))    { $hit = $byId[$cid];    $how = '客戶編號'; }
        elseif ($tax  !== '' && isset($byTax[$tax]))   { $hit = $byTax[$tax];   $how = '統一編號'; }
        elseif ($name !== '' && isset($byName[$name])) { $hit = $byName[$name]; $how = '客戶簡稱'; }
        elseif ($full !== '' && isset($byFull[$full])) { $hit = $byFull[$full]; $how = '客戶全名'; }

        $taxBad = ($tax !== '' && !acc_valid_tax_id($tax));
        if ($taxBad) $out['summary']['bad_tax']++;

        if (!$hit) {
            $out['summary']['unmatched']++;
            $out['unmatched'][] = ['row' => $i + 1, 'customer_id' => $cid, 'customer' => $name,
                                   'customer_full' => $full, 'tax_id' => $tax, 'tax_bad' => $taxBad];
            continue;
        }

        // 逐欄比對出「真正會變動」的欄位（空值不覆蓋既有值）
        $chg = [];
        foreach (acc_invoice_fields() as $col) {
            $nv = trim((string)($r[$col] ?? ''));
            if ($col === 'tax_id') $nv = preg_replace('/\D/', '', $nv);
            if ($nv === '') continue;                            // 匯入檔留空 = 不動既有資料
            $ov = trim((string)($hit[$col] ?? ''));
            if ($col === 'tax_id') $ov = preg_replace('/\D/', '', $ov);
            if ($nv !== $ov) $chg[$col] = ['old' => $ov, 'new' => $nv];
        }

        $out['summary']['matched']++;
        if ($chg) $out['summary']['changed']++; else $out['summary']['same']++;

        $out['matched'][] = [
            'row'         => $i + 1,
            'customer_id' => $hit['customer_id'],
            'customer'    => $hit['customer'],
            'match_by'    => $how,
            'changes'     => $chg,
            'tax_bad'     => $taxBad,
        ];
    }
    return $out;
}

/** 套用匯入（只寫入前端勾選的 customer_id；統編檢查碼不合格者一律擋下） */
function acc_import_apply(PDO $db, array $items, string $userId): array
{
    $applied = 0; $skipped = 0; $errors = [];
    try {
        $db->beginTransaction();
        foreach ($items as $it) {
            $cid = trim((string)($it['customer_id'] ?? ''));
            $chg = $it['changes'] ?? [];
            if ($cid === '' || !$chg) { $skipped++; continue; }

            $set = []; $vals = [];
            foreach ($chg as $col => $v) {
                if (!in_array($col, acc_invoice_fields(), true)) continue;
                $nv = trim((string)(is_array($v) ? ($v['new'] ?? '') : $v));
                if ($col === 'tax_id') {
                    $nv = preg_replace('/\D/', '', $nv);
                    if ($nv !== '' && !acc_valid_tax_id($nv)) {
                        $errors[] = "{$cid}：統編 {$nv} 檢查碼不正確，已略過";
                        continue 2;
                    }
                }
                $set[]  = "$col = ?";
                $vals[] = ($nv === '') ? null : $nv;
            }
            if (!$set) { $skipped++; continue; }

            $set[]  = "Modified_By = ?"; $vals[] = $userId;
            $set[]  = "Modified_At = NOW()";
            $vals[] = $cid;
            $st = $db->prepare("UPDATE customer_list SET " . implode(', ', $set) . " WHERE customer_id = ?");
            $st->execute($vals);
            if ($st->rowCount() > 0) $applied++; else $skipped++;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '匯入失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'applied' => $applied, 'skipped' => $skipped, 'errors' => $errors,
            'message' => "已更新 {$applied} 家客戶" . ($skipped ? "，略過 {$skipped} 家" : '')];
}

/* ============================================================
 * 帳款月份（結帳日切月）
 *
 * 口徑沿用 Shipping_Analysis_new.php 的 compute_billing_month_global，
 * 但額外支援客戶自己的結帳日（customer_list.settlement_mode / settlement_day）：
 *   FIXED    → 用 settlement_day（實測 908 家 = 25、5 家 = 20）
 *   EOM      → 月底結帳，等於不跨月（實測 11 家）
 *   VARIABLE → 無固定規則，退回用全域截止日（實測 1 家）
 * is_list / ir_track 的 billing_month_override 一律優先於上述計算。
 * ============================================================ */

/** 全域帳款月份截止日（system_settings.billing_cutoff_day，實測 = 25） */
function acc_global_cutoff(PDO $db): int
{
    static $c = null;
    if ($c !== null) return $c;
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key='billing_cutoff_day' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        $c = ($v !== false) ? (int)$v : 0;
    } catch (Throwable $e) { $c = 0; }
    return $c;
}

/** 營業稅率（system_settings.acc_tax_rate，預設 5%） */
function acc_tax_rate(PDO $db): float
{
    static $r = null;
    if ($r !== null) return $r;
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key='acc_tax_rate' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        $r = ($v !== false && $v !== '' && (float)$v > 0) ? (float)$v : 0.05;
    } catch (Throwable $e) { $r = 0.05; }
    return $r;
}

/** 取某客戶適用的結帳日；回傳 0 = 不跨月（當月即帳款月） */
function acc_cutoff_for(?array $cust, int $global): int
{
    if (!$cust) return $global;
    $mode = strtoupper(trim((string)($cust['settlement_mode'] ?? '')));
    if ($mode === 'EOM') return 0;                       // 月底結帳＝不跨月
    if ($mode === 'VARIABLE') return 0;                  // 不固定（不定時）：沒有截止日，選哪個帳款月份就是該月 1 號～月底
    if ($mode === 'FIXED') {
        $d = (int)($cust['settlement_day'] ?? 0);
        if ($d >= 1 && $d <= 31) return $d;
    }
    return $global;                                      // VARIABLE 或未設定
}

/** 依出貨/退貨日期與結帳日算出帳款月份 YYYY-MM */
function acc_billing_month(string $date, int $cutoff): string
{
    $ts = strtotime($date);
    if ($ts === false) return '';
    $y = (int)date('Y', $ts);
    $m = (int)date('n', $ts);
    $d = (int)date('j', $ts);
    if ($cutoff > 0 && $d > $cutoff) {
        return ($m === 12) ? sprintf('%04d-01', $y + 1) : sprintf('%04d-%02d', $y, $m + 1);
    }
    return sprintf('%04d-%02d', $y, $m);
}

/** 帳款月份對應要掃描的出貨日期區間（放寬一個月，實際歸屬再逐列精算） */
function acc_scan_range(string $bmFrom, string $bmTo): array
{
    $from = date('Y-m-d', strtotime($bmFrom . '-01 -1 month'));
    // 尾端也放寬一個月：臨時結帳日（customer_settlement_exceptions）可能把結帳日
    // 往後挪到下個月初，那幾天的單仍屬本月的帳，只掃到本月底會整批漏掉。
    $to   = date('Y-m-t', strtotime($bmTo . '-01 +1 month'));
    return [$from, $to];
}

/* ============================================================
 * 客戶簡稱別名（ERP 出貨單上的簡稱 ↔ 客戶主檔）
 *
 * 為什麼需要：is_list.Client_id 全表都是空的，應收一路是拿
 * Client_name（出貨單上的客戶簡稱）去對 customer_list.customer 歸戶。
 * 但 ERP 那邊常寫得比主檔簡稱長——「高鋒工業」對主檔的「高鋒」、
 * 「如陽科技」對「如陽」、「榮田精機」對「榮田」——對不到就被當成
 * 一家沒有主檔的新客戶，統編／發票資料／結帳日／臨時結帳日全部套不上。
 *
 * 一筆別名同時涵蓋歷史與往後 ERP 匯入的新資料，所以修的是「對照」，
 * 不是把 is_list 上的字串改掉（那等於改出貨單本身）。
 * 別名一律不覆蓋真正的主檔簡稱，避免把兩家不同的客戶對在一起。
 * ============================================================ */

/** 別名對照：alias_name => customer_id */
function acc_customer_alias_map(PDO $db, bool $reload = false): array
{
    static $m = null;
    if ($m !== null && !$reload) return $m;
    $m = [];
    try {
        foreach ($db->query("SELECT alias_name, customer_id FROM acc_customer_alias")
                    ->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $a = trim((string)$r['alias_name']);
            if ($a !== '') $m[$a] = trim((string)$r['customer_id']);
        }
    } catch (Throwable $e) { $m = []; }
    return $m;
}

/**
 * 「出貨單上的客戶簡稱 → 客戶主檔列」對照（含別名）。
 * 應收歸戶只准用這一支，不要各處再自己 SELECT customer_list 拼一份，
 * 否則別名只會在其中幾個畫面生效（鐵律4）。
 */
function acc_customer_by_name(PDO $db, bool $reload = false): array
{
    static $map = null;
    if ($map !== null && !$reload) return $map;
    $map = [];
    try {
        require_once __DIR__ . '/cust_option_lib.php';
        eg_cust_opt_ensure($db);   // recon_channels 欄位保證存在
        $byId = [];
        foreach ($db->query("SELECT customer_id, customer, customer_full, tax_id, invoice_email,
                                    customer_address, customer_tel, customer_fax,
                                    billing_contact, settlement_mode, settlement_day,
                                    payment_method, net_days, need_recon_stmt, recon_provide_by,
                                    recon_channels, recon_line_contact, billing_note, einv_max_pages, einv_merge_part, einv_split_part,
                                    allow_deduct, deduct_pct
                             FROM customer_list")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $c['alias_of'] = null;
            $byId[trim((string)$c['customer_id'])] = $c;
            $n = trim((string)$c['customer']);
            if ($n !== '' && !isset($map[$n])) $map[$n] = $c;
        }
        foreach (acc_customer_alias_map($db, $reload) as $alias => $cid) {
            if (isset($map[$alias]) || !isset($byId[$cid])) continue;   // 真正的簡稱優先
            $c = $byId[$cid];
            $c['alias_of'] = $alias;
            $map[$alias] = $c;
        }
        // 客戶更名歷史／手動別名（party_name_alias）：舊名稱的出貨單、ERP 匯入也要對得到同一個客戶
        try {
            foreach ($db->query("SELECT party_id, alias_name FROM party_name_alias WHERE party_type='customer'")->fetchAll(PDO::FETCH_ASSOC) as $pa) {
                $alias = trim((string)$pa['alias_name']); $cid = trim((string)$pa['party_id']);
                if ($alias === '' || isset($map[$alias]) || !isset($byId[$cid])) continue;
                $c = $byId[$cid];
                $c['alias_of'] = $alias;
                $map[$alias] = $c;
            }
        } catch (Throwable $e) {}   // 表尚未建立時略過
    } catch (Throwable $e) {}
    return $map;
}

/** 單一簡稱（或別名）對應的客戶主檔列；查不到回 null */
function acc_customer_of_name(PDO $db, string $name): ?array
{
    $map = acc_customer_by_name($db);
    return $map[trim($name)] ?? null;
}

/** 對帳單的對象（應收＝客戶簡稱、應付＝廠商編號）→ [顯示名稱, 代碼, 全名]，查不到就以原值回傳 */
function acc_party_name_code(PDO $db, string $side, string $partyId): array
{
    if ($side === 'ap') {
        $q = $db->prepare("SELECT maker_id, maker_id_no, maker_full FROM maker_list WHERE maker_id_no=? LIMIT 1");
        $q->execute([$partyId]);
        $m = $q->fetch(PDO::FETCH_ASSOC);
        if ($m) return [(string)$m['maker_id'], (string)$m['maker_id_no'], (string)($m['maker_full'] ?: $m['maker_id'])];
        return [$partyId, $partyId, $partyId];
    }
    $cu = acc_customer_of_name($db, $partyId);
    if ($cu) {
        $nm = trim((string)($cu['customer'] ?? '')) ?: $partyId;
        return [$nm, (string)($cu['customer_id'] ?? $partyId), (string)(($cu['customer_full'] ?? '') ?: $nm)];
    }
    return [$partyId, $partyId, $partyId];
}

/* ============================================================
 * 臨時結帳日（customer_settlement_exceptions）
 *
 * 這張表與設定 UI（主檔管理→客戶編輯→結帳例外）早就存在，但在 2026-08-28
 * 之前沒有任何程式讀它：填了完全不影響帳款月份，也不會報錯。這一節把它接進來，
 * acc_ar_summary／acc_ar_detail／acc_invoice_candidates／acc_default_billing_month
 * 全部自動吃到（唯一實作，不准在對帳頁自己再算一份）。
 *
 * 口徑：target_year_month = 被調整的那個「日曆月」，
 *       adjusted_date     = 該月實際的結帳日期（允許落到下個月初）。
 *   例 2026-07 / 2026-07-20 → 7/21~7/31 的單改算 2026-08 的帳（提前結）。
 *      2026-07 / 2026-08-02 → 8/1~8/2  的單仍算 2026-07 的帳（延後結）。
 * ============================================================ */

/** 全部臨時結帳日：[customer_id][YYYY-MM] => YYYY-MM-DD */
function acc_settle_ex_map(PDO $db, bool $reload = false): array
{
    static $m = null;
    if ($m !== null && !$reload) return $m;
    $m = [];
    try {
        foreach ($db->query("SELECT customer_id, target_year_month, adjusted_date
                             FROM customer_settlement_exceptions
                             WHERE adjusted_date IS NOT NULL AND target_year_month IS NOT NULL")
                    ->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cid = trim((string)$r['customer_id']);
            $ym  = trim((string)$r['target_year_month']);
            if ($cid === '' || !preg_match('/^\d{4}-\d{2}$/', $ym)) continue;
            $m[$cid][$ym] = substr((string)$r['adjusted_date'], 0, 10);
        }
    } catch (Throwable $e) { $m = []; }
    return $m;
}

/** 某客戶的臨時結帳日 [YYYY-MM => YYYY-MM-DD] */
function acc_settle_ex_of(PDO $db, ?array $cust): array
{
    if (!$cust) return [];
    $cid = trim((string)($cust['customer_id'] ?? ''));
    if ($cid === '') return [];
    $m = acc_settle_ex_map($db);
    return $m[$cid] ?? [];
}

/**
 * 依出貨/退貨日期算帳款月份，但先看有沒有臨時結帳日。
 * 沒有例外時行為與 acc_billing_month() 完全相同（既有資料不受影響）。
 */
function acc_billing_month_ex(string $date, int $cutoff, array $ex): string
{
    $ts = strtotime($date);
    if ($ts === false) return '';
    if ($ex) {
        $d    = date('Y-m-d', $ts);
        $ym   = date('Y-m', $ts);
        $prev = date('Y-m', strtotime($ym . '-01 -1 month'));
        // 上個月的結帳日被延到這個月 → 這幾天的單還算上個月的帳
        if (isset($ex[$prev]) && $ex[$prev] >= ($ym . '-01') && $d <= $ex[$prev]) return $prev;
        if (isset($ex[$ym])) {
            return ($d > $ex[$ym]) ? date('Y-m', strtotime($ym . '-01 +1 month')) : $ym;
        }
    }
    return acc_billing_month($date, $cutoff);
}

/** 應收歸屬帳款月份的唯一入口（結帳日 + 臨時結帳日） */
function acc_bm_for(PDO $db, string $date, ?array $cust, int $global): string
{
    return acc_billing_month_ex($date, acc_cutoff_for($cust, $global), acc_settle_ex_of($db, $cust));
}

/** 某客戶的臨時結帳日清單（新到舊） */
function acc_settle_ex_list(PDO $db, string $customerId, int $limit = 24): array
{
    $customerId = trim($customerId);
    if ($customerId === '') return [];
    try {
        $limit = ($limit > 0 && $limit <= 200) ? $limit : 24;
        $st = $db->prepare("SELECT exception_id, customer_id, target_year_month, adjusted_date, reason,
                                   created_at
                            FROM customer_settlement_exceptions
                            WHERE customer_id = ?
                            ORDER BY target_year_month DESC LIMIT {$limit}");
        $st->execute([$customerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/**
 * 新增／修改臨時結帳日（一個客戶一個年月只有一筆＝upsert）。
 * 這是全站唯一寫入點：主檔管理的客戶編輯與對帳頁的對象設定都呼叫這一支，
 * 兩邊各寫一份規則必定走鐘（鐵律4）。
 */
function acc_settle_ex_save(PDO $db, string $customerId, string $ym, string $adjusted,
                            string $reason, ?array $user): array
{
    $customerId = trim($customerId);
    $ym         = trim($ym);
    $adjusted   = trim($adjusted);
    $reason     = mb_substr(trim($reason), 0, 100);

    if ($customerId === '')                  return ['success' => false, 'message' => '缺少客戶'];
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) return ['success' => false, 'message' => '適用年月格式錯誤（要 YYYY-MM）'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $adjusted))
        return ['success' => false, 'message' => '調整後結帳日格式錯誤（要 YYYY-MM-DD）'];
    $t = strtotime($adjusted);
    if ($t === false || date('Y-m-d', $t) !== $adjusted)
        return ['success' => false, 'message' => '調整後結帳日不是有效日期'];

    // 只允許落在「該月 1 日」到「次月月底」之間：再遠就不是同一期的帳，
    // 放行只會讓兩個月的單互相跑進對方的帳款月份。
    $lo = $ym . '-01';
    $hi = date('Y-m-t', strtotime($ym . '-01 +1 month'));
    if ($adjusted < $lo || $adjusted > $hi)
        return ['success' => false, 'message' => "調整後結帳日要落在 {$lo} ~ {$hi} 之間"];

    try {
        $st = $db->prepare("SELECT customer FROM customer_list WHERE customer_id = ? LIMIT 1");
        $st->execute([$customerId]);
        $cname = $st->fetchColumn();
        if ($cname === false) return ['success' => false, 'message' => '找不到這家客戶'];

        $chk = $db->prepare("SELECT exception_id, adjusted_date, reason
                             FROM customer_settlement_exceptions
                             WHERE customer_id = ? AND target_year_month = ? LIMIT 1");
        $chk->execute([$customerId, $ym]);
        $old = $chk->fetch(PDO::FETCH_ASSOC);
        if ($old) {
            $db->prepare("UPDATE customer_settlement_exceptions
                          SET adjusted_date = ?, reason = ? WHERE exception_id = ?")
               ->execute([$adjusted, $reason, $old['exception_id']]);
            $eid = (int)$old['exception_id'];
            $chg = ['adjusted_date' => [substr((string)$old['adjusted_date'], 0, 10), $adjusted],
                    'reason'        => [(string)$old['reason'], $reason]];
        } else {
            $db->prepare("INSERT INTO customer_settlement_exceptions
                          (customer_id, target_year_month, adjusted_date, reason)
                          VALUES (?,?,?,?)")->execute([$customerId, $ym, $adjusted, $reason]);
            $eid = (int)$db->lastInsertId();
            $chg = ['target_year_month' => [null, $ym], 'adjusted_date' => [null, $adjusted],
                    'reason' => [null, $reason]];
        }
        acc_audit($db, 'ACC_MONTH', 'settlement_exception', $eid,
                  $cname . ' ' . $ym, $chg, $reason, $user);
        acc_settle_ex_map($db, true);                       // 立刻重算，同一請求內就要生效
        return ['success' => true, 'message' => '已儲存臨時結帳日', 'exception_id' => $eid];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => '儲存失敗：' . $e->getMessage()];
    }
}

/** 刪除臨時結帳日 */
function acc_settle_ex_delete(PDO $db, int $exceptionId, ?array $user): array
{
    if ($exceptionId <= 0) return ['success' => false, 'message' => '缺少項目'];
    try {
        $st = $db->prepare("SELECT * FROM customer_settlement_exceptions WHERE exception_id = ? LIMIT 1");
        $st->execute([$exceptionId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['success' => false, 'message' => '找不到這一筆'];
        $db->prepare("DELETE FROM customer_settlement_exceptions WHERE exception_id = ?")
           ->execute([$exceptionId]);
        acc_audit($db, 'ACC_MONTH', 'settlement_exception', $exceptionId,
                  (string)$r['customer_id'] . ' ' . (string)$r['target_year_month'],
                  ['deleted' => [substr((string)$r['adjusted_date'], 0, 10), null]], null, $user);
        acc_settle_ex_map($db, true);
        return ['success' => true, 'message' => '已刪除臨時結帳日'];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => '刪除失敗：' . $e->getMessage()];
    }
}

/* ============================================================
 * 沒有客戶主檔的出貨對象（應收）
 * ============================================================ */

/**
 * 找出這段期間內「Client_name 對不到客戶主檔也對不到別名」的出貨對象，
 * 並替每一個猜出可能對應的主檔客戶（簡稱互為前綴／包含關係）。
 *
 * @param array $f bm（只看某個帳款月份的日期區間）或 months（預設近 12 個月）
 */
function acc_ar_unbound(PDO $db, array $f = []): array
{
    $bm = trim((string)($f['bm'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}$/', $bm)) {
        [$from, $to] = acc_scan_range($bm, $bm);
    } else {
        $months = (int)($f['months'] ?? 12);
        if ($months < 0 || $months > 600) $months = 12;
        // months=0＝不限期間（出貨分析的「未綁定客戶」要能補任何年份的舊資料）
        $from = $months === 0 ? '1990-01-01' : date('Y-m-d', strtotime("-{$months} months"));
        $to   = date('Y-m-d');
    }

    $known = acc_customer_by_name($db);          // 含別名
    $rows  = [];

    $add = function (string $name, int $cnt, float $amt, ?string $d1, ?string $d2) use (&$rows) {
        $name = trim($name);
        if ($name === '') return;
        if (!isset($rows[$name])) {
            $rows[$name] = ['name' => $name, 'cnt' => 0, 'amount' => 0.0,
                            'first_date' => $d1, 'last_date' => $d2];
        }
        $rows[$name]['cnt']    += $cnt;
        $rows[$name]['amount'] += $amt;
        if ($d1 && (!$rows[$name]['first_date'] || $d1 < $rows[$name]['first_date'])) $rows[$name]['first_date'] = $d1;
        if ($d2 && (!$rows[$name]['last_date']  || $d2 > $rows[$name]['last_date']))  $rows[$name]['last_date']  = $d2;
    };

    try {
        $st = $db->prepare("SELECT TRIM(Client_name) AS nm, COUNT(*) AS cnt,
                                   SUM(Qty * Unit_price) AS amt,
                                   MIN(Order_date) AS d1, MAX(Order_date) AS d2
                            FROM is_list
                            WHERE Order_date BETWEEN ? AND ? AND TRIM(IFNULL(Client_name,'')) <> ''
                            GROUP BY TRIM(Client_name)");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($known[trim((string)$r['nm'])])) continue;
            $add((string)$r['nm'], (int)$r['cnt'], (float)$r['amt'],
                 substr((string)$r['d1'], 0, 10), substr((string)$r['d2'], 0, 10));
        }
        $st2 = $db->prepare("SELECT TRIM(Client_name) AS nm, COUNT(*) AS cnt,
                                    SUM(Qty * Unit_price) AS amt,
                                    MIN(IR_date) AS d1, MAX(IR_date) AS d2
                             FROM ir_track
                             WHERE IR_date BETWEEN ? AND ? AND TRIM(IFNULL(Client_name,'')) <> ''
                             GROUP BY TRIM(Client_name)");
        $st2->execute([$from, $to]);
        foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($known[trim((string)$r['nm'])])) continue;
            $add((string)$r['nm'], (int)$r['cnt'], -(float)$r['amt'],
                 substr((string)$r['d1'], 0, 10), substr((string)$r['d2'], 0, 10));
        }
    } catch (Throwable $e) {
        return ['rows' => [], 'total' => 0, 'range' => [$from, $to], 'error' => $e->getMessage()];
    }

    foreach ($rows as $k => $r) $rows[$k]['suggest'] = acc_customer_guess($db, $r['name']);

    $rows = array_values($rows);
    usort($rows, fn($a, $b) => $b['cnt'] <=> $a['cnt']);
    return ['rows' => $rows, 'total' => count($rows), 'range' => [$from, $to]];
}

/**
 * 猜這個出貨簡稱可能是哪一家主檔客戶。
 * 只做「互為前綴／互相包含」這種看得懂的比對並附上理由，
 * 絕不自動綁——「泓創綠能」與「泓創綠能科技」有可能是兩家。
 */
function acc_customer_guess(PDO $db, string $name, int $limit = 5): array
{
    $name = trim($name);
    if ($name === '') return [];
    $out = [];
    foreach (acc_customer_by_name($db) as $n => $c) {
        if (!empty($c['alias_of'])) continue;                     // 只比真正的主檔簡稱
        $full  = trim((string)($c['customer_full'] ?? ''));
        $score = 0; $why = '';
        if ($n !== '' && mb_strpos($name, $n) === 0)     { $score = 100 + mb_strlen($n);    $why = '主檔簡稱是它的開頭'; }
        elseif ($n !== '' && mb_strpos($n, $name) === 0) { $score = 90  + mb_strlen($name); $why = '它是主檔簡稱的開頭'; }
        elseif ($n !== '' && mb_strlen($n) >= 2 && mb_strpos($name, $n) !== false)
                                                         { $score = 70  + mb_strlen($n);    $why = '主檔簡稱包含在裡面'; }
        elseif ($full !== '' && mb_strpos($full, $name) !== false)
                                                         { $score = 60;                     $why = '發票全名含這個名稱'; }
        if ($score <= 0) continue;
        $out[] = ['customer_id' => $c['customer_id'], 'customer' => $c['customer'],
                  'customer_full' => $c['customer_full'], 'score' => $score, 'why' => $why];
    }
    usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($out, 0, $limit);
}

/**
 * 別名套用到出貨明細（唯一實作）：
 * ①補 is_list.Client_id（只補空的） ②把「匯入時因客戶對不上而自動建的無客戶料號主檔」改指到
 *   同料號、同客戶的正式主檔（訂單用的是正式那筆，不改的話快速出貨認不出是同一個料號）。
 * $alias 為空字串＝套用全部別名（匯入後／補舊資料用）。回傳 ['filled'=>補客戶編號筆數,'repointed'=>改指料號筆數]
 */
function acc_alias_apply_to_is_list(PDO $db, string $alias = ''): array
{
    $filled = 0; $repointed = 0;
    $aliases = [];
    foreach ($db->query("SELECT alias_name, customer_id FROM acc_customer_alias")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $a = trim((string)$r['alias_name']);
        if ($a !== '' && ($alias === '' || $a === trim($alias))) $aliases[$a] = trim((string)$r['customer_id']);
    }
    $upC = $db->prepare("UPDATE is_list SET Client_id = ?
                         WHERE TRIM(Client_name) = ? AND (Client_id IS NULL OR TRIM(Client_id) = '')");
    $sel = $db->prepare("SELECT DISTINCT il.d_setting_id AS bad, good.d_id AS good
                           FROM is_list il
                           JOIN d_setting bad ON bad.d_id = il.d_setting_id
                                              AND (bad.Customer_Id IS NULL OR TRIM(bad.Customer_Id) = '')
                           JOIN d_setting good ON good.D_Setting_Id = bad.D_Setting_Id AND good.Customer_Id = ?
                          WHERE TRIM(il.Client_name) = ?");
    $rp = $db->prepare("UPDATE is_list SET d_setting_id = ?
                         WHERE TRIM(Client_name) = ? AND d_setting_id = ?");
    foreach ($aliases as $a => $cid) {
        if ($cid === '') continue;
        $upC->execute([$cid, $a]);
        $filled += $upC->rowCount();
        $sel->execute([$cid, $a]);
        $pairs = [];
        foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $x) $pairs[(int)$x['bad']][] = (int)$x['good'];
        foreach ($pairs as $bad => $goods) {
            if (count($goods) !== 1) continue;          // 同料號在該客戶下有多筆主檔＝無法判斷，不猜
            $rp->execute([$goods[0], $a, $bad]);
            $repointed += $rp->rowCount();
        }
    }
    return ['filled' => $filled, 'repointed' => $repointed];
}

/**
 * 建立別名並回填歷史出貨的 is_list.Client_id（使用者 2026-08-28 指定：一律回填）。
 * 回填只補「原本是空的」那些列，不動金額、不動帳款月份，全程留稽核。
 */
function acc_customer_alias_bind(PDO $db, string $alias, string $customerId, ?array $user): array
{
    $alias      = trim($alias);
    $customerId = trim($customerId);
    if ($alias === '')      return ['success' => false, 'message' => '缺少出貨簡稱'];
    if ($customerId === '') return ['success' => false, 'message' => '請選擇要對應的客戶'];
    if (mb_strlen($alias) > 100) return ['success' => false, 'message' => '出貨簡稱過長'];

    try {
        $st = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE customer_id = ? LIMIT 1");
        $st->execute([$customerId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return ['success' => false, 'message' => '找不到這家客戶主檔'];

        /* 這個名稱本身就是某家客戶的主檔簡稱 → 一律不收。
           指到別家＝把兩家客戶對在一起；指到同一家＝這筆別名永遠不會被用到
           （acc_customer_by_name 一律以真正的主檔簡稱優先），只會留一列垃圾資料。 */
        $st = $db->prepare("SELECT customer_id FROM customer_list WHERE TRIM(customer) = ? LIMIT 1");
        $st->execute([$alias]);
        $exist = $st->fetchColumn();
        if ($exist !== false)
            return ['success' => false,
                    'message' => ((string)$exist === $customerId)
                        ? "「{$alias}」本身就是這家客戶的主檔簡稱，本來就對得起來，不需要設對應"
                        : "「{$alias}」本身就是客戶 {$exist} 的主檔簡稱，不可再指到別家"];

        $db->beginTransaction();
        $db->prepare("INSERT INTO acc_customer_alias
                      (alias_name, customer_id, created_by, created_by_name, created_at)
                      VALUES (?,?,?,?,NOW())
                      ON DUPLICATE KEY UPDATE customer_id = VALUES(customer_id),
                                              created_by = VALUES(created_by),
                                              created_by_name = VALUES(created_by_name),
                                              created_at = NOW()")
           ->execute([$alias, $customerId, $user ? (int)$user['id'] : null,
                      $user ? (string)$user['user_cname'] : null]);

        $ap = acc_alias_apply_to_is_list($db, $alias);
        $filled = $ap['filled'];
        $db->commit();

        acc_audit($db, 'ACC_EDIT', 'customer_alias', $alias, $alias . ' → ' . $c['customer'],
                  ['customer_id' => [null, $customerId], 'is_list_client_id_filled' => [0, $filled]],
                  '對帳頁綁定未建主檔的出貨對象', $user);
        acc_customer_by_name($db, true);
        return ['success' => true, 'filled' => $filled, 'customer' => $c['customer'],
                'message' => "已將「{$alias}」對應到 {$c['customer']}（{$customerId}）"
                             . ($filled ? "，回填 {$filled} 列出貨的客戶編號" : '')];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '綁定失敗：' . $e->getMessage()];
    }
}

/** 解除別名（連同當初回填的 is_list.Client_id 一起還原，不留下對不上的殘值） */
function acc_customer_alias_unbind(PDO $db, string $alias, ?array $user): array
{
    $alias = trim($alias);
    if ($alias === '') return ['success' => false, 'message' => '缺少出貨簡稱'];
    try {
        $st = $db->prepare("SELECT customer_id FROM acc_customer_alias WHERE alias_name = ? LIMIT 1");
        $st->execute([$alias]);
        $cid = $st->fetchColumn();
        if ($cid === false) return ['success' => false, 'message' => '這個簡稱沒有綁定紀錄'];

        $db->beginTransaction();
        $db->prepare("DELETE FROM acc_customer_alias WHERE alias_name = ?")->execute([$alias]);
        $up = $db->prepare("UPDATE is_list SET Client_id = NULL
                            WHERE TRIM(Client_name) = ? AND Client_id = ?");
        $up->execute([$alias, $cid]);
        $cleared = $up->rowCount();
        $db->commit();

        acc_audit($db, 'ACC_EDIT', 'customer_alias', $alias, $alias,
                  ['customer_id' => [$cid, null], 'is_list_client_id_cleared' => [$cleared, 0]],
                  '解除未建主檔對象的綁定', $user);
        acc_customer_by_name($db, true);
        return ['success' => true, 'cleared' => $cleared, 'message' => '已解除綁定'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '解除失敗：' . $e->getMessage()];
    }
}

/** 已建立的別名清單（含客戶名稱與影響筆數） */
function acc_customer_alias_list(PDO $db): array
{
    try {
        $st = $db->query("SELECT a.alias_name, a.customer_id, a.created_by_name, a.created_at,
                                 c.customer, c.customer_full,
                                 (SELECT COUNT(*) FROM is_list il WHERE TRIM(il.Client_name) = a.alias_name) AS cnt
                          FROM acc_customer_alias a
                          LEFT JOIN customer_list c ON c.customer_id = a.customer_id
                          ORDER BY a.created_at DESC, a.alias_name");
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/** 客戶主檔精簡清單（給「要對應到哪一家」的下拉用） */
function acc_customer_options(PDO $db): array
{
    try {
        return $db->query("SELECT customer_id, customer, customer_full
                           FROM customer_list
                           WHERE (is_inactive = 0 OR is_inactive IS NULL)
                           ORDER BY customer")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}


/* ============================================================
 * 應收對帳（客戶 × 帳款月份）
 * ============================================================ */

/**
 * 應收金額口徑（重要）：
 *  - 不使用 is_sale_type.is_count——那是「本業業績統計」用的旗標。
 *    機台買賣/刀具/砂輪/非本業 的 is_count=0，但那些都是真的要開發票收錢的。
 *  - 計入所有金額不為 0 的出貨列；退貨(ir_track)金額則從應收扣除。
 *  - is_sale_type.exclude_when_nonzero=1（備註、歸還NG）本來就該是 0 元，
 *    若出現金額不視為正常，計入但另外標記為待確認，不靜默吞掉。
 *  - ir_return_type.is_note=1（備註性質退貨）不計金額。
 *
 * @param array $f bm_from, bm_to (YYYY-MM), customer_id, kw, only_gap, sort, dir, page, per_page
 */
function acc_ar_summary(PDO $db, array $f): array
{
    $bmFrom = preg_match('/^\d{4}-\d{2}$/', (string)($f['bm_from'] ?? '')) ? $f['bm_from'] : date('Y-m');
    $bmTo   = preg_match('/^\d{4}-\d{2}$/', (string)($f['bm_to'] ?? ''))   ? $f['bm_to']   : $bmFrom;
    if ($bmTo < $bmFrom) [$bmFrom, $bmTo] = [$bmTo, $bmFrom];
    [$scanFrom, $scanTo] = acc_scan_range($bmFrom, $bmTo);

    $global = acc_global_cutoff($db);
    $rate   = acc_tax_rate($db);

    // 客戶主檔（用簡稱歸戶：is_list.Client_id 全表都是空的）
    // 含別名對照，ERP 寫「高鋒工業」而主檔是「高鋒」時也對得起來。
    $cust = acc_customer_by_name($db);
    // unvouch：只算「還沒被未作廢傳票佔用」的憑證（傳票開立頁的待開清單用）
    $vmap = null;
    if (!empty($f['unvouch'])) { require_once __DIR__ . '/acc_voucher_lib.php'; $vmap = acc_voucher_src_map($db); }

    $bucket = [];   // key = customer_key|billing_month
    $anomaly = [];

    $addRow = function (string $name, string $bm, array $add) use (&$bucket, $cust) {
        $c   = $cust[$name] ?? null;
        $key = ($c ? $c['customer_id'] : '?' . $name) . '|' . $bm;
        if (!isset($bucket[$key])) {
            $bucket[$key] = [
                'customer_id'    => $c['customer_id']   ?? null,
                'customer'       => $name,
                'customer_full'  => $c['customer_full'] ?? null,
                'tax_id'         => $c['tax_id']        ?? null,
                'invoice_email'  => $c['invoice_email'] ?? null,
                'payment_method' => $c['payment_method'] ?? null,
                'net_days'       => $c['net_days']      ?? null,
                'in_master'      => (bool)$c,
                'billing_month'  => $bm,
                'ship_cnt' => 0, 'ship_amt' => 0.0,
                'ret_cnt'  => 0, 'ret_amt'  => 0.0,
                'anomaly'  => 0,
            ];
        }
        foreach ($add as $k => $v) $bucket[$key][$k] += $v;
    };

    // ── 出貨 ────────────────────────────────────────────────────────────
    $st = $db->prepare("
        SELECT il.IS_id, il.IS_number, il.Client_name, il.Order_date, il.Qty, il.Unit_price,
               il.sale_type, il.billing_month_override,
               COALESCE(ist.exclude_when_nonzero, 0) AS excl_nonzero
        FROM is_list il
        LEFT JOIN is_sale_type ist ON ist.sale_type_id = il.sale_type
        WHERE il.Order_date BETWEEN ? AND ?
           OR (il.billing_month_override IS NOT NULL AND il.billing_month_override BETWEEN ? AND ?)");
    $st->execute([$scanFrom, $scanTo, $bmFrom, $bmTo]);

    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (abs($amt) < 0.0001) continue;                       // 0 元列不構成應收
        if ($vmap !== null && isset($vmap['IS-' . (int)$r['IS_id']])) continue;
        $name = trim((string)$r['Client_name']);
        if ($name === '') continue;

        $bm = trim((string)$r['billing_month_override']);
        if (!preg_match('/^\d{4}-\d{2}$/', $bm)) {
            $bm = acc_bm_for($db, $r['Order_date'], $cust[$name] ?? null, $global);
        }
        if ($bm < $bmFrom || $bm > $bmTo) continue;

        $bad = ((int)$r['excl_nonzero'] === 1);
        $addRow($name, $bm, ['ship_cnt' => 1, 'ship_amt' => $amt, 'anomaly' => $bad ? 1 : 0]);
        if ($bad) {
            $anomaly[] = ['is_number' => $r['IS_number'], 'client' => $name, 'date' => $r['Order_date'],
                          'amount' => $amt, 'reason' => '此出貨性質應為 0 元卻有金額，請確認'];
        }
    }

    // ── 退貨（從應收扣除；備註性質不計金額）─────────────────────────────
    $st2 = $db->prepare("
        SELECT it.IR_id, it.IR_no, it.Client_name, it.IR_date, it.Qty, it.Unit_price,
               it.billing_month_override, COALESCE(rt.is_note, 0) AS is_note
        FROM ir_track it
        LEFT JOIN ir_return_type rt ON rt.type_id = it.return_type_id
        WHERE it.IR_date BETWEEN ? AND ?
           OR (it.billing_month_override IS NOT NULL AND it.billing_month_override BETWEEN ? AND ?)");
    $st2->execute([$scanFrom, $scanTo, $bmFrom, $bmTo]);

    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['is_note'] === 1) continue;
        $r['Qty'] = abs((float)$r['Qty']); $r['Unit_price'] = abs((float)$r['Unit_price']);
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (abs($amt) < 0.0001) continue;
        if ($vmap !== null && isset($vmap['IR-' . (int)$r['IR_id']])) continue;
        $name = trim((string)$r['Client_name']);
        if ($name === '') continue;

        $bm = trim((string)$r['billing_month_override']);
        if (!preg_match('/^\d{4}-\d{2}$/', $bm)) {
            $bm = acc_bm_for($db, $r['IR_date'], $cust[$name] ?? null, $global);
        }
        if ($bm < $bmFrom || $bm > $bmTo) continue;

        $addRow($name, $bm, ['ret_cnt' => 1, 'ret_amt' => $amt]);
    }

    // ── 收斂成清單 ──────────────────────────────────────────────────────
    $rows = [];
    foreach ($bucket as $b) {
        $net = $b['ship_amt'] - $b['ret_amt'];
        $b['net_amt']   = $net;
        $b['tax_amt']   = round($net * $rate);
        $b['total_amt'] = $net + $b['tax_amt'];
        $b['inv_ready'] = acc_invoice_ready($b);            // 能不能開發票
        $rows[] = $b;
    }

    // 篩選
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $rows = array_values(array_filter($rows, fn($r) =>
            mb_stripos((string)$r['customer'], $kw) !== false
            || mb_stripos((string)$r['customer_full'], $kw) !== false
            || mb_stripos((string)$r['customer_id'], $kw) !== false));
    }
    if (!empty($f['customer_id'])) {
        $rows = array_values(array_filter($rows, fn($r) => $r['customer_id'] === $f['customer_id']));
    }
    if (!empty($f['only_gap'])) {                            // 只看不能開發票的
        $rows = array_values(array_filter($rows, fn($r) => $r['inv_ready'] !== 'ok'));
    }

    // 全部符合條件才算合計
    $summary = ['groups' => count($rows), 'ship_amt' => 0.0, 'ret_amt' => 0.0,
                'net_amt' => 0.0, 'tax_amt' => 0.0, 'total_amt' => 0.0,
                'not_ready' => 0, 'not_in_master' => 0, 'anomaly' => count($anomaly)];
    foreach ($rows as $r) {
        $summary['ship_amt']  += $r['ship_amt'];
        $summary['ret_amt']   += $r['ret_amt'];
        $summary['net_amt']   += $r['net_amt'];
        $summary['tax_amt']   += $r['tax_amt'];
        $summary['total_amt'] += $r['total_amt'];
        if ($r['inv_ready'] !== 'ok') $summary['not_ready']++;
        if (!$r['in_master'])         $summary['not_in_master']++;
    }

    // 排序：預設應收金額由大到小
    $sort = $f['sort'] ?? 'net_amt';
    $dir  = (($f['dir'] ?? 'desc') === 'asc') ? 1 : -1;
    usort($rows, function ($a, $b) use ($sort, $dir) {
        switch ($sort) {
            case 'customer':      return $dir * strnatcasecmp($a['customer'], $b['customer']);
            case 'billing_month': return $dir * strcmp($a['billing_month'], $b['billing_month']);
            case 'ship_amt':      return $dir * ($a['ship_amt'] <=> $b['ship_amt']);
            case 'total_amt':     return $dir * ($a['total_amt'] <=> $b['total_amt']);
            default:              return $dir * ($a['net_amt'] <=> $b['net_amt']);
        }
    });

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage === 0) {
        return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0,
                'summary' => $summary, 'anomaly' => $anomaly, 'tax_rate' => $rate,
                'bm_from' => $bmFrom, 'bm_to' => $bmTo];
    }
    if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
    $page = max(1, (int)($f['page'] ?? 1));

    return [
        'rows'     => array_slice($rows, ($page - 1) * $perPage, $perPage),
        'total'    => $total, 'page' => $page, 'per_page' => $perPage,
        'summary'  => $summary, 'anomaly' => $anomaly, 'tax_rate' => $rate,
        'bm_from'  => $bmFrom, 'bm_to' => $bmTo,
    ];
}

/** 單一客戶單一帳款月份的明細（對帳單內容） */
/** 同一個客戶主檔底下的所有名稱（簡稱＋別名）。查不到主檔就只回原名稱。 */
function acc_client_name_variants(PDO $db, string $name): array
{
    $map = acc_customer_by_name($db);
    $c = $map[$name] ?? null;
    if (!$c) return [$name];
    $out = [];
    foreach ($map as $n => $row) if ((string)$row['customer_id'] === (string)$c['customer_id']) $out[] = (string)$n;
    return $out ?: [$name];
}

function acc_ar_detail(PDO $db, string $clientName, string $billingMonth, bool $withZero = false): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $billingMonth)) return ['items' => [], 'head' => null];
    [$scanFrom, $scanTo] = acc_scan_range($billingMonth, $billingMonth);
    $nmList = acc_client_name_variants($db, $clientName);   // 簡稱＋別名（與應收彙總以客戶主檔歸戶一致）
    $nmPh   = implode(',', array_fill(0, count($nmList), '?'));
    $global = acc_global_cutoff($db);
    $rate   = acc_tax_rate($db);

    $c   = acc_customer_of_name($db, $clientName);      // 含別名
    $cut = acc_cutoff_for($c, $global);
    $ex  = acc_settle_ex_of($db, $c);                   // 臨時結帳日

    $items = [];

    $st = $db->prepare("
        SELECT il.IS_id, il.IS_number, DATE_FORMAT(il.Order_date,'%Y-%m-%d') AS d,
               il.Product_id, il.Specification, il.Content, il.Qty, il.Unit_price, il.Note,
               il.billing_month_override, ot.Order_oo,
               COALESCE(ist.sale_type_name,'') AS sale_type_name
        FROM is_list il
        LEFT JOIN order_track  ot  ON ot.Order_id = il.Order_id
        LEFT JOIN is_sale_type ist ON ist.sale_type_id = il.sale_type
        WHERE il.Client_name IN ($nmPh)
          AND (il.Order_date BETWEEN ? AND ? OR il.billing_month_override = ?)
        ORDER BY il.Order_date, il.IS_number, il.IS_id");
    $st->execute(array_merge($nmList, [$scanFrom, $scanTo, $billingMonth]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (!$withZero && abs($amt) < 0.0001) continue;      // 對帳底稿要列出 0 元（才看得出漏填單價），其餘用途照舊不列
        $bm = trim((string)$r['billing_month_override']);
        if (!preg_match('/^\d{4}-\d{2}$/', $bm)) $bm = acc_billing_month_ex($r['d'], $cut, $ex);
        if ($bm !== $billingMonth) continue;
        $items[] = ['kind' => 'ship', 'src_type' => 'IS', 'src_id' => (int)$r['IS_id'],
                    'no' => $r['IS_number'], 'date' => $r['d'],
                    'order_oo' => $r['Order_oo'], 'product_id' => $r['Product_id'], 'part_no' => $r['Product_id'],
                    // 與出貨分析明細同一規格：匯入 ERP 時空格右側（製程）存在 Content，要接在規格後面才看得出業務在 ERP 出貨單打了什麼
                    'spec' => trim((string)$r['Specification'] . ' ' . (string)$r['Content']), 'qty' => (int)$r['Qty'],
                    'unit_price' => (float)$r['Unit_price'], 'amount' => $amt,
                    'note' => $r['Note'], 'sale_type' => $r['sale_type_name']];
    }

    $st2 = $db->prepare("
        SELECT it.IR_id, it.IR_no, DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d, it.d_id, it.Specification,
               it.Qty, it.Unit_price, it.IR_ps, it.billing_month_override,
               COALESCE(rt.is_note,0) AS is_note, ds.D_Setting_Id AS part_no
        FROM ir_track it
        LEFT JOIN ir_return_type rt ON rt.type_id = it.return_type_id
        LEFT JOIN d_setting ds ON ds.d_id = it.d_id
        WHERE it.Client_name IN ($nmPh)
          AND (it.IR_date BETWEEN ? AND ? OR it.billing_month_override = ?)
        ORDER BY it.IR_date, it.IR_no");
    $st2->execute(array_merge($nmList, [$scanFrom, $scanTo, $billingMonth]));
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['is_note'] === 1) continue;
        $r['Qty'] = abs((float)$r['Qty']); $r['Unit_price'] = abs((float)$r['Unit_price']);   // 退貨一律是扣款：數量與單價存正數，金額由呼叫端取負
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (!$withZero && abs($amt) < 0.0001) continue;
        $bm = trim((string)$r['billing_month_override']);
        if (!preg_match('/^\d{4}-\d{2}$/', $bm)) $bm = acc_billing_month_ex($r['d'], $cut, $ex);
        if ($bm !== $billingMonth) continue;
        $items[] = ['kind' => 'return', 'src_type' => 'IR', 'src_id' => (int)$r['IR_id'],
                    'no' => $r['IR_no'], 'date' => $r['d'],
                    'order_oo' => null, 'product_id' => $r['d_id'], 'part_no' => $r['part_no'], 'spec' => $r['Specification'],
                    'qty' => -(int)$r['Qty'], 'unit_price' => (float)$r['Unit_price'],
                    'amount' => -$amt, 'note' => $r['IR_ps'], 'sale_type' => '退貨'];
    }

    usort($items, fn($a, $b) => strcmp($a['date'], $b['date']) ?: strcmp((string)$a['no'], (string)$b['no']));

    $net = 0.0;
    foreach ($items as $i) $net += $i['amount'];
    $tax = round($net * $rate);

    return [
        'head' => [
            'customer'       => $clientName,
            'customer_id'    => $c['customer_id']   ?? null,
            'customer_full'  => $c['customer_full'] ?? null,
            'tax_id'         => $c['tax_id']        ?? null,
            'address'        => $c['customer_address'] ?? null,
            'contact'        => $c['billing_contact']  ?? null,
            'payment_method' => $c['payment_method']   ?? null,
            'net_days'       => $c['net_days']         ?? null,
            'cutoff'         => $cut,
            'billing_month'  => $billingMonth,
            'in_master'      => (bool)$c,
            'inv_ready'      => $c ? acc_invoice_ready($c) : 'no_tax',
        ],
        'items'     => $items,
        'net_amt'   => $net,
        'tax_amt'   => $tax,
        'total_amt' => $net + $tax,
        'tax_rate'  => $rate,
    ];
}

/* ============================================================
 * 發票開立（本系統不連電子發票，只產生「待開立清單」供外部平台開立，
 * 再把實際開出的發票號碼與日期回填。）
 * ============================================================ */

/**
 * 已被「未作廢的發票或折讓單」佔用的來源憑證：'IS-123' => 佔用資訊。
 * 必須同時涵蓋 INVOICE 與 ALLOWANCE——折讓單一樣會消耗退貨憑證，
 * 只算 INVOICE 會讓同一張退貨可被重複折讓，最後才被資料庫唯一鍵擋下，
 * 使用者看到的是原始 SQL 錯誤而不是看得懂的訊息。
 */
function acc_invoiced_src_map(PDO $db): array
{
    // 唯讀批次情境（待開傳票清單）可開 $GLOBALS['acc_map_cache_on']，同一請求只讀一次
    if (!empty($GLOBALS['acc_map_cache_on']) && isset($GLOBALS['acc_ism_cache'])) return $GLOBALS['acc_ism_cache'];
    $st = $db->query("SELECT ii.src_type, ii.src_id, ii.invoice_id, i.status, i.invoice_no, i.doc_type, i.total_amount, i.tax_amount, i.discount_amt
                      FROM acc_invoice_item ii
                      JOIN acc_invoice i ON i.invoice_id = ii.invoice_id
                      WHERE i.status <> 'void'");
    $m = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m[$r['src_type'] . '-' . (int)$r['src_id']] = [
            'invoice_id' => (int)$r['invoice_id'],
            'status'     => $r['status'],
            'invoice_no' => $r['invoice_no'],
            'doc_type'   => $r['doc_type'],
            'total'      => (float)$r['total_amount'],
            'tax'        => (float)$r['tax_amount'],
            'disc'       => (float)$r['discount_amt'],
        ];
    }
    if (!empty($GLOBALS['acc_map_cache_on'])) $GLOBALS['acc_ism_cache'] = $m;
    return $m;
}

/**
 * 取某帳款月份「尚未開發票」的憑證，依客戶分組（＝待開立清單）。
 * 作廢的發票會把其憑證釋放回來，可重新開立。
 *
 * @return array ['groups'=>[...], 'summary'=>[...]]
 */
function acc_invoice_candidates(PDO $db, string $bm, array $f = []): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) return ['groups' => [], 'summary' => []];
    [$scanFrom, $scanTo] = acc_scan_range($bm, $bm);
    $global = acc_global_cutoff($db);
    $rate   = acc_tax_rate($db);
    $used   = acc_invoiced_src_map($db);
    // 指定單號（單筆開立）：只取該張出貨／退貨單，不受「已鎖帳對帳單」範圍與鎖帳要求限制
    $docNo  = strtoupper(trim((string)($f['doc_no'] ?? '')));
    $docOnly = ($docNo !== '');

    $cust = acc_customer_by_name($db);                  // 含別名

    /* 這個帳款月份若客戶已有「已確認鎖帳」的對帳單，只能開立對帳單裡有的憑證（未對到的不開、留待下次對帳） */
    $confSet = []; $batchOf = [];
    try {
        $cq = $db->prepare("SELECT s.party_id, l.src_type, l.src_id, l.adj_qty, l.adj_price, l.adj_amount, l.split_parent, b.seq AS batch_seq FROM acc_recon_line l
                             JOIN acc_recon_sheet s ON s.sheet_id = l.sheet_id
                             LEFT JOIN acc_recon_batch b ON b.batch_id = l.batch_id
                             WHERE s.side='ar' AND s.status='confirmed' AND s.billing_month=? AND l.src_id>0");
        $cq->execute([$bm]);
        $cnt = [];
        foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $cr) {
            $k = strtoupper($cr['src_type']) . '-' . (int)$cr['src_id'];
            $cnt[$cr['party_id']][$k] = ($cnt[$cr['party_id']][$k] ?? 0) + 1;
            $batchOf[$cr['party_id']][$k] = (int)($cr['batch_seq'] ?? 0);      // 第幾次鎖帳（舊資料無批次＝0）
            $hasAdj = $cr['adj_qty'] !== null || $cr['adj_price'] !== null || $cr['adj_amount'] !== null;
            // 對帳單上調整過的數量／單價／金額，開發票時以它為準（拆分列不套用：同一憑證有多列）
            $confSet[$cr['party_id']][$k] = ($hasAdj && empty($cr['split_parent'])) ? $cr : true;
        }
        foreach ($cnt as $pn => $ks) foreach ($ks as $k => $n) if ($n > 1) $confSet[$pn][$k] = true;
    } catch (Throwable $e) {}
    // 套用對帳單調整：回傳 [數量, 單價, 金額]（退貨數量與金額為負、單價存正數）
    $applyAdj = function (string $name, string $key, float $qty, float $price, float $amt, bool $ret) use (&$confSet): array {
        $c = $confSet[$name][$key] ?? null;
        if (!is_array($c)) return [$qty, $price, $amt];
        $q = $c['adj_qty'] !== null ? (float)$c['adj_qty'] : $qty;
        $p = $c['adj_price'] !== null ? abs((float)$c['adj_price']) : $price;
        if ($ret) $q = -abs($q);
        $a = $c['adj_amount'] !== null ? (float)$c['adj_amount'] : $q * $p;
        if ($ret && $a > 0) $a = -$a;
        return [$q, $p, $a];
    };

    $groups = [];
    $touch = function (string $name) use (&$groups, $cust, $bm) {
        if (isset($groups[$name])) return;
        $c = $cust[$name] ?? null;
        $groups[$name] = [
            'customer'      => $name,
            'customer_id'   => $c['customer_id']   ?? null,
            'customer_full' => $c['customer_full'] ?? null,
            'tax_id'        => $c['tax_id']        ?? null,
            'invoice_email' => $c['invoice_email'] ?? null,
            'in_master'     => (bool)$c,
            'billing_month' => $bm,
            'items'         => [],
            'net_amt'       => 0.0,
        ];
        $groups[$name]['inv_ready'] = $c ? acc_invoice_ready($c) : 'no_tax';
    };

    // 出貨
    $st = $db->prepare("
        SELECT il.IS_id, il.IS_number, DATE_FORMAT(il.Order_date,'%Y-%m-%d') AS d,
               il.Client_name, il.Product_id, il.Specification, il.Qty, il.Unit_price,
               il.billing_month_override
        FROM is_list il
        WHERE il.Order_date BETWEEN ? AND ?
        ORDER BY il.Order_date, il.IS_number, il.IS_id");
    $st->execute([$scanFrom, $scanTo]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        $name = trim((string)$r['Client_name']);
        // 原始金額 0（如單價漏填）但對帳單已調整成有金額者要保留，不然鎖帳後對不到發票
        if (abs($amt) < 0.0001 && !isset($confSet[$name]['IS-' . (int)$r['IS_id']])) continue;   // 已鎖帳對帳單上的 0 元列也要顯示在發票（不計入金額）
        if ($name === '') continue;
        $b = trim((string)$r['billing_month_override']);
        if (!preg_match('/^\d{4}-\d{2}$/', $b)) {
            $b = acc_bm_for($db, $r['d'], $cust[$name] ?? null, $global);
        }
        if ($b !== $bm) continue;
        if (isset($used['IS-' . (int)$r['IS_id']])) continue;      // 已開過發票
        if ($docOnly && strtoupper((string)$r['IS_number']) !== $docNo) continue;
        if (!$docOnly && isset($confSet[$name]) && !isset($confSet[$name]['IS-' . (int)$r['IS_id']])) continue;   // 已鎖帳的對帳單沒有這筆

        $touch($name);
        [$aq, $ap, $aa] = $applyAdj($name, 'IS-' . (int)$r['IS_id'], (float)$r['Qty'], (float)$r['Unit_price'], $amt, false);
        $amt = $aa;
        $groups[$name]['items'][] = [
            'src_type' => 'IS', 'src_id' => (int)$r['IS_id'], 'src_no' => $r['IS_number'],
            'src_date' => $r['d'], 'product_id' => $r['Product_id'],
            'spec' => $r['Specification'], 'qty' => (int)$aq,
            'unit_price' => $ap, 'amount' => $aa,
        ];
        $groups[$name]['net_amt'] += $amt;
    }

    // 退貨（同期退貨直接在發票中扣除，就不需要另開折讓單）
    $st2 = $db->prepare("
        SELECT it.IR_id, it.IR_no, DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d, it.Client_name,
               it.d_id, it.Specification, it.Qty, it.Unit_price, it.billing_month_override,
               COALESCE(rt.is_note,0) AS is_note
        FROM ir_track it
        LEFT JOIN ir_return_type rt ON rt.type_id = it.return_type_id
        WHERE it.IR_date BETWEEN ? AND ?
        ORDER BY it.IR_date, it.IR_no");
    $st2->execute([$scanFrom, $scanTo]);
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['is_note'] === 1) continue;
        $r['Qty'] = abs((float)$r['Qty']); $r['Unit_price'] = abs((float)$r['Unit_price']);   // 退貨一律是扣款：數量與單價存正數，金額由呼叫端取負
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        $name = trim((string)$r['Client_name']);
        if (abs($amt) < 0.0001 && !isset($confSet[$name]['IR-' . (int)$r['IR_id']])) continue;
        if ($name === '') continue;
        $b = trim((string)$r['billing_month_override']);
        if (!preg_match('/^\d{4}-\d{2}$/', $b)) {
            $b = acc_bm_for($db, $r['d'], $cust[$name] ?? null, $global);
        }
        if ($b !== $bm) continue;
        if (isset($used['IR-' . (int)$r['IR_id']])) continue;
        if ($docOnly && strtoupper((string)$r['IR_no']) !== $docNo) continue;
        if (!$docOnly && isset($confSet[$name]) && !isset($confSet[$name]['IR-' . (int)$r['IR_id']])) continue;

        $touch($name);
        [$aq, $ap, $aa] = $applyAdj($name, 'IR-' . (int)$r['IR_id'], -(float)$r['Qty'], (float)$r['Unit_price'], -$amt, true);
        $groups[$name]['items'][] = [
            'src_type' => 'IR', 'src_id' => (int)$r['IR_id'], 'src_no' => $r['IR_no'],
            'src_date' => $r['d'], 'product_id' => $r['d_id'],
            'spec' => $r['Specification'], 'qty' => (int)$aq,
            'unit_price' => $ap, 'amount' => $aa,
        ];
        $groups[$name]['net_amt'] += $aa;
    }

    // 已鎖帳的對帳單：對帳單上的憑證即為開立依據。對帳單可能帶入「依結帳日屬於別的帳款月份」的單
    // （例：對帳區間延到 10/25 而納入 10/14 出貨），上面依帳款月份／掃描區間篩不到，這裡依 id 補進來
    foreach ($docOnly ? [] : $confSet as $pName => $keys) {
        $have = [];
        if (isset($groups[$pName])) foreach ($groups[$pName]['items'] as $it) $have[$it['src_type'] . '-' . $it['src_id']] = 1;
        foreach (array_keys($keys) as $k) {
            if (isset($have[$k]) || isset($used[$k])) continue;
            [$tp, $sid] = explode('-', $k, 2); $sid = (int)$sid;
            if ($tp === 'IS') {
                $q = $db->prepare("SELECT IS_id, IS_number, DATE_FORMAT(Order_date,'%Y-%m-%d') AS d, Product_id, Specification, Qty, Unit_price
                                   FROM is_list WHERE IS_id=?");
                $q->execute([$sid]); $r = $q->fetch(PDO::FETCH_ASSOC);
                if (!$r) continue;
                $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
                if (abs($amt) < 0.0001 && !isset($confSet[$pName][$k])) continue;
                [$aq, $ap, $amt] = $applyAdj($pName, $k, (float)$r['Qty'], (float)$r['Unit_price'], $amt, false);
                $touch($pName);
                $groups[$pName]['items'][] = ['src_type' => 'IS', 'src_id' => $sid, 'src_no' => $r['IS_number'], 'src_date' => $r['d'],
                    'product_id' => $r['Product_id'], 'spec' => $r['Specification'], 'qty' => (int)$aq,
                    'unit_price' => $ap, 'amount' => $amt];
                $groups[$pName]['net_amt'] += $amt;
            } elseif ($tp === 'IR') {
                $q = $db->prepare("SELECT IR_id, IR_no, DATE_FORMAT(IR_date,'%Y-%m-%d') AS d, d_id, Specification, Qty, Unit_price
                                   FROM ir_track WHERE IR_id=?");
                $q->execute([$sid]); $r = $q->fetch(PDO::FETCH_ASSOC);
                if (!$r) continue;
                $r['Qty'] = abs((float)$r['Qty']); $r['Unit_price'] = abs((float)$r['Unit_price']);   // 退貨一律是扣款：數量與單價存正數，金額由呼叫端取負
                $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
                if (abs($amt) < 0.0001 && !isset($confSet[$pName][$k])) continue;
                [$aq, $ap, $aa] = $applyAdj($pName, $k, -(float)$r['Qty'], (float)$r['Unit_price'], -$amt, true);
                $touch($pName);
                $groups[$pName]['items'][] = ['src_type' => 'IR', 'src_id' => $sid, 'src_no' => $r['IR_no'], 'src_date' => $r['d'],
                    'product_id' => $r['d_id'], 'spec' => $r['Specification'], 'qty' => (int)$aq,
                    'unit_price' => $ap, 'amount' => $aa];
                $groups[$pName]['net_amt'] += $aa;
            }
        }
        if (isset($groups[$pName])) usort($groups[$pName]['items'], fn($a, $b) => strcmp((string)$a['src_date'], (string)$b['src_date']) ?: strcmp((string)$a['src_no'], (string)$b['src_no']));
    }

    // 稅與可開立判定
    $out = [];
    foreach ($groups as $g) {
        if (!$g['items']) continue;
        if (!array_filter($g['items'], fn($it) => abs((float)$it['amount']) >= 0.0001)) continue;   // 只有 0 元列＝沒有東西可開
        // 對帳單尚未確認鎖帳＝還沒對完帳，不可開發票（先到對帳作業「確認正確（鎖帳）」）
        if (!$docOnly && !isset($confSet[$g['customer']])) $g['inv_ready'] = 'no_lock';
        $g['tax_amt']   = round($g['net_amt'] * $rate);
        $g['total_amt'] = $g['net_amt'] + $g['tax_amt'];
        $g['item_cnt']  = count($g['items']);
        $g['can_issue'] = ($g['inv_ready'] === 'ok' && $g['net_amt'] > 0);
        // 分次鎖帳（同月鎖好幾次）：每一次鎖帳各列一列，可單獨或勾選多列合併開立
        $bs = [];
        if (!$docOnly) foreach ($g['items'] as $it) $bs[$batchOf[$g['customer']][$it['src_type'] . '-' . $it['src_id']] ?? 0][] = $it;
        if (count($bs) > 1) {
            ksort($bs);
            $n = 0;
            foreach ($bs as $seq => $its) {
                $n++;
                $sg = $g;
                $sg['items'] = $its; $sg['item_cnt'] = count($its);
                $sg['net_amt'] = array_sum(array_column($its, 'amount'));
                $sg['tax_amt'] = round($sg['net_amt'] * $rate);
                $sg['total_amt'] = $sg['net_amt'] + $sg['tax_amt'];
                $sg['can_issue'] = ($sg['inv_ready'] === 'ok' && $sg['net_amt'] > 0);
                $sg['key'] = $g['customer'] . '|' . $bm . '|b' . $seq;
                $sg['batch_seq'] = $seq > 0 ? $seq : $n;
                $sg['batch_cnt'] = count($bs);
                $out[] = $sg;
            }
            continue;
        }
        $out[] = $g;
    }
    usort($out, fn($a, $b) => $b['net_amt'] <=> $a['net_amt']);

    $summary = ['groups' => count($out), 'can_issue' => 0, 'blocked' => 0,
                'net_amt' => 0.0, 'tax_amt' => 0.0, 'total_amt' => 0.0];
    foreach ($out as $g) {
        $summary['net_amt']   += $g['net_amt'];
        $summary['tax_amt']   += $g['tax_amt'];
        $summary['total_amt'] += $g['total_amt'];
        if ($g['can_issue']) $summary['can_issue']++; else $summary['blocked']++;
    }
    return ['groups' => $out, 'summary' => $summary, 'tax_rate' => $rate, 'billing_month' => $bm];
}

/**
 * 不指定帳款月份：列出所有「尚未開發票」的憑證（逐帳款月份各算一次後合併，同客戶不同月份是不同列）。
 * 起算月＝系統內最早一張未作廢發票的帳款月份（查不到則往前 12 個月），最多往前 24 個月，到下個月為止。
 */
function acc_invoice_candidates_all(PDO $db): array
{
    $first = null;
    try {
        $first = $db->query("SELECT MIN(billing_month) FROM acc_invoice WHERE status <> 'void' AND billing_month REGEXP '^[0-9]{4}-[0-9]{2}$'")->fetchColumn();
    } catch (Throwable $e) {}
    $end = new DateTime('first day of next month');
    $floor = (new DateTime('first day of this month'))->modify('-24 months');
    $start = (new DateTime('first day of this month'))->modify('-12 months');
    if ($first && preg_match('/^(\d{4})-(\d{2})$/', $first, $m)) $start = new DateTime("{$m[1]}-{$m[2]}-01");
    if ($start < $floor) $start = $floor;

    $all = [];
    for ($d = clone $start; $d <= $end; $d->modify('+1 month')) {
        $bm = $d->format('Y-m');
        $r = acc_invoice_candidates($db, $bm);
        foreach ($r['groups'] ?? [] as $g) {
            if (empty($g['key'])) $g['key'] = $g['customer'] . '|' . $bm;
            $all[] = $g;
        }
    }
    usort($all, fn($a, $b) => strcmp($a['billing_month'], $b['billing_month']) ?: ($b['net_amt'] <=> $a['net_amt']));
    $summary = ['groups' => count($all), 'can_issue' => 0, 'blocked' => 0, 'net_amt' => 0.0, 'tax_amt' => 0.0, 'total_amt' => 0.0];
    foreach ($all as $g) {
        $summary['net_amt']   += $g['net_amt'];
        $summary['tax_amt']   += $g['tax_amt'];
        $summary['total_amt'] += $g['total_amt'];
        if ($g['can_issue']) $summary['can_issue']++; else $summary['blocked']++;
    }
    return ['groups' => $all, 'summary' => $summary, 'billing_month' => '', 'all_months' => true];
}

/* ══ 客戶折扣（主檔「接受扣%」＋折扣百分比）══════════════════════════════ */

/** 折扣百分比允許範圍（管理員可改，system_settings）：預設 0.1~30 */
function acc_disc_range(PDO $db): array
{
    $out = ['min' => 0.1, 'max' => 30.0];
    try {
        $st = $db->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('acc_disc_pct_min','acc_disc_pct_max')");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $v = trim((string)$r['setting_value']);
            if (!is_numeric($v)) continue;
            if ($r['setting_key'] === 'acc_disc_pct_min') $out['min'] = (float)$v; else $out['max'] = (float)$v;
        }
    } catch (Throwable $e) {}
    return $out;
}

function acc_disc_range_save(PDO $db, $min, $max, string $uid, string $uname): array
{
    $min = trim((string)$min); $max = trim((string)$max);
    if (!is_numeric($min) || !is_numeric($max)) return ['success' => false, 'message' => '請輸入數字'];
    if (!preg_match('/^\d{1,3}(\.\d{1,3})?$/', $min) || !preg_match('/^\d{1,3}(\.\d{1,3})?$/', $max)) return ['success' => false, 'message' => '最多 3 位小數'];
    if ((float)$min <= 0 || (float)$max > 100 || (float)$min >= (float)$max) return ['success' => false, 'message' => '須 0 < 下限 < 上限 ≤ 100'];
    $st = $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by) VALUES (?,?,?,?)
                        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by_id=VALUES(updated_by_id), updated_by=VALUES(updated_by)");
    $st->execute(['acc_disc_pct_min', (string)(float)$min, (int)$uid, $uname]);
    $st->execute(['acc_disc_pct_max', (string)(float)$max, (int)$uid, $uname]);
    return ['success' => true, 'message' => '已儲存', 'range' => acc_disc_range($db)];
}

/** 驗證折扣百分比；回 [正規化數值|null, 錯誤訊息|null]（最多 3 位小數、須在管理員設定的範圍內） */
function acc_disc_pct_check(PDO $db, $v): array
{
    $v = trim((string)$v);
    $r = acc_disc_range($db);
    if ($v === '' || !preg_match('/^\d{1,3}(\.\d{1,3})?$/', $v)) return [null, '折扣百分比請輸入數字（最多 3 位小數）'];
    $f = round((float)$v, 3);
    if ($f < $r['min'] - 1e-9 || $f > $r['max'] + 1e-9) return [null, '折扣百分比須介於 ' . rtrim(rtrim(number_format($r['min'], 3, '.', ''), '0'), '.') . ' ~ ' . rtrim(rtrim(number_format($r['max'], 3, '.', ''), '0'), '.')];
    return [$f, null];
}

/** 折扣百分比顯示：2.500 → 2.5、3.000 → 3 */
function acc_disc_pct_txt($p): string
{
    return rtrim(rtrim(number_format((float)$p, 3, '.', ''), '0'), '.');
}

/** 客戶主檔列的折扣百分比；沒勾接受扣%或沒設定回 0 */
function acc_disc_pct_of(?array $cust): float
{
    if (!$cust || empty($cust['allow_deduct'])) return 0.0;
    $p = (float)($cust['deduct_pct'] ?? 0);
    return $p > 0 ? round($p, 3) : 0.0;
}

/** 折扣金額＝折扣前未稅 × 百分比（四捨五入到整數） */
function acc_disc_amount(float $gross, float $pct): float
{
    return ($gross > 0 && $pct > 0) ? (float)round($gross * $pct / 100) : 0.0;
}

/**
 * 依發票明細重算金額：折扣前未稅（不含折扣列）→ 折扣列（src_type='DISC'、src_id＝-invoice_id）→ 未稅／稅額／含稅。
 * 只對草稿發票做；沒有折扣百分比的發票等同單純加總。
 */
function acc_inv_recalc(PDO $db, int $iid): array
{
    $q = $db->prepare("SELECT discount_pct, tax_rate, discount_mode FROM acc_invoice WHERE invoice_id=?");
    $q->execute([$iid]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv) return ['net' => 0.0, 'tax' => 0.0, 'disc' => 0.0];
    $g = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM acc_invoice_item WHERE invoice_id=? AND src_type NOT IN ('DISC','PRP')");
    $g->execute([$iid]);
    $gross = (float)$g->fetchColumn();
    $pct = (float)($inv['discount_pct'] ?? 0);
    $inclMode = (($inv['discount_mode'] ?? 'net') === 'incl') && $pct > 0;
    $dq0 = $db->prepare("SELECT COALESCE(SUM(net_amount),0) FROM acc_prepay_deduct WHERE invoice_id=?");
    $dq0->execute([$iid]);
    $ded0 = (float)$dq0->fetchColumn();
    if ($inclMode) {
        // 含稅總額維持原金額：未稅＝原金額÷(1+稅率)，折扣＝原金額－未稅（客戶扣的%等於稅額，加稅後回到原金額）
        $base = $gross - $ded0;
        $disc = $base > 0 ? $base - round($base / (1 + (float)$inv['tax_rate'])) : 0.0;
    } else {
        $disc = acc_disc_amount($gross, $pct);
    }
    $db->prepare("DELETE FROM acc_invoice_item WHERE invoice_id=? AND src_type='DISC'")->execute([$iid]);
    if ($disc > 0) {
        $txt = acc_disc_pct_txt($pct) . '%折扣';
        $db->prepare("INSERT INTO acc_invoice_item (invoice_id, src_type, src_id, src_no, src_date, product_id, spec, qty, unit_price, amount)
                      VALUES (?,?,?,?,NULL,NULL,?,1,?,?)")
           ->execute([$iid, 'DISC', -$iid, '', $txt, -$disc, -$disc]);
    }
    // 扣除已開過發票的預收（方案 B：出貨發票只開差額），折扣之後再扣
    $dq = $db->prepare("SELECT COALESCE(SUM(net_amount),0) FROM acc_prepay_deduct WHERE invoice_id=?");
    $dq->execute([$iid]);
    $ded = (float)$dq->fetchColumn();
    $db->prepare("DELETE FROM acc_invoice_item WHERE invoice_id=? AND src_type='PRP'")->execute([$iid]);
    if ($ded > 0) {
        $db->prepare("INSERT INTO acc_invoice_item (invoice_id, src_type, src_id, src_no, src_date, product_id, spec, qty, unit_price, amount)
                      VALUES (?,?,?,?,NULL,NULL,?,1,?,?)")
           ->execute([$iid, 'PRP', -$iid, '', '扣除預收貨款', -$ded, -$ded]);
    }
    $net = round($gross - $disc - $ded);   // 未稅總額四捨五入（明細小計不捨入）
    $tax = $inclMode ? ($gross - $ded0 - $net) : round($net * (float)$inv['tax_rate']);   // incl：稅額＝原金額－未稅，保證含稅＝原金額
    $db->prepare("UPDATE acc_invoice SET sales_amount=?, tax_amount=?, total_amount=?, discount_amt=? WHERE invoice_id=?")
       ->execute([$net, $tax, $net + $tax, $disc, $iid]);
    return ['net' => $net, 'tax' => $tax, 'disc' => $disc];
}

/**
 * 出貨發票扣除預收（方案 B）：只扣「已開過預收發票（未作廢）」的訂單預收，未稅；
 * 同一訂單的預收可分多次出貨分次扣，已扣過的（發票未作廢）不重複扣。
 * @param array $items 這張發票的出貨／退貨明細（只看 IS 且金額為正）
 */
function acc_prepay_deduct_apply(PDO $db, int $invId, array $items): void
{
    $shipByIs = [];
    foreach ($items as $it) {
        if (($it['src_type'] ?? '') === 'IS' && (float)$it['amount'] > 0) $shipByIs[(int)$it['src_id']] = ($shipByIs[(int)$it['src_id']] ?? 0) + (float)$it['amount'];
    }
    if (!$shipByIs) return;
    $ids = array_keys($shipByIs); $ph = implode(',', array_fill(0, count($ids), '?'));
    $ord = [];
    $q = $db->prepare("SELECT IS_id, Order_id FROM is_list WHERE IS_id IN ($ph)"); $q->execute($ids);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if ((int)$r['Order_id'] > 0) $ord[(int)$r['IS_id']] = (int)$r['Order_id'];
    $miss = array_values(array_diff($ids, array_keys($ord)));
    if ($miss) {
        try {
            $p2 = implode(',', array_fill(0, count($miss), '?'));
            $q = $db->prepare("SELECT IS_id, Order_id FROM shipment_order_map WHERE IS_id IN ($p2) ORDER BY shipped_qty DESC"); $q->execute($miss);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($ord[(int)$r['IS_id']])) $ord[(int)$r['IS_id']] = (int)$r['Order_id'];
        } catch (Throwable $e) {}
    }
    $shipByOrder = [];
    foreach ($shipByIs as $isId => $amt) if (isset($ord[$isId])) $shipByOrder[$ord[$isId]] = ($shipByOrder[$ord[$isId]] ?? 0) + $amt;
    if (!$shipByOrder) return;
    $oids = array_keys($shipByOrder); $p3 = implode(',', array_fill(0, count($oids), '?'));
    $q = $db->prepare("SELECT vo.voucher_id, vo.order_id, vo.amount, inv.sales_amount, inv.total_amount
                       FROM acc_voucher_order vo
                       JOIN acc_voucher v ON v.voucher_id=vo.voucher_id AND v.status='open'
                       JOIN acc_invoice inv ON inv.status<>'void' AND inv.invoice_id IN " . acc_prepay_inv_ids_sql() . "
                       WHERE vo.order_id IN ($p3) ORDER BY vo.voucher_id");
    $q->execute($oids);
    $used = $db->prepare("SELECT COALESCE(SUM(d.net_amount),0) FROM acc_prepay_deduct d JOIN acc_invoice i ON i.invoice_id=d.invoice_id AND i.status<>'void'
                          WHERE d.voucher_id=? AND d.order_id=?");
    $ins = $db->prepare("INSERT INTO acc_prepay_deduct (invoice_id, voucher_id, order_id, net_amount) VALUES (?,?,?,?)");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $oid = (int)$r['order_id'];
        if (($shipByOrder[$oid] ?? 0) <= 0.004 || (float)$r['total_amount'] <= 0) continue;
        $net = round((float)$r['amount'] * (float)$r['sales_amount'] / (float)$r['total_amount'], 2);
        $used->execute([(int)$r['voucher_id'], $oid]);
        $remain = round($net - (float)$used->fetchColumn(), 2);
        $d = round(min($remain, $shipByOrder[$oid]), 2);
        if ($d <= 0.004) continue;
        $ins->execute([$invId, (int)$r['voucher_id'], $oid, $d]);
        $shipByOrder[$oid] -= $d;
    }
}

/** 「預收傳票 vo.voucher_id 對應的發票」子查詢：預收發票（PRE 明細）或預收貨款類無單據發票（MAN 明細經傳票明細連回） */
function acc_prepay_inv_ids_sql(): string
{
    return "(SELECT p1.invoice_id FROM acc_invoice_item p1 WHERE p1.src_type='PRE' AND p1.src_id=vo.voucher_id
             UNION SELECT p2.invoice_id FROM acc_invoice_item p2 JOIN acc_voucher_item vi2 ON vi2.src_type='MAN' AND vi2.src_id=p2.src_id
                    WHERE p2.src_type='MAN' AND vi2.voucher_id=vo.voucher_id)";
}

/**
 * 某客戶「已開預收發票、但還沒被出貨發票扣完」的預收餘額（未稅，逐 傳票×訂單）。
 * 自動沖用（acc_prepay_deduct_apply）只認出貨單有綁訂單的；沒綁訂單的出貨，靠這份清單提醒並讓人手動勾選扣除。
 */
function acc_prepay_open_list(PDO $db, string $customerName): array
{
    acc_ensure_schema($db);
    $q = $db->prepare("SELECT vo.voucher_id, vo.order_id, vo.order_no, vo.c_order, vo.part_no, vo.amount,
                              inv.invoice_id, inv.invoice_no, inv.invoice_date, inv.sales_amount, inv.total_amount,
                              v.voucher_no, v.voucher_date
                       FROM acc_voucher_order vo
                       JOIN acc_voucher v ON v.voucher_id=vo.voucher_id AND v.status='open'
                       JOIN acc_invoice inv ON inv.status<>'void' AND inv.customer_name=? AND inv.invoice_id IN " . acc_prepay_inv_ids_sql() . "
                       ORDER BY v.voucher_date, vo.voucher_id, vo.id");
    $q->execute([$customerName]);
    $used = $db->prepare("SELECT COALESCE(SUM(d.net_amount),0) FROM acc_prepay_deduct d JOIN acc_invoice i ON i.invoice_id=d.invoice_id AND i.status<>'void'
                          WHERE d.voucher_id=? AND d.order_id=?");
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((float)$r['total_amount'] <= 0) continue;
        $net = round((float)$r['amount'] * (float)$r['sales_amount'] / (float)$r['total_amount'], 2);
        $used->execute([(int)$r['voucher_id'], (int)$r['order_id']]);
        $remain = round($net - (float)$used->fetchColumn(), 2);
        if ($remain <= 0.004) continue;
        $out[] = ['voucher_id' => (int)$r['voucher_id'], 'order_id' => (int)$r['order_id'], 'order_no' => $r['order_no'],
                  'c_order' => $r['c_order'], 'part_no' => $r['part_no'], 'voucher_no' => $r['voucher_no'], 'voucher_date' => $r['voucher_date'],
                  'invoice_id' => (int)$r['invoice_id'], 'invoice_no' => $r['invoice_no'], 'invoice_date' => $r['invoice_date'],
                  'net' => $net, 'remain' => $remain];
    }
    // 無單據的預收貨款：傳票貸方有 2251000 預收貨款、但沒綁訂單（舊的無單據預收發票）。以 order_id=0 計，扣除時不歸屬任何訂單
    $q = $db->prepare("SELECT v.voucher_id, v.voucher_no, v.voucher_date,
                              (SELECT SUM(l.amount) FROM acc_voucher_line l WHERE l.voucher_id=v.voucher_id AND l.code=? AND l.side='C') pre_amt,
                              inv.invoice_id, inv.invoice_no, inv.invoice_date
                       FROM acc_voucher v
                       JOIN acc_invoice inv ON inv.status<>'void' AND inv.customer_name=? AND inv.invoice_id IN " . str_replace('vo.voucher_id', 'v.voucher_id', acc_prepay_inv_ids_sql()) . "
                       WHERE v.status='open' AND NOT EXISTS (SELECT 1 FROM acc_voucher_order o WHERE o.voucher_id=v.voucher_id)
                         AND EXISTS (SELECT 1 FROM acc_voucher_line l2 WHERE l2.voucher_id=v.voucher_id AND l2.code=? AND l2.side='C')
                       ORDER BY v.voucher_date, v.voucher_id");
    $q->execute(['2251000', $customerName, '2251000']);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $net = round((float)$r['pre_amt'], 2);
        $used->execute([(int)$r['voucher_id'], 0]);
        $remain = round($net - (float)$used->fetchColumn(), 2);
        if ($remain <= 0.004) continue;
        $out[] = ['voucher_id' => (int)$r['voucher_id'], 'order_id' => 0, 'order_no' => '（未綁訂單）', 'c_order' => '', 'part_no' => '',
                  'voucher_no' => $r['voucher_no'], 'voucher_date' => $r['voucher_date'],
                  'invoice_id' => (int)$r['invoice_id'], 'invoice_no' => $r['invoice_no'], 'invoice_date' => $r['invoice_date'],
                  'net' => $net, 'remain' => $remain];
    }
    return $out;
}

/** 扣除金額超過發票未稅額時，從最後一筆往前縮減（縮到 0 就刪掉），多出的預收仍留在餘額 */
function acc_prepay_trim(PDO $db, int $invId, float $excess): void
{
    $q = $db->prepare("SELECT id, net_amount FROM acc_prepay_deduct WHERE invoice_id=? ORDER BY id DESC");
    $q->execute([$invId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($excess <= 0.004) break;
        $cut = min((float)$r['net_amount'], $excess);
        $new = round((float)$r['net_amount'] - $cut, 2);
        if ($new <= 0.004) $db->prepare("DELETE FROM acc_prepay_deduct WHERE id=?")->execute([$r['id']]);
        else $db->prepare("UPDATE acc_prepay_deduct SET net_amount=? WHERE id=?")->execute([$new, $r['id']]);
        $excess -= $cut;
    }
}

/** 手動指定扣除的預收（$want＝[{voucher_id,order_id,amount}]）：以資料庫當下餘額為上限，不信前端金額 */
function acc_prepay_deduct_manual(PDO $db, int $invId, string $customerName, array $want): void
{
    if (!$want) return;
    $open = [];
    foreach (acc_prepay_open_list($db, $customerName) as $r) $open[$r['voucher_id'] . '-' . $r['order_id']] = $r['remain'];
    $ins = $db->prepare("INSERT INTO acc_prepay_deduct (invoice_id, voucher_id, order_id, net_amount) VALUES (?,?,?,?)");
    foreach ($want as $w) {
        $k = (int)($w['voucher_id'] ?? 0) . '-' . (int)($w['order_id'] ?? 0);
        if (!isset($open[$k])) continue;
        $amt = round(min((float)($w['amount'] ?? 0), $open[$k]), 2);
        if ($amt <= 0.004) continue;
        $ins->execute([$invId, (int)$w['voucher_id'], (int)$w['order_id'], $amt]);
        unset($open[$k]);
    }
}

/**
 * 預收傳票 → 預收發票草稿。金額＝傳票貸方 2251000（未稅）＋2281000（稅額），一張傳票一張發票；
 * 發票日期於匯出電子發票檔時另外指定，可與傳票日期不同。
 */
function acc_prepay_invoice_create(PDO $db, int $voucherId, string $userId): array
{
    acc_ensure_schema($db);
    try { acc_customer_by_name($db); } catch (Throwable $e) {}
    $q = $db->prepare("SELECT * FROM acc_voucher WHERE voucher_id=? AND status='open' AND kind='order' LIMIT 1");
    $q->execute([$voucherId]); $v = $q->fetch(PDO::FETCH_ASSOC);
    if (!$v) return ['success' => false, 'message' => '找不到有效的訂單預收傳票'];
    $q = $db->prepare("SELECT COALESCE(SUM(CASE WHEN code='2251000' THEN amount END),0) net, COALESCE(SUM(CASE WHEN code='2281000' THEN amount END),0) tax
                       FROM acc_voucher_line WHERE voucher_id=? AND side='C'");
    $q->execute([$voucherId]); $l = $q->fetch(PDO::FETCH_ASSOC);
    $net = (float)$l['net']; $tax = (float)$l['tax'];
    if ($net <= 0) return ['success' => false, 'message' => '傳票沒有貸方預收貨款（2251000）'];
    if ($tax <= 0) return ['success' => false, 'message' => '傳票沒有貸方銷項稅額（2281000），請先修改分錄為「借應收帳款、貸預收貨款＋銷項稅額」再開預收發票'];
    $q = $db->prepare("SELECT i.invoice_id, i.status FROM acc_invoice_item it JOIN acc_invoice i ON i.invoice_id=it.invoice_id
                       WHERE it.src_type='PRE' AND it.src_id=?");
    $q->execute([$voucherId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) {
        if ($x['status'] !== 'void') return ['success' => false, 'message' => '此傳票已開立預收發票（發票 #' . $x['invoice_id'] . '）'];
    }
    $q = $db->prepare("SELECT i.invoice_id FROM acc_invoice_item mi JOIN acc_voucher_item vi ON vi.src_type='MAN' AND vi.src_id=mi.src_id AND vi.voucher_id=?
                       JOIN acc_invoice i ON i.invoice_id=mi.invoice_id AND i.status<>'void' WHERE mi.src_type='MAN' LIMIT 1");
    $q->execute([$voucherId]);
    if ($x = $q->fetchColumn()) return ['success' => false, 'message' => '此傳票已對應預收貨款發票（發票 #' . $x . '）'];
    $c = acc_customer_of_name($db, (string)$v['party_name']) ?? [];
    $cid = trim((string)($v['party_id'] ?? '')) !== '' ? (string)$v['party_id'] : (string)($c['customer_id'] ?? '');
    $on = $db->prepare("SELECT order_no, c_order, part_no FROM acc_voucher_order WHERE voucher_id=? ORDER BY order_no"); $on->execute([$voucherId]);
    $ors = $on->fetchAll(PDO::FETCH_ASSOC);
    $uniq = function (string $k) use ($ors) { $o = []; foreach ($ors as $r) { $x = trim((string)$r[$k]); if ($x !== '') $o[$x] = 1; } return array_keys($o); };
    // 預設品名＝料號、商品備註＝首次交易 客戶訂單編號 訂金 ?%（都可在預覽人工修改）；數量固定 1、單價＝未稅金額
    $spec = mb_substr(implode('、', $uniq('part_no')) ?: '預收貨款', 0, 120);
    $note = mb_substr('首次交易 ' . implode('、', $uniq('c_order')) . ' 訂金 ?%', 0, 40);
    try {
        $db->beginTransaction();
        $db->prepare("DELETE it FROM acc_invoice_item it JOIN acc_invoice i ON i.invoice_id=it.invoice_id AND i.status='void' WHERE it.src_type='PRE' AND it.src_id=?")->execute([$voucherId]);
        $db->prepare("INSERT INTO acc_invoice (doc_type, customer_id, customer_name, customer_full, tax_id, billing_month, tax_type, tax_rate, sales_amount, tax_amount, total_amount, status, note, Created_By)
                      VALUES ('INVOICE',?,?,?,?,?,1,0.05,?,?,?,'draft',?,?)")
           ->execute([$cid, $v['party_name'], $c['customer_full'] ?? null, $c['tax_id'] ?? null, $v['billing_month'], $net, $tax, $net + $tax,
                      mb_substr('預收發票 傳票 ' . $v['voucher_no'], 0, 200), $userId]);
        $iid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO acc_invoice_item (invoice_id, src_type, src_id, src_no, src_date, product_id, spec, qty, unit_price, amount)
                      VALUES (?,?,?,?,?,NULL,?,1,?,?)")->execute([$iid, 'PRE', $voucherId, $note, $v['voucher_date'], $spec, $net, $net]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立預收發票失敗：' . $e->getMessage()];
    }
    $warn = trim((string)($c['tax_id'] ?? '')) === '' ? '（此客戶主檔沒有統一編號，匯出前請補齊）' : '';
    return ['success' => true, 'invoice_id' => $iid, 'billing_month' => (string)$v['billing_month'], 'net' => $net, 'tax' => $tax, 'total' => $net + $tax,
            'message' => '已建立預收發票草稿 #' . $iid . '，含稅 ' . number_format($net + $tax) . $warn . '。請到「發票開立」匯出電子發票檔，發票日期可與傳票日期不同'];
}

/** 預收發票明細人工修改：品名／數量／商品備註；單價＝未稅金額 ÷ 數量（金額固定不變） */
function acc_pre_item_edit(PDO $db, int $itemId, array $f): array
{
    $q = $db->prepare("SELECT it.*, i.status inv_status FROM acc_invoice_item it JOIN acc_invoice i ON i.invoice_id=it.invoice_id WHERE it.item_id=? AND it.src_type='PRE'");
    $q->execute([$itemId]); $it = $q->fetch(PDO::FETCH_ASSOC);
    if (!$it) return ['success' => false, 'message' => '找不到預收發票明細'];
    if (!in_array($it['inv_status'], ['draft', 'exported'], true)) return ['success' => false, 'message' => '此發票已開立或作廢，不可修改明細'];
    $spec = isset($f['spec']) ? trim((string)$f['spec']) : (string)$it['spec'];
    $note = isset($f['note']) ? trim((string)$f['note']) : (string)$it['src_no'];
    $qty  = isset($f['qty']) ? (int)$f['qty'] : (int)$it['qty'];
    if ($spec === '') return ['success' => false, 'message' => '品名不可空白'];
    if (mb_strlen($spec) > 120) return ['success' => false, 'message' => '品名最多 120 字'];
    if (mb_strlen($note) > 40) return ['success' => false, 'message' => '商品備註最多 40 字'];
    if ($qty < 1) return ['success' => false, 'message' => '數量須為 1 以上的整數'];
    $price = round((float)$it['amount'] / $qty, 4);
    $db->prepare("UPDATE acc_invoice_item SET spec=?, src_no=?, qty=?, unit_price=? WHERE item_id=?")->execute([$spec, $note, $qty, $price, $itemId]);
    return ['success' => true, 'item' => ['item_id' => $itemId, 'spec' => $spec, 'note' => $note, 'qty' => $qty, 'unit_price' => $price, 'amount' => (float)$it['amount']]];
}

/**
 * 無單據發票（src_type='MAN'）：沒有出貨／退貨單據也能開票（模具費、服務費…）。
 * 規則：必須填事由；開立發票號碼（回填）前一定要先有傳票（acc_manual_invoice_voucher_ok 檢查），傳票明細以 (MAN,-item_id) 連到發票。
 * @param array $items [{spec 品名, qty, unit_price(未稅), note 商品備註≤40}]
 */
function acc_manual_invoice_create(PDO $db, string $customer, string $bm, array $items, string $reason, string $userId, bool $prepay = false, array $orders = []): array
{
    acc_ensure_schema($db);
    try { acc_customer_by_name($db); } catch (Throwable $e) {}
    $customer = trim($customer); $reason = trim($reason);
    if ($customer === '') return ['success' => false, 'message' => '請選擇客戶'];
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) return ['success' => false, 'message' => '帳款月份格式錯誤'];
    if ($reason === '') return ['success' => false, 'message' => '請填寫無單據開立事由'];
    $c = acc_customer_of_name($db, $customer);
    if (!$c) return ['success' => false, 'message' => '客戶主檔找不到「' . $customer . '」'];
    $rows = []; $net = 0.0;
    foreach ($items as $i => $it) {
        $n = $i + 1;
        $spec = trim((string)($it['spec'] ?? '')); $qty = (float)($it['qty'] ?? 0); $price = (float)($it['unit_price'] ?? 0);
        if ($spec === '' && $price == 0) continue;   // 品名與單價都空＝沒用到的列（數量預設 1 不算）
        if ($spec === '') return ['success' => false, 'message' => "第 {$n} 列：品名不可空白"];
        if (mb_strlen($spec) > 120) return ['success' => false, 'message' => "第 {$n} 列：品名最多 120 字"];
        if (mb_strlen(trim((string)($it['note'] ?? ''))) > 40) return ['success' => false, 'message' => "第 {$n} 列：商品備註最多 40 字"];
        if (!($qty > 0)) return ['success' => false, 'message' => "第 {$n} 列：數量須大於 0"];
        if (!($price > 0)) return ['success' => false, 'message' => "第 {$n} 列：單價須大於 0"];
        $amt = round($qty * $price, 2);
        $rows[] = ['spec' => $spec, 'note' => trim((string)($it['note'] ?? '')), 'qty' => $qty, 'price' => $price, 'amt' => $amt];
        $net += $amt;
    }
    if (!$rows) return ['success' => false, 'message' => '請至少填一列明細'];
    $net = round($net); $rate = acc_tax_rate($db); $tax = round($net * $rate);
    // 預收貨款：必須綁定至少一張訂單（可多筆，各訂單含稅金額合計＝發票含稅金額），之後補傳票才知道這筆預收屬於哪些訂單／料號
    $ordRows = [];
    if ($prepay) {
        $oAmt = [];
        foreach ($orders as $o) { $oid = (int)($o['order_id'] ?? 0); if ($oid > 0) $oAmt[$oid] = round((float)($o['amount'] ?? 0), 2); }
        if (!$oAmt) return ['success' => false, 'message' => '預收貨款發票請至少綁定一張訂單'];
        $q = $db->prepare("SELECT Order_id, Order_oo, Client_name, Client_name_ID FROM order_track WHERE Order_id=?");
        $sum = 0.0;
        foreach ($oAmt as $oid => $amt) {
            $q->execute([$oid]); $o = $q->fetch(PDO::FETCH_ASSOC);
            if (!$o) return ['success' => false, 'message' => '訂單不存在（id ' . $oid . '）'];
            if (!($amt > 0)) return ['success' => false, 'message' => '訂單 ' . $o['Order_oo'] . ' 的預收金額須大於 0'];
            $okCust = (trim((string)$o['Client_name_ID']) !== '' && trim((string)$o['Client_name_ID']) === trim((string)($c['customer_id'] ?? '')))
                   || trim((string)$o['Client_name']) === $customer;
            if (!$okCust) return ['success' => false, 'message' => '訂單 ' . $o['Order_oo'] . ' 不是「' . $customer . '」的訂單'];
            $sum += $amt; $ordRows[] = [$oid, $amt];
        }
        if (abs($sum - ($net + $tax)) > 1) return ['success' => false, 'message' => '各訂單預收金額合計（' . number_format($sum, 2) . '）須等於發票含稅金額（' . number_format($net + $tax) . '）'];
    }
    try {
        $db->beginTransaction();
        $db->prepare("INSERT INTO acc_invoice (doc_type, customer_id, customer_name, customer_full, tax_id, billing_month, tax_type, tax_rate, sales_amount, tax_amount, total_amount, status, note, is_prepay, Created_By)
                      VALUES ('INVOICE',?,?,?,?,?,1,?,?,?,?,'draft',?,?,?)")
           ->execute([$c['customer_id'] ?? null, $customer, $c['customer_full'] ?? null, $c['tax_id'] ?? null, $bm, $rate, $net, $tax, $net + $tax,
                      mb_substr(($prepay ? '預收貨款：' : '無單據發票：') . $reason, 0, 200), $prepay ? 1 : 0, $userId]);
        $iid = (int)$db->lastInsertId();
        $insO = $db->prepare("INSERT INTO acc_invoice_order (invoice_id, order_id, amount) VALUES (?,?,?)");
        foreach ($ordRows as $or) $insO->execute([$iid, $or[0], $or[1]]);
        $ins = $db->prepare("INSERT INTO acc_invoice_item (invoice_id, src_type, src_id, src_no, src_date, product_id, spec, qty, unit_price, amount)
                             VALUES (?,?,?,?,CURDATE(),NULL,?,?,?,?)");
        $fix = $db->prepare("UPDATE acc_invoice_item SET src_id=? WHERE item_id=?");
        foreach ($rows as $r) {
            $ins->execute([$iid, 'MAN', 0, $r['note'], $r['spec'], $r['qty'], $r['price'], $r['amt']]);
            $fix->execute([-(int)$db->lastInsertId(), (int)$db->lastInsertId()]);   // src_id 取負的 item_id：與出貨／退貨來源 id 不會撞，傳票明細以此連回發票
        }
        $rc = acc_inv_recalc($db, $iid);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立無單據發票失敗：' . $e->getMessage()];
    }
    $warn = trim((string)($c['tax_id'] ?? '')) === '' ? '（此客戶主檔沒有統一編號，匯出前請補齊）' : '';
    return ['success' => true, 'invoice_id' => $iid, 'invoices' => [['invoice_id' => $iid]], 'net' => $rc['net'], 'tax' => $rc['tax'],
            'message' => '已建立' . ($prepay ? '預收貨款（無單據）' : '無單據') . '發票草稿 #' . $iid . '，含稅 ' . number_format($rc['net'] + $rc['tax']) . $warn . '。開立發票號碼前請先開立傳票'];
}

/** 無單據發票是否已有（未作廢）傳票；非無單據發票一律回 true */
function acc_manual_invoice_voucher_ok(PDO $db, int $invoiceId): bool
{
    $q = $db->prepare("SELECT COUNT(*) FROM acc_invoice_item WHERE invoice_id=? AND src_type='MAN'");
    $q->execute([$invoiceId]);
    if ((int)$q->fetchColumn() === 0) return true;
    try {
        $q = $db->prepare("SELECT COUNT(*) FROM acc_invoice_item xi
                           JOIN acc_voucher_item vi ON vi.src_type=xi.src_type AND vi.src_id=xi.src_id
                           JOIN acc_voucher av ON av.voucher_id=vi.voucher_id AND av.status<>'void'
                           WHERE xi.invoice_id=? AND xi.src_type='MAN'");
        $q->execute([$invoiceId]);
        return (int)$q->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

/**
 * 建立發票（狀態 draft）。預設一客戶一帳款月份一張；
 * 若 $splitBySrc 為 true 則每張來源出貨單各開一張（使用者可自選）。
 *
 * @param array $sel [{customer, billing_month, src:[{src_type,src_id}...]（可省略＝全取）}]
 */
function acc_create_invoices(PDO $db, array $sel, string $userId, bool $splitBySrc = false, string $discMode = 'net'): array
{
    $discMode = ($discMode === 'incl') ? 'incl' : 'net';
    acc_ensure_schema($db);
    $made = []; $errors = [];

    // 交易內不可觸發 DDL（會隱式 commit，之後 commit() 爆 "no active transaction"）：
    // 先把會補欄位／建表的函式在交易外跑一次（static 快取，交易內不會再執行）
    try {
        acc_customer_by_name($db);
        acc_settle_ex_map($db);
        acc_invoiced_src_map($db);
        acc_invoice_candidates($db, date('Y-m'));
    } catch (Throwable $e) { /* 暖機失敗不阻擋，交易內再報實際錯誤 */ }

    try {
        $db->beginTransaction();
        $insInv = $db->prepare(
            "INSERT INTO acc_invoice
             (doc_type, customer_id, customer_name, customer_full, tax_id, billing_month,
              tax_type, tax_rate, sales_amount, tax_amount, total_amount, status, Created_By)
             VALUES ('INVOICE',?,?,?,?,?,1,?,?,?,?,'draft',?)");
        $insItem = $db->prepare(
            "INSERT INTO acc_invoice_item
             (invoice_id, src_type, src_id, src_no, src_date, product_id, spec, qty, unit_price, amount)
             VALUES (?,?,?,?,?,?,?,?,?,?)");

        foreach ($sel as $s) {
            $bm   = trim((string)($s['billing_month'] ?? ''));
            $name = trim((string)($s['customer'] ?? ''));
            if ($name === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) { $errors[] = "資料不完整，略過"; continue; }

            // 一律以資料庫當下狀態重算可開立項目，不信前端傳來的金額
            $cand = acc_invoice_candidates($db, $bm, ['doc_no' => (string)($s['doc_no'] ?? '')]);
            $grp  = null;
            $allItems = [];
            foreach ($cand['groups'] as $g) if ($g['customer'] === $name) {
                if (!$grp) $grp = $g;
                foreach ($g['items'] as $it) $allItems[] = $it;   // 分次鎖帳會拆成好幾列，憑證要合起來才選得到任一次
            }
            if (!$grp) { $errors[] = "{$name} {$bm}：已無可開立的憑證"; continue; }

            // 若前端指定了憑證子集，就只取那些
            if (!empty($s['src']) && is_array($s['src'])) {
                $grp['items'] = $allItems;
                $want = [];
                foreach ($s['src'] as $x) $want[$x['src_type'] . '-' . (int)$x['src_id']] = 1;
                $grp['items'] = array_values(array_filter($grp['items'],
                    fn($it) => isset($want[$it['src_type'] . '-' . $it['src_id']])));
            }
            if (!$grp['items']) { $errors[] = "{$name} {$bm}：沒有選到憑證"; continue; }
            if ($grp['inv_ready'] !== 'ok') {
                $errors[] = $grp['inv_ready'] === 'no_lock'
                    ? "{$name} {$bm}：對帳單尚未確認鎖帳，請先到對帳作業完成對帳並鎖帳後再開發票"
                    : "{$name}：發票資料不完整（" . $grp['inv_ready'] . "），無法開立";
                continue;
            }

            if ($splitBySrc) {
                $batches = array_map(fn($it) => [$it], $grp['items']);
            } elseif (!empty((acc_customer_of_name($db, $name) ?? [])['einv_split_part'])) {
                // 客戶主檔勾了「每種料號一張發票」：依料號分組（有料號主檔 id 用 id，否則用品名規格）
                $byPart = [];
                foreach ($grp['items'] as $it) {
                    $pk = !empty($it['product_id']) ? 'p' . $it['product_id'] : 's' . trim((string)($it['spec'] ?? ''));
                    $byPart[$pk][] = $it;
                }
                $batches = array_values($byPart);
            } else {
                $batches = [$grp['items']];
            }
            $manualDone = false;
            foreach ($batches as $items) {
                $net = 0.0;
                foreach ($items as $it) $net += $it['amount'];
                if ($net <= 0) { $errors[] = "{$name} {$bm}：金額為 " . round($net) . "，不開立發票（請用折讓單處理）"; continue; }
                $tax = round($net * $cand['tax_rate']);

                $insInv->execute([$grp['customer_id'], $name, $grp['customer_full'], $grp['tax_id'],
                                  $bm, $cand['tax_rate'], $net, $tax, $net + $tax, $userId]);
                $invId = (int)$db->lastInsertId();
                foreach ($items as $it) {
                    $insItem->execute([$invId, $it['src_type'], $it['src_id'], $it['src_no'],
                                       $it['src_date'], $it['product_id'], $it['spec'],
                                       $it['qty'], $it['unit_price'], $it['amount']]);
                }
                // 客戶接受扣%且主檔有設定折扣百分比：自動加一筆「?%折扣」（數量1、金額為負），未稅改為折扣後金額
                $dpct = acc_disc_pct_of(acc_customer_of_name($db, $name));
                if ($dpct > 0) $db->prepare("UPDATE acc_invoice SET discount_pct=?, discount_mode=? WHERE invoice_id=?")->execute([$dpct, $discMode, $invId]);
                acc_prepay_deduct_apply($db, $invId, $items);
                if (!$manualDone && !empty($s['prepay']) && is_array($s['prepay'])) {   // 手動勾選要扣的預收（只掛在這一組的第一張）
                    acc_prepay_deduct_manual($db, $invId, $name, $s['prepay']);
                    $manualDone = true;
                }
                $rc = acc_inv_recalc($db, $invId);
                if ($rc['net'] < -0.004) {   // 扣除金額超過這張發票的未稅額：多出的部分不扣，留在預收餘額
                    acc_prepay_trim($db, $invId, -$rc['net']);
                    $rc = acc_inv_recalc($db, $invId);
                }
                $isOffset = false;
                $dq = $db->prepare("SELECT COALESCE(SUM(net_amount),0) FROM acc_prepay_deduct WHERE invoice_id=?"); $dq->execute([$invId]);
                if ((float)$dq->fetchColumn() > 0.004 && $rc['net'] <= 0.004) {   // 預收已全額涵蓋：不需要再開發票（預收已開過發票），改記為「預收沖銷」
                    $nq = $db->prepare("SELECT GROUP_CONCAT(DISTINCT i2.invoice_no SEPARATOR '、') FROM acc_prepay_deduct d
                                        JOIN acc_invoice_item p ON ((p.src_type='PRE' AND p.src_id=d.voucher_id)
                                             OR (p.src_type='MAN' AND EXISTS (SELECT 1 FROM acc_voucher_item vi WHERE vi.voucher_id=d.voucher_id AND vi.src_type='MAN' AND vi.src_id=p.src_id)))
                                        JOIN acc_invoice i2 ON i2.invoice_id=p.invoice_id AND i2.status<>'void' AND i2.invoice_id<>d.invoice_id
                                        WHERE d.invoice_id=?");
                    $nq->execute([$invId]); $preNos = (string)$nq->fetchColumn();
                    $db->prepare("UPDATE acc_invoice SET status='offset', sales_amount=0, tax_amount=0, total_amount=0, note=? WHERE invoice_id=?")
                       ->execute([mb_substr('全額以預收貨款沖銷，免開發票（沖預收發票 ' . ($preNos !== '' ? $preNos : '—') . '）', 0, 200), $invId]);
                    $isOffset = true;
                }
                $made[] = ['offset' => $isOffset,'invoice_id' => $invId, 'customer' => $name, 'billing_month' => $bm,
                           'net' => $rc['net'], 'tax' => $rc['tax'], 'total' => $rc['net'] + $rc['tax'],
                           'item_cnt' => count($items), 'discount_pct' => $dpct, 'discount_amt' => $rc['disc']];
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立發票失敗：' . $e->getMessage()];
    }

    $t = 0.0; $off = 0;
    foreach ($made as $m) { $t += $m['total']; if (!empty($m['offset'])) $off++; }
    $real = count($made) - $off;
    return ['success' => true, 'created' => $real, 'offset_cnt' => $off, 'invoices' => $made, 'errors' => $errors,
            'message' => ($real > 0 ? '已建立 ' . $real . ' 張發票，含稅合計 ' . number_format($t) : '')
                         . ($off > 0 ? ($real > 0 ? '；' : '') . $off . ' 筆已全額以預收貨款沖銷，免開發票（可在「發票管理」狀態「預收沖銷」查詢）' : '')];
}

/** 發票清單 */
function acc_invoice_list(PDO $db, array $f): array
{
    acc_ensure_schema($db);
    require_once __DIR__ . '/acc_invoice_attach_lib.php';
    acc_inv_att_ensure($db);
    $where = []; $params = [];

    $bmFrom = trim((string)($f['bm_from'] ?? ''));
    $bmTo   = trim((string)($f['bm_to'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}$/', $bmFrom)) { $where[] = "i.billing_month >= ?"; $params[] = $bmFrom; }
    if (preg_match('/^\d{4}-\d{2}$/', $bmTo))   { $where[] = "i.billing_month <= ?"; $params[] = $bmTo; }

    $status = trim((string)($f['status'] ?? ''));
    if ($status !== '' && $status !== 'all') { $where[] = "i.status = ?"; $params[] = $status; }
    $docType = trim((string)($f['doc_type'] ?? ''));
    if ($docType !== '' && $docType !== 'all') { $where[] = "i.doc_type = ?"; $params[] = $docType; }

    // 金額範圍（未稅 sales_amount／含稅 total_amount）
    $amtCol = (($f['amt_type'] ?? '') === 'total') ? 'i.total_amount' : 'i.sales_amount';
    if (isset($f['amt_min']) && $f['amt_min'] !== '' && is_numeric($f['amt_min'])) { $where[] = "$amtCol >= ?"; $params[] = (float)$f['amt_min']; }
    if (isset($f['amt_max']) && $f['amt_max'] !== '' && is_numeric($f['amt_max'])) { $where[] = "$amtCol <= ?"; $params[] = (float)$f['amt_max']; }

    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $where[] = "(i.customer_name LIKE ? OR i.customer_full LIKE ? OR i.invoice_no LIKE ?
                     OR i.tax_id LIKE ? OR i.customer_id LIKE ?)";
        for ($k = 0; $k < 5; $k++) $params[] = '%' . $kw . '%';
    }
    $ws = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $sql = "SELECT i.*,
                   (SELECT COUNT(*) FROM acc_invoice_item x WHERE x.invoice_id = i.invoice_id) AS item_cnt,
                   (SELECT COUNT(*) FROM acc_invoice_attach iat WHERE iat.invoice_id = i.invoice_id) AS attach_cnt,
                   (SELECT COUNT(*) FROM acc_invoice_item mi WHERE mi.invoice_id = i.invoice_id AND mi.src_type = 'MAN') AS man_cnt,
                   COALESCE(
                     (SELECT MAX(vi.voucher_id) FROM acc_invoice_item xi
                        JOIN acc_voucher_item vi ON vi.src_type = xi.src_type AND vi.src_id = xi.src_id
                        JOIN acc_voucher av ON av.voucher_id = vi.voucher_id AND av.status <> 'void'
                       WHERE xi.invoice_id = i.invoice_id),
                     -- 預收發票：由預收傳票開出（明細 src_type='PRE'、src_id＝傳票編號），也算已有傳票
                     (SELECT MAX(av2.voucher_id) FROM acc_invoice_item pi
                        JOIN acc_voucher av2 ON av2.voucher_id = pi.src_id AND av2.status <> 'void'
                       WHERE pi.invoice_id = i.invoice_id AND pi.src_type = 'PRE')
                   ) AS vch_id,
                   COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a
                             WHERE a.invoice_id = i.invoice_id), 0) AS paid_amt
            FROM acc_invoice i
            $ws
            ORDER BY (i.status IN ('draft','exported') AND (i.invoice_no IS NULL OR i.invoice_no='')) DESC,
                     i.invoice_date DESC, i.invoice_id DESC";
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $today = new DateTime(date('Y-m-d'));
    foreach ($rows as &$r) {
        $r['sales_amount'] = (float)$r['sales_amount'];
        $r['tax_amount']   = (float)$r['tax_amount'];
        $r['total_amount'] = (float)$r['total_amount'];
        $r['paid_amt']     = (float)$r['paid_amt'];
        $r['open_amt']     = round($r['total_amount'] - $r['paid_amt'], 2);
        $r['item_cnt']     = (int)$r['item_cnt'];
        // 帳齡：以發票日起算；未開立者不算帳齡
        $r['age_days'] = null;
        if (!empty($r['invoice_date']) && $r['status'] === 'issued' && $r['open_amt'] > 0.005) {
            $r['age_days'] = (int)$today->diff(new DateTime($r['invoice_date']))->days;
        }
        $r['age_bucket'] = ($r['age_days'] === null) ? ''
            : ($r['age_days'] <= 30 ? '0-30' : ($r['age_days'] <= 60 ? '31-60'
              : ($r['age_days'] <= 90 ? '61-90' : '90+')));
    }
    unset($r);

    if (!empty($f['only_open'])) {
        $rows = array_values(array_filter($rows, fn($r) => $r['open_amt'] > 0.005 && $r['status'] === 'issued'));
    }

    $summary = ['count' => count($rows), 'total_amt' => 0.0, 'paid_amt' => 0.0, 'open_amt' => 0.0,
                'draft' => 0, 'exported' => 0, 'issued' => 0, 'void' => 0, 'offset' => 0,
                'age' => ['0-30' => 0.0, '31-60' => 0.0, '61-90' => 0.0, '90+' => 0.0]];
    foreach ($rows as $r) {
        if ($r['status'] === 'void') { $summary['void']++; continue; }
        $sign = ($r['doc_type'] === 'ALLOWANCE') ? -1 : 1;
        $summary['total_amt'] += $r['total_amount'] * $sign;
        $summary['paid_amt']  += $r['paid_amt'];
        $summary['open_amt']  += $r['open_amt'] * $sign;
        if (isset($summary[$r['status']])) $summary[$r['status']]++;
        if ($r['age_bucket'] !== '') $summary['age'][$r['age_bucket']] += $r['open_amt'];
    }

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage === 0) return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0, 'summary' => $summary];
    if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
    $page = max(1, (int)($f['page'] ?? 1));

    return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => $total, 'page' => $page, 'per_page' => $perPage, 'summary' => $summary];
}

/**
 * 發票的預收沖銷明細：
 *  uses    ＝這張若是預收發票，被哪些發票沖掉多少（含「預收沖銷」單），及預收總額／已沖／餘額
 *  deducts ＝這張若有「扣除預收貨款」，沖的是哪幾筆預收（預收發票號碼、傳票、訂單、金額）
 */
function acc_invoice_prepay_detail(PDO $db, int $invoiceId): array
{
    $out = ['uses' => [], 'deducts' => [], 'prepay_total' => 0.0, 'prepay_used' => 0.0];
    try {
        $q = $db->prepare("SELECT src_id v FROM acc_invoice_item WHERE invoice_id=? AND src_type='PRE'
                           UNION SELECT vi.voucher_id FROM acc_invoice_item m
                                 JOIN acc_voucher_item vi ON vi.src_type='MAN' AND vi.src_id=m.src_id
                                 JOIN acc_voucher v ON v.voucher_id=vi.voucher_id AND v.status='open' AND v.kind IN ('order','free')
                                 WHERE m.invoice_id=? AND m.src_type='MAN'");
        $q->execute([$invoiceId, $invoiceId]);
        $vids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if ($vids) {
            $in = implode(',', $vids);
            $t = $db->query("SELECT COALESCE(SUM(amount),0) FROM acc_voucher_line WHERE voucher_id IN ($in) AND code='2251000' AND side='C'")->fetchColumn();
            $out['prepay_total'] = round((float)$t, 2);
            $u = $db->query("SELECT d.net_amount, d.order_id, i.invoice_id, i.invoice_no, i.invoice_date, i.status, i.billing_month, i.customer_name,
                                    (SELECT ot.Order_oo FROM order_track ot WHERE ot.Order_id=d.order_id) order_no
                             FROM acc_prepay_deduct d JOIN acc_invoice i ON i.invoice_id=d.invoice_id AND i.status<>'void'
                             WHERE d.voucher_id IN ($in) ORDER BY d.id");
            $out['uses'] = $u->fetchAll(PDO::FETCH_ASSOC);
            $it = $db->prepare("SELECT src_type, src_no, src_date, product_id, spec, qty, unit_price, amount FROM acc_invoice_item
                                WHERE invoice_id=? AND src_type NOT IN ('DISC','PRP') ORDER BY src_date, item_id");
            foreach ($out['uses'] as &$ur) { $it->execute([(int)$ur['invoice_id']]); $ur['items'] = $it->fetchAll(PDO::FETCH_ASSOC); }
            unset($ur);
            foreach ($out['uses'] as $r) $out['prepay_used'] += (float)$r['net_amount'];
            $out['prepay_used'] = round($out['prepay_used'], 2);
        }
        $d = $db->prepare("SELECT d.net_amount, d.order_id, v.voucher_no,
                                  (SELECT ot.Order_oo FROM order_track ot WHERE ot.Order_id=d.order_id) order_no,
                                  (SELECT GROUP_CONCAT(DISTINCT i2.invoice_no SEPARATOR '、') FROM acc_invoice_item p
                                     JOIN acc_invoice i2 ON i2.invoice_id=p.invoice_id AND i2.status<>'void' AND i2.invoice_id<>d.invoice_id
                                    WHERE (p.src_type='PRE' AND p.src_id=d.voucher_id)
                                       OR (p.src_type='MAN' AND EXISTS (SELECT 1 FROM acc_voucher_item vi WHERE vi.voucher_id=d.voucher_id AND vi.src_type='MAN' AND vi.src_id=p.src_id))) pre_invoice_no
                           FROM acc_prepay_deduct d LEFT JOIN acc_voucher v ON v.voucher_id=d.voucher_id
                           WHERE d.invoice_id=? ORDER BY d.id");
        $d->execute([$invoiceId]);
        $out['deducts'] = $d->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { /* 明細輔助資訊失敗不影響發票明細顯示 */ }
    return $out;
}

/** 發票明細 */
function acc_invoice_items(PDO $db, int $invoiceId): array
{
    $st = $db->prepare("SELECT * FROM acc_invoice_item WHERE invoice_id = ? ORDER BY (src_type IN ('DISC','PRP')), src_date, item_id");
    $st->execute([$invoiceId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 標記為已轉出（給外部平台開立），回傳批次編號 */
function acc_invoice_mark_exported(PDO $db, array $ids, string $userId): array
{
    $ids = array_values(array_unique(array_map('intval', array_filter($ids))));
    if (!$ids) return ['success' => false, 'message' => '沒有選取發票'];
    $batch = 'EXP' . date('YmdHis');
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $db->beginTransaction();
        $st = $db->prepare("UPDATE acc_invoice
                            SET status='exported', export_batch=?, exported_at=NOW(),
                                Modified_By=?, Modified_At=NOW()
                            WHERE invoice_id IN ($ph) AND status='draft'");
        $st->execute(array_merge([$batch, $userId], $ids));
        $n = $st->rowCount();
        $db->commit();
        return ['success' => true, 'batch' => $batch, 'updated' => $n,
                'message' => "已標記 {$n} 張為待開立（批次 {$batch}）"];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '標記失敗：' . $e->getMessage()];
    }
}

/**
 * 發票實際開立後，若「開立日期的日曆月（不看結帳日）」早於目前記的帳款月份
 * （例：10/24 就開了票，卻因為單據落在 10/26 之後被記成 11 月），改以開立日期認定，
 * 發票與同客戶同月份的底稿一併移過去。尚未開立的發票不動（仍依原本做帳規則）。
 * 早於或晚於都以開立日期的月份為準；目標月份已有底稿時底稿不搬，避免撞鍵。
 */
function acc_invoice_align_bm_by_date(PDO $db, int $invoiceId, string $invDate): void
{
    try {
        $st = $db->prepare("SELECT customer_name, billing_month FROM acc_invoice WHERE invoice_id=?");
        $st->execute([$invoiceId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) return;
        $name = trim((string)$inv['customer_name']); $old = (string)$inv['billing_month'];
        $new = substr($invDate, 0, 7);   // 發票月份＝開立日期的日曆月（10/1~10/31 都是 10 月帳），不看客戶結帳日
        if (!preg_match('/^\d{4}-\d{2}$/', $new) || $new === $old) return;
        $db->prepare("UPDATE acc_invoice SET billing_month=? WHERE invoice_id=?")->execute([$new, $invoiceId]);
        $ex = $db->prepare("SELECT COUNT(*) FROM acc_recon_sheet WHERE side='ar' AND party_id=? AND billing_month=?");
        $ex->execute([$name, $new]);
        if ((int)$ex->fetchColumn() === 0) {
            $db->prepare("UPDATE acc_recon_sheet SET billing_month=? WHERE side='ar' AND party_id=? AND billing_month=?")
               ->execute([$new, $name, $old]);
        }
    } catch (Throwable $e) { error_log('acc_invoice_align_bm_by_date: ' . $e->getMessage()); }
}

/**
 * 回填實際開立的發票號碼與日期（手動逐張或 CSV 批次共用同一支）。
 * @param array $pairs [{invoice_id 或 match_key, invoice_no, invoice_date}]
 */
function acc_invoice_backfill(PDO $db, array $pairs, string $userId): array
{
    $ok = 0; $skip = 0; $errors = []; $noVch = [];
    try {
        $db->beginTransaction();
        $up = $db->prepare("UPDATE acc_invoice
                            SET invoice_no=?, invoice_date=?, status='issued',
                                Modified_By=?, Modified_At=NOW()
                            WHERE invoice_id=? AND status IN ('draft','exported')");
        foreach ($pairs as $p) {
            $id = (int)($p['invoice_id'] ?? 0);
            $no = strtoupper(trim((string)($p['invoice_no'] ?? '')));
            $dt = trim((string)($p['invoice_date'] ?? ''));
            if ($id <= 0 || $no === '') { $skip++; continue; }
            // 台灣電子發票號碼格式：2 英文字母 + 8 數字
            if (!preg_match('/^[A-Z]{2}\d{8}$/', $no)) {
                $errors[] = "發票號碼 {$no} 格式不正確（應為 2 個英文字母＋8 位數字），已略過";
                $skip++; continue;
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) {
                $errors[] = "發票 {$no} 的開立日期格式不正確，已略過";
                $skip++; continue;
            }
            try {
                $up->execute([$no, $dt, $userId, $id]);
                if ($up->rowCount() > 0) {
                    $ok++;
                    acc_invoice_align_bm_by_date($db, $id, $dt);
                    if (!acc_manual_invoice_voucher_ok($db, $id)) $noVch[] = $no;   // 無單據發票沒有傳票：不阻擋，只提醒補傳票
                } else $skip++;
            } catch (PDOException $e) {
                // uq_inv_no 撞號
                $errors[] = "發票號碼 {$no} 已存在於系統，已略過";
                $skip++;
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '回填失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'applied' => $ok, 'skipped' => $skip, 'errors' => $errors,
            'message' => "已回填 {$ok} 張發票號碼" . ($skip ? "，略過 {$skip} 張" : '')
                . ($noVch ? '。提醒：無單據發票 ' . implode('、', $noVch) . ' 還沒有傳票，請到發票管理按紅色「補傳票」' : '')];
}

/** 已開立但尚未開傳票的發票：更正發票號碼（不必作廢重開） */
function acc_invoice_change_no(PDO $db, int $invoiceId, string $newNo, string $userId, string $newDate = ''): array
{
    $no = strtoupper(trim($newNo));
    if (!preg_match('/^[A-Z]{2}\d{8}$/', $no)) return ['success' => false, 'message' => '發票號碼格式不正確（應為 2 個英文字母＋8 位數字）'];
    $newDate = trim($newDate);
    if ($newDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate)) return ['success' => false, 'message' => '開立日期格式不正確'];
    $st = $db->prepare("SELECT invoice_no, status, doc_type, DATE_FORMAT(invoice_date,'%Y-%m-%d') AS invoice_date FROM acc_invoice WHERE invoice_id=?");
    $st->execute([$invoiceId]);
    $iv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$iv) return ['success' => false, 'message' => '找不到發票'];
    if ($iv['status'] !== 'issued' || $iv['doc_type'] === 'ALLOWANCE') return ['success' => false, 'message' => '只有已開立的發票可更正號碼'];
    if ($newDate === '') $newDate = (string)$iv['invoice_date'];
    if ($iv['invoice_no'] === $no && (string)$iv['invoice_date'] === $newDate) return ['success' => false, 'message' => '號碼與日期都與原本相同'];
    // 傳票以 invoice_id 連動（傳票明細→發票明細→發票），發票號碼是即時 JOIN 出來的，所以已開傳票也可更正號碼／日期；
    // 唯一會存成文字的是傳票分錄摘要「發票 XXXX」，下面一併換成新號碼。
    $v = $db->prepare("SELECT av.voucher_id FROM acc_invoice_item xi
                         JOIN acc_voucher_item vi ON vi.src_type = xi.src_type AND vi.src_id = xi.src_id
                         JOIN acc_voucher av ON av.voucher_id = vi.voucher_id AND av.status <> 'void'
                        WHERE xi.invoice_id = ?
                       UNION
                       SELECT av2.voucher_id FROM acc_invoice_item pi
                         JOIN acc_voucher av2 ON av2.voucher_id = pi.src_id AND av2.status <> 'void'
                        WHERE pi.invoice_id = ? AND pi.src_type = 'PRE'");
    $v->execute([$invoiceId, $invoiceId]);
    $vchIds = array_map('intval', $v->fetchAll(PDO::FETCH_COLUMN));
    try {
        $db->prepare("UPDATE acc_invoice SET invoice_no=?, invoice_date=?, Modified_By=?, Modified_At=NOW() WHERE invoice_id=? AND status='issued'")
           ->execute([$no, $newDate, $userId, $invoiceId]);
        if ((string)$iv['invoice_date'] !== $newDate) acc_invoice_align_bm_by_date($db, $invoiceId, $newDate);
        if ($vchIds && (string)$iv['invoice_no'] !== '' && (string)$iv['invoice_no'] !== $no) {
            $in = implode(',', $vchIds);
            $db->prepare("UPDATE acc_voucher_line SET memo = REPLACE(memo, ?, ?) WHERE voucher_id IN ($in) AND memo LIKE ?")
               ->execute([(string)$iv['invoice_no'], $no, '%' . $iv['invoice_no'] . '%']);
        }
    } catch (PDOException $e) {
        return ['success' => false, 'message' => "發票號碼 {$no} 已存在於系統"];
    }
    return ['success' => true, 'old_no' => (string)$iv['invoice_no'], 'new_no' => $no,
            'old_date' => (string)$iv['invoice_date'], 'new_date' => $newDate,
            'message' => "已更正：號碼 {$iv['invoice_no']} → {$no}，開立日期 {$iv['invoice_date']} → {$newDate}"];
}

/** 作廢發票（憑證會釋放回待開立清單；已沖帳者不可作廢） */
function acc_invoice_void(PDO $db, int $invoiceId, string $reason, string $userId): array
{
    if ($invoiceId <= 0) return ['success' => false, 'message' => '缺少發票'];
    $paid = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM acc_receipt_alloc
                               WHERE invoice_id = " . (int)$invoiceId)->fetchColumn();
    if ($paid > 0.005) {
        return ['success' => false, 'message' => '此發票已有收款沖帳紀錄（' . number_format($paid)
                . ' 元），請先取消沖帳再作廢'];
    }
    try {
        $db->beginTransaction();
        $st = $db->prepare("UPDATE acc_invoice SET status='void', void_reason=?,
                            Modified_By=?, Modified_At=NOW()
                            WHERE invoice_id=? AND status<>'void'");
        $st->execute([mb_substr($reason, 0, 200), $userId, $invoiceId]);
        $n = $st->rowCount();
        if ($n) $db->prepare("UPDATE acc_invoice_item SET live_key=NULL WHERE invoice_id=?")->execute([$invoiceId]);   // 釋放來源憑證，可重新開立
        $db->commit();
        return ['success' => true, 'updated' => $n,
                'message' => $n ? '已作廢，該發票的出貨憑證已釋放回待開立清單' : '此發票已是作廢狀態'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '作廢失敗：' . $e->getMessage()];
    }
}

/**
 * 發票拆併重開（一個動作、同一交易）：把一或多張同客戶同帳款月份的發票作廢，明細依 $groups 重新分成新的發票草稿。
 * 合併＝選多張、分成 1 組；拆分＝選 1 張、分成多組。$groups 是「明細 item_id 的陣列」的陣列，必須恰好涵蓋原發票全部出貨／退貨明細一次，
 * 金額不會多也不會少（折扣、預收扣除依新發票重算）。已有收款沖帳、預收／無單據發票不支援。
 * 傳票以出貨憑證為依據，內容不變，不需要重開；只有稅額因各張四捨五入可能差幾元，回傳 tax_diff 供對傳票。
 */
function acc_invoice_regroup(PDO $db, array $invoiceIds, array $groups, string $reason, string $userId, bool $keep = false): array
{
    acc_ensure_schema($db);
    if ($keep && count(array_unique(array_map('intval', $invoiceIds))) !== 1)
        return ['success' => false, 'message' => '「保留原發票」只能對單一張發票拆分'];
    $invoiceIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds))));
    if (!$invoiceIds) return ['success' => false, 'message' => '請先選擇要拆併的發票'];
    if (trim($reason) === '') return ['success' => false, 'message' => '請填寫拆併原因（會記錄在作廢的原發票上）'];
    $ph = implode(',', array_fill(0, count($invoiceIds), '?'));
    $q = $db->prepare("SELECT * FROM acc_invoice WHERE invoice_id IN ($ph)");
    $q->execute($invoiceIds);
    $invs = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($invs) !== count($invoiceIds)) return ['success' => false, 'message' => '找不到部分發票'];
    $first = $invs[0]; $oldTax = 0.0; $oldNos = [];
    foreach ($invs as $v) {
        $tag = $v['invoice_no'] ?: '#' . $v['invoice_id'];
        if ($v['doc_type'] !== 'INVOICE') return ['success' => false, 'message' => "{$tag} 是折讓單，不能拆併"];
        if ($v['status'] === 'void') return ['success' => false, 'message' => "{$tag} 已作廢"];
        if ($v['customer_name'] !== $first['customer_name'] || $v['billing_month'] !== $first['billing_month'])
            return ['success' => false, 'message' => '拆併只能在同一客戶、同一帳款月份的發票之間進行'];
        $p = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM acc_receipt_alloc WHERE invoice_id=?"); $p->execute([$v['invoice_id']]);
        if ((float)$p->fetchColumn() > 0.005) return ['success' => false, 'message' => "{$tag} 已有收款沖帳，請先取消沖帳再拆併"];
        $oldTax += (float)$v['tax_amount']; $oldNos[] = $tag;
    }
    $it = $db->prepare("SELECT * FROM acc_invoice_item WHERE invoice_id IN ($ph) ORDER BY item_id");
    $it->execute($invoiceIds);
    $real = [];
    foreach ($it->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array($r['src_type'], ['DISC', 'PRP'], true)) continue;   // 折扣／預收扣除是依發票重算的，不屬於可分配的明細
        if (!in_array($r['src_type'], ['IS', 'IR'], true)) return ['success' => false, 'message' => '含預收或無單據明細的發票不支援拆併'];
        $real[(int)$r['item_id']] = $r;
    }
    $seen = [];
    foreach ($groups as $g) foreach ((array)$g as $iid) {
        $iid = (int)$iid;
        if (!isset($real[$iid])) return ['success' => false, 'message' => '分組中含有不屬於這些發票的明細'];
        if (isset($seen[$iid])) return ['success' => false, 'message' => '同一筆明細被分到兩張發票'];
        $seen[$iid] = 1;
    }
    if (count($seen) !== count($real)) return ['success' => false, 'message' => '有 ' . (count($real) - count($seen)) . ' 筆明細沒有分到任何發票（必須全部分配，金額才不會對掉）'];
    $groups = array_values(array_filter($groups, fn($g) => !empty($g)));
    if (!$groups) return ['success' => false, 'message' => '沒有任何分組'];
    if (count($groups) === count($invs) && count($groups) === 1 && count($real) === count($groups[0]) && count($invs) === 1)
        return ['success' => false, 'message' => '分組結果與原發票相同，不需要拆併'];
    foreach ($groups as $g) {
        $sum = 0.0; foreach ($g as $iid) $sum += (float)$real[(int)$iid]['amount'];
        if ($sum <= 0) return ['success' => false, 'message' => '有一組金額合計不是正數（' . round($sum) . '），退貨明細不可單獨開成發票，請與出貨明細放在同一組'];
    }
    if ($keep && count($groups) < 2) return ['success' => false, 'message' => '至少要分成 2 組才需要拆分（第 1 組留在原發票）'];
    try {
        $db->beginTransaction();
        $made = []; $newTax = 0.0;
        $mark = '拆併自 ' . implode('、', $oldNos);
        if ($keep) {
            // 保留原發票：第 1 組留在原發票，其餘組搬到新草稿；憑證（live_key）不釋放、不作廢
            $oid = (int)$first['invoice_id'];
            $keepIds = array_flip(array_map('intval', $groups[0]));
            $mvIt = $db->prepare("UPDATE acc_invoice_item SET invoice_id=? WHERE item_id=? AND invoice_id=?");
            $insInv = $db->prepare("INSERT INTO acc_invoice
                (doc_type, customer_id, customer_name, customer_full, tax_id, billing_month, tax_type, tax_rate,
                 sales_amount, tax_amount, total_amount, status, discount_pct, note, Created_By)
                VALUES ('INVOICE',?,?,?,?,?,?,?,0,0,0,'draft',?,?,?)");
            $db->prepare("DELETE FROM acc_prepay_deduct WHERE invoice_id=?")->execute([$oid]);
            $nm = '由 ' . $oldNos[0] . ' 拆出';
            foreach (array_slice($groups, 1) as $g) {
                $insInv->execute([$first['customer_id'], $first['customer_name'], $first['customer_full'], $first['tax_id'],
                                  $first['billing_month'], $first['tax_type'], $first['tax_rate'],
                                  (float)$first['discount_pct'], mb_substr($nm, 0, 250), $userId]);
                $nid = (int)$db->lastInsertId(); $its = [];
                foreach ($g as $iid) {
                    $r = $real[(int)$iid];
                    $mvIt->execute([$nid, (int)$iid, $oid]);
                    $its[] = ['src_type' => $r['src_type'], 'src_id' => (int)$r['src_id'], 'amount' => $r['amount']];
                }
                acc_prepay_deduct_apply($db, $nid, $its);
                $rc = acc_inv_recalc($db, $nid);
                $newTax += $rc['tax'];
                $made[] = ['invoice_id' => $nid, 'item_cnt' => count($g), 'net' => $rc['net'], 'tax' => $rc['tax'], 'total' => $rc['net'] + $rc['tax']];
            }
            $its = [];
            foreach ($groups[0] as $iid) { $r = $real[(int)$iid]; $its[] = ['src_type' => $r['src_type'], 'src_id' => (int)$r['src_id'], 'amount' => $r['amount']]; }
            acc_prepay_deduct_apply($db, $oid, $its);
            $rc = acc_inv_recalc($db, $oid);
            $newTax += $rc['tax'];
            $db->prepare("UPDATE acc_invoice SET note=CONCAT(COALESCE(note,''),?), Modified_By=?, Modified_At=NOW() WHERE invoice_id=?")
               ->execute([mb_substr('（已拆分：' . $reason . '）', 0, 120), $userId, $oid]);
            $db->commit();
            return ['success' => true, 'old' => $oldNos, 'kept' => $oid, 'invoices' => $made, 'tax_diff' => round($newTax - $oldTax, 2),
                    'message' => '原發票 ' . $oldNos[0] . ' 已保留並修改（第 1 組 ' . count($groups[0]) . ' 筆），另拆出 ' . count($made) . ' 張新發票草稿'
                        . (in_array($first['status'], ['exported','issued'], true) ? '（原發票已' . ($first['status']==='issued'?'開立':'轉出') . '，若已上傳電子發票平台，請另行辦理更正／折讓）' : '')
                        . (abs($newTax - $oldTax) > 0.004 ? '；稅額合計與原發票差 ' . number_format($newTax - $oldTax, 2) . ' 元，請對傳票稅額' : '')];
        }
        $db->prepare("UPDATE acc_invoice SET status='void', void_reason=?, Modified_By=?, Modified_At=NOW() WHERE invoice_id IN ($ph)")
           ->execute(array_merge([mb_substr('拆併重開：' . $reason, 0, 200), $userId], $invoiceIds));
        $db->prepare("UPDATE acc_invoice_item SET live_key=NULL WHERE invoice_id IN ($ph)")->execute($invoiceIds);
        $insInv = $db->prepare("INSERT INTO acc_invoice
            (doc_type, customer_id, customer_name, customer_full, tax_id, billing_month, tax_type, tax_rate,
             sales_amount, tax_amount, total_amount, status, discount_pct, note, Created_By)
            VALUES ('INVOICE',?,?,?,?,?,?,?,0,0,0,'draft',?,?,?)");
        $insItem = $db->prepare("INSERT INTO acc_invoice_item
            (invoice_id, src_type, src_id, src_no, src_date, product_id, spec, qty, unit_price, amount) VALUES (?,?,?,?,?,?,?,?,?,?)");
        foreach ($groups as $g) {
            $insInv->execute([$first['customer_id'], $first['customer_name'], $first['customer_full'], $first['tax_id'],
                              $first['billing_month'], $first['tax_type'], $first['tax_rate'],
                              (float)$first['discount_pct'], mb_substr($mark, 0, 250), $userId]);
            $nid = (int)$db->lastInsertId();
            $its = [];
            foreach ($g as $iid) {
                $r = $real[(int)$iid]; $its[] = ['src_type' => $r['src_type'], 'src_id' => (int)$r['src_id'], 'amount' => $r['amount']];
                $insItem->execute([$nid, $r['src_type'], $r['src_id'], $r['src_no'], $r['src_date'], $r['product_id'], $r['spec'], $r['qty'], $r['unit_price'], $r['amount']]);
            }
            acc_prepay_deduct_apply($db, $nid, $its);
            $rc = acc_inv_recalc($db, $nid);
            $newTax += $rc['tax'];
            $made[] = ['invoice_id' => $nid, 'item_cnt' => count($g), 'net' => $rc['net'], 'tax' => $rc['tax'], 'total' => $rc['net'] + $rc['tax']];
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '拆併失敗：' . $e->getMessage()];
    }
    $issued = array_filter($invs, fn($v) => $v['status'] === 'issued');
    return ['success' => true, 'old' => $oldNos, 'invoices' => $made, 'tax_diff' => round($newTax - $oldTax, 2),
            'message' => '已作廢 ' . count($invs) . ' 張原發票，產生 ' . count($made) . ' 張新發票草稿'
                . ($issued ? '（原發票已開立，若已上傳電子發票平台，請另行辦理作廢／折讓）' : '')
                . (abs($newTax - $oldTax) > 0.004 ? '；稅額合計與原發票差 ' . number_format($newTax - $oldTax, 2) . ' 元，請對傳票稅額' : '')];
}

/**
 * 建立銷貨折讓證明單：處理「發票已開立之後才發生的退貨」。
 * 同期退貨會直接在發票中扣除，不需要折讓單；只有跨期（發票已開）才需要。
 *
 * @param int   $refInvoiceId 原發票
 * @param array $irIds        要折讓的 ir_track.IR_id
 */
function acc_create_allowance(PDO $db, int $refInvoiceId, array $irIds, string $userId): array
{
    acc_ensure_schema($db);
    $irIds = array_values(array_unique(array_map('intval', array_filter($irIds))));
    if ($refInvoiceId <= 0 || !$irIds) return ['success' => false, 'message' => '缺少原發票或退貨明細'];

    $st = $db->prepare("SELECT * FROM acc_invoice WHERE invoice_id=? AND doc_type='INVOICE' LIMIT 1");
    $st->execute([$refInvoiceId]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv)                       return ['success' => false, 'message' => '找不到原發票'];
    if ($inv['status'] === 'void')   return ['success' => false, 'message' => '原發票已作廢，不可開折讓單'];
    if ($inv['status'] !== 'issued') return ['success' => false, 'message' => '原發票尚未開立（狀態 ' . $inv['status'] . '），同期退貨請直接在發票中扣除'];

    $used = acc_invoiced_src_map($db);
    $ph   = implode(',', array_fill(0, count($irIds), '?'));
    $sti  = $db->prepare("SELECT it.IR_id, it.IR_no, DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d,
                                 it.Client_name, it.d_id, it.Specification, it.Qty, it.Unit_price
                          FROM ir_track it WHERE it.IR_id IN ($ph)");
    $sti->execute($irIds);
    $irs = $sti->fetchAll(PDO::FETCH_ASSOC);
    if (!$irs) return ['success' => false, 'message' => '找不到退貨資料'];

    $items = []; $net = 0.0; $errors = [];
    foreach ($irs as $r) {
        if (trim((string)$r['Client_name']) !== trim((string)$inv['customer_name'])) {
            $errors[] = "退貨單 {$r['IR_no']} 的客戶與原發票不符，已略過"; continue;
        }
        if (isset($used['IR-' . (int)$r['IR_id']])) {
            $u = $used['IR-' . (int)$r['IR_id']];
            $what = ($u['doc_type'] === 'ALLOWANCE') ? '折讓單' : '發票';
            $errors[] = "退貨單 {$r['IR_no']} 已折讓或已入帳（{$what} "
                      . ($u['invoice_no'] ?: '#' . $u['invoice_id']) . "），已略過";
            continue;
        }
        $r['Qty'] = abs((float)$r['Qty']); $r['Unit_price'] = abs((float)$r['Unit_price']);   // 退貨一律是扣款：數量與單價存正數，金額由呼叫端取負
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (abs($amt) < 0.0001) { $errors[] = "退貨單 {$r['IR_no']} 金額為 0，已略過"; continue; }
        $items[] = ['src_id' => (int)$r['IR_id'], 'src_no' => $r['IR_no'], 'src_date' => $r['d'],
                    'product_id' => $r['d_id'], 'spec' => $r['Specification'],
                    'qty' => -(int)$r['Qty'], 'unit_price' => (float)$r['Unit_price'], 'amount' => $amt];
        $net += $amt;
    }
    if (!$items) return ['success' => false, 'message' => '沒有可折讓的退貨明細', 'errors' => $errors];

    $rate = (float)$inv['tax_rate'];
    $tax  = round($net * $rate);
    try {
        $db->beginTransaction();
        $ins = $db->prepare(
            "INSERT INTO acc_invoice
             (doc_type, customer_id, customer_name, customer_full, tax_id, billing_month,
              tax_type, tax_rate, sales_amount, tax_amount, total_amount, status,
              ref_invoice_id, note, Created_By)
             VALUES ('ALLOWANCE',?,?,?,?,?,?,?,?,?,?,'draft',?,?,?)");
        $ins->execute([$inv['customer_id'], $inv['customer_name'], $inv['customer_full'], $inv['tax_id'],
                       date('Y-m'), (int)$inv['tax_type'], $rate, $net, $tax, $net + $tax,
                       $refInvoiceId, '對應原發票 ' . ($inv['invoice_no'] ?: $refInvoiceId), $userId]);
        $aid = (int)$db->lastInsertId();
        $insItem = $db->prepare(
            "INSERT INTO acc_invoice_item
             (invoice_id, src_type, src_id, src_no, src_date, product_id, spec, qty, unit_price, amount)
             VALUES (?,'IR',?,?,?,?,?,?,?,?)");
        foreach ($items as $it) {
            $insItem->execute([$aid, $it['src_id'], $it['src_no'], $it['src_date'],
                               $it['product_id'], $it['spec'], $it['qty'], $it['unit_price'], $it['amount']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立折讓單失敗：' . $e->getMessage()];
    }

    return ['success' => true, 'allowance_id' => $aid, 'net' => $net, 'tax' => $tax,
            'total' => $net + $tax, 'item_cnt' => count($items), 'errors' => $errors,
            'message' => '已建立折讓單，折讓未稅 ' . number_format($net) . '、含稅 ' . number_format($net + $tax)];
}

/** 某客戶已開立、仍可開折讓的發票（供折讓單選原發票用） */
function acc_allowance_targets(PDO $db, string $clientName): array
{
    acc_ensure_schema($db);
    $st = $db->prepare("SELECT invoice_id, invoice_no, invoice_date, billing_month,
                               sales_amount, tax_amount, total_amount
                        FROM acc_invoice
                        WHERE doc_type='INVOICE' AND status='issued' AND customer_name=?
                        ORDER BY invoice_date DESC, invoice_id DESC LIMIT 100");
    $st->execute([$clientName]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 某客戶尚未被任何發票／折讓單使用的退貨（供折讓單選明細用） */
function acc_uninvoiced_returns(PDO $db, string $clientName): array
{
    $used = acc_invoiced_src_map($db);
    // 折讓單本身也會佔用 IR，需一併排除
    $st0 = $db->query("SELECT ii.src_id FROM acc_invoice_item ii
                       JOIN acc_invoice i ON i.invoice_id = ii.invoice_id
                       WHERE ii.src_type='IR' AND i.status <> 'void'");
    foreach ($st0->fetchAll(PDO::FETCH_COLUMN) as $sid) $used['IR-' . (int)$sid] = ['x' => 1];

    $st = $db->prepare("SELECT it.IR_id, it.IR_no, DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d,
                               it.d_id, it.Specification, it.Qty, it.Unit_price, it.IR_ps,
                               COALESCE(rt.is_note,0) AS is_note
                        FROM ir_track it
                        LEFT JOIN ir_return_type rt ON rt.type_id = it.return_type_id
                        WHERE it.Client_name=? ORDER BY it.IR_date DESC LIMIT 300");
    $st->execute([$clientName]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['is_note'] === 1) continue;
        if (isset($used['IR-' . (int)$r['IR_id']])) continue;
        $r['Qty'] = abs((float)$r['Qty']); $r['Unit_price'] = abs((float)$r['Unit_price']);   // 退貨一律是扣款：數量與單價存正數，金額由呼叫端取負
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (abs($amt) < 0.0001) continue;
        $r['amount'] = $amt;
        $out[] = $r;
    }
    return $out;
}

/* ============================================================
 * 收款與沖帳
 *
 * 彈性設計（使用者指定）：一筆收款可沖多張發票、一張發票可被多筆收款分次沖，
 * 支援部分收款與尾款。折讓單以負數參與未收餘額計算（等於減少應收）。
 * ============================================================ */

/** 收款單號：RC + 民國年(3) + MMDD + 序號(3) */
function acc_receipt_next_no(PDO $db, string $date): string
{
    $y      = (int)substr($date, 0, 4) - 1911;
    $prefix = 'RC' . str_pad((string)$y, 3, '0', STR_PAD_LEFT) . substr($date, 5, 2) . substr($date, 8, 2);
    $st = $db->prepare("SELECT MAX(CAST(SUBSTRING(receipt_no, 10) AS UNSIGNED)) FROM acc_receipt WHERE receipt_no LIKE ?");
    $st->execute([$prefix . '%']);
    return $prefix . str_pad((string)((int)$st->fetchColumn() + 1), 3, '0', STR_PAD_LEFT);
}

/** 某張發票目前的未收餘額（扣掉所有收款單已沖金額） */
function acc_invoice_open(PDO $db, int $invoiceId): array
{
    $st = $db->prepare("SELECT i.invoice_id, i.invoice_no, i.doc_type, i.status, i.customer_name,
                               i.billing_month, i.total_amount,
                               COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a
                                         WHERE a.invoice_id = i.invoice_id), 0) AS paid
                        FROM acc_invoice i WHERE i.invoice_id = ? LIMIT 1");
    $st->execute([$invoiceId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return [];
    $r['total_amount'] = (float)$r['total_amount'];
    $r['paid']         = (float)$r['paid'];
    $r['open']         = round($r['total_amount'] - $r['paid'], 2);
    return $r;
}

/** 某客戶尚未收完的已開立發票（供沖帳挑選；折讓單一併列出，金額為負） */
function acc_open_invoices(PDO $db, string $clientName, ?int $includeReceiptId = null): array
{
    acc_ensure_schema($db);
    $st = $db->prepare("
        SELECT i.invoice_id, i.doc_type, i.invoice_no, i.invoice_date, i.billing_month,
               i.total_amount, i.customer_name,
               COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a
                         WHERE a.invoice_id = i.invoice_id), 0) AS paid,
               COALESCE((SELECT SUM(a2.amount) FROM acc_receipt_alloc a2
                         WHERE a2.invoice_id = i.invoice_id AND a2.receipt_id = ?), 0) AS this_paid
        FROM acc_invoice i
        WHERE i.customer_name = ? AND i.status = 'issued'
        ORDER BY i.invoice_date, i.invoice_id");
    $st->execute([$includeReceiptId ?? 0, $clientName]);

    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sign  = ($r['doc_type'] === 'ALLOWANCE') ? -1 : 1;
        $total = (float)$r['total_amount'] * $sign;
        $paid  = (float)$r['paid'];
        $open  = round($total - $paid, 2);
        // 編輯中的收款單：把它自己已沖的金額算回可沖額度，否則會沖不回去
        $r['total_amount'] = $total;
        $r['paid']         = $paid;
        $r['this_paid']    = (float)$r['this_paid'];
        $r['open']         = $open;
        $r['available']    = round($open + $r['this_paid'], 2);
        if (abs($r['available']) < 0.005) continue;
        $out[] = $r;
    }
    return $out;
}

/**
 * ERP 收款單號：PI＋民國年3碼＋MMDD＋流水3碼（例 PI1151126001）。只輸入 10 碼數字會自動補 PI。
 * 回 [正規化後單號, 錯誤訊息]；空白＝不指定（由系統自動編 RC 單號）
 */
function acc_receipt_no_norm(string $no): array
{
    $no = strtoupper(preg_replace('/\s+/u', '', $no));
    if ($no === '') return ['', ''];
    if (preg_match('/^\d{10}$/', $no)) $no = 'PI' . $no;
    if (!preg_match('/^PI(\d{3})(\d{2})(\d{2})(\d{3})$/', $no, $m))
        return ['', 'ERP 收款單號格式須為 PI＋民國年(3碼)＋MMDD＋流水號(3碼)，例如 PI1151126001'];
    if ((int)$m[2] < 1 || (int)$m[2] > 12 || (int)$m[3] < 1 || (int)$m[3] > 31)
        return ['', 'ERP 收款單號裡的月日（' . $m[2] . $m[3] . '）不正確'];
    return [$no, ''];
}

/** 建立或更新收款單（不含沖帳明細，沖帳走 acc_alloc_save） */
function acc_receipt_save(PDO $db, array $d, string $userId): array
{
    acc_ensure_schema($db);
    $id   = (int)($d['receipt_id'] ?? 0);
    $name = trim((string)($d['customer_name'] ?? ''));
    $date = trim((string)($d['receipt_date'] ?? ''));
    $amt  = (float)($d['amount'] ?? 0);

    if ($name === '')                                  return ['success' => false, 'message' => '請填客戶'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))   return ['success' => false, 'message' => '入帳日格式錯誤'];
    if ($amt <= 0)                                     return ['success' => false, 'message' => '收款金額必須大於 0'];

    $cid = trim((string)($d['customer_id'] ?? ''));
    if ($cid === '') {
        $pc  = acc_customer_of_name($db, $name);        // 含別名
        $cid = (string)($pc['customer_id'] ?? '');
    }

    $method  = trim((string)($d['method'] ?? '匯款'));
    $fee     = (float)($d['fee'] ?? 0);
    $bank    = trim((string)($d['bank'] ?? ''));
    $ckNo    = trim((string)($d['check_no'] ?? ''));
    $ckDue   = trim((string)($d['check_due'] ?? ''));
    $note    = trim((string)($d['note'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ckDue)) $ckDue = null;
    [$manNo, $noErr] = acc_receipt_no_norm((string)($d['receipt_no'] ?? ''));
    if ($noErr) return ['success' => false, 'message' => $noErr];
    if ($manNo !== '') {
        $q = $db->prepare("SELECT 1 FROM acc_receipt WHERE receipt_no=? AND receipt_id<>? LIMIT 1");
        $q->execute([$manNo, $id]);
        if ($q->fetchColumn()) return ['success' => false, 'message' => '收款單號 ' . $manNo . ' 已存在'];
    }

    try {
        $db->beginTransaction();
        if ($id > 0) {
            // 縮小金額時不可小於已沖總額
            $alloc = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM acc_receipt_alloc
                                        WHERE receipt_id = " . (int)$id)->fetchColumn();
            // 新版收款單（settle_extra=1）沖帳上限含客戶扣款與匯費，縮小金額的檢查要一併算進去
            $xq = $db->query("SELECT settle_extra, deduct_amt FROM acc_receipt WHERE receipt_id = " . (int)$id)->fetch(PDO::FETCH_ASSOC);
            $capExtra = ($xq && !empty($xq['settle_extra'])) ? (float)$xq['deduct_amt'] + $fee : 0.0;
            if ($amt + $capExtra < $alloc - 0.005) {
                $db->rollBack();
                return ['success' => false, 'message' => '收款金額 ' . number_format($amt)
                        . ' 小於已沖帳金額 ' . number_format($alloc) . '，請先調整沖帳明細'];
            }
            $st = $db->prepare("UPDATE acc_receipt SET customer_id=?, customer_name=?, receipt_date=?,
                                method=?, amount=?, fee=?, bank=?, check_no=?, check_due=?, note=?,
                                Modified_By=?, Modified_At=NOW() WHERE receipt_id=?");
            $st->execute([$cid ?: null, $name, $date, $method, $amt, $fee, $bank ?: null,
                          $ckNo ?: null, $ckDue, $note ?: null, $userId, $id]);
            if ($manNo !== '') $db->prepare("UPDATE acc_receipt SET receipt_no=? WHERE receipt_id=?")->execute([$manNo, $id]);   // 沒填＝維持原單號
            $db->commit();
            return ['success' => true, 'receipt_id' => $id, 'message' => '已更新收款單'];
        }

        $no = $manNo !== '' ? $manNo : acc_receipt_next_no($db, $date);
        $st = $db->prepare("INSERT INTO acc_receipt
                            (receipt_no, customer_id, customer_name, receipt_date, method, amount,
                             fee, bank, check_no, check_due, note, Created_By)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $st->execute([$no, $cid ?: null, $name, $date, $method, $amt, $fee, $bank ?: null,
                      $ckNo ?: null, $ckDue, $note ?: null, $userId]);
        $newId = (int)$db->lastInsertId();
        $db->commit();
        return ['success' => true, 'receipt_id' => $newId, 'receipt_no' => $no,
                'message' => '已建立收款單 ' . $no];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '存檔失敗：' . $e->getMessage()];
    }
}

/**
 * 寫入沖帳明細（整批取代該收款單原有的沖帳）。
 * 三道檢查：沖帳總額 ≤ 收款金額、每張發票不可超沖、發票客戶需與收款單一致。
 */
function acc_alloc_save(PDO $db, int $receiptId, array $allocs, string $userId): array
{
    acc_ensure_schema($db);
    if ($receiptId <= 0) return ['success' => false, 'message' => '缺少收款單'];

    $st = $db->prepare("SELECT * FROM acc_receipt WHERE receipt_id=? LIMIT 1");
    $st->execute([$receiptId]);
    $rc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$rc) return ['success' => false, 'message' => '找不到收款單'];

    // 整理輸入
    $clean = [];
    $sum   = 0.0;
    foreach ($allocs as $a) {
        $iid = (int)($a['invoice_id'] ?? 0);
        $amt = round((float)($a['amount'] ?? 0), 2);
        if ($iid <= 0 || abs($amt) < 0.005) continue;
        if (isset($clean[$iid])) $clean[$iid] += $amt; else $clean[$iid] = $amt;
    }
    foreach ($clean as $amt) $sum += $amt;

    // settle_extra=1（新版收款單）：客戶扣款與匯費也算沖掉發票；舊收款單維持上限＝收款金額
    $extra = !empty($rc['settle_extra']) ? (float)($rc['deduct_amt'] ?? 0) + (float)$rc['fee'] : 0.0;
    if ($sum > (float)$rc['amount'] + $extra + 0.005) {
        return ['success' => false, 'message' => '沖帳總額 ' . number_format($sum)
                . ' 超過可沖金額 ' . number_format((float)$rc['amount'] + $extra)
                . ($extra > 0 ? '（實收 ' . number_format((float)$rc['amount']) . '＋扣款／匯費 ' . number_format($extra) . '）' : '（收款金額）')];
    }

    try {
        $db->beginTransaction();
        // 先刪掉本收款單原有沖帳，再重寫（額度計算才不會把自己算進去）
        $db->prepare("DELETE FROM acc_receipt_alloc WHERE receipt_id=?")->execute([$receiptId]);

        $ins = $db->prepare("INSERT INTO acc_receipt_alloc (receipt_id, invoice_id, amount, Created_By)
                             VALUES (?,?,?,?)");
        foreach ($clean as $iid => $amt) {
            $inv = acc_invoice_open($db, $iid);
            if (!$inv) { $db->rollBack(); return ['success' => false, 'message' => "發票 #{$iid} 不存在"]; }
            if ($inv['status'] !== 'issued') {
                $db->rollBack();
                return ['success' => false, 'message' => '發票 ' . ($inv['invoice_no'] ?: '#' . $iid)
                        . ' 尚未開立或已作廢，不可沖帳'];
            }
            if (trim((string)$inv['customer_name']) !== trim((string)$rc['customer_name'])) {
                $db->rollBack();
                return ['success' => false, 'message' => '發票 ' . ($inv['invoice_no'] ?: '#' . $iid)
                        . ' 的客戶（' . $inv['customer_name'] . '）與收款單（' . $rc['customer_name'] . '）不符'];
            }
            $sign = ($inv['doc_type'] === 'ALLOWANCE') ? -1 : 1;
            $open = round((float)$inv['total_amount'] * $sign - (float)$inv['paid'], 2);
            if ($sign > 0 && $amt > $open + 0.005) {
                $db->rollBack();
                return ['success' => false, 'message' => '發票 ' . ($inv['invoice_no'] ?: '#' . $iid)
                        . ' 未收餘額只有 ' . number_format($open) . '，不可沖 ' . number_format($amt)];
            }
            if ($sign < 0 && $amt < $open - 0.005) {
                $db->rollBack();
                return ['success' => false, 'message' => '折讓單 ' . ($inv['invoice_no'] ?: '#' . $iid)
                        . ' 可沖額度只有 ' . number_format($open)];
            }
            $ins->execute([$receiptId, $iid, $amt, $userId]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '沖帳失敗：' . $e->getMessage()];
    }

    $left = round((float)$rc['amount'] + $extra - $sum, 2);
    return ['success' => true, 'allocated' => $sum, 'unallocated' => $left,
            'count' => count($clean),
            'message' => '已沖帳 ' . count($clean) . ' 張發票、合計 ' . number_format($sum)
                       . ($left > 0.005 ? '，尚有 ' . number_format($left) . ' 元未分配（暫收款）' : '')];
}

/** 收款單清單（含已沖／未分配金額） */
function acc_receipt_list(PDO $db, array $f): array
{
    acc_ensure_schema($db);
    $where = []; $params = [];
    if (!empty($f['date_from'])) { $where[] = "r.receipt_date >= ?"; $params[] = $f['date_from']; }
    if (!empty($f['date_to']))   { $where[] = "r.receipt_date <= ?"; $params[] = $f['date_to']; }
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $where[] = "(r.receipt_no LIKE ? OR r.customer_name LIKE ? OR r.bank LIKE ? OR r.check_no LIKE ?)";
        for ($i = 0; $i < 4; $i++) $params[] = '%' . $kw . '%';
    }
    $ws = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $st = $db->prepare("SELECT r.*,
                          COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a
                                    WHERE a.receipt_id = r.receipt_id), 0) AS allocated,
                          (SELECT COUNT(*) FROM acc_receipt_alloc a2
                           WHERE a2.receipt_id = r.receipt_id) AS alloc_cnt
                        FROM acc_receipt r
                        $ws
                        ORDER BY r.receipt_date DESC, r.receipt_id DESC");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $r['amount']      = (float)$r['amount'];
        $r['fee']         = (float)$r['fee'];
        $r['allocated']   = (float)$r['allocated'];
        $r['alloc_cnt']   = (int)$r['alloc_cnt'];
        $r['extra']       = !empty($r['settle_extra']) ? (float)($r['deduct_amt'] ?? 0) + $r['fee'] : 0.0;
        $r['unallocated'] = round($r['amount'] + $r['extra'] - $r['allocated'], 2);
    }
    unset($r);

    if (!empty($f['only_unalloc'])) {
        $rows = array_values(array_filter($rows, fn($r) => $r['unallocated'] > 0.005));
    }

    $summary = ['count' => count($rows), 'amount' => 0.0, 'allocated' => 0.0, 'unallocated' => 0.0, 'fee' => 0.0];
    foreach ($rows as $r) {
        $summary['amount']      += $r['amount'];
        $summary['allocated']   += $r['allocated'];
        $summary['unallocated'] += $r['unallocated'];
        $summary['fee']         += $r['fee'];
    }

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage === 0) return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0, 'summary' => $summary];
    if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
    $page = max(1, (int)($f['page'] ?? 1));
    return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => $total, 'page' => $page, 'per_page' => $perPage, 'summary' => $summary];
}

/** 某收款單的沖帳明細 */
function acc_receipt_allocs(PDO $db, int $receiptId): array
{
    $st = $db->prepare("SELECT a.alloc_id, a.invoice_id, a.amount,
                               i.invoice_no, i.invoice_date, i.doc_type, i.billing_month, i.total_amount
                        FROM acc_receipt_alloc a
                        JOIN acc_invoice i ON i.invoice_id = a.invoice_id
                        WHERE a.receipt_id = ?
                        ORDER BY i.invoice_date, a.alloc_id");
    $st->execute([$receiptId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 刪除收款單（連同沖帳明細） */
function acc_receipt_delete(PDO $db, int $receiptId, string $userId): array
{
    if ($receiptId <= 0) return ['success' => false, 'message' => '缺少收款單'];
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM acc_receipt_alloc WHERE receipt_id=?")->execute([$receiptId]);
        $st = $db->prepare("DELETE FROM acc_receipt WHERE receipt_id=?");
        $st->execute([$receiptId]);
        $n = $st->rowCount();
        $db->commit();
        return ['success' => true, 'deleted' => $n,
                'message' => $n ? '已刪除收款單與其沖帳明細' : '找不到該收款單'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '刪除失敗：' . $e->getMessage()];
    }
}

/* ============================================================
 * 應付對帳（廠商加工費）
 *
 * 來源：bom_ing_transfer_log。實測 43,622 筆有金額的紀錄中有 43,616 筆
 * 已經帶了 invoice_date / invoice_ym / tax_amount / paid_qty（99.99%），
 * 也就是廠商發票資訊本來就在維護，所以會計端只需要彙總對帳，不必重新登錄。
 * 歸戶：maker_from（本次加工廠商）對 maker_list.maker_id_no。
 * 月份：優先用資料本身的 invoice_ym（廠商發票年月）；沒有才用 transfer_date 配廠商結帳日推算。
 * ============================================================ */

/**
 * 應付彙總（廠商 × 發票年月）
 *
 * 來源有兩種，以 $f['src'] 切換：
 *   TLOG＝廠商加工費（bom_ing_transfer_log）、PURC＝材料／其他採購（purchase_request，只算月結）、
 *   all（預設）＝兩者合併成同一列（同一廠商同一月份本來就該收在同一份對帳單裡）。
 * 每一列都帶 amt_tlog／amt_purc／cnt_tlog／cnt_purc 讓畫面看得出組成。
 *
 * @param array $f ym_from, ym_to (YYYY-MM), src, kw, only_gap, sort, dir, page, per_page
 */
/**
 * 應付（加工費）帳款月份的唯一口徑＝bom_ing_transfer_log.bill_ym（對帳進度追蹤 recon_track 同一欄）。
 * 算法：J- 單號日期＋該廠商主檔結帳日（沒設用全域預設），人工指定者 bill_ym_manual=1（billing_month_lib.php）。
 * 2026-10-28 起取代原本的 invoice_ym（ERP 發票年月）／transfer_date 日曆月，避免與進度追蹤兩邊月份對不起來。
 * 這裡只負責把還沒算過（bill_ym 空）的列補齊，每個請求最多一次。
 */
function acc_ap_bm_ready(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        require_once __DIR__ . '/billing_month_lib.php';
        eg_bm_fill($db, ['only_empty' => true]);
    } catch (Throwable $e) {}
}

function acc_ap_summary(PDO $db, array $f): array
{
    acc_ap_bm_ready($db);
    $src = strtoupper(trim((string)($f['src'] ?? 'all')));
    if (!in_array($src, ['TLOG', 'PURC', 'ALL'], true)) $src = 'ALL';
    $ymFrom = preg_match('/^\d{4}-\d{2}$/', (string)($f['ym_from'] ?? '')) ? $f['ym_from'] : date('Y-m');
    $ymTo   = preg_match('/^\d{4}-\d{2}$/', (string)($f['ym_to'] ?? ''))   ? $f['ym_to']   : $ymFrom;
    if ($ymTo < $ymFrom) [$ymFrom, $ymTo] = [$ymTo, $ymFrom];
    $c1 = str_replace('-', '', $ymFrom);       // invoice_ym 是 char(6) YYYYMM
    $c2 = str_replace('-', '', $ymTo);
    [$dFrom, $dTo] = acc_scan_range($ymFrom, $ymTo);
    // unvouch：只算還沒被未作廢傳票佔用的移轉單／採購單（傳票開立頁的待開清單用）
    $unvT = ''; $vmapAp = null;
    if (!empty($f['unvouch'])) {
        require_once __DIR__ . '/acc_voucher_lib.php';
        $vmapAp = acc_voucher_src_map($db);
        $unvT = " AND NOT EXISTS (SELECT 1 FROM acc_voucher_item vi JOIN acc_voucher vv ON vv.voucher_id=vi.voucher_id
                                  WHERE vv.status<>'void' AND vi.src_type='TLOG' AND vi.src_id=t.transfer_id)";
    }

    $st = $db->prepare("
        SELECT t.maker_from,
               COALESCE(NULLIF(t.bill_ym,''), DATE_FORMAT(t.transfer_date,'%Y%m')) AS ym,
               COUNT(*)                                            AS cnt,
               SUM(COALESCE(t.process_amount,0))                   AS amt,
               SUM(COALESCE(t.tax_amount,0))                       AS tax,
               SUM(COALESCE(t.transfer_qty,0))                     AS qty,
               SUM(CASE WHEN t.invoice_date IS NULL THEN 1 ELSE 0 END) AS no_inv_date,
               MIN(t.transfer_date)                                AS d_min,
               MAX(t.transfer_date)                                AS d_max
        FROM bom_ing_transfer_log t
        WHERE COALESCE(t.process_amount,0) <> 0
          AND (
                (t.bill_ym IS NOT NULL AND t.bill_ym <> '' AND t.bill_ym BETWEEN ? AND ?)
             OR ((t.bill_ym IS NULL OR t.bill_ym = '') AND t.transfer_date BETWEEN ? AND ?)
              )" . $unvT . "
        GROUP BY t.maker_from, ym
        ORDER BY amt DESC");
    $st->execute([$c1, $c2, $dFrom, $dTo]);
    $raw = ($src === 'PURC') ? [] : $st->fetchAll(PDO::FETCH_ASSOC);

    // 廠商主檔
    $mk = [];
    foreach ($db->query("SELECT maker_id_no, maker_id, maker_id_all, tax_id, payment_method,
                                net_days, settlement_mode, settlement_day, status
                         FROM maker_list")->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $mk[trim((string)$m['maker_id_no'])] = $m;
    }

    $rows = [];
    foreach ($raw as $r) {
        $id  = trim((string)$r['maker_from']);
        $m   = $mk[$id] ?? null;
        $ym  = (string)$r['ym'];
        $ymF = (strlen($ym) === 6) ? substr($ym, 0, 4) . '-' . substr($ym, 4, 2) : $ym;
        $amt = (float)$r['amt'];
        $tax = (float)$r['tax'];
        $rows[] = [
            'maker_id_no'    => $id,
            'maker_name'     => $m['maker_id']     ?? ($id !== '' ? $id : '（未指定廠商）'),
            'maker_full'     => $m['maker_id_all'] ?? null,
            'tax_id'         => $m['tax_id']       ?? null,
            'payment_method' => $m['payment_method'] ?? null,
            'net_days'       => $m['net_days']     ?? null,
            'in_master'      => (bool)$m,
            'inactive'       => ($m && strtoupper(trim((string)$m['status'])) === 'X'),
            'invoice_ym'     => $ymF,
            'cnt'            => (int)$r['cnt'],
            'qty'            => (int)$r['qty'],
            'amount'         => $amt,
            'tax_amount'     => $tax,
            'total_amount'   => $amt + $tax,
            'no_inv_date'    => (int)$r['no_inv_date'],
            'date_range'     => substr((string)$r['d_min'], 0, 10) . ' ~ ' . substr((string)$r['d_max'], 0, 10),
            'has_tax_id'     => ($m && trim((string)$m['tax_id']) !== ''),
            'src'            => 'TLOG',
            'cnt_tlog'       => (int)$r['cnt'],  'amt_tlog' => $amt,
            'cnt_purc'       => 0,               'amt_purc' => 0.0,
            'paid_purc'      => 0.0,
        ];
    }

    /* 採購側：同一廠商同一月份若加工費那邊已經有一列，就併進同一列
       （對帳時本來就是一份對帳單對一個廠商一個月，不該拆成兩列各對各的）。 */
    if ($src !== 'TLOG') {
        $idx = [];
        foreach ($rows as $i => $r) $idx[$r['maker_id_no'] . '|' . $r['invoice_ym']] = $i;

        foreach (acc_purc_rows($db, ['ym_from' => $ymFrom, 'ym_to' => $ymTo]) as $p) {
            if ($vmapAp !== null && isset($vmapAp['PURC-' . (int)$p['req_id']])) continue;
            $id  = trim((string)$p['vendor_id']);
            $ymF = $p['billing_month'];
            $key = $id . '|' . $ymF;
            $amt = (float)$p['subtotal'];
            $tax = (float)$p['tax_amount'];

            if (isset($idx[$key])) {
                $r = &$rows[$idx[$key]];
                $r['cnt']          += 1;
                $r['amount']       += $amt;
                $r['tax_amount']   += $tax;
                $r['total_amount'] += $amt + $tax;
                $r['cnt_purc']     += 1;
                $r['amt_purc']     += $amt;
                $r['paid_purc']    += (float)$p['paid_amt'];
                if ($p['invoice_date'] === null || $p['invoice_date'] === '') $r['no_inv_date'] += 1;
                $r['src'] = 'MIX';
                unset($r);
                continue;
            }
            $m = $mk[$id] ?? null;
            $rows[] = [
                'maker_id_no'    => $id,
                'maker_name'     => $m['maker_id'] ?? ($p['vendor_name'] ?: ($id !== '' ? $id : '（未指定廠商）')),
                'maker_full'     => $m['maker_id_all'] ?? null,
                'tax_id'         => $m['tax_id']       ?? null,
                'payment_method' => $m['payment_method'] ?? null,
                'net_days'       => $m['net_days']     ?? null,
                'in_master'      => (bool)$m,
                'inactive'       => ($m && strtoupper(trim((string)$m['status'])) === 'X'),
                'invoice_ym'     => $ymF,
                'cnt'            => 1,
                'qty'            => 0,
                'amount'         => $amt,
                'tax_amount'     => $tax,
                'total_amount'   => $amt + $tax,
                'no_inv_date'    => ($p['invoice_date'] === null || $p['invoice_date'] === '') ? 1 : 0,
                'date_range'     => ($p['invoice_date'] ?: $p['ordered_at']) . ' ~ ' . ($p['invoice_date'] ?: $p['ordered_at']),
                'has_tax_id'     => ($m && trim((string)$m['tax_id']) !== ''),
                'src'            => 'PURC',
                'cnt_tlog'       => 0, 'amt_tlog' => 0.0,
                'cnt_purc'       => 1, 'amt_purc' => $amt,
                'paid_purc'      => (float)$p['paid_amt'],
            ];
            $idx[$key] = count($rows) - 1;
        }
    }

    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $rows = array_values(array_filter($rows, fn($r) =>
            mb_stripos((string)$r['maker_name'], $kw) !== false
            || mb_stripos((string)$r['maker_full'], $kw) !== false
            || mb_stripos((string)$r['maker_id_no'], $kw) !== false
            || mb_stripos((string)$r['tax_id'], $kw) !== false));
    }
    if (!empty($f['only_gap'])) {
        $rows = array_values(array_filter($rows, fn($r) => !$r['in_master'] || !$r['has_tax_id'] || $r['no_inv_date'] > 0));
    }

    $summary = ['groups' => count($rows), 'cnt' => 0, 'amount' => 0.0, 'tax_amount' => 0.0,
                'total_amount' => 0.0, 'not_in_master' => 0, 'no_tax_id' => 0, 'no_inv_date' => 0,
                'amt_tlog' => 0.0, 'amt_purc' => 0.0, 'cnt_tlog' => 0, 'cnt_purc' => 0, 'paid_purc' => 0.0];
    foreach ($rows as $r) {
        $summary['cnt']          += $r['cnt'];
        $summary['amount']       += $r['amount'];
        $summary['tax_amount']   += $r['tax_amount'];
        $summary['total_amount'] += $r['total_amount'];
        if (!$r['in_master'])  $summary['not_in_master']++;
        if (!$r['has_tax_id']) $summary['no_tax_id']++;
        $summary['no_inv_date'] += $r['no_inv_date'];
        $summary['amt_tlog']    += $r['amt_tlog'];
        $summary['amt_purc']    += $r['amt_purc'];
        $summary['cnt_tlog']    += $r['cnt_tlog'];
        $summary['cnt_purc']    += $r['cnt_purc'];
        $summary['paid_purc']   += $r['paid_purc'];
    }

    $sort = $f['sort'] ?? 'total_amount';
    $dir  = (($f['dir'] ?? 'desc') === 'asc') ? 1 : -1;
    usort($rows, function ($a, $b) use ($sort, $dir) {
        switch ($sort) {
            case 'maker':      return $dir * strnatcasecmp($a['maker_name'], $b['maker_name']);
            case 'invoice_ym': return $dir * strcmp($a['invoice_ym'], $b['invoice_ym']);
            case 'cnt':        return $dir * ($a['cnt'] <=> $b['cnt']);
            case 'amount':     return $dir * ($a['amount'] <=> $b['amount']);
            default:           return $dir * ($a['total_amount'] <=> $b['total_amount']);
        }
    });

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage === 0) return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0,
                                'summary' => $summary, 'ym_from' => $ymFrom, 'ym_to' => $ymTo];
    if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
    $page = max(1, (int)($f['page'] ?? 1));
    return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => $total, 'page' => $page, 'per_page' => $perPage,
            'summary' => $summary, 'ym_from' => $ymFrom, 'ym_to' => $ymTo, 'src' => $src];
}

/**
 * 應付明細（單一廠商單一發票年月）
 * @param string $src TLOG＝只加工費、PURC＝只採購、all（預設）＝兩者都列
 */
function acc_ap_detail(PDO $db, string $makerIdNo, string $ym, string $src = 'all'): array
{
    acc_ap_bm_ready($db);
    $src = strtoupper(trim($src));
    if (!in_array($src, ['TLOG', 'PURC', 'ALL'], true)) $src = 'ALL';
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) return ['items' => [], 'head' => null];
    $c = str_replace('-', '', $ym);
    [$dFrom, $dTo] = acc_scan_range($ym, $ym);

    $stm = $db->prepare("SELECT maker_id_no, maker_id, maker_id_all, tax_id, payment_method,
                                net_days, settlement_mode, settlement_day, invoice_address, billing_address
                         FROM maker_list WHERE maker_id_no = ? LIMIT 1");
    $stm->execute([$makerIdNo]);
    $m = $stm->fetch(PDO::FETCH_ASSOC) ?: null;

    $st = $db->prepare("
        SELECT t.transfer_id, t.transfer_no, DATE_FORMAT(t.transfer_date,'%Y-%m-%d') AS d,
               t.bom, t.bom_sn, t.product_id, t.transfer_qty, t.loss_qty, t.paid_qty,
               t.price, t.modified_unit_price, t.process_amount, t.tax_amount,
               DATE_FORMAT(t.invoice_date,'%Y-%m-%d') AS inv_date, t.invoice_ym,
               t.note, t.note2, t.order_no,
               -- bom_ing 同一 (bom, bom_sn) 可能有多列，用 MAX 收斂；
               -- 直接 SELECT 非聚合欄位會被 only_full_group_by 擋下（錯誤 1055）
               COALESCE(MAX(pn.ProcessName),'') AS process_name
        FROM bom_ing_transfer_log t
        LEFT JOIN bom_ing bi ON bi.bom = t.bom AND bi.bom_sn = t.bom_sn
        LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
        WHERE t.maker_from = ? AND COALESCE(t.process_amount,0) <> 0
          AND ( (t.bill_ym IS NOT NULL AND t.bill_ym <> '' AND t.bill_ym = ?)
             OR ((t.bill_ym IS NULL OR t.bill_ym = '') AND t.transfer_date BETWEEN ? AND ?) )
        GROUP BY t.transfer_id
        ORDER BY t.transfer_date, t.transfer_no, t.transfer_id");
    $st->execute([$makerIdNo, $c, $dFrom, $dTo]);
    $items = ($src === 'PURC') ? [] : $st->fetchAll(PDO::FETCH_ASSOC);

    $amt = 0.0; $tax = 0.0;
    foreach ($items as &$it) {
        $it['process_amount'] = (float)$it['process_amount'];
        $it['tax_amount']     = (float)$it['tax_amount'];
        $it['unit_price']     = (float)($it['modified_unit_price'] ?: $it['price']);
        $it['src']            = 'TLOG';
        $it['src_id']         = (int)$it['transfer_id'];
        $it['doc_no']         = $it['transfer_no'];
        $amt += $it['process_amount'];
        $tax += $it['tax_amount'];
    }
    unset($it);

    /* 採購（月結）也是這個廠商這個月的應付，同一份對帳單裡一起列，
       欄位對齊加工費那側（src/src_id/doc_no/d/process_name/…），下游不必分兩套處理。 */
    if ($src !== 'TLOG') {
        foreach (acc_purc_rows($db, ['vendor_id' => $makerIdNo, 'ym_from' => $ym, 'ym_to' => $ym]) as $p) {
            $items[] = [
                'src'            => 'PURC',
                'src_id'         => (int)$p['req_id'],
                'transfer_id'    => null,
                'transfer_no'    => $p['req_no'],
                'doc_no'         => $p['req_no'],
                'd'              => $p['invoice_date'] ?: $p['ordered_at'],
                'bom'            => null,
                'bom_sn'         => null,
                'product_id'     => null,
                'transfer_qty'   => 1,
                'loss_qty'       => null,
                'paid_qty'       => null,
                'price'          => (float)$p['subtotal'],
                'modified_unit_price' => null,
                'unit_price'     => (float)$p['subtotal'],
                'process_amount' => (float)$p['subtotal'],
                'tax_amount'     => (float)$p['tax_amount'],
                'inv_date'       => $p['invoice_date'],
                'invoice_ym'     => str_replace('-', '', (string)$p['billing_month']),
                'invoice_no'     => $p['invoice_no'],
                'note'           => $p['title'] . ((!empty($p['erp_rcpt_nos']) && mb_strpos((string)$p['title'], (string)$p['erp_rcpt_nos']) === false) ? '（ERP進貨單 ' . $p['erp_rcpt_nos'] . '）' : ''),
                'note2'          => $p['purpose_label'],
                'order_no'       => null,
                'process_name'   => $p['title'] . ((!empty($p['erp_rcpt_nos']) && mb_strpos((string)$p['title'], (string)$p['erp_rcpt_nos']) === false) ? '（' . $p['erp_rcpt_nos'] . '）' : ''),
                'purc_status'    => $p['status'],
                'pay_status'     => $p['pay_status'],
                'paid_amt'       => (float)$p['paid_amt'],
                'open_amt'       => (float)$p['open_amt'],
                'grand_total'    => (float)$p['grand_total'],
            ];
            $amt += (float)$p['subtotal'];
            $tax += (float)$p['tax_amount'];
        }
        usort($items, fn($a, $b) => strcmp((string)$a['d'], (string)$b['d'])
                                 ?: strcmp((string)$a['doc_no'], (string)$b['doc_no']));
    }

    return [
        'head' => [
            'maker_id_no'    => $makerIdNo,
            'maker_name'     => $m['maker_id']     ?? $makerIdNo,
            'maker_full'     => $m['maker_id_all'] ?? null,
            'tax_id'         => $m['tax_id']       ?? null,
            'payment_method' => $m['payment_method'] ?? null,
            'net_days'       => $m['net_days']     ?? null,
            'address'        => $m['billing_address'] ?? ($m['invoice_address'] ?? null),
            'invoice_ym'     => $ym,
            'in_master'      => (bool)$m,
        ],
        'items'        => $items,
        'amount'       => $amt,
        'tax_amount'   => $tax,
        'total_amount' => $amt + $tax,
    ];
}

/* ============================================================
 * 應付：材料／其他採購（來源 purchase_request）
 *
 * 現場採購分兩種（使用者 2026-07-30 說明）：
 *   現金付款 → 採購自己做簡單的零用金記帳，**目前不經過會計**，所以不進應付。
 *   月結     → 要經過會計，才是這裡要收的應付。
 * purchase_request 沒有「結帳方式」這個結構化欄位（pay_method 是自由文字，
 * 提示字是「匯款／月結／現金」），所以用規則判定＋會計可逐單覆寫（acc_purc_flag）。
 * 判錯不會卡死：應付頁列得出被排除的單與排除原因，一鍵就能改判。
 * 之後採購模組穩定了，正解是在採購頁加一個結帳方式下拉，這裡再改讀那個欄位。
 *
 * 應付成立時點：**已下單之後**（ordered_at 有值或狀態已到 ordered 以後）。
 * 還在詢價／簽核／待下單的單子只是意向，不是負債，不列入應付。
 *
 * 帳款月份：優先用廠商發票日 invoice_date 的月份，沒有才用下單日 ordered_at 的月份，
 * 與加工費那側「優先用 invoice_ym、沒有才用 transfer_date」同一套邏輯。
 * ============================================================ */

/** 被視為現金／零用金的付款方式關鍵字（比對 purchase_request.pay_method 自由文字） */
function acc_purc_cash_keywords(): array
{
    return ['現金', '零用金', '小額', '代墊', 'petty', 'cash'];
}

/**
 * 判定一張採購單的結帳方式。
 * @param array       $r        purchase_request 的一列（要有 pay_method）
 * @param string|null $override acc_purc_flag.settle_mode，有值就以它為準
 * @return string 'CREDIT'（月結，進應付）或 'CASH'（現金／零用金，不進應付）
 */
function acc_purc_settle_mode(array $r, ?string $override = null): string
{
    $ov = strtoupper(trim((string)$override));
    if ($ov === 'CREDIT' || $ov === 'CASH') return $ov;
    $pm = trim((string)($r['pay_method'] ?? ''));
    if ($pm !== '') {
        foreach (acc_purc_cash_keywords() as $kw) {
            if (mb_stripos($pm, $kw) !== false) return 'CASH';
        }
    }
    return 'CREDIT';
}

/** 判定理由（給畫面顯示，讓會計看得出為什麼被排除／納入） */
function acc_purc_mode_reason(array $r, ?string $override = null): string
{
    if (in_array(strtoupper(trim((string)$override)), ['CREDIT', 'CASH'], true)) return '會計手動指定';
    $pm = trim((string)($r['pay_method'] ?? ''));
    if ($pm === '') return '付款方式未填，預設當月結';
    foreach (acc_purc_cash_keywords() as $kw) {
        if (mb_stripos($pm, $kw) !== false) return '付款方式「' . $pm . '」含「' . $kw . '」';
    }
    return '付款方式「' . $pm . '」';
}

/** 採購單是否已成立應付（已下單之後、金額不為 0、未作廢） */
function acc_purc_is_payable_stage(array $r): bool
{
    if ((int)($r['is_active'] ?? 1) !== 1) return false;
    if (abs((float)($r['grand_total'] ?? 0)) < 0.005) return false;
    $st = strtolower(trim((string)($r['status'] ?? '')));
    if (in_array($st, ['rejected', 'canceled'], true)) return false;
    if (!empty($r['ordered_at'])) return true;
    return in_array($st, ['ordered', 'partial', 'received', 'closed'], true);
}

/** 採購單的帳款月份（YYYY-MM）：發票日優先，其次下單日，最後建立日 */
function acc_purc_month(array $r): string
{
    foreach (['invoice_date', 'ordered_at', 'Created_At'] as $k) {
        $v = trim((string)($r[$k] ?? ''));
        if ($v !== '' && $v !== '0000-00-00' && strlen($v) >= 7) return substr($v, 0, 7);
    }
    return '';
}

/**
 * 取出採購應付的原始資料（已判好結帳方式與帳款月份、已算好已付金額）。
 * 這是採購側應付的唯一取數入口，彙總／明細／付款沖帳都吃它，口徑才不會各算各的。
 *
 * @param array $f vendor_id, ym_from, ym_to(YYYY-MM), req_id, include_cash(bool),
 *                 only_open(bool 只列還沒付完的), req_ids(array)
 */
function acc_purc_rows(PDO $db, array $f = []): array
{
    acc_ensure_schema($db);
    $where = ["p.is_active = 1"]; $params = [];
    if (!empty($f['vendor_id'])) { $where[] = "p.vendor_id = ?"; $params[] = $f['vendor_id']; }
    if (!empty($f['req_id']))    { $where[] = "p.req_id = ?";    $params[] = (int)$f['req_id']; }
    if (!empty($f['req_ids']) && is_array($f['req_ids'])) {
        $ids = array_values(array_filter(array_map('intval', $f['req_ids'])));
        if (!$ids) return [];
        $where[] = "p.req_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";
        foreach ($ids as $x) $params[] = $x;
    }

    $st = $db->prepare("
        SELECT p.req_id, p.req_no, p.title, p.status, p.vendor_id, p.vendor_name,
               p.tax_type, p.subtotal, p.tax_amount, p.grand_total,
               p.invoice_no, DATE_FORMAT(p.invoice_date,'%Y-%m-%d')  AS invoice_date,
               DATE_FORMAT(p.ordered_at,'%Y-%m-%d')                  AS ordered_at,
               DATE_FORMAT(p.Created_At,'%Y-%m-%d')                  AS Created_At,
               p.pay_status, DATE_FORMAT(p.pay_date,'%Y-%m-%d')      AS pay_date,
               p.pay_method, p.is_active, p.requester_name, p.dept_name,
               p.purpose_type, p.purpose_label, p.no_doc,
               DATE_FORMAT(p.order_date,'%Y-%m-%d')                  AS order_date,
               (SELECT GROUP_CONCAT(DISTINCT rc.erp_rcpt_no ORDER BY rc.erp_rcpt_no SEPARATOR '、') FROM purchase_receipt rc
                 WHERE rc.req_id = p.req_id AND rc.erp_rcpt_no IS NOT NULL AND rc.erp_rcpt_no <> '') AS erp_rcpt_nos,
               f.settle_mode AS flag_mode, f.reason AS flag_reason, f.set_by_name AS flag_by,
               COALESCE((SELECT SUM(a.amount) FROM acc_payment_alloc a
                         WHERE a.src_type='PURC' AND a.src_id = p.req_id), 0) AS paid_amt,
               (SELECT COUNT(*) FROM acc_payment_alloc a2
                 WHERE a2.src_type='PURC' AND a2.src_id = p.req_id)           AS pay_cnt
        FROM purchase_request p
        LEFT JOIN acc_purc_flag f ON f.req_id = p.req_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY p.req_id");
    $st->execute($params);

    $ymFrom = preg_match('/^\d{4}-\d{2}$/', (string)($f['ym_from'] ?? '')) ? $f['ym_from'] : '';
    $ymTo   = preg_match('/^\d{4}-\d{2}$/', (string)($f['ym_to'] ?? ''))   ? $f['ym_to']   : '';

    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // 「無申請單據」的進貨單（由 ERP 對帳單補登）：單據日期是 ERP 進貨日（order_date），ordered_at 只是補登當下的時間，
        // 拿它當帳款月份會讓舊月份的 II 進貨單永遠列不到
        if (!empty($r['no_doc']) && !empty($r['order_date'])) $r['ordered_at'] = $r['order_date'];
        $r['settle_mode']   = acc_purc_settle_mode($r, $r['flag_mode']);
        $r['mode_reason']   = acc_purc_mode_reason($r, $r['flag_mode']);
        $r['mode_manual']   = in_array(strtoupper(trim((string)$r['flag_mode'])), ['CREDIT', 'CASH'], true);
        $r['payable_stage'] = acc_purc_is_payable_stage($r);
        $r['billing_month'] = acc_purc_month($r);
        $r['subtotal']      = (float)$r['subtotal'];
        $r['tax_amount']    = (float)$r['tax_amount'];
        $r['grand_total']   = (float)$r['grand_total'];
        $r['paid_amt']      = (float)$r['paid_amt'];
        $r['pay_cnt']       = (int)$r['pay_cnt'];
        $r['open_amt']      = round($r['grand_total'] - $r['paid_amt'], 2);

        if (!$r['payable_stage']) continue;
        if ($r['settle_mode'] === 'CASH' && empty($f['include_cash'])) continue;
        if ($ymFrom !== '' && ($r['billing_month'] === '' || $r['billing_month'] < $ymFrom)) continue;
        if ($ymTo   !== '' && ($r['billing_month'] === '' || $r['billing_month'] > $ymTo))   continue;
        if (!empty($f['only_open']) && $r['open_amt'] <= 0.005) continue;
        $out[] = $r;
    }
    return $out;
}

/** 被排除在應付之外的採購單（現金／零用金），讓會計看得到並可改判 */
function acc_purc_cash_rows(PDO $db, array $f = []): array
{
    $rows = acc_purc_rows($db, array_merge($f, ['include_cash' => true, 'only_open' => false]));
    return array_values(array_filter($rows, fn($r) => $r['settle_mode'] === 'CASH'));
}

/** 會計覆寫某張採購單的結帳方式（現金⇄月結），寫稽核 */
function acc_purc_set_mode(PDO $db, int $reqId, string $mode, string $reason, ?array $user): array
{
    acc_ensure_schema($db);
    $mode = strtoupper(trim($mode));
    if ($reqId <= 0) return ['success' => false, 'message' => '缺少採購單'];
    if (!in_array($mode, ['CREDIT', 'CASH', 'AUTO'], true)) {
        return ['success' => false, 'message' => '結帳方式只能是 CREDIT（月結）／CASH（現金）／AUTO（回到自動判定）'];
    }
    $reason = trim($reason);
    if ($mode !== 'AUTO' && mb_strlen($reason) < 2) {
        return ['success' => false, 'message' => '請填寫原因（至少 2 個字），日後查帳要看得出為什麼這樣歸類'];
    }

    $st = $db->prepare("SELECT p.*, f.settle_mode AS flag_mode FROM purchase_request p
                        LEFT JOIN acc_purc_flag f ON f.req_id = p.req_id
                        WHERE p.req_id = ? LIMIT 1");
    $st->execute([$reqId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['success' => false, 'message' => '找不到採購單'];

    $old = acc_purc_settle_mode($r, $r['flag_mode']);
    $paid = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM acc_payment_alloc
                               WHERE src_type='PURC' AND src_id=" . (int)$reqId)->fetchColumn();
    if ($mode === 'CASH' && $paid > 0.005) {
        return ['success' => false, 'message' => '這張採購單已經有 ' . number_format($paid)
                . ' 元的付款沖帳紀錄，不能改判成現金；請先刪掉相關付款沖帳'];
    }

    try {
        $db->beginTransaction();
        if ($mode === 'AUTO') {
            $db->prepare("DELETE FROM acc_purc_flag WHERE req_id=?")->execute([$reqId]);
        } else {
            $db->prepare("INSERT INTO acc_purc_flag (req_id, settle_mode, reason, set_by, set_by_name, set_at)
                          VALUES (?,?,?,?,?,NOW())
                          ON DUPLICATE KEY UPDATE settle_mode=VALUES(settle_mode), reason=VALUES(reason),
                            set_by=VALUES(set_by), set_by_name=VALUES(set_by_name), set_at=NOW()")
               ->execute([$reqId, $mode, mb_substr($reason, 0, 200),
                          $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null]);
        }
        $st2 = $db->prepare("SELECT p.*, f.settle_mode AS flag_mode FROM purchase_request p
                             LEFT JOIN acc_purc_flag f ON f.req_id = p.req_id WHERE p.req_id=? LIMIT 1");
        $st2->execute([$reqId]);
        $new = acc_purc_settle_mode($st2->fetch(PDO::FETCH_ASSOC) ?: $r, null);
        if ($mode !== 'AUTO') $new = $mode;

        acc_audit($db, 'ACC_EDIT', 'purchase_request', $reqId, (string)$r['req_no'],
                  ['settle_mode' => ['old' => $old, 'new' => $new]],
                  $mode === 'AUTO' ? '取消手動指定，回到自動判定' : $reason, $user);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '設定失敗：' . $e->getMessage()];
    }
    $lbl = ['CREDIT' => '月結（列入應付）', 'CASH' => '現金／零用金（不列入應付）'];
    return ['success' => true, 'settle_mode' => $new,
            'message' => '已設定為 ' . ($lbl[$new] ?? $new)];
}

/* ── 付款單與沖帳 ─────────────────────────────────────────── */

/** 付款單號：PY + 民國年3碼 + MMDD + 3 碼流水（與收款單 RC 同一套規則） */
function acc_payment_next_no(PDO $db, string $date): string
{
    $y      = (int)substr($date, 0, 4) - 1911;
    $prefix = 'PY' . str_pad((string)$y, 3, '0', STR_PAD_LEFT) . substr($date, 5, 2) . substr($date, 8, 2);
    $st = $db->prepare("SELECT MAX(CAST(SUBSTRING(payment_no, 10) AS UNSIGNED)) FROM acc_payment WHERE payment_no LIKE ?");
    $st->execute([$prefix . '%']);
    return $prefix . str_pad((string)((int)$st->fetchColumn() + 1), 3, '0', STR_PAD_LEFT);
}

/** 某廠商還沒付完的採購單（供付款沖帳挑選；編輯中的付款單要把自己已沖的算回額度） */
function acc_open_purchases(PDO $db, string $vendorId, ?int $includePaymentId = null): array
{
    $rows = acc_purc_rows($db, ['vendor_id' => $vendorId]);
    if (!$rows) return [];
    $ids = array_column($rows, 'req_id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $st  = $db->prepare("SELECT src_id, COALESCE(SUM(amount),0) AS amt FROM acc_payment_alloc
                         WHERE src_type='PURC' AND payment_id = ? AND src_id IN ($in) GROUP BY src_id");
    $st->execute(array_merge([$includePaymentId ?? 0], $ids));
    $mine = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $mine[(int)$x['src_id']] = (float)$x['amt'];

    $out = [];
    foreach ($rows as $r) {
        $r['this_paid'] = $mine[(int)$r['req_id']] ?? 0.0;
        $r['available'] = round($r['open_amt'] + $r['this_paid'], 2);
        if ($r['available'] <= 0.005) continue;
        $out[] = $r;
    }
    return $out;
}

/**
 * 加工移轉憑單（J單）側的應付：以「廠商＋帳款月份」為沖帳單位（src_type='TLOG'，src_id＝YYYYMM 整數）。
 * 口徑與 acc_ap_summary 的 TLOG 區一致（bill_ym 優先、否則移轉日月份，金額為 0 的不算）。
 * 同一個 src_id 會出現在不同廠商，所以已沖金額一律 JOIN acc_payment 限定同廠商。
 */
function acc_tlog_month_rows(PDO $db, string $vendorId): array
{
    if (trim($vendorId) === '') return [];
    $st = $db->prepare("
        SELECT COALESCE(NULLIF(t.bill_ym,''), DATE_FORMAT(t.transfer_date,'%Y%m')) AS ym,
               COUNT(*) AS cnt,
               SUM(COALESCE(t.process_amount,0)) AS sub,
               SUM(COALESCE(t.tax_amount,0))     AS tax
        FROM bom_ing_transfer_log t
        WHERE t.maker_from = ? AND COALESCE(t.process_amount,0) <> 0
        GROUP BY ym ORDER BY ym");
    $st->execute([$vendorId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function acc_tlog_paid_map(PDO $db, string $vendorId, int $excludePaymentId = 0): array
{
    $st = $db->prepare("SELECT a.src_id, COALESCE(SUM(a.amount),0) AS amt
                        FROM acc_payment_alloc a JOIN acc_payment p ON p.payment_id = a.payment_id
                        WHERE a.src_type='TLOG' AND p.vendor_id = ? AND a.payment_id <> ?
                        GROUP BY a.src_id");
    $st->execute([$vendorId, $excludePaymentId]);
    $m = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $m[(int)$x['src_id']] = (float)$x['amt'];
    return $m;
}

function acc_open_tlog(PDO $db, string $vendorId, ?int $includePaymentId = null): array
{
    $rows = acc_tlog_month_rows($db, $vendorId);
    if (!$rows) return [];
    $others = acc_tlog_paid_map($db, $vendorId, (int)($includePaymentId ?? 0));
    $mine = [];
    if ($includePaymentId) {
        $st = $db->prepare("SELECT src_id, SUM(amount) amt FROM acc_payment_alloc
                            WHERE payment_id=? AND src_type='TLOG' GROUP BY src_id");
        $st->execute([$includePaymentId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $mine[(int)$x['src_id']] = (float)$x['amt'];
    }
    $out = [];
    foreach ($rows as $r) {
        $ym   = (int)$r['ym'];
        $sub  = round((float)$r['sub'], 2);
        $tax  = round((float)$r['tax'], 2);
        $gt   = round($sub + $tax, 2);
        $oth  = $others[$ym] ?? 0.0;
        $mineAmt = $mine[$ym] ?? 0.0;
        $avail = round($gt - $oth, 2);
        if ($avail <= 0.005 && $mineAmt <= 0.005) continue;
        $ymS = substr((string)$ym, 0, 4) . '-' . substr((string)$ym, 4, 2);
        $out[] = ['src' => 'TLOG', 'req_id' => $ym, 'req_no' => '加工移轉 ' . $ymS,
                  'title' => 'J單 ' . (int)$r['cnt'] . ' 筆', 'billing_month' => $ymS, 'invoice_no' => '',
                  'subtotal' => $sub, 'tax_amount' => $tax, 'grand_total' => $gt,
                  'paid_amt' => $oth + $mineAmt, 'this_paid' => $mineAmt, 'available' => $avail];
    }
    return $out;
}

/** 建立或更新付款單（不含沖帳明細，沖帳走 acc_payment_alloc_save） */
function acc_payment_save(PDO $db, array $d, string $userId): array
{
    acc_ensure_schema($db);
    $id   = (int)($d['payment_id'] ?? 0);
    $name = trim((string)($d['vendor_name'] ?? ''));
    $date = trim((string)($d['pay_date'] ?? ''));
    $amt  = (float)($d['amount'] ?? 0);

    if ($name === '')                                return ['success' => false, 'message' => '請填廠商'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return ['success' => false, 'message' => '出帳日格式錯誤'];
    if ($amt <= 0)                                   return ['success' => false, 'message' => '付款金額必須大於 0'];

    $vid = trim((string)($d['vendor_id'] ?? ''));
    if ($vid === '') {
        $stv = $db->prepare("SELECT maker_id_no FROM maker_list WHERE maker_id = ? LIMIT 1");
        $stv->execute([$name]);
        $vid = (string)($stv->fetchColumn() ?: '');
    }

    $method = trim((string)($d['method'] ?? '匯款'));
    $fee    = (float)($d['fee'] ?? 0);
    $bank   = trim((string)($d['bank'] ?? ''));
    $ckNo   = trim((string)($d['check_no'] ?? ''));
    $ckDue  = trim((string)($d['check_due'] ?? ''));
    $note   = trim((string)($d['note'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ckDue)) $ckDue = null;

    try {
        $db->beginTransaction();
        if ($id > 0) {
            $alloc = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM acc_payment_alloc
                                        WHERE payment_id = " . (int)$id)->fetchColumn();
            if ($amt < $alloc - 0.005) {
                $db->rollBack();
                return ['success' => false, 'message' => '付款金額 ' . number_format($amt)
                        . ' 小於已沖帳金額 ' . number_format($alloc) . '，請先調整沖帳明細'];
            }
            $st = $db->prepare("UPDATE acc_payment SET vendor_id=?, vendor_name=?, pay_date=?, method=?,
                                amount=?, fee=?, bank=?, check_no=?, check_due=?, note=?,
                                Modified_By=?, Modified_At=NOW() WHERE payment_id=?");
            $st->execute([$vid ?: null, $name, $date, $method, $amt, $fee, $bank ?: null,
                          $ckNo ?: null, $ckDue, $note ?: null, $userId, $id]);
            $db->commit();
            // 出帳日可能被改過，付款狀態要跟著重算
            acc_purc_sync_pay_status($db, acc_payment_req_ids($db, $id));
            return ['success' => true, 'payment_id' => $id, 'message' => '已更新付款單'];
        }

        $no = acc_payment_next_no($db, $date);
        $st = $db->prepare("INSERT INTO acc_payment
                            (payment_no, vendor_id, vendor_name, pay_date, method, amount,
                             fee, bank, check_no, check_due, note, Created_By)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $st->execute([$no, $vid ?: null, $name, $date, $method, $amt, $fee, $bank ?: null,
                      $ckNo ?: null, $ckDue, $note ?: null, $userId]);
        $newId = (int)$db->lastInsertId();
        $db->commit();
        return ['success' => true, 'payment_id' => $newId, 'payment_no' => $no,
                'message' => '已建立付款單 ' . $no];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '存檔失敗：' . $e->getMessage()];
    }
}

/** 某張付款單沖到的採購單 req_id 清單 */
function acc_payment_req_ids(PDO $db, int $paymentId): array
{
    $st = $db->prepare("SELECT DISTINCT src_id FROM acc_payment_alloc WHERE payment_id=? AND src_type='PURC'");
    $st->execute([$paymentId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * 寫入付款沖帳明細（整批取代該付款單原有的沖帳）。
 * 檢查：沖帳總額 ≤ 付款金額、每張採購單不可超付、採購單廠商需與付款單一致、
 * 現金／零用金採購單不可沖（那本來就不經過會計）。
 */
function acc_payment_alloc_save(PDO $db, int $paymentId, array $allocs, string $userId): array
{
    acc_ensure_schema($db);
    if ($paymentId <= 0) return ['success' => false, 'message' => '缺少付款單'];

    $st = $db->prepare("SELECT * FROM acc_payment WHERE payment_id=? LIMIT 1");
    $st->execute([$paymentId]);
    $pay = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pay) return ['success' => false, 'message' => '找不到付款單'];

    $clean = []; $cleanT = [];
    foreach ($allocs as $a) {
        $rid = (int)($a['req_id'] ?? $a['src_id'] ?? 0);
        $amt = round((float)($a['amount'] ?? 0), 2);
        if ($rid <= 0 || abs($amt) < 0.005) continue;
        if (strtoupper((string)($a['src'] ?? '')) === 'TLOG') $cleanT[$rid] = ($cleanT[$rid] ?? 0) + $amt;
        else $clean[$rid] = ($clean[$rid] ?? 0) + $amt;
    }
    $sum = array_sum($clean) + array_sum($cleanT);
    if ($sum > (float)$pay['amount'] + 0.005) {
        return ['success' => false, 'message' => '沖帳總額 ' . number_format($sum)
                . ' 超過付款金額 ' . number_format((float)$pay['amount'])];
    }

    $before = acc_payment_req_ids($db, $paymentId);
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM acc_payment_alloc WHERE payment_id=?")->execute([$paymentId]);
        $ins = $db->prepare("INSERT INTO acc_payment_alloc (payment_id, src_type, src_id, amount, Created_By)
                             VALUES (?,'PURC',?,?,?)");
        foreach ($clean as $rid => $amt) {
            $rows = acc_purc_rows($db, ['req_id' => $rid, 'include_cash' => true]);
            $r = $rows[0] ?? null;
            if (!$r) {
                $db->rollBack();
                return ['success' => false, 'message' => "採購單 #{$rid} 不存在、已作廢，或尚未下單（未成立應付）"];
            }
            if ($r['settle_mode'] === 'CASH') {
                $db->rollBack();
                return ['success' => false, 'message' => '採購單 ' . $r['req_no']
                        . ' 是現金／零用金（' . $r['mode_reason'] . '），不經過會計付款；'
                        . '若判定有誤請先在應付頁把它改判成月結'];
            }
            if (trim((string)$r['vendor_id']) !== '' && trim((string)$pay['vendor_id']) !== ''
                && trim((string)$r['vendor_id']) !== trim((string)$pay['vendor_id'])) {
                $db->rollBack();
                return ['success' => false, 'message' => '採購單 ' . $r['req_no'] . ' 的廠商（'
                        . $r['vendor_name'] . '）與付款單（' . $pay['vendor_name'] . '）不符'];
            }
            // 這張單扣掉「本付款單以外」的已沖金額，才是這次可沖的上限
            $stO = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM acc_payment_alloc
                                 WHERE src_type='PURC' AND src_id=? AND payment_id<>?");
            $stO->execute([$rid, $paymentId]);
            $others = (float)$stO->fetchColumn();
            $open   = round((float)$r['grand_total'] - $others, 2);
            if ($amt > $open + 0.005) {
                $db->rollBack();
                return ['success' => false, 'message' => '採購單 ' . $r['req_no'] . ' 未付餘額只有 '
                        . number_format($open) . '，不可沖 ' . number_format($amt)];
            }
            $ins->execute([$paymentId, $rid, $amt, $userId]);
        }
        if ($cleanT) {
            $insT = $db->prepare("INSERT INTO acc_payment_alloc (payment_id, src_type, src_id, amount, Created_By)
                                  VALUES (?,'TLOG',?,?,?)");
            $openT = [];
            foreach (acc_open_tlog($db, trim((string)$pay['vendor_id']), null) as $o) $openT[(int)$o['req_id']] = $o;
            foreach ($cleanT as $ym => $amt) {
                if (!isset($openT[$ym])) {
                    $db->rollBack();
                    return ['success' => false, 'message' => '加工移轉 ' . $ym . ' 查無該廠商的應付（或已沖完）'];
                }
                // 本單舊的沖帳已在上方 DELETE 清掉，available 即為這次可沖上限
                $open = (float)$openT[$ym]['available'];
                if ($amt > $open + 0.005) {
                    $db->rollBack();
                    return ['success' => false, 'message' => $openT[$ym]['req_no'] . ' 未付餘額只有 '
                            . number_format($open) . '，不可沖 ' . number_format($amt)];
                }
                $insT->execute([$paymentId, $ym, $amt, $userId]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '沖帳失敗：' . $e->getMessage()];
    }

    // 這次沖到的、以及被拿掉的採購單，付款狀態都要重算
    acc_purc_sync_pay_status($db, array_values(array_unique(array_merge($before, array_keys($clean)))));

    $left = round((float)$pay['amount'] - $sum, 2);
    return ['success' => true, 'allocated' => $sum, 'unallocated' => $left, 'count' => count($clean),
            'message' => '已沖帳 ' . count($clean) . ' 張採購單、合計 ' . number_format($sum)
                       . ($left > 0.005 ? '，尚有 ' . number_format($left) . ' 元未分配（暫付款）' : '')];
}

/**
 * 依會計的沖帳結果回寫 purchase_request.pay_status／pay_date／pay_method。
 * 使用者已拍板：月結採購走會計，所以會計的沖帳就是付款狀態的唯一真相，
 * 採購頁只顯示結果，不再自己判一套。現金單不經會計，這裡完全不碰。
 */
function acc_purc_sync_pay_status(PDO $db, array $reqIds): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $reqIds))));
    if (!$ids) return 0;
    $n = 0;
    foreach ($ids as $rid) {
        $rows = acc_purc_rows($db, ['req_id' => $rid, 'include_cash' => true]);
        $r = $rows[0] ?? null;
        if (!$r || $r['settle_mode'] === 'CASH') continue;   // 現金單不碰
        $st = $db->prepare("SELECT COALESCE(SUM(a.amount),0) AS paid, MAX(p.pay_date) AS last_date,
                                   SUBSTRING_INDEX(GROUP_CONCAT(p.method ORDER BY p.pay_date DESC), ',', 1) AS last_method
                            FROM acc_payment_alloc a JOIN acc_payment p ON p.payment_id = a.payment_id
                            WHERE a.src_type='PURC' AND a.src_id = ?");
        $st->execute([$rid]);
        $x    = $st->fetch(PDO::FETCH_ASSOC) ?: ['paid' => 0, 'last_date' => null, 'last_method' => null];
        $paid = (float)$x['paid'];
        $full = ($paid >= (float)$r['grand_total'] - 0.005) && $paid > 0.005;

        $db->prepare("UPDATE purchase_request SET pay_status=?, pay_date=?, pay_method=? WHERE req_id=?")
           ->execute([$full ? 'paid' : 'unpaid',
                      $full ? ($x['last_date'] ?: null) : null,
                      $paid > 0.005 ? ($x['last_method'] ?: $r['pay_method']) : $r['pay_method'],
                      $rid]);
        $n++;
    }
    return $n;
}

/** 付款單清單（含已沖／未分配金額） */
function acc_payment_list(PDO $db, array $f): array
{
    acc_ensure_schema($db);
    $where = []; $params = [];
    if (!empty($f['date_from'])) { $where[] = "p.pay_date >= ?"; $params[] = $f['date_from']; }
    if (!empty($f['date_to']))   { $where[] = "p.pay_date <= ?"; $params[] = $f['date_to']; }
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $where[] = "(p.payment_no LIKE ? OR p.vendor_name LIKE ? OR p.vendor_id LIKE ? OR p.bank LIKE ? OR p.check_no LIKE ?)";
        for ($i = 0; $i < 5; $i++) $params[] = '%' . $kw . '%';
    }
    $ws = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $st = $db->prepare("SELECT p.*,
                          COALESCE((SELECT SUM(a.amount) FROM acc_payment_alloc a
                                    WHERE a.payment_id = p.payment_id), 0) AS allocated,
                          (SELECT COUNT(*) FROM acc_payment_alloc a2
                           WHERE a2.payment_id = p.payment_id) AS alloc_cnt
                        FROM acc_payment p $ws
                        ORDER BY p.pay_date DESC, p.payment_id DESC");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['amount']      = (float)$r['amount'];
        $r['fee']         = (float)$r['fee'];
        $r['allocated']   = (float)$r['allocated'];
        $r['alloc_cnt']   = (int)$r['alloc_cnt'];
        $r['unallocated'] = round($r['amount'] - $r['allocated'], 2);
    }
    unset($r);
    if (!empty($f['only_unalloc'])) {
        $rows = array_values(array_filter($rows, fn($r) => $r['unallocated'] > 0.005));
    }

    $summary = ['count' => count($rows), 'amount' => 0.0, 'allocated' => 0.0, 'unallocated' => 0.0, 'fee' => 0.0];
    foreach ($rows as $r) {
        $summary['amount']      += $r['amount'];
        $summary['allocated']   += $r['allocated'];
        $summary['unallocated'] += $r['unallocated'];
        $summary['fee']         += $r['fee'];
    }

    $total   = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage === 0) return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0, 'summary' => $summary];
    if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
    $page = max(1, (int)($f['page'] ?? 1));
    return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => $total, 'page' => $page, 'per_page' => $perPage, 'summary' => $summary];
}

/** 某付款單的沖帳明細（帶採購單資訊） */
function acc_payment_allocs(PDO $db, int $paymentId): array
{
    $st = $db->prepare("SELECT a.alloc_id, a.src_type, a.src_id AS req_id, a.amount,
                               p.req_no, p.title, p.grand_total, p.status,
                               DATE_FORMAT(p.invoice_date,'%Y-%m-%d') AS invoice_date, p.invoice_no
                        FROM acc_payment_alloc a
                        LEFT JOIN purchase_request p ON p.req_id = a.src_id
                        WHERE a.payment_id = ? AND a.src_type='PURC'
                        ORDER BY p.invoice_date, a.alloc_id");
    $st->execute([$paymentId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['amount'] = (float)$r['amount']; $r['grand_total'] = (float)$r['grand_total']; }
    unset($r);
    return $rows;
}

/** 刪除付款單（連同沖帳明細），並把受影響的採購單付款狀態重算回去 */
function acc_payment_delete(PDO $db, int $paymentId, string $userId): array
{
    if ($paymentId <= 0) return ['success' => false, 'message' => '缺少付款單'];
    $ids = acc_payment_req_ids($db, $paymentId);
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM acc_payment_alloc WHERE payment_id=?")->execute([$paymentId]);
        $st = $db->prepare("DELETE FROM acc_payment WHERE payment_id=?");
        $st->execute([$paymentId]);
        $n = $st->rowCount();
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '刪除失敗：' . $e->getMessage()];
    }
    acc_purc_sync_pay_status($db, $ids);
    return ['success' => true, 'deleted' => $n,
            'message' => $n ? '已刪除付款單與其沖帳明細，相關採購單付款狀態已重算' : '找不到該付款單'];
}

/* ============================================================
 * 單據快搜（對帳神器）
 *
 * 使用情境：客戶／廠商拿一張紙本單據或對帳單來，上面可能只有
 * 一個單號、一個金額、一個料號或一個日期。這支函式用同一個關鍵字
 * 跨「出貨單／退貨單／發票／折讓單／收款單／加工移轉單」全找一遍，
 * 並直接告訴你每一筆「算在哪個客戶／廠商的哪個帳款月份」，
 * 免得人工翻月份猜。純數字關鍵字會額外做金額比對（含容差）。
 * ============================================================ */
function acc_doc_lookup(PDO $db, string $kw, array $opt = []): array
{
    $kw = trim($kw);
    if ($kw === '') return ['groups' => [], 'summary' => ['total' => 0]];

    $like    = '%' . $kw . '%';
    $isNum   = (bool)preg_match('/^\d{1,12}(\.\d+)?$/', str_replace(',', '', $kw));
    $num     = $isNum ? (float)str_replace(',', '', $kw) : 0.0;
    $tol     = max(1.0, $num * 0.005);           // 金額容差 0.5%，至少 1 元
    $limit   = (int)($opt['limit'] ?? 60);
    $global  = acc_global_cutoff($db);

    // 客戶結帳日（算帳款月份要用；含別名與臨時結帳日）
    $cust = acc_customer_by_name($db);
    // 已開發票的憑證 → 讓結果能顯示「已開在哪張發票上」
    $used = acc_invoiced_src_map($db);

    $groups = [];

    /* ── 出貨單 ── */
    $sql = "SELECT il.IS_id, il.IS_number, DATE_FORMAT(il.Order_date,'%Y-%m-%d') AS d,
                   il.Client_name, il.Product_id, il.Specification, il.Qty, il.Unit_price,
                   il.billing_month_override, il.Note, ot.Order_oo
            FROM is_list il
            LEFT JOIN order_track ot ON ot.Order_id = il.Order_id
            WHERE il.IS_number LIKE ? OR il.Client_name LIKE ? OR il.Product_id LIKE ?
                  OR il.Specification LIKE ? OR il.Note LIKE ?"
         . ($isNum ? " OR ABS(il.Qty * il.Unit_price - ?) <= ? OR il.Qty = ?" : "")
         . " ORDER BY il.Order_date DESC LIMIT " . $limit;
    $p = [$like, $like, $like, $like, $like];
    if ($isNum) { $p[] = $num; $p[] = $tol; $p[] = (int)$num; }
    $st = $db->prepare($sql); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $name = trim((string)$r['Client_name']);
        $bm   = trim((string)$r['billing_month_override']);
        $auto = acc_bm_for($db, $r['d'], $cust[$name] ?? null, $global);
        $u    = $used['IS-' . (int)$r['IS_id']] ?? null;
        $groups['ship'][] = [
            'kind' => 'ship', 'id' => (int)$r['IS_id'], 'no' => $r['IS_number'], 'date' => $r['d'],
            'party' => $name, 'party_kind' => '客戶',
            'product_id' => $r['Product_id'], 'spec' => $r['Specification'],
            'qty' => (int)$r['Qty'], 'unit_price' => (float)$r['Unit_price'],
            'amount' => (float)$r['Qty'] * (float)$r['Unit_price'],
            'billing_month' => ($bm !== '' ? $bm : $auto),
            'auto_month' => $auto, 'overridden' => ($bm !== ''),
            'order_oo' => $r['Order_oo'], 'note' => $r['Note'],
            'invoiced' => $u ? ($u['invoice_no'] ?: '#' . $u['invoice_id']) : null,
            'can_edit_month' => !$u,     // 已開發票的不可再改月份
        ];
    }

    /* ── 退貨單 ── */
    $sql = "SELECT it.IR_id, it.IR_no, DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d,
                   it.Client_name, it.d_id, it.Specification, it.Qty, it.Unit_price,
                   it.billing_month_override, it.IR_ps
            FROM ir_track it
            WHERE it.IR_no LIKE ? OR it.Client_name LIKE ? OR it.d_id LIKE ?
                  OR it.Specification LIKE ? OR it.IR_ps LIKE ? OR it.C_IR LIKE ?"
         . ($isNum ? " OR ABS(it.Qty * it.Unit_price - ?) <= ? OR it.Qty = ?" : "")
         . " ORDER BY it.IR_date DESC LIMIT " . $limit;
    $p = [$like, $like, $like, $like, $like, $like];
    if ($isNum) { $p[] = $num; $p[] = $tol; $p[] = (int)$num; }
    $st = $db->prepare($sql); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $name = trim((string)$r['Client_name']);
        $bm   = trim((string)$r['billing_month_override']);
        $auto = acc_bm_for($db, $r['d'], $cust[$name] ?? null, $global);
        $u    = $used['IR-' . (int)$r['IR_id']] ?? null;
        $groups['return'][] = [
            'kind' => 'return', 'id' => (int)$r['IR_id'], 'no' => $r['IR_no'], 'date' => $r['d'],
            'party' => $name, 'party_kind' => '客戶',
            'product_id' => $r['d_id'], 'spec' => $r['Specification'],
            'qty' => -(int)$r['Qty'], 'unit_price' => (float)$r['Unit_price'],
            'amount' => -((float)$r['Qty'] * (float)$r['Unit_price']),
            'billing_month' => ($bm !== '' ? $bm : $auto),
            'auto_month' => $auto, 'overridden' => ($bm !== ''),
            'note' => $r['IR_ps'],
            'invoiced' => $u ? ($u['invoice_no'] ?: '#' . $u['invoice_id']) : null,
            'can_edit_month' => !$u,
        ];
    }

    /* ── 發票／折讓單 ── */
    try {
        acc_ensure_schema($db);
        $sql = "SELECT i.*, COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a
                                      WHERE a.invoice_id = i.invoice_id),0) AS paid
                FROM acc_invoice i
                WHERE i.invoice_no LIKE ? OR i.customer_name LIKE ? OR i.customer_full LIKE ?
                      OR i.tax_id LIKE ?"
             . ($isNum ? " OR ABS(i.total_amount - ?) <= ? OR ABS(i.sales_amount - ?) <= ?" : "")
             . " ORDER BY i.invoice_date DESC, i.invoice_id DESC LIMIT " . $limit;
        $p = [$like, $like, $like, $like];
        if ($isNum) { $p[] = $num; $p[] = $tol; $p[] = $num; $p[] = $tol; }
        $st = $db->prepare($sql); $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $groups['invoice'][] = [
                'kind' => ($r['doc_type'] === 'ALLOWANCE') ? 'allowance' : 'invoice',
                'id' => (int)$r['invoice_id'], 'no' => $r['invoice_no'] ?: '#' . $r['invoice_id'],
                'date' => $r['invoice_date'], 'party' => $r['customer_name'], 'party_kind' => '客戶',
                'billing_month' => $r['billing_month'], 'status' => $r['status'],
                'amount' => (float)$r['total_amount'], 'sales' => (float)$r['sales_amount'],
                'tax' => (float)$r['tax_amount'], 'paid' => (float)$r['paid'],
                'open' => round((float)$r['total_amount'] - (float)$r['paid'], 2),
                'tax_id' => $r['tax_id'], 'can_edit_month' => false,
            ];
        }
    } catch (Throwable $e) { /* 表還沒建就略過 */ }

    /* ── 收款單 ── */
    try {
        $sql = "SELECT r.*, COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a
                                      WHERE a.receipt_id = r.receipt_id),0) AS allocated
                FROM acc_receipt r
                WHERE r.receipt_no LIKE ? OR r.customer_name LIKE ? OR r.bank LIKE ?
                      OR r.check_no LIKE ?"
             . ($isNum ? " OR ABS(r.amount - ?) <= ?" : "")
             . " ORDER BY r.receipt_date DESC LIMIT " . $limit;
        $p = [$like, $like, $like, $like];
        if ($isNum) { $p[] = $num; $p[] = $tol; }
        $st = $db->prepare($sql); $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $groups['receipt'][] = [
                'kind' => 'receipt', 'id' => (int)$r['receipt_id'], 'no' => $r['receipt_no'],
                'date' => $r['receipt_date'], 'party' => $r['customer_name'], 'party_kind' => '客戶',
                'amount' => (float)$r['amount'], 'allocated' => (float)$r['allocated'],
                'open' => round((float)$r['amount'] - (float)$r['allocated'], 2),
                'method' => $r['method'], 'check_no' => $r['check_no'],
                'can_edit_month' => false,
            ];
        }
    } catch (Throwable $e) { }

    /* ── 加工移轉單（應付側）── */
    $sql = "SELECT t.transfer_id, t.transfer_no, DATE_FORMAT(t.transfer_date,'%Y-%m-%d') AS d,
                   t.maker_from, t.bom, t.product_id, t.transfer_qty,
                   COALESCE(t.modified_unit_price, t.price) AS up,
                   t.process_amount, t.tax_amount,
                   DATE_FORMAT(t.invoice_date,'%Y-%m-%d') AS inv_date, t.invoice_ym, t.bill_ym, t.bill_ym_manual,
                   t.note, t.order_no, m.maker_id, m.maker_id_all
            FROM bom_ing_transfer_log t
            LEFT JOIN maker_list m ON m.maker_id_no = t.maker_from
            WHERE COALESCE(t.process_amount,0) <> 0
              AND (t.transfer_no LIKE ? OR t.bom LIKE ? OR t.product_id LIKE ?
                   OR t.maker_from LIKE ? OR m.maker_id LIKE ? OR m.maker_id_all LIKE ?
                   OR t.order_no LIKE ? OR t.note LIKE ?"
         . ($isNum ? " OR ABS(t.process_amount - ?) <= ? OR t.transfer_qty = ?" : "")
         . ") ORDER BY t.transfer_date DESC LIMIT " . $limit;
    $p = [$like, $like, $like, $like, $like, $like, $like, $like];
    if ($isNum) { $p[] = $num; $p[] = $tol; $p[] = (int)$num; }
    $st = $db->prepare($sql); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ym  = trim((string)$r['bill_ym']);
        $ymF = (strlen($ym) === 6) ? substr($ym, 0, 4) . '-' . substr($ym, 4, 2) : '';
        $groups['process'][] = [
            'kind' => 'process', 'id' => (int)$r['transfer_id'], 'no' => $r['transfer_no'],
            'date' => $r['d'], 'party' => $r['maker_id'] ?: $r['maker_from'], 'party_kind' => '廠商',
            'party_id' => $r['maker_from'], 'party_full' => $r['maker_id_all'],
            'bom' => $r['bom'], 'product_id' => $r['product_id'],
            'qty' => (int)$r['transfer_qty'], 'unit_price' => (float)$r['up'],
            'amount' => (float)$r['process_amount'], 'tax' => (float)$r['tax_amount'],
            'billing_month' => ($ymF !== '' ? $ymF : substr((string)$r['d'], 0, 7)),
            'auto_month' => substr((string)$r['d'], 0, 7),
            'overridden' => ((int)$r['bill_ym_manual'] === 1),
            'inv_date' => $r['inv_date'], 'note' => $r['note'], 'order_no' => $r['order_no'],
            'can_edit_month' => true,
        ];
    }

    // 金額完全相符的排最前面（對紙本時最想先看到的就是這些），其餘依日期新到舊。
    // 另外標出哪些分組撞到 LIMIT——不可靜默截斷，否則使用者以為就這些。
    $truncated = [];
    foreach ($groups as $k => &$g) {
        if (count($g) >= $limit) $truncated[$k] = true;
        usort($g, function ($a, $b) use ($isNum, $num, $tol) {
            if ($isNum) {
                $ha = (abs(abs((float)($a['amount'] ?? 0)) - $num) <= $tol) ? 1 : 0;
                $hb = (abs(abs((float)($b['amount'] ?? 0)) - $num) <= $tol) ? 1 : 0;
                if ($ha !== $hb) return $hb - $ha;
            }
            return strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? ''));
        });
    }
    unset($g);

    $cnt = 0;
    foreach ($groups as $g) $cnt += count($g);
    return ['groups' => $groups, 'keyword' => $kw, 'is_amount_search' => $isNum,
            'limit' => $limit, 'truncated' => $truncated,
            'summary' => ['total' => $cnt,
                          'ship'    => count($groups['ship'] ?? []),
                          'return'  => count($groups['return'] ?? []),
                          'invoice' => count($groups['invoice'] ?? []),
                          'receipt' => count($groups['receipt'] ?? []),
                          'process' => count($groups['process'] ?? [])]];
}

/* ============================================================
 * 帳款月份調整
 *
 * 為什麼需要：出貨或收貨日期超過結帳日時，系統會自動歸到下個月，
 * 但對方（客戶或廠商）可能認定算本月帳。這時要能人工指定。
 *
 * 應收側：改 is_list / ir_track 的 billing_month_override（留空＝恢復自動計算）。
 *         已開過發票的憑證不可改月份——金額已經在發票上了，改月份會讓
 *         對帳單與發票對不起來；要改請先作廢發票。
 * 應付側：改 bom_ing_transfer_log.invoice_ym（廠商發票年月，本來就是這個欄位的語意）。
 * ============================================================ */

/** 可調整帳款月份的單據搜尋（應收：出貨＋退貨；應付：加工移轉單） */
function acc_billing_search(PDO $db, array $f): array
{
    $side = ($f['side'] ?? 'ar') === 'ap' ? 'ap' : 'ar';
    $kw   = trim((string)($f['kw'] ?? ''));
    $from = trim((string)($f['date_from'] ?? ''));
    $to   = trim((string)($f['date_to'] ?? ''));
    $bm   = trim((string)($f['billing_month'] ?? ''));
    $onlyOvr = !empty($f['only_override']);
    $limit   = 300;
    $global  = acc_global_cutoff($db);

    $rows = [];

    if ($side === 'ar') {
        $cust = acc_customer_by_name($db);              // 含別名
        $used = acc_invoiced_src_map($db);

        foreach ([['is', 'is_list'], ['ir', 'ir_track']] as [$t, $tbl]) {
            $isShip = ($t === 'is');
            $w = []; $p = [];
            if ($isShip) {
                $sel = "il.IS_id AS id, il.IS_number AS no, DATE_FORMAT(il.Order_date,'%Y-%m-%d') AS d,
                        il.Client_name AS party, il.Product_id AS pid, il.Specification AS spec,
                        il.Qty AS qty, il.Unit_price AS up, il.billing_month_override AS ovr";
                $tb  = "is_list il"; $dcol = 'il.Order_date';
                if ($kw !== '') { $w[] = "(il.IS_number LIKE ? OR il.Client_name LIKE ? OR il.Product_id LIKE ?)";
                                  $p = array_merge($p, ["%$kw%", "%$kw%", "%$kw%"]); }
            } else {
                $sel = "it.IR_id AS id, it.IR_no AS no, DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d,
                        it.Client_name AS party, it.d_id AS pid, it.Specification AS spec,
                        it.Qty AS qty, it.Unit_price AS up, it.billing_month_override AS ovr";
                $tb  = "ir_track it"; $dcol = 'it.IR_date';
                if ($kw !== '') { $w[] = "(it.IR_no LIKE ? OR it.Client_name LIKE ? OR it.d_id LIKE ?)";
                                  $p = array_merge($p, ["%$kw%", "%$kw%", "%$kw%"]); }
            }
            if ($from !== '') { $w[] = "$dcol >= ?"; $p[] = $from; }
            if ($to   !== '') { $w[] = "$dcol <= ?"; $p[] = $to; }
            $ws = $w ? 'WHERE ' . implode(' AND ', $w) : '';
            $st = $db->prepare("SELECT $sel FROM $tb $ws ORDER BY $dcol DESC LIMIT $limit");
            $st->execute($p);

            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $amt = (float)$r['qty'] * (float)$r['up'];
                if (abs($amt) < 0.0001) continue;
                $name = trim((string)$r['party']);
                $o    = trim((string)$r['ovr']);
                $auto = acc_bm_for($db, $r['d'], $cust[$name] ?? null, $global);
                $cur  = ($o !== '' ? $o : $auto);
                if ($bm !== '' && $cur !== $bm) continue;
                if ($onlyOvr && $o === '') continue;
                $u = $used[strtoupper($t) . '-' . (int)$r['id']] ?? null;
                $rows[] = [
                    'src_type' => strtoupper($t), 'id' => (int)$r['id'], 'no' => $r['no'],
                    'kind' => $isShip ? 'ship' : 'return', 'date' => $r['d'],
                    'party' => $name, 'product_id' => $r['pid'], 'spec' => $r['spec'],
                    'qty' => $isShip ? (int)$r['qty'] : -(int)$r['qty'],
                    'amount' => $isShip ? $amt : -$amt,
                    'auto_month' => $auto, 'override' => $o, 'billing_month' => $cur,
                    'overridden' => ($o !== ''),
                    'invoiced' => $u ? ($u['invoice_no'] ?: '#' . $u['invoice_id']) : null,
                    'locked' => (bool)$u,
                ];
            }
        }
    } else {
        $w = ["COALESCE(t.process_amount,0) <> 0"]; $p = [];
        if ($kw !== '') {
            $w[] = "(t.transfer_no LIKE ? OR t.bom LIKE ? OR t.product_id LIKE ?
                     OR t.maker_from LIKE ? OR m.maker_id LIKE ?)";
            $p = array_merge($p, array_fill(0, 5, "%$kw%"));
        }
        if ($from !== '') { $w[] = "t.transfer_date >= ?"; $p[] = $from; }
        if ($to   !== '') { $w[] = "t.transfer_date <= ?"; $p[] = $to; }
        if ($bm   !== '') { $w[] = "COALESCE(NULLIF(t.bill_ym,''), DATE_FORMAT(t.transfer_date,'%Y%m')) = ?";
                            $p[] = str_replace('-', '', $bm); }
        $st = $db->prepare("
            SELECT t.transfer_id AS id, t.transfer_no AS no,
                   DATE_FORMAT(t.transfer_date,'%Y-%m-%d') AS d,
                   t.maker_from, m.maker_id, t.bom, t.product_id AS pid,
                   t.transfer_qty AS qty, COALESCE(t.modified_unit_price,t.price) AS up,
                   t.process_amount AS amt, t.tax_amount AS tax,
                   t.bill_ym AS invoice_ym, t.bill_ym_manual, t.transfer_no AS tno, t.transfer_date AS tdate,
                   DATE_FORMAT(t.invoice_date,'%Y-%m-%d') AS inv_date
            FROM bom_ing_transfer_log t
            LEFT JOIN maker_list m ON m.maker_id_no = t.maker_from
            WHERE " . implode(' AND ', $w) . "
            ORDER BY t.transfer_date DESC LIMIT $limit");
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ym   = trim((string)$r['invoice_ym']);
            $ymF  = (strlen($ym) === 6) ? substr($ym, 0, 4) . '-' . substr($ym, 4, 2) : '';
            // 自動值＝J- 單號日期＋廠商結帳日（billing_month_lib 同一支算法）；人工指定才算「已調整」
            require_once __DIR__ . '/billing_month_lib.php';
            $autoYm = eg_bm_calc_row($db, ['transfer_no' => $r['tno'], 'transfer_date' => $r['tdate'], 'maker_from' => $r['maker_from']]);
            $auto = $autoYm ? substr($autoYm, 0, 4) . '-' . substr($autoYm, 4, 2) : substr((string)$r['d'], 0, 7);
            $cur  = ($ymF !== '' ? $ymF : $auto);
            $isMan = ((int)$r['bill_ym_manual'] === 1);
            if ($onlyOvr && !$isMan) continue;
            $rows[] = [
                'src_type' => 'TLOG', 'id' => (int)$r['id'], 'no' => $r['no'], 'kind' => 'process',
                'date' => $r['d'], 'party' => $r['maker_id'] ?: $r['maker_from'],
                'party_id' => $r['maker_from'], 'bom' => $r['bom'],
                'product_id' => $r['pid'], 'qty' => (int)$r['qty'],
                'amount' => (float)$r['amt'], 'tax' => (float)$r['tax'],
                'auto_month' => $auto, 'override' => $ymF, 'billing_month' => $cur,
                'overridden' => $isMan,
                'inv_date' => $r['inv_date'], 'locked' => false,
            ];
        }
    }

    usort($rows, fn($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp((string)$a['no'], (string)$b['no']));

    $sum = ['count' => count($rows), 'amount' => 0.0, 'overridden' => 0, 'locked' => 0];
    foreach ($rows as $r) {
        $sum['amount'] += $r['amount'];
        if ($r['overridden']) $sum['overridden']++;
        if (!empty($r['locked'])) $sum['locked']++;
    }
    return ['rows' => $rows, 'summary' => $sum, 'side' => $side];
}

/**
 * 設定單一單據的帳款月份。
 * @param string $srcType IS=出貨 IR=退貨 TLOG=加工移轉單
 * @param string $ym      YYYY-MM；空字串＝恢復自動計算
 */
function acc_set_billing_month(PDO $db, string $srcType, int $id, string $ym, string $userId): array
{
    $srcType = strtoupper(trim($srcType));
    if (!in_array($srcType, ['IS', 'IR', 'TLOG'], true)) return ['success' => false, 'message' => '不支援的單據類型'];
    if ($id <= 0) return ['success' => false, 'message' => '缺少單據'];
    $ym = trim($ym);
    if ($ym !== '' && !preg_match('/^\d{4}-\d{2}$/', $ym)) {
        return ['success' => false, 'message' => '帳款月份格式須為 YYYY-MM'];
    }

    // 已開發票的憑證不可改月份（金額已在發票上，改了對帳單與發票會對不起來）
    if ($srcType === 'IS' || $srcType === 'IR') {
        $used = acc_invoiced_src_map($db);
        $u = $used[$srcType . '-' . $id] ?? null;
        if ($u) {
            return ['success' => false,
                    'message' => '此單據已開立在發票 ' . ($u['invoice_no'] ?: '#' . $u['invoice_id'])
                               . ' 上，不可變更帳款月份。若確定要改，請先作廢該發票。'];
        }
    }

    try {
        $db->beginTransaction();
        if ($srcType === 'IS') {
            $st = $db->prepare("UPDATE is_list SET billing_month_override = ? WHERE IS_id = ?");
            $st->execute([$ym !== '' ? $ym : null, $id]);
        } elseif ($srcType === 'IR') {
            $st = $db->prepare("UPDATE ir_track SET billing_month_override = ?, Modified_By = ?,
                                Modified_At = NOW() WHERE IR_id = ?");
            $st->execute([$ym !== '' ? $ym : null, $userId, $id]);
        } else {
            // 應付：寫 bill_ym（與對帳進度追蹤同一欄）；指定＝bill_ym_manual=1，清空＝還原自動計算
            require_once __DIR__ . '/billing_month_lib.php';
            $db->commit();   // eg_bm_* 內含 DDL 檢查，不可在交易中呼叫（隱式 commit 會害外層 commit 失敗）
            if ($ym !== '') $r = eg_bm_set_manual($db, [$id], 'set', str_replace('-', '', $ym), 0, (int)$userId);
            else            $r = eg_bm_reset_auto($db, [$id]);
            $n = (int)$r['updated'];
            return ['success' => true, 'updated' => $n,
                    'message' => $n ? ($ym !== '' ? "已指定帳款月份為 {$ym}" : '已恢復為自動計算') : '資料未變更'];
        }
        $n = $st->rowCount();
        $db->commit();
        return ['success' => true, 'updated' => $n,
                'message' => $n ? ($ym !== '' ? "已指定帳款月份為 {$ym}" : '已恢復為自動計算')
                                : '資料未變更'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '設定失敗：' . $e->getMessage()];
    }
}

/** 批次設定帳款月份 */
function acc_set_billing_month_bulk(PDO $db, array $items, string $ym, string $userId): array
{
    $ok = 0; $fail = 0; $errors = [];
    foreach ($items as $it) {
        $r = acc_set_billing_month($db, (string)($it['src_type'] ?? ''), (int)($it['id'] ?? 0), $ym, $userId);
        if ($r['success'] && ($r['updated'] ?? 0) > 0) $ok++;
        else { $fail++; if (count($errors) < 12) $errors[] = ($it['no'] ?? ('#' . ($it['id'] ?? '?'))) . '：' . $r['message']; }
    }
    return ['success' => true, 'applied' => $ok, 'failed' => $fail, 'errors' => $errors,
            'message' => "已調整 {$ok} 筆" . ($fail ? "，{$fail} 筆未變更" : '')];
}

/** 解析上傳的 CSV（支援 UTF-8 BOM 與 Big5），回傳 [表頭, 資料列] */
function acc_parse_csv(string $raw): array
{
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $conv = @mb_convert_encoding($raw, 'UTF-8', 'BIG-5,CP950,UTF-8');
        if ($conv !== false) $raw = $conv;
    }
    $raw   = str_replace(["\r\n", "\r"], "\n", $raw);
    $lines = array_values(array_filter(explode("\n", $raw), fn($l) => trim($l) !== ''));
    if (!$lines) return [[], []];

    $head = str_getcsv(array_shift($lines));
    $head = array_map(fn($h) => trim($h, " \t\"'"), $head);

    $data = [];
    foreach ($lines as $l) $data[] = str_getcsv($l);
    return [$head, $data];
}

/* ============================================================
 * 對帳作業（reconcile.php）的延伸功能
 *
 * 這一段全部是「對帳當下要用的參考資料」，共同原則：
 *  - 只讀來源憑證與報價／訂單，不改它們（唯一例外是使用者明確按下「綁定」）。
 *  - 交接日期前後的帳常被對方做到前一個或後一個月份，所以要能跨月找單並改帳款月份，
 *    改的是既有的 billing_month_override（acc_set_billing_month），不另開一套機制。
 * ============================================================ */

/** 對帳單綁定 AS 文件時用的模組代碼（system_parameters AS_DOC_BIND 的 key） */
if (!defined('ACC_RECON_ASDOC_MODULE')) define('ACC_RECON_ASDOC_MODULE', 'acc_recon');

/** 對帳頁的全站預設值（管理員可改）：勾選順序自動排序、拖移排序功能 */
function acc_recon_pref(PDO $db): array
{
    $out = ['autosort_default' => 0, 'drag_default' => 0];
    try {
        $st = $db->query("SELECT setting_key, setting_value FROM system_settings
                          WHERE setting_key IN ('acc_recon_autosort_default','acc_recon_drag_default')");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['setting_key'] === 'acc_recon_autosort_default') $out['autosort_default'] = (int)$r['setting_value'] ? 1 : 0;
            if ($r['setting_key'] === 'acc_recon_drag_default')     $out['drag_default']     = (int)$r['setting_value'] ? 1 : 0;
        }
    } catch (Throwable $e) {}
    return $out;
}

/** 儲存對帳頁預設值（呼叫端須先確認是會計管理員） */
function acc_recon_pref_save(PDO $db, array $d): array
{
    try {
        $st = $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?)
                            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $st->execute(['acc_recon_autosort_default', !empty($d['autosort_default']) ? '1' : '0']);
        $st->execute(['acc_recon_drag_default',     !empty($d['drag_default'])     ? '1' : '0']);
        return ['success' => true, 'message' => '已儲存對帳頁預設值', 'pref' => acc_recon_pref($db)];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => '儲存失敗：' . $e->getMessage()];
    }
}

/* ------------------------------------------------------------------
 * 對帳時直接看料號附件（2026-09-01 使用者交辦）
 *
 * 應付對帳（生管對加工費）常常要回頭確認「這個料號當初講好的加工條件是什麼」，
 * 原本得另開 BOM 總表→點料號→料號查閱頁，對到一半離開畫面很容易失焦。
 * 現在直接在對帳單上點那一列的**料號**就開跳窗看。
 *
 * 要顯示哪些標籤的附件由**會計管理員**在「模組設定」勾（存 system_settings，CSV of 類別 id）：
 *   - 預設一個都沒勾 ＝ 這個功能不啟用，料號欄不會變成連結，也不會回傳任何檔案
 *     （寧可預設關著，也不要一上線就把整包附件攤在對帳頁上）。
 *   - 不寫死標籤名稱，一律由設定推導（鐵律4）。
 * ------------------------------------------------------------------ */

/** 對帳頁可查看的料號附件標籤（類別 id 陣列；空陣列＝功能未啟用） */
function acc_recon_part_attach_cats(PDO $db): array
{
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute(['acc_recon_part_attach_cats']);
        $v = (string)$st->fetchColumn();
        if ($v === '') return [];
        $ids = array_values(array_filter(array_map('intval', explode(',', $v))));
        return array_values(array_unique($ids));
    } catch (Throwable $e) { return []; }
}

/** 儲存可查看的標籤（呼叫端須先確認是會計管理員）；只收實際存在的類別 id */
function acc_recon_part_attach_cats_save(PDO $db, array $ids): array
{
    try {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $db->prepare("SELECT id FROM quotation_file_categories WHERE id IN ($ph)");
            $st->execute($ids);
            $ok  = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            $ids = array_values(array_intersect($ids, $ok));   // 後端再驗一次，不採信前端送什麼就存什麼
        }
        $st = $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?)
                            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $st->execute(['acc_recon_part_attach_cats', implode(',', $ids)]);
        return ['success' => true, 'message' => $ids ? ('已儲存，共 ' . count($ids) . ' 個標籤') : '已清除設定（功能關閉）',
                'cats' => $ids];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => '儲存失敗：' . $e->getMessage()];
    }
}

/** 設定畫面用：全部啟用中的附件類別＋目前勾選狀態（順便標出價格類的優選標籤） */
function acc_recon_part_attach_cat_options(PDO $db): array
{
    require_once __DIR__ . '/pref_attach_lib.php';
    eg_pref_attach_ensure_schema($db);
    $cur = acc_recon_part_attach_cats($db);
    $out = [];
    try {
        $rows = $db->query("SELECT id, category_name, COALESCE(show_in_part_viewer,0) AS pref
                            FROM quotation_file_categories
                            WHERE is_active = 1 ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => $r['category_name'],
                      'pref' => (int)$r['pref'] ? 1 : 0,
                      'checked' => in_array((int)$r['id'], $cur, true) ? 1 : 0];
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * 取某個料號（文字）的附件，只回管理員勾選的那些標籤。
 *
 * 對帳單上的料號是**文字**（來源憑證沒存 d_setting 的 PK），所以歸戶走
 * part_scope_lib：同名料號有多筆主檔時預設鎖定最新一筆，其餘一併回傳讓畫面可切換
 * （直接全部混在一起就會出現「別家客戶的圖」，見 part_scope_lib 開頭的說明）。
 *
 * @param string $partNo 料號文字
 * @param int    $pk     指定的 d_setting.d_id（畫面上切換過才有；0＝自動挑）
 */
function acc_recon_part_attach(PDO $db, string $partNo, int $pk = 0): array
{
    require_once __DIR__ . '/part_scope_lib.php';
    require_once __DIR__ . '/pref_attach_lib.php';

    $cats = acc_recon_part_attach_cats($db);
    $out  = ['enabled' => !empty($cats), 'part_no' => $partNo, 'pk' => 0,
             'candidates' => [], 'attachments' => []];
    if (!$cats) return $out;                       // 管理員還沒設定 ＝ 功能關閉
    if ($partNo === '' && $pk <= 0) return $out;

    $scope = eg_part_scope_resolve($db, $pk, $partNo);
    $out['pk']      = (int)($scope['pk'] ?? 0);
    $out['part_no'] = $scope['part_no'] !== '' ? $scope['part_no'] : $partNo;
    if (count($scope['candidates'] ?? []) > 1) {
        $cnt = [];
        try { $cnt = eg_part_scope_counts($db, $scope['candidates']); } catch (Throwable $e) {}
        foreach ($scope['candidates'] as $c) {
            $out['candidates'][] = ['d_id' => (int)$c['d_id'],
                                    'label' => eg_part_scope_label($c, $cnt[$c['d_id']] ?? null)];
        }
    }
    if (empty($scope['dids'])) return $out;

    // 三種來源（料號／報價／訂單）共用同一支撈取，不在這裡再寫一份 SQL
    $out['attachments'] = eg_pref_attach_fetch($db, $scope['dids'], $cats, '../../');
    return $out;
}

/** 某對象的對帳選項（是否提供對帳單） */
function acc_recon_party_opt(PDO $db, string $side, string $partyId): array
{
    acc_ensure_schema($db);
    $def = ['side' => $side, 'party_id' => $partyId, 'no_statement' => 0, 'note' => null,
            'updated_by_name' => null, 'updated_at' => null];
    try {
        $st = $db->prepare("SELECT * FROM acc_recon_party_opt WHERE side=? AND party_id=? LIMIT 1");
        $st->execute([$side, $partyId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return $def;
        $r['no_statement'] = (int)$r['no_statement'];
        return $r;
    } catch (Throwable $e) { return $def; }
}

/** 一次取多個對象的選項（對象清單要標示「不提供對帳單」用） */
function acc_recon_party_opt_map(PDO $db, string $side): array
{
    acc_ensure_schema($db);
    $m = [];
    try {
        $st = $db->prepare("SELECT party_id, no_statement, note FROM acc_recon_party_opt WHERE side=?");
        $st->execute([$side]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m[(string)$r['party_id']] = ['no_statement' => (int)$r['no_statement'], 'note' => $r['note']];
        }
    } catch (Throwable $e) {}
    return $m;
}

/** 存某對象的對帳選項 */
function acc_recon_party_opt_save(PDO $db, string $side, string $partyId, array $d, ?array $user): array
{
    acc_ensure_schema($db);
    $side = ($side === 'ap') ? 'ap' : 'ar';
    $partyId = trim($partyId);
    if ($partyId === '') return ['success' => false, 'message' => '缺少對象'];
    $no = !empty($d['no_statement']) ? 1 : 0;
    $note = mb_substr(trim((string)($d['note'] ?? '')), 0, 200);
    try {
        $st = $db->prepare("INSERT INTO acc_recon_party_opt
                            (side, party_id, no_statement, note, updated_by, updated_by_name, updated_at)
                            VALUES (?,?,?,?,?,?,NOW())
                            ON DUPLICATE KEY UPDATE no_statement=VALUES(no_statement), note=VALUES(note),
                              updated_by=VALUES(updated_by), updated_by_name=VALUES(updated_by_name),
                              updated_at=NOW()");
        $st->execute([$side, $partyId, $no, $note !== '' ? $note : null,
                      $user ? (int)$user['id'] : null, $user ? (string)$user['user_cname'] : null]);
        acc_audit($db, 'ACC_RECON', 'party_opt', $side . '-' . $partyId, $partyId,
                  ['no_statement' => $no, 'note' => $note], null, $user);
        return ['success' => true, 'message' => $no ? '已設為「不提供對帳單」' : '已設為「有提供對帳單」',
                'opt' => acc_recon_party_opt($db, $side, $partyId)];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => '儲存失敗：' . $e->getMessage()];
    }
}

/**
 * 找「這個對象、但不屬於本帳款月份」的單據。
 * 用途：交接日期前後的單子，對方常做在前一個或後一個月份的帳裡，
 * 對帳時要能立刻找出來並改成目前這個月份（改的是 billing_month_override）。
 *
 * @param array $f kw(料號/單號模糊)、months(往前後各幾個月，預設3)
 */
function acc_recon_outside(PDO $db, string $side, string $partyId, string $bm, array $f = []): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) return ['rows' => [], 'message' => '帳款月份格式錯誤'];
    $kw   = trim((string)($f['kw'] ?? ''));
    $span = (int)($f['months'] ?? 3);
    if ($span < 1) $span = 1;
    if ($span > 12) $span = 12;
    $from = date('Y-m-01', strtotime($bm . '-01 -' . $span . ' month'));
    $to   = date('Y-m-t',  strtotime($bm . '-01 +' . $span . ' month'));
    $rows = [];

    if ($side === 'ap') {
        $w = ["t.maker_from = ?", "COALESCE(t.process_amount,0) <> 0", "t.transfer_date BETWEEN ? AND ?"];
        $p = [$partyId, $from, $to];
        if ($kw !== '') {
            $w[] = "(t.product_id LIKE ? OR t.transfer_no LIKE ? OR t.bom LIKE ?)";
            $p = array_merge($p, ["%$kw%", "%$kw%", "%$kw%"]);
        }
        $st = $db->prepare("SELECT t.transfer_id, t.transfer_no, DATE_FORMAT(t.transfer_date,'%Y-%m-%d') AS d,
                                   t.bom, t.product_id, t.transfer_qty, t.price, t.modified_unit_price,
                                   t.process_amount, t.bill_ym AS invoice_ym, t.bill_ym_manual, t.note
                            FROM bom_ing_transfer_log t
                            WHERE " . implode(' AND ', $w) . "
                            ORDER BY t.transfer_date DESC, t.transfer_id DESC LIMIT 400");
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ovr = trim((string)$r['invoice_ym']);
            $cur = (strlen($ovr) >= 6) ? substr($ovr, 0, 4) . '-' . substr($ovr, 4, 2)
                                       : substr((string)$r['d'], 0, 7);
            if ($cur === $bm) continue;                       // 已經在本月份的不用列
            $rows[] = ['src_type' => 'TLOG', 'src_id' => (int)$r['transfer_id'], 'no' => $r['transfer_no'],
                       'date' => $r['d'], 'product_id' => $r['product_id'], 'spec' => $r['bom'],
                       'qty' => (int)$r['transfer_qty'],
                       'unit_price' => (float)($r['modified_unit_price'] ?: $r['price']),
                       'amount' => (float)$r['process_amount'], 'cur_month' => $cur,
                       'is_override' => ((int)$r['bill_ym_manual'] === 1), 'kind' => 'process',
                       'locked' => null, 'note' => $r['note']];
        }
        return ['rows' => $rows, 'range' => [$from, $to], 'billing_month' => $bm];
    }

    // 應收：出貨與退貨都要（退貨也是對帳單上的一列，只是金額為負）
    $pc   = acc_customer_of_name($db, $partyId);        // 含別名
    $cut  = acc_cutoff_for($pc, acc_global_cutoff($db));
    $pex  = acc_settle_ex_of($db, $pc);                 // 臨時結帳日
    $used = acc_invoiced_src_map($db);

    $w = ["il.Client_name = ?", "il.Order_date BETWEEN ? AND ?"];
    $p = [$partyId, $from, $to];
    if ($kw !== '') { $w[] = "(il.Product_id LIKE ? OR il.IS_number LIKE ? OR il.Specification LIKE ?)";
                      $p = array_merge($p, ["%$kw%", "%$kw%", "%$kw%"]); }
    $st = $db->prepare("SELECT il.IS_id, il.IS_number, DATE_FORMAT(il.Order_date,'%Y-%m-%d') AS d,
                               il.Product_id, il.Specification, il.Qty, il.Unit_price, il.Note,
                               il.billing_month_override
                        FROM is_list il WHERE " . implode(' AND ', $w) . "
                        ORDER BY il.Order_date DESC, il.IS_id DESC LIMIT 400");
    $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (abs($amt) < 0.0001) continue;
        $ovr = trim((string)$r['billing_month_override']);
        $cur = preg_match('/^\d{4}-\d{2}$/', $ovr) ? $ovr : acc_billing_month_ex($r['d'], $cut, $pex);
        if ($cur === $bm) continue;
        $lk = $used['IS-' . (int)$r['IS_id']] ?? null;
        $rows[] = ['src_type' => 'IS', 'src_id' => (int)$r['IS_id'], 'no' => $r['IS_number'],
                   'date' => $r['d'], 'product_id' => $r['Product_id'], 'spec' => $r['Specification'],
                   'qty' => (int)$r['Qty'], 'unit_price' => (float)$r['Unit_price'], 'amount' => $amt,
                   'cur_month' => $cur, 'is_override' => $ovr !== '', 'kind' => 'ship',
                   'locked' => $lk ? ($lk['invoice_no'] ?: ('#' . $lk['invoice_id'])) : null,
                   'note' => $r['Note']];
    }

    $w2 = ["it.Client_name = ?", "it.IR_date BETWEEN ? AND ?"];
    $p2 = [$partyId, $from, $to];
    if ($kw !== '') { $w2[] = "(it.d_id LIKE ? OR it.IR_no LIKE ? OR it.Specification LIKE ?)";
                      $p2 = array_merge($p2, ["%$kw%", "%$kw%", "%$kw%"]); }
    $st2 = $db->prepare("SELECT it.IR_id, it.IR_no, DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d, it.d_id,
                                it.Specification, it.Qty, it.Unit_price, it.IR_ps, it.billing_month_override,
                                COALESCE(rt.is_note,0) AS is_note
                         FROM ir_track it
                         LEFT JOIN ir_return_type rt ON rt.type_id = it.return_type_id
                         WHERE " . implode(' AND ', $w2) . "
                         ORDER BY it.IR_date DESC, it.IR_id DESC LIMIT 200");
    $st2->execute($p2);
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['is_note'] === 1) continue;
        $r['Qty'] = abs((float)$r['Qty']); $r['Unit_price'] = abs((float)$r['Unit_price']);   // 退貨一律是扣款：數量與單價存正數，金額由呼叫端取負
        $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
        if (abs($amt) < 0.0001) continue;
        $ovr = trim((string)$r['billing_month_override']);
        $cur = preg_match('/^\d{4}-\d{2}$/', $ovr) ? $ovr : acc_billing_month_ex($r['d'], $cut, $pex);
        if ($cur === $bm) continue;
        $lk = $used['IR-' . (int)$r['IR_id']] ?? null;
        $rows[] = ['src_type' => 'IR', 'src_id' => (int)$r['IR_id'], 'no' => $r['IR_no'],
                   'date' => $r['d'], 'product_id' => $r['d_id'], 'spec' => $r['Specification'],
                   'qty' => -(int)$r['Qty'], 'unit_price' => (float)$r['Unit_price'], 'amount' => -$amt,
                   'cur_month' => $cur, 'is_override' => $ovr !== '', 'kind' => 'return',
                   'locked' => $lk ? ($lk['invoice_no'] ?: ('#' . $lk['invoice_id'])) : null,
                   'note' => $r['IR_ps']];
    }

    usort($rows, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date'])
                            ?: strcmp((string)$a['no'], (string)$b['no']));
    return ['rows' => $rows, 'range' => [$from, $to], 'billing_month' => $bm];
}

/* ── 出貨列的報價／訂單對照 ────────────────────────────────────────────
 * 對帳時最常被問的是「這個單價對不對」。單價的來源鏈是：
 *   報價單(quotation_item，可能是階梯價) → 訂單(order_track.unit_price) → 出貨(is_list.Unit_price)
 * 三段只要有一段沒接上（沒綁訂單、訂單沒綁報價），就只能人工判斷，
 * 所以這裡同時提供「目前綁到誰」與「可以綁誰」的候選清單。
 *
 * 數量比對刻意做得寬鬆（使用者指定先粗略）：報價數量與實際出貨/訂單數量本來就會有誤差，
 * 有階梯報價時用階梯區間（含該階自帶的容差）判定，沒有階梯時用 ±QUOTE_QTY_TOL 百分比。
 */

if (!defined('ACC_QUOTE_QTY_TOL')) define('ACC_QUOTE_QTY_TOL', 0.10);   // 非階梯報價的數量寬容度 ±10%

/** 依數量挑出報價階梯（含該階容差）；回傳 [tier|null, 是否落在容差內] */
function acc_quote_tier_for_qty(array $tiers, float $qty): array
{
    foreach ($tiers as $t) {
        $min = (float)$t['qty_min'];
        $max = ($t['qty_max'] === null || $t['qty_max'] === '') ? null : (float)$t['qty_max'];
        if ($qty >= $min && ($max === null || $qty <= $max)) return [$t, true];
    }
    // 沒有正好落在區間內：看看加上容差後是否勉強算得上（現場常見差幾顆）
    foreach ($tiers as $t) {
        $tol = (float)($t['tolerance_value'] ?? 0);
        if ($tol <= 0) continue;
        $min = (float)$t['qty_min'];
        $max = ($t['qty_max'] === null || $t['qty_max'] === '') ? null : (float)$t['qty_max'];
        $lo  = ($t['tolerance_unit'] === '%') ? $min * (1 - $tol / 100) : $min - $tol;
        $hi  = ($max === null) ? null : (($t['tolerance_unit'] === '%') ? $max * (1 + $tol / 100) : $max + $tol);
        if ($qty >= $lo && ($hi === null || $qty <= $hi)) return [$t, false];
    }
    return [null, false];
}

/**
 * 取某一列來源憑證的「報價／訂單對照」。
 * @return array doc/order/quote/checks/候選清單
 */
function acc_recon_line_ref(PDO $db, string $srcType, int $srcId): array
{
    $srcType = strtoupper(trim($srcType));
    $out = ['src_type' => $srcType, 'src_id' => $srcId, 'doc' => null, 'order' => null,
            'quote' => null, 'checks' => [], 'order_candidates' => [], 'quote_candidates' => [],
            'supports_bind' => false];

    if ($srcType === 'TLOG') {
        $st = $db->prepare("SELECT t.transfer_id, t.transfer_no, DATE_FORMAT(t.transfer_date,'%Y-%m-%d') AS d,
                                   t.bom, t.bom_sn, t.product_id, t.transfer_qty, t.price,
                                   t.modified_unit_price, t.process_amount, t.order_no, t.note,
                                   COALESCE(MAX(pn.ProcessName),'') AS process_name
                            FROM bom_ing_transfer_log t
                            LEFT JOIN bom_ing bi ON bi.bom = t.bom AND bi.bom_sn = t.bom_sn
                            LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                            WHERE t.transfer_id = ? GROUP BY t.transfer_id LIMIT 1");
        $st->execute([$srcId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { $out['checks'][] = ['label' => '來源單據', 'status' => 'bad', 'text' => '找不到這筆加工移轉紀錄']; return $out; }
        $up = (float)($r['modified_unit_price'] ?: $r['price']);
        $out['doc'] = ['no' => $r['transfer_no'], 'date' => $r['d'], 'product_id' => $r['product_id'],
                       'spec' => $r['process_name'] ?: $r['bom'], 'qty' => (int)$r['transfer_qty'],
                       'unit_price' => $up, 'amount' => (float)$r['process_amount'],
                       'bom' => $r['bom'], 'order_no' => $r['order_no'], 'note' => $r['note'],
                       'kind' => 'process',
                       'erp_price' => (float)$r['price'],
                       'price_overridden' => ($r['modified_unit_price'] !== null
                                              && abs((float)$r['modified_unit_price'] - (float)$r['price']) > 0.0001)];
        if ($r['modified_unit_price'] !== null && (float)$r['modified_unit_price'] > 0
            && abs((float)$r['modified_unit_price'] - (float)$r['price']) > 0.0001) {
            $out['checks'][] = ['label' => '加工單價', 'status' => 'warn',
                'text' => 'ERP 原始單價 ' . rtrim(rtrim(number_format((float)$r['price'], 4, '.', ''), '0'), '.')
                        . '，本系統覆寫為 ' . rtrim(rtrim(number_format($up, 4, '.', ''), '0'), '.')];
        }
        $calc = round((float)$r['transfer_qty'] * $up, 2);
        $out['checks'][] = (abs($calc - (float)$r['process_amount']) < 0.51)
            ? ['label' => '金額', 'status' => 'ok', 'text' => '數量 × 單價 與加工金額相符']
            : ['label' => '金額', 'status' => 'bad',
               'text' => '數量 × 單價 = ' . number_format($calc, 2) . '，與加工金額 '
                       . number_format((float)$r['process_amount'], 2) . ' 不符'];
        $out['checks'][] = ['label' => '報價／訂單', 'status' => 'na',
                            'text' => '應付（加工費）沒有報價單與客戶訂單可對照，請以加工單價表核對'];
        return $out;
    }

    if ($srcType === 'IR') {
        $st = $db->prepare("SELECT IR_id, IR_no, DATE_FORMAT(IR_date,'%Y-%m-%d') AS d, Client_name,
                                   d_id, Specification, Qty, Unit_price, IR_ps, C_IR, Processing_items
                            FROM ir_track WHERE IR_id = ? LIMIT 1");
        $st->execute([$srcId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { $out['checks'][] = ['label' => '來源單據', 'status' => 'bad', 'text' => '找不到這筆退貨單']; return $out; }
        $out['doc'] = ['no' => $r['IR_no'], 'date' => $r['d'], 'product_id' => $r['d_id'],
                       'spec' => $r['Specification'], 'qty' => -(int)$r['Qty'],
                       'unit_price' => (float)$r['Unit_price'],
                       'amount' => -((float)$r['Qty'] * (float)$r['Unit_price']),
                       'client' => $r['Client_name'], 'note' => $r['IR_ps'],
                       'their_no' => $r['C_IR'], 'kind' => 'return'];
        // 退貨要對的是「當初那張出貨單的單價」——退回價不同的話金額一定對不起來
        $s2 = $db->prepare("SELECT IS_number, DATE_FORMAT(Order_date,'%Y-%m-%d') AS d, Qty, Unit_price
                            FROM is_list WHERE Client_name = ? AND Product_id = ?
                            ORDER BY Order_date DESC LIMIT 5");
        $s2->execute([$r['Client_name'], $r['d_id']]);
        $ships = $s2->fetchAll(PDO::FETCH_ASSOC);
        $out['returns_of'] = $ships;
        if ($ships) {
            $same = false;
            foreach ($ships as $s) if (abs((float)$s['Unit_price'] - (float)$r['Unit_price']) < 0.005) $same = true;
            $out['checks'][] = $same
                ? ['label' => '退貨單價', 'status' => 'ok', 'text' => '與同料號近期出貨單價一致']
                : ['label' => '退貨單價', 'status' => 'warn',
                   'text' => '退回單價 ' . rtrim(rtrim(number_format((float)$r['Unit_price'], 4, '.', ''), '0'), '.')
                           . ' 與同料號近期出貨單價不同（近期為 '
                           . rtrim(rtrim(number_format((float)$ships[0]['Unit_price'], 4, '.', ''), '0'), '.') . '），請確認是否為折讓價'];
        }
        $out['checks'][] = ['label' => '對帳影響', 'status' => 'na',
                            'text' => '退貨在對帳單上以負數計入，會直接扣減本月應收'];
        return $out;
    }

    /* 出貨（IS）：訂單 → 報價 三段對照 */
    $st = $db->prepare("SELECT il.IS_id, il.IS_number, DATE_FORMAT(il.Order_date,'%Y-%m-%d') AS d,
                               il.Client_name, il.Client_id, il.Product_id, il.Specification,
                               il.Qty, il.Unit_price, il.Note, il.Order_id, il.Content
                        FROM is_list il WHERE il.IS_id = ? LIMIT 1");
    $st->execute([$srcId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) { $out['checks'][] = ['label' => '來源單據', 'status' => 'bad', 'text' => '找不到這筆出貨單']; return $out; }

    $shipQty = (int)$r['Qty'];
    $shipUp  = (float)$r['Unit_price'];
    $out['supports_bind'] = true;
    $out['doc'] = ['no' => $r['IS_number'], 'date' => $r['d'], 'product_id' => $r['Product_id'],
                   'spec' => $r['Specification'] ?: $r['Content'], 'qty' => $shipQty,
                   'unit_price' => $shipUp, 'amount' => $shipQty * $shipUp,
                   'client' => $r['Client_name'], 'note' => $r['Note'], 'kind' => 'ship'];

    $order = null;
    if ((int)$r['Order_id'] > 0) {
        $so = $db->prepare("SELECT Order_id, Order_oo, d_id, Specification, Client_name, Qty, Open_Qty,
                                   unit_price, DATE_FORMAT(Order_date,'%Y-%m-%d') AS odate,
                                   DATE_FORMAT(Delivery_date,'%Y-%m-%d') AS ddate, C_order,
                                   quote_no, quote_item_id, Order_status, qty_over_range
                            FROM order_track WHERE Order_id = ? LIMIT 1");
        $so->execute([(int)$r['Order_id']]);
        $order = $so->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$order) {
        $out['checks'][] = ['label' => '訂單', 'status' => 'warn',
                            'text' => '這張出貨單沒有綁定訂單，無法自動比對訂單單價；請人工核對或在下方綁定'];
    } else {
        $ss = $db->prepare("SELECT COALESCE(SUM(Qty),0) FROM is_list WHERE Order_id = ?");
        $ss->execute([(int)$order['Order_id']]);
        $order['shipped_qty'] = (int)$ss->fetchColumn();
        $out['order'] = $order;

        $oup = ($order['unit_price'] === null) ? null : (float)$order['unit_price'];
        if ($oup === null || $oup <= 0) {
            $out['checks'][] = ['label' => '訂單單價', 'status' => 'warn',
                                'text' => '訂單 ' . $order['Order_oo'] . ' 沒有填單價，無法比對'];
        } elseif (abs($oup - $shipUp) < 0.005) {
            $out['checks'][] = ['label' => '訂單單價', 'status' => 'ok',
                                'text' => '出貨單價與訂單單價相符（' . acc_num($shipUp) . '）'];
        } else {
            $out['checks'][] = ['label' => '訂單單價', 'status' => 'bad',
                                'text' => '出貨單價 ' . acc_num($shipUp) . ' ≠ 訂單單價 ' . acc_num($oup)
                                        . '，差 ' . acc_num($shipUp - $oup) . '／件，本列金額差 '
                                        . number_format(($shipUp - $oup) * $shipQty, 0)];
        }
        if (strcasecmp(trim((string)$order['d_id']), trim((string)$r['Product_id'])) !== 0) {
            $out['checks'][] = ['label' => '料號', 'status' => 'bad',
                                'text' => '出貨料號 ' . $r['Product_id'] . ' 與訂單料號 ' . $order['d_id'] . ' 不同'];
        }
        $ordQty = (int)$order['Qty'];
        if ($ordQty > 0) {
            $over = $order['shipped_qty'] - $ordQty;
            $out['checks'][] = ($over > 0)
                ? ['label' => '訂單數量', 'status' => 'warn',
                   'text' => '此訂單累計已出 ' . number_format($order['shipped_qty']) . ' 件，超出訂單量 '
                           . number_format($ordQty) . ' 件（超 ' . number_format($over) . '）']
                : ['label' => '訂單數量', 'status' => 'ok',
                   'text' => '此訂單累計已出 ' . number_format($order['shipped_qty']) . ' / '
                           . number_format($ordQty) . ' 件，尚餘 ' . number_format(-$over)];
        }
    }

    // 報價：由訂單帶出（order_track.quote_no + quote_item_id）
    $quote = null;
    if ($order && (int)$order['quote_item_id'] > 0) {
        $sq = $db->prepare("SELECT qi.item_id, qi.quote_id, qi.product_id, qi.specification, qi.quantity,
                                   qi.unit, qi.unit_price, qi.amount, qi.is_tiered, qi.process_notes,
                                   ql.quote_no, DATE_FORMAT(ql.quote_date,'%Y-%m-%d') AS quote_date,
                                   ql.client_name, ql.currency, ql.approval_status,
                                   DATE_FORMAT(ql.valid_until,'%Y-%m-%d') AS valid_until
                            FROM quotation_item qi
                            JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                            WHERE qi.item_id = ? LIMIT 1");
        $sq->execute([(int)$order['quote_item_id']]);
        $quote = $sq->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$order) {
        // 沒訂單就沒報價鏈，訊息已在上面給了
    } elseif (!$quote) {
        $out['checks'][] = ['label' => '報價', 'status' => 'warn',
                            'text' => '訂單 ' . $order['Order_oo'] . ' 沒有綁定報價單項次，單價無法回溯到報價；可在下方綁定'];
    } else {
        $tiers = [];
        if ((int)$quote['is_tiered'] === 1) {
            $stt = $db->prepare("SELECT tier_id, qty_min, qty_max, unit_price, tolerance_value,
                                        tolerance_unit, tolerance_note
                                 FROM quotation_item_tier WHERE item_id = ? ORDER BY sort_order, qty_min");
            $stt->execute([(int)$quote['item_id']]);
            $tiers = $stt->fetchAll(PDO::FETCH_ASSOC);
        }
        $quote['tiers'] = $tiers;

        $baseQty = (int)$order['Qty'] > 0 ? (int)$order['Qty'] : $shipQty;
        $qup = (float)$quote['unit_price'];
        if ($tiers) {
            [$tier, $exact] = acc_quote_tier_for_qty($tiers, (float)$baseQty);
            $quote['matched_tier'] = $tier;
            $quote['tier_exact']   = $exact;
            if ($tier) {
                $qup = (float)$tier['unit_price'];
                $out['checks'][] = ['label' => '報價數量（粗略）', 'status' => $exact ? 'ok' : 'warn',
                    'text' => '訂單數量 ' . number_format($baseQty) . ' 落在階梯 '
                            . acc_num((float)$tier['qty_min']) . '~'
                            . ($tier['qty_max'] === null ? '以上' : acc_num((float)$tier['qty_max']))
                            . '（單價 ' . acc_num($qup) . '）'
                            . ($exact ? '' : '，是靠容差才勉強落入，請確認單價')];
            } else {
                $out['checks'][] = ['label' => '報價數量（粗略）', 'status' => 'bad',
                    'text' => '訂單數量 ' . number_format($baseQty) . ' 不在任何報價階梯區間內，單價需人工確認'];
            }
        } else {
            $qq = (float)$quote['quantity'];
            if ($qq > 0) {
                $diff = abs($baseQty - $qq) / $qq;
                $out['checks'][] = ($diff <= ACC_QUOTE_QTY_TOL)
                    ? ['label' => '報價數量（粗略）', 'status' => 'ok',
                       'text' => '報價數量 ' . number_format($qq) . '、訂單數量 ' . number_format($baseQty)
                               . '，差異在 ' . (int)(ACC_QUOTE_QTY_TOL * 100) . '% 內']
                    : ['label' => '報價數量（粗略）', 'status' => 'warn',
                       'text' => '報價數量 ' . number_format($qq) . '、訂單數量 ' . number_format($baseQty)
                               . '，差異 ' . round($diff * 100) . '%（超過 ' . (int)(ACC_QUOTE_QTY_TOL * 100)
                               . '%），單價可能不該直接沿用'];
            }
        }
        $quote['eff_unit_price'] = $qup;
        $out['quote'] = $quote;

        if ($qup > 0) {
            $out['checks'][] = (abs($qup - $shipUp) < 0.005)
                ? ['label' => '報價單價', 'status' => 'ok',
                   'text' => '出貨單價與報價單價相符（' . acc_num($qup) . '）']
                : ['label' => '報價單價', 'status' => 'warn',
                   'text' => '出貨單價 ' . acc_num($shipUp) . ' ≠ 報價單價 ' . acc_num($qup)
                           . '（報價單 ' . $quote['quote_no'] . '），差 ' . acc_num($shipUp - $qup) . '／件'];
        }
        if (strcasecmp(trim((string)$quote['client_name']), trim((string)$r['Client_name'])) !== 0) {
            $out['checks'][] = ['label' => '報價客戶', 'status' => 'warn',
                'text' => '報價單客戶為 ' . $quote['client_name'] . '，與出貨客戶 ' . $r['Client_name'] . ' 不同'];
        }
    }

    // 候選清單（同客戶同料號），未綁定時給人選，已綁定也可換綁
    $oc = $db->prepare("SELECT ot.Order_id, ot.Order_oo, ot.d_id, ot.Qty, ot.unit_price, ot.C_order,
                               DATE_FORMAT(ot.Order_date,'%Y-%m-%d') AS odate,
                               DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS ddate, ot.Order_status,
                               ot.quote_no, ot.quote_item_id,
                               (SELECT COALESCE(SUM(x.Qty),0) FROM is_list x WHERE x.Order_id = ot.Order_id) AS shipped
                        FROM order_track ot
                        WHERE ot.Client_name = ? AND ot.d_id = ?
                        ORDER BY ot.Order_date DESC, ot.Order_id DESC LIMIT 20");
    $oc->execute([$r['Client_name'], $r['Product_id']]);
    $out['order_candidates'] = $oc->fetchAll(PDO::FETCH_ASSOC);

    $qc = $db->prepare("SELECT qi.item_id, qi.quote_id, qi.product_id, qi.specification, qi.quantity,
                               qi.unit_price, qi.is_tiered, ql.quote_no, ql.client_name,
                               DATE_FORMAT(ql.quote_date,'%Y-%m-%d') AS quote_date, ql.approval_status
                        FROM quotation_item qi
                        JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                        WHERE qi.product_id = ? AND (ql.client_name = ? OR ql.client_name IS NULL)
                        ORDER BY ql.quote_date DESC, qi.item_id DESC LIMIT 20");
    $qc->execute([$r['Product_id'], $r['Client_name']]);
    $out['quote_candidates'] = $qc->fetchAll(PDO::FETCH_ASSOC);

    return $out;
}

/** 顯示用數字：小數尾 0 省略（3.50→3.5、3.00→3），符合全站輸入規則的呈現方式 */
function acc_num($v): string
{
    $s = number_format((float)$v, 4, '.', ',');
    if (strpos($s, '.') !== false) $s = rtrim(rtrim($s, '0'), '.');
    return $s === '' || $s === '-' ? '0' : $s;
}

/** 出貨單綁定訂單（is_list.Order_id）。$orderId=0 代表解除綁定。 */
function acc_recon_bind_order(PDO $db, int $isId, int $orderId, ?array $user): array
{
    if ($isId <= 0) return ['success' => false, 'message' => '缺少出貨單'];
    $lock = acc_sheet_locked_src($db, 'IS', $isId);
    if ($lock) return ['success' => false,
        'message' => '此出貨單已在「' . $lock['party_name'] . ' ' . $lock['billing_month']
                   . '」的對帳單鎖帳，請先請會計管理員退回重對'];

    $st = $db->prepare("SELECT IS_id, IS_number, Client_name, Product_id, Order_id FROM is_list WHERE IS_id=? LIMIT 1");
    $st->execute([$isId]);
    $is = $st->fetch(PDO::FETCH_ASSOC);
    if (!$is) return ['success' => false, 'message' => '找不到這筆出貨單'];

    $note = '';
    if ($orderId > 0) {
        $so = $db->prepare("SELECT Order_id, Order_oo, Client_name, d_id FROM order_track WHERE Order_id=? LIMIT 1");
        $so->execute([$orderId]);
        $ot = $so->fetch(PDO::FETCH_ASSOC);
        if (!$ot) return ['success' => false, 'message' => '找不到這張訂單'];
        if (strcasecmp(trim((string)$ot['Client_name']), trim((string)$is['Client_name'])) !== 0) {
            return ['success' => false, 'message' => '訂單客戶（' . $ot['Client_name'] . '）與出貨客戶（'
                   . $is['Client_name'] . '）不同，不可綁定'];
        }
        if (strcasecmp(trim((string)$ot['d_id']), trim((string)$is['Product_id'])) !== 0) {
            $note = '（注意：訂單料號 ' . $ot['d_id'] . ' 與出貨料號 ' . $is['Product_id'] . ' 不同）';
        }
    }
    try {
        $up = $db->prepare("UPDATE is_list SET Order_id = ? WHERE IS_id = ?");
        $up->execute([$orderId > 0 ? $orderId : null, $isId]);
        acc_audit($db, 'ACC_RECON', 'IS', $isId, $is['IS_number'],
                  ['Order_id' => ['from' => $is['Order_id'], 'to' => $orderId ?: null]],
                  '對帳頁綁定訂單', $user);
        return ['success' => true,
                'message' => ($orderId > 0 ? '已綁定訂單' : '已解除訂單綁定') . $note];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => '綁定失敗：' . $e->getMessage()];
    }
}

/** 訂單綁定報價單項次（order_track.quote_no / quote_item_id）。$itemId=0 代表解除。 */
/**
 * 訂單綁定報價（order_track.quote_no / quote_item_id 的唯一寫入點）
 *
 * $opt['force_part']=true：料號不同時只警示不擋。
 *   給 tc_sync_order_quote() 用——真相已經改成 order_quote_map，那邊寫入時已經驗過一輪，
 *   而且「主要報價」有可能是治具那一列（料號本來就與訂單不同）。不放行的話會變成
 *   分配表寫進去了、快取卻同步失敗，兩邊對不起來。對帳頁的呼叫端不帶這個參數，行為完全不變。
 */
/**
 * 報價料號與訂單料號是不是同一支（唯一實作，兩個呼叫端共用：本檔的綁定與對帳頁的守門）。
 * 回傳 ['ok'=>bool, 'message'=>?string]；查不到任一邊時一律回 ok=false 並說明。
 */
function acc_quote_part_match(PDO $db, int $orderId, int $itemId): array
{
    $so = $db->prepare("SELECT d_id FROM order_track WHERE Order_id=? LIMIT 1");
    $so->execute([$orderId]);
    $od = $so->fetchColumn();
    if ($od === false) return ['ok' => false, 'message' => '找不到這張訂單'];
    $sq = $db->prepare("SELECT product_id FROM quotation_item WHERE item_id=? LIMIT 1");
    $sq->execute([$itemId]);
    $qp = $sq->fetchColumn();
    if ($qp === false) return ['ok' => false, 'message' => '找不到這筆報價明細'];
    if (strcasecmp(trim((string)$qp), trim((string)$od)) !== 0)
        return ['ok' => false, 'message' => '報價料號（' . $qp . '）與訂單料號（' . $od . '）不同，不可綁定'];
    return ['ok' => true, 'message' => null];
}

function acc_recon_bind_quote(PDO $db, int $orderId, int $itemId, ?array $user, array $opt = []): array
{
    if ($orderId <= 0) return ['success' => false, 'message' => '這張出貨單還沒有綁定訂單，請先綁訂單再綁報價'];
    $so = $db->prepare("SELECT Order_id, Order_oo, Client_name, d_id, quote_no, quote_item_id
                        FROM order_track WHERE Order_id=? LIMIT 1");
    $so->execute([$orderId]);
    $ot = $so->fetch(PDO::FETCH_ASSOC);
    if (!$ot) return ['success' => false, 'message' => '找不到這張訂單'];

    $quoteNo = null;
    if ($itemId > 0) {
        $sq = $db->prepare("SELECT qi.item_id, qi.product_id, ql.quote_no, ql.client_name
                            FROM quotation_item qi JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                            WHERE qi.item_id = ? LIMIT 1");
        $sq->execute([$itemId]);
        $qi = $sq->fetch(PDO::FETCH_ASSOC);
        if (!$qi) return ['success' => false, 'message' => '找不到這筆報價明細'];
        if (empty($opt['force_part'])) {
            $pm = acc_quote_part_match($db, $orderId, $itemId);
            if (!$pm['ok']) return ['success' => false, 'message' => $pm['message']];
        }
        $quoteNo = $qi['quote_no'];
    }
    try {
        $up = $db->prepare("UPDATE order_track SET quote_no = ?, quote_item_id = ?,
                            Modified_By = ?, Modified_At = NOW() WHERE Order_id = ?");
        $up->execute([$quoteNo, $itemId > 0 ? $itemId : null,
                      $user ? (string)($user['user_id'] ?? $user['id']) : null, $orderId]);
        acc_audit($db, 'ACC_RECON', 'ORDER', $orderId, $ot['Order_oo'],
                  ['quote_no' => ['from' => $ot['quote_no'], 'to' => $quoteNo],
                   'quote_item_id' => ['from' => $ot['quote_item_id'], 'to' => $itemId ?: null]],
                  '對帳頁綁定報價', $user);
        return ['success' => true, 'message' => $itemId > 0 ? ('已綁定報價單 ' . $quoteNo) : '已解除報價綁定'];
    } catch (Throwable $e) {
        return ['success' => false, 'message' => '綁定失敗：' . $e->getMessage()];
    }
}

/* ── 「現在應該預設對哪一個月的帳」───────────────────────────────────────
 * 使用者 2026-08-28 交辦：開啟對帳頁時預設的帳款月份要依**結帳日**自動切換，
 * 而不是一律「上個月」。
 *
 * 判準（與「某張單屬於哪個帳款月份」是兩回事，別混用）：
 *   **結帳日還沒到 → 這個月的帳還沒結完，現在在對的是上個月；結帳日當天起 → 對本月。**
 *   例：廠商結帳日 20 → 8/20 進應付＝8 月帳（當天就到了）；8/19 進去＝7 月帳。
 *       客戶結帳日 25 → 8/20 進應收＝7 月帳；8/25 進去＝8 月帳。
 *
 * 結帳條件來源（與主檔管理→類別字典設定→基本設定同一份，不另存一份＝鐵律4）：
 *   對象自己設的優先（customer_list / maker_list 的 settlement_mode+settlement_day），
 *   沒設才用全域預設（system_settings 的 cust_default_* / vendor_default_*）。
 *
 * 模式：
 *   FIXED    固定日 → 如上。結帳日大於當月天數時視同當月最後一天（例 31 遇到 2 月）。
 *   EOM      月底結帳 → 要到月底才結得完，所以月底當天起才算本月，其餘時間都在對上個月。
 *   WEEKLY   每週結帳 → 帳是連續在結的，預設就對本月（目前主檔還沒有這個選項，先接著等）。
 *   VARIABLE 不固定 → 推不出結帳日，維持原本的「上個月」（最保守，也與改動前的行為一致）。
 */
function acc_settlement_for(PDO $db, string $side, ?string $partyId = null): array
{
    $side = ($side === 'ap') ? 'ap' : 'ar';
    $pre  = ($side === 'ap') ? 'vendor_default_' : 'cust_default_';
    $mode = 'FIXED';
    $day  = ($side === 'ap') ? 20 : 25;
    try {
        $st = $db->prepare("SELECT setting_key, setting_value FROM system_settings
                            WHERE setting_key IN (?, ?)");
        $st->execute([$pre . 'settlement_mode', $pre . 'settlement_day']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $v = trim((string)$r['setting_value']);
            if ($v === '') continue;
            if ($r['setting_key'] === $pre . 'settlement_mode') $mode = strtoupper($v);
            else                                               $day  = (int)$v;
        }
    } catch (Throwable $e) {}
    if ($day < 1 || $day > 31) $day = ($side === 'ap') ? 20 : 25;
    $out = ['mode' => $mode, 'day' => $day, 'source' => 'default', 'party_id' => $partyId];

    $partyId = trim((string)$partyId);
    if ($partyId === '') return $out;
    try {
        if ($side === 'ap') {
            $st = $db->prepare("SELECT settlement_mode, settlement_day FROM maker_list WHERE maker_id_no=? LIMIT 1");
            $st->execute([$partyId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } else {
            $r = acc_customer_of_name($db, $partyId);   // 含別名
            if ($r) $out['customer_id'] = $r['customer_id'];
        }
        if (!$r) return $out;
        $m = strtoupper(trim((string)$r['settlement_mode']));
        $d = ($r['settlement_day'] === null || $r['settlement_day'] === '') ? null : (int)$r['settlement_day'];
        if ($m === '' && $d === null) return $out;                 // 主檔沒設＝用全域預設
        if ($m !== '') $out['mode'] = $m;
        if ($d !== null && $d >= 1 && $d <= 31) $out['day'] = $d;
        $out['source'] = 'party';
    } catch (Throwable $e) {}
    return $out;
}

/** 依結帳日算出「今天應該預設對哪一個帳款月份」；回傳含說明文字，畫面要顯示給人看。 */
function acc_default_billing_month(PDO $db, string $side, ?string $partyId = null, ?string $today = null): array
{
    $s   = acc_settlement_for($db, $side, $partyId);
    $ts  = $today ? strtotime($today) : time();
    if (!$ts) $ts = time();
    $y = (int)date('Y', $ts); $m = (int)date('n', $ts); $d = (int)date('j', $ts);
    $lastDay = (int)date('t', $ts);
    $cur  = sprintf('%04d-%02d', $y, $m);
    $prev = date('Y-m', strtotime(sprintf('%04d-%02d-01', $y, $m) . ' -1 month'));
    $mode = strtoupper($s['mode']);

    /* 臨時結帳日：這個月被人工調過（節慶、盤點）就一律以它為準。
       不看的話畫面會說「還沒到結帳日、現在對上個月」，但帳其實已經結了。 */
    if ($side === 'ar') {
        $cid = trim((string)($s['customer_id'] ?? ''));
        if ($cid === '' && trim((string)$partyId) !== '') {
            $pc  = acc_customer_of_name($db, (string)$partyId);
            $cid = trim((string)($pc['customer_id'] ?? ''));
        }
        $exDate = ($cid !== '') ? (acc_settle_ex_map($db)[$cid][$cur] ?? null) : null;
        if ($exDate) {
            $today = date('Y-m-d', $ts);
            $bm    = ($today >= $exDate) ? $cur : $prev;
            return $s + ['billing_month' => $bm, 'cut_day' => (int)date('j', strtotime($exDate)),
                         'exception_date' => $exDate,
                         'reason' => '此對象 ' . $cur . ' 有臨時結帳日 ' . $exDate . '：'
                             . ($today >= $exDate
                                ? ('已過結帳日，預設對本月（' . $cur . '）')
                                : ('還沒到結帳日，現在還在對上個月（' . $prev . '）'))];
        }
    }

    if ($mode === 'WEEKLY') {
        return $s + ['billing_month' => $cur, 'cut_day' => null,
                     'reason' => '每週結帳，帳是連續在結的，預設對本月（' . $cur . '）'];
    }
    if ($mode === 'VARIABLE') {
        return $s + ['billing_month' => $prev, 'cut_day' => null,
                     'reason' => '結帳日不固定，推不出結帳時點，預設對上個月（' . $prev . '）'];
    }
    if ($mode === 'EOM') {
        $bm = ($d >= $lastDay) ? $cur : $prev;
        return $s + ['billing_month' => $bm, 'cut_day' => $lastDay,
                     'reason' => '月底結帳：' . ($d >= $lastDay
                        ? ('今天已是月底，本月帳可以對了（' . $cur . '）')
                        : ('本月要到 ' . $lastDay . " 日才結帳，現在還在對上個月（{$prev}）"))];
    }
    $cut = min((int)$s['day'], $lastDay);          // 結帳日超過當月天數 → 視同當月最後一天
    $bm  = ($d >= $cut) ? $cur : $prev;
    $who = ($s['source'] === 'party') ? '此對象自訂' : (($side === 'ap') ? '廠商預設' : '客戶預設');
    return $s + ['billing_month' => $bm, 'cut_day' => $cut,
                 'reason' => $who . '結帳日 ' . $cut . ' 日：' . ($d >= $cut
                    ? ("今天 {$m}/{$d} 已過結帳日，預設對本月（{$cur}）")
                    : ("今天 {$m}/{$d} 還沒到結帳日，本月帳還沒結完，預設對上個月（{$prev}）"))];
}

/** 對帳底稿「不加入」的來源單據（自動帶入時略過）。表在交易外建立。 */
function acc_sheet_excl_ensure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_sheet_excl (
        sheet_id INT NOT NULL, src_type VARCHAR(6) NOT NULL, src_id INT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (sheet_id, src_type, src_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='對帳底稿：使用者選擇不加入的來源單據'");
}
function acc_sheet_excl_keys(PDO $db, int $sheetId): array
{
    try {
        acc_sheet_excl_ensure($db);
        $st = $db->prepare("SELECT src_type, src_id FROM acc_recon_sheet_excl WHERE sheet_id=?");
        $st->execute([$sheetId]);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['src_type'] . '-' . (int)$r['src_id']] = true;
        return $o;
    } catch (Throwable $e) { return []; }
}
function acc_sheet_excl_set(PDO $db, int $sheetId, array $keys, string $mode): void
{
    acc_sheet_excl_ensure($db);
    foreach ($keys as $k) {
        if (!preg_match('/^(IS|IR|TLOG|PURC)-(\d+)$/', (string)$k, $m)) continue;
        if ($mode === 'remove') $db->prepare("DELETE FROM acc_recon_sheet_excl WHERE sheet_id=? AND src_type=? AND src_id=?")->execute([$sheetId, $m[1], (int)$m[2]]);
        else $db->prepare("INSERT IGNORE INTO acc_recon_sheet_excl (sheet_id, src_type, src_id) VALUES (?,?,?)")->execute([$sheetId, $m[1], (int)$m[2]]);
    }
}