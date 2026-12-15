<?php
/**
 * 會議紀錄管理（2-GM-05-01 會議記錄／2-GM-05-03 會議通知單）
 * 權限：meeting_perms()（roles module='meeting'；admin⊃edit⊃view，比照 training 模組）
 * 簽核：借用共用 approval_record（module='meeting'，level='chair'→'gm'），流程函式見 approval_lib.php
 * 代理：主席／總經理缺席時的簽核人解析一律走 delegate_lib（ai-rules/11），不自己猜
 */
include_once __DIR__ . '/approval_lib.php';
include_once __DIR__ . '/org_role_lib.php';
include_once __DIR__ . '/role_features_helper.php';
include_once __DIR__ . '/attach_lib.php';
include_once __DIR__ . '/asdoc_lib.php';
include_once __DIR__ . '/kpi_lib.php';
include_once __DIR__ . '/people_lib.php';
include_once __DIR__ . '/date_fmt_lib.php';   // 通知內文的日期顯示一律 YYYY.MM.DD（ai-rules/20）

const MEETING_FEATURES = [
    ['code'=>'meeting_view',      'group'=>'view', 'label'=>'檢閱會議記錄列表（沒勾也看得到自己的草稿、有簽核/出席到的會議）'],
    ['code'=>'meeting_view_all',  'group'=>'view', 'label'=>'檢索全部會議記錄（不限是否與自己相關或自己建立；不含他人尚未送出的草稿）'],
    ['code'=>'meeting_view_prod', 'group'=>'view', 'label'=>'檢視全部「產銷會議」（主題含「產銷」，不含草稿）；其他會議仍只看得到自己建立或與自己相關的'],
    ['code'=>'meeting_edit',      'group'=>'op',   'label'=>'新增/編輯/送出會議記錄'],
    ['code'=>'meeting_print',     'group'=>'op',   'label'=>'列印（會議記錄／空白簽到表）'],
    ['code'=>'meeting_kpi_insert','group'=>'op',   'label'=>'可將本月出貨目標達成率插入會議記錄'],
    ['code'=>'meeting_admin',     'group'=>'op',   'label'=>'模組設定、刪除會議記錄、修改他人已送出的記錄'],
];
const MEETING_DEFAULT_ROLE_FEATURES = [
    'meeting_view'  => ['meeting_view'],
    'meeting_edit'  => ['meeting_edit', 'meeting_view', 'meeting_print'],
    'meeting_admin' => ['meeting_admin', 'meeting_edit', 'meeting_view', 'meeting_view_all', 'meeting_print', 'meeting_kpi_insert'],
];

/* ============================================================
 * Schema（CREATE TABLE IF NOT EXISTS，比照 training_ensure_schema 慣例，每次 API 啟動時跑一次）
 * ============================================================ */
/* 把會議記錄的日期／時間／主題／出席人員回寫到來源行事曆事件（行事曆事件 id 存在 meeting_record.cal_event_id）。
   只動 category_id=2 的會議事件；出席人員整批與會議名單對齊（evenement_actor）。失敗只記 log，不影響會議存檔。 */
function meeting_sync_calendar(PDO $db, int $meetingId): void {
    try {
        $q = $db->prepare("SELECT cal_event_id, subject, meeting_date, start_time, end_time FROM meeting_record WHERE meeting_id=?");
        $q->execute([$meetingId]);
        $m = $q->fetch(PDO::FETCH_ASSOC);
        $eid = (int)($m['cal_event_id'] ?? 0);
        if (!$m || $eid <= 0) return;
        $chk = $db->prepare("SELECT COUNT(*) FROM evenement WHERE id=? AND category_id=2");
        $chk->execute([$eid]);
        if ((int)$chk->fetchColumn() === 0) return;
        $s = $m['start_time'] ?: '09:00'; $e = $m['end_time'] ?: $s;
        $ids = $db->prepare("SELECT DISTINCT user_id FROM meeting_attendee WHERE meeting_id=?");
        $ids->execute([$meetingId]);
        $uids = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        $db->prepare("UPDATE evenement SET title=?, start=?, `end`=? WHERE id=?")
           ->execute([$m['subject'], $m['meeting_date'].' '.$s.':00', $m['meeting_date'].' '.$e.':00', $eid]);
        $db->prepare("DELETE FROM evenement_actor WHERE event_id=?")->execute([$eid]);
        $ins = $db->prepare("INSERT INTO evenement_actor (event_id, user_id) VALUES (?,?)");
        foreach ($uids as $u) if ($u > 0) $ins->execute([$eid, $u]);
        if ($own) $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('meeting_sync_calendar: '.$ex->getMessage());
    }
}

function meeting_ensure_schema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS meeting_record (
        meeting_id INT AUTO_INCREMENT PRIMARY KEY,
        subject VARCHAR(100) NOT NULL COMMENT '主題',
        meeting_date DATE NOT NULL,
        start_time VARCHAR(5) NULL,
        end_time VARCHAR(5) NULL,
        location VARCHAR(100) NULL,
        chair_user_id INT NULL COMMENT '主席 user.id(來自簽到勾選)',
        chair_name VARCHAR(50) NULL,
        recorder_user_id INT NOT NULL COMMENT '記錄(建立者) user.id',
        recorder_name VARCHAR(50) NULL,
        status VARCHAR(15) NOT NULL DEFAULT 'draft' COMMENT 'draft/submitted/chair_done/done/rejected',
        kpi_snapshot_json LONGTEXT NULL COMMENT '插入的出貨目標達成率快照(JSON，凍結當下數字不隨後續資料再變動)',
        kpi_snapshot_asof DATE NULL COMMENT '快照資料基準日',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_by INT NULL,
        created_by_name VARCHAR(50) NULL,
        updated_at DATETIME NULL,
        KEY idx_status (status),
        KEY idx_date (meeting_date),
        KEY idx_recorder (recorder_user_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='會議記錄表頭(2-GM-05-01)'");

    $db->exec("CREATE TABLE IF NOT EXISTS meeting_attendee (
        att_id INT AUTO_INCREMENT PRIMARY KEY,
        meeting_id INT NOT NULL,
        user_id INT NOT NULL,
        user_name VARCHAR(50) NULL,
        dept_name VARCHAR(50) NULL,
        position_name VARCHAR(50) NULL,
        alt_posts VARCHAR(255) NULL COMMENT '其餘兼任職務(純顯示用 JSON，元素 d=部門 p=職稱)；名單與簽到表多行顯示，圖章一律只吃 dept_name/position_name',
        is_chair TINYINT(1) NOT NULL DEFAULT 0,
        signed TINYINT(1) NOT NULL DEFAULT 0,
        signed_at DATETIME NULL,
        UNIQUE KEY uq_ma (meeting_id, user_id),
        KEY idx_meeting (meeting_id),
        KEY idx_user (user_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='會議出席人員名單(含簽到)'");

    $db->exec("CREATE TABLE IF NOT EXISTS meeting_item (
        item_id INT AUTO_INCREMENT PRIMARY KEY,
        meeting_id INT NOT NULL,
        kind VARCHAR(15) NOT NULL DEFAULT 'general' COMMENT 'directive=上級指示要項 general=會議要項',
        sort_order INT NOT NULL DEFAULT 0,
        content TEXT NOT NULL COMMENT '報告要點及決議事項',
        due_date DATE NULL COMMENT '應完成日期',
        owner_depts VARCHAR(200) NULL COMMENT '負責部門 department.id 逗號分隔(可多選)',
        owner_dept_names VARCHAR(200) NULL COMMENT '負責部門名稱(冗餘顯示用)',
        remark VARCHAR(200) NULL,
        confirm_user_id INT NULL COMMENT '(舊,已停用)確認簽名者：改用 meeting_item_confirm 一人一部門一列',
        confirm_user_name VARCHAR(50) NULL COMMENT '(舊,已停用)',
        confirm_at DATETIME NULL COMMENT '(舊,已停用)',
        gm_comment TEXT NULL COMMENT '總經理逐筆回覆意見(選填)',
        KEY idx_meeting (meeting_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='會議記錄項目(上級指示要項/會議要項)'");

    // 項目確認簽名(2026-08-05改版，使用者明確要求)：負責部門每部門各一位簽名(該部門有出席的主管優先，沒有主管出席才由任一出席人員代表)，
    // 一部門一列，(item_id,user_id) 唯一；取代舊版 meeting_item.confirm_user_id 的「任一人簽即整項完成」單欄位設計。
    $db->exec("CREATE TABLE IF NOT EXISTS meeting_item_confirm (
        confirm_id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        user_id INT NOT NULL,
        user_name VARCHAR(50) NULL,
        dept_name VARCHAR(50) NULL,
        confirmed_at DATETIME NOT NULL,
        UNIQUE KEY uq_ic (item_id, user_id),
        KEY idx_item (item_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='會議記錄項目確認簽名(依負責部門各一位,manager優先)'");
    // 負責人「指定人員」模式(2026-08-05使用者明確要求)：有值時完全取代 owner_depts 的部門自動判定，
    // 直接指定的人只要本次有出席就是必簽者(不套用主管優先的判定，因為是特別指名的)。
    // 既有表加欄位一律先查 information_schema 再 ALTER(MySQL 無 ADD COLUMN IF NOT EXISTS)，比照 homepage.php 慣例。
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_item' AND COLUMN_NAME='owner_users'")->fetchColumn();
        if ($c === 0) {
            $db->exec("ALTER TABLE meeting_item ADD COLUMN owner_users VARCHAR(200) NULL
                       COMMENT '直接指定負責人員 user.id 逗號分隔(與owner_depts二擇一,有值時完全取代部門判定)' AFTER owner_dept_names");
        }
    } catch (Throwable $e) {}
    /* 應完成日期＝NA(2026-10-15 使用者要求)：不是每項都有應完成日期，NA 的項目不必指定負責人、也不回簽，等同僅宣布。 */
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_item' AND COLUMN_NAME='due_na'")->fetchColumn();
        if ($c === 0) $db->exec("ALTER TABLE meeting_item ADD COLUMN due_na TINYINT NOT NULL DEFAULT 0 COMMENT '1=應完成日期NA(不需負責人與回簽)'");
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_record' AND COLUMN_NAME='discussion_json'")->fetchColumn();
        if ($c === 0) $db->exec("ALTER TABLE meeting_record ADD COLUMN discussion_json MEDIUMTEXT NULL COMMENT '討論過程紀錄 [{ref:kind:序號,content}]'");
    } catch (Throwable $e) {}
    /* 討論過程紀錄(2026-10-15 使用者要求)：會議要項只有結論，稽核要看得到「怎麼討論、為什麼這樣決議」。
       純文字（換行保留），檢視與列印顯示在會議要項之後，列印另成一頁。 */
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_record' AND COLUMN_NAME='discussion'")->fetchColumn();
        if ($c === 0) $db->exec("ALTER TABLE meeting_record ADD COLUMN discussion MEDIUMTEXT NULL COMMENT '討論過程紀錄(純文字)'");
    } catch (Throwable $e) {}
    /* 範本項目的「輸入框」結構(2026-10-20 管理審查範本)：範本內容裡每個【待填：提示】在編輯畫面變成一個輸入框，
       tpl_json={"t":範本原文,"v":[各輸入框填的值]}；content 仍然是組好的完整文字（列印／檢視／通知都只讀 content，
       所以輸出和其他會議完全相同）。沒有 tpl_json 的舊項目與一般會議照舊用單一文字框。 */
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_item' AND COLUMN_NAME='tpl_json'")->fetchColumn();
        if ($c === 0) $db->exec("ALTER TABLE meeting_item ADD COLUMN tpl_json TEXT NULL COMMENT '範本項目輸入框結構 {t,v}'");
    } catch (Throwable $e) {}
    /* 管理審查結果摘要(2026-10-20)：管理審查會議最後的 5 欄摘要（整體狀況／重要問題／管理階層決定／資源／後續追蹤），
       JSON {a,b,c,d,e}；只對主題含「管理審查」的會議使用，其他會議此欄一律是 NULL。 */
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_record' AND COLUMN_NAME='mr_summary_json'")->fetchColumn();
        if ($c === 0) $db->exec("ALTER TABLE meeting_record ADD COLUMN mr_summary_json TEXT NULL COMMENT '管理審查結果摘要 {a,b,c,d,e}'");
    } catch (Throwable $e) {}
    /* 行事曆連動(2026-11-18)：從行事曆帶入建立的會議記錄記下來源事件 id，存檔時把時間／主題／出席人員回寫行事曆 */
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_record' AND COLUMN_NAME='cal_event_id'")->fetchColumn();
        if ($c === 0) $db->exec("ALTER TABLE meeting_record ADD COLUMN cal_event_id INT NULL COMMENT '來源行事曆事件 evenement.id'");
    } catch (Throwable $e) {}
    /* 負責人確認方式(2026-10-15 使用者要求)：每個項目一個設定。
         onsite＝出席者當場簽章、未出席者收通知回簽(預設，與舊行為相同)
         later ＝出席與否一律不當場簽，全部改收通知、會後確認（可回覆）
         ack   ＝出席者當場簽章，未出席者收「僅知會」通知，只按簽收、不留回覆 */
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_item' AND COLUMN_NAME='confirm_mode'")->fetchColumn();
        if ($c === 0) {
            $db->exec("ALTER TABLE meeting_item ADD COLUMN confirm_mode VARCHAR(10) NOT NULL DEFAULT 'onsite'
                       COMMENT 'onsite當場簽/later會後通知確認/ack僅通知簽收' AFTER owner_users");
        }
    } catch (Throwable $e) {}
    /* 出席人員的「其餘兼任職務」(2026-09-17 使用者要求)：內部稽核的稽核小組是「一筆職務一列」，
       同一個人可能掛兩個職務(例 何沐桐＝生管組 組長＋技術課 工程師)，但出席名單是一人一列，
       只印一個職務會讓使用者對不上小組名單(11 筆職務 vs 9 列)。
       這一欄**純顯示用**：名單與簽到表的部門/職稱欄多行列出，**圖章一律只吃 dept_name/position_name**
       (章面 schema 是「{部門} {姓名}」，塞兩個職務會爆版)。 */
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_attendee' AND COLUMN_NAME='alt_posts'")->fetchColumn();
        if ($c === 0) {
            $db->exec("ALTER TABLE meeting_attendee ADD COLUMN alt_posts VARCHAR(255) NULL
                       COMMENT '其餘兼任職務(純顯示用 JSON)；圖章不吃' AFTER position_name");
        }
    } catch (Throwable $e) {}
    // 2026-08-06使用者明確要求：送出時不再因負責部門/指定人員未現場簽名而擋下，改為擴大通知相關人員回簽，
    // 任一人透過通知系統回覆即視同完成——但回覆的人不一定是當初系統挑出的那位「現場必簽代表」，
    // 需要靠 dept_id 而非 user_id 來比對「這格部門的簽名槽是否已由『任何一位代表這個部門的人』簽過」；
    // reply_content 存回覆內容供畫面在項目下方顯示(取代舊版只顯示已讀/已回簽狀態，看不到內容)。
    try {
        $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_item_confirm' AND COLUMN_NAME='dept_id'")->fetchColumn();
        if ($c === 0) {
            $db->exec("ALTER TABLE meeting_item_confirm ADD COLUMN dept_id INT NULL
                       COMMENT '此簽名對應的負責部門id(部門模式；指定人員模式為NULL)，用來判定同部門任一人回覆都算完成該格' AFTER dept_name");
        }
        $c2 = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_item_confirm' AND COLUMN_NAME='reply_content'")->fetchColumn();
        if ($c2 === 0) {
            $db->exec("ALTER TABLE meeting_item_confirm ADD COLUMN reply_content TEXT NULL
                       COMMENT '透過通知系統回覆時的回覆內容(現場密碼簽名無此內容)' AFTER confirmed_at");
        }
    } catch (Throwable $e) {}
    // dept_id 回填(2026-08-11修正)：新增 dept_id 欄位之前就存在的舊確認簽名列全部是 NULL，get_detail
    // 的簽名槽比對(部門模式)改用 dept_id 判定後，這些舊資料變成永遠對不到、畫面上顯示不出蓋章，但
    // item_confirm 的「已簽過」檢查是用 item_id+user_id 比對不受影響，造成使用者點了被擋「已簽過」
    // 卻完全看不到簽名的矛盾情況(2026-08-11使用者實測回報)。用當初存的 dept_name 文字比對 department
    // 表回填一次；沒有符合部門名稱的(如指定人員模式，dept_name本來就是空的)不受影響，維持NULL。
    try {
        $needBackfill = (int)$db->query("SELECT COUNT(*) FROM meeting_item_confirm WHERE dept_id IS NULL AND dept_name IS NOT NULL AND dept_name<>''")->fetchColumn();
        if ($needBackfill > 0) {
            $db->exec("UPDATE meeting_item_confirm mic JOIN department d ON d.name=mic.dept_name
                        SET mic.dept_id=d.id WHERE mic.dept_id IS NULL");
        }
    } catch (Throwable $e) {}
    // 舊資料一次性搬移(只搬一次)：把舊單欄位 confirm_user_id 的既有簽名保留下來，避免改版後歷史紀錄的簽名憑空消失
    try {
        $migrated = $db->query("SELECT setting_value FROM system_settings WHERE setting_key='meeting_item_confirm_migrated'")->fetchColumn();
        if (!$migrated) {
            $db->exec("INSERT IGNORE INTO meeting_item_confirm (item_id, user_id, user_name, dept_name, confirmed_at)
                       SELECT item_id, confirm_user_id, confirm_user_name, NULL, COALESCE(confirm_at, NOW())
                       FROM meeting_item WHERE confirm_user_id IS NOT NULL");
            $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('meeting_item_confirm_migrated','1')
                          ON DUPLICATE KEY UPDATE setting_value='1'")->execute();
        }
    } catch (Throwable $e) {}

    // 附件（手動輸入類型/說明的自由文字，非固定分類）；status: temp=草稿暫存(meeting_id=0)、active=已隨會議存檔
    $db->exec("CREATE TABLE IF NOT EXISTS meeting_attach (
        attach_id INT AUTO_INCREMENT PRIMARY KEY,
        meeting_id INT NOT NULL DEFAULT 0,
        file_name VARCHAR(120) NOT NULL COMMENT '實體檔名(亂數,只存檔名不存路徑)',
        original_name VARCHAR(200) NULL,
        attach_type VARCHAR(100) NULL COMMENT '附件類型/說明(使用者手動輸入)',
        file_size INT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        expire_at DATETIME NULL COMMENT 'temp暫存到期時間(轉正時清空)',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_by INT NULL, created_by_name VARCHAR(50) NULL,
        KEY idx_meeting (meeting_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='會議記錄附件'");

    // 常用設定：主題綁地點綁時間，套用後仍可自行修改（管理員維護）
    $db->exec("CREATE TABLE IF NOT EXISTS meeting_preset (
        preset_id INT AUTO_INCREMENT PRIMARY KEY,
        subject VARCHAR(100) NOT NULL,
        location VARCHAR(100) NULL,
        start_time VARCHAR(5) NULL,
        end_time VARCHAR(5) NULL,
        sort_order INT NOT NULL DEFAULT 0,
        created_by INT NULL,
        created_at DATETIME NULL
    ) DEFAULT CHARSET=utf8mb4 COMMENT='會議常用設定(主題/地點/時間組合)，套用後仍可自行修改'");

    /* ── 會議通知單（2-GM-05-03，2026-09-29 使用者交辦）──────────────────────────────
       刻意**不另開一張表**，而是掛在同一筆 meeting_record 上：通知單與會議記錄的表頭
       （主題／日期／時間／地點／主席／記錄／出席人員）在紙本上是一模一樣的六欄，另建一張表
       就等於要使用者把同一場會議的表頭輸入兩次，而且兩邊改了之後一定會對不起來（鐵律4）。
       實務順序也剛好吻合：開會前先發通知單 → 開完會在同一筆補記錄內容，一路走完不必重打。
       通知單有自己的狀態與簽核關卡（approval_record level='notice'），**與會議記錄的
       status 完全獨立**——通知單簽完了，會議記錄本身還是草稿，這是正常狀態不是矛盾。 */
    foreach ([
        ['notice_status',       "VARCHAR(15) NULL COMMENT '會議通知單狀態：NULL/空=尚未建立, draft, submitted(待主席確認), done(主席已確認), rejected'"],
        ['notice_date',         "DATE NULL COMMENT '通知日期(發文日)＝本單的業務日期，兩格圖章都印這一天。必須早於會議日期、是工作日、且主席與製表人當天都有上班'"],
        ['notice_items',        "TEXT NULL COMMENT '通知單的「會議要項」(自由文字，紙本是一格多行，例：請先詳讀 2-GM-05 管理審查管理程序)'"],
        ['notice_depts',        "VARCHAR(200) NULL COMMENT '通知單的「應出席單位」department.id 逗號分隔(只存id，名稱一律即時查主檔)'"],
        ['notice_submitted_at', "DATETIME NULL COMMENT '通知單送出(待主席確認)的時間'"],
        ['notice_sent_at',      "DATETIME NULL COMMENT '最後一次把「會議通知」發給應出席人員的時間'"],
        ['mr_waive',            "TEXT NULL COMMENT '管理審查會議：已檢視、本次不需列入的 2-GM-05 條文 {條文key: 原因}（mr_clause_lib 的 key）'"],
    ] as [$col, $ddl]) {
        try {
            $c = (int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='meeting_record' AND COLUMN_NAME='{$col}'")->fetchColumn();
            if ($c === 0) $db->exec("ALTER TABLE meeting_record ADD COLUMN {$col} {$ddl}");
        } catch (Throwable $e) {}
    }
    /* 通知單「應出席單位」預設值只種一次（使用者拍板：管理員可設定，預設＝紙本上那 9 個單位）。
       一律以**部門主檔的名稱**查 id，不寫死 id（鐵律4）；紙本的「品保課」現在主檔叫「品管課」，
       兩種寫法都認。種過之後管理員自己增減就是真的增減，不會被這段再蓋回去。 */
    try {
        $seededU = $db->query("SELECT setting_value FROM system_settings WHERE setting_key='meeting_notice_units_seeded'")->fetchColumn();
        if (!$seededU) {
            $want = ['總經理室', '管理課', '業務課', '技術課', '品管課', '品保課', '生產課', '生管組', '採購組', '倉管組'];
            $in = implode(',', array_fill(0, count($want), '?'));
            $q = $db->prepare("SELECT id FROM department WHERE name IN ($in) ORDER BY sort_order, id");
            $q->execute($want);
            $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            if ($ids) meeting_setting_save($db, 'meeting_notice_units', implode(',', $ids));
            $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('meeting_notice_units_seeded','1')
                          ON DUPLICATE KEY UPDATE setting_value='1'")->execute();
        }
    } catch (Throwable $e) {}
    /* AS 文件綁定的初始值：通知單就是 2-GM-05-03，沒有第二種可能（頁面標題上本來就印著這個編號），
       所以第一次啟用時直接綁好，省掉管理員一定會做的那一步；已經綁過(含刻意解除)就不再動它。 */
    try {
        if (!eg_asdoc_get($db, 'meeting_notice')) {
            $seededD = $db->query("SELECT setting_value FROM system_settings WHERE setting_key='meeting_notice_asdoc_seeded'")->fetchColumn();
            if (!$seededD) {
                $did = (int)$db->query("SELECT id FROM as_document WHERE doc_no='2-GM-05-03' LIMIT 1")->fetchColumn();
                if ($did) eg_asdoc_save($db, 'meeting_notice', $did, 'system');
                $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('meeting_notice_asdoc_seeded','1')
                              ON DUPLICATE KEY UPDATE setting_value='1'")->execute();
            }
        }
    } catch (Throwable $e) {}

    // 內建 3 個角色只在模組第一次啟用時種一次（比照 training_roles_seeded 的做法：種過之後管理員刪除就是真的刪除）
    try {
        $seeded = $db->query("SELECT setting_value FROM system_settings WHERE setting_key='meeting_roles_seeded'")->fetchColumn();
        if (!$seeded) {
            foreach ([['meeting_view','會議記錄檢閱'],['meeting_edit','會議記錄登錄'],['meeting_admin','會議記錄管理員']] as $r) {
                $st = $db->prepare("SELECT role_id FROM roles WHERE role_code=? AND module='meeting' LIMIT 1");
                $st->execute([$r[0]]);
                $rid = (int)$st->fetchColumn();
                if (!$rid) {
                    $db->prepare("INSERT INTO roles (role_code, role_name, module) VALUES (?,?, 'meeting')")->execute([$r[0], $r[1]]);
                    $rid = (int)$db->lastInsertId();
                }
                $cnt = $db->prepare("SELECT COUNT(*) FROM role_features WHERE role_id=?");
                $cnt->execute([$rid]);
                if ((int)$cnt->fetchColumn() === 0) {
                    $ins = $db->prepare("INSERT IGNORE INTO role_features (role_id, feature_code) VALUES (?,?)");
                    foreach (MEETING_DEFAULT_ROLE_FEATURES[$r[0]] ?? [$r[0]] as $fc) $ins->execute([$rid, $fc]);
                }
            }
            $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('meeting_roles_seeded','1')
                          ON DUPLICATE KEY UPDATE setting_value='1'")->execute();
        }
    } catch (Throwable $e) {}
}

/* ============================================================
 * 使用者／權限
 * ============================================================ */
/**
 * 範本項目輸入框：把範本原文 $t 裡第 n 個【待填：…】換成 $v[n]（空白就保留原標記，送出前仍會被擋）。
 * 前端與後端用同一規則；後端存檔時以此重算 content，不採信前端送來的組好文字（鐵律8）。
 */
function meeting_tpl_fill(string $t, array $v): string {
    $n = -1;
    return preg_replace_callback('/【待填[：:][^】]*】/u', function ($m) use (&$n, $v) {
        $n++;
        $val = trim((string)($v[$n] ?? ''));
        return $val === '' ? $m[0] : $val;
    }, $t);
}
/** 驗證前端送來的 tpl：回 [json字串, 重算後的 content]；不合格回 [null, null]（該項目退回單純文字） */
function meeting_tpl_clean($raw): array {
    if (!is_array($raw)) return [null, null];
    $t = (string)($raw['t'] ?? '');
    $cnt = preg_match_all('/【待填[：:][^】]*】/u', $t);
    if ($t === '' || $cnt < 1 || mb_strlen($t, 'UTF-8') > 20000) return [null, null];
    $v = [];
    for ($i = 0; $i < $cnt; $i++) $v[] = mb_substr(trim((string)(((array)($raw['v'] ?? []))[$i] ?? '')), 0, 5000, 'UTF-8');
    return [json_encode(['t' => $t, 'v' => $v], JSON_UNESCAPED_UNICODE), meeting_tpl_fill($t, $v)];
}
/** 管理審查結果摘要的 5 個問題（唯一登記處；前端 MR_SUM_Q 與列印用同樣的鍵與標題） */
function meeting_mr_summary_questions(): array {
    return ['a' => '品質管理系統目前整體狀況如何？（適切性、充分性、有效性及與組織策略方向的一致性）',
            'b' => '本次管理審查發現哪些重要問題？（品質目標、交期、客訴、稽核、風險與機會等重要結果）',
            'c' => '管理階層決定了什麼？（改善事項、品質管理系統變更及風險處理決議）',
            'd' => '是否需要調整資源？（資源需求及管理階層的處理決定）',
            'e' => '後續有哪些事項需要追蹤？（決議內容、負責人或單位、預定完成日期及追蹤安排）'];
}
function meeting_is_mr(array $m): bool { return (bool)preg_match('/管理審查|管審/u', (string)($m['subject'] ?? '')); }
/** 驗證＋整理前端送來的摘要；全空回 null */
function meeting_mr_summary_clean($raw): ?string {
    $a = is_array($raw) ? $raw : json_decode((string)$raw, true);
    if (!is_array($a)) return null;
    $out = []; $any = false;
    foreach (array_keys(meeting_mr_summary_questions()) as $k) {
        $v = mb_substr(trim((string)($a[$k] ?? '')), 0, 6000, 'UTF-8');
        $out[$k] = $v; if ($v !== '') $any = true;
    }
    return $any ? json_encode($out, JSON_UNESCAPED_UNICODE) : null;
}
/** 管理審查會議送出前缺的摘要欄位標題（不是管理審查、或 5 欄都有填＝空陣列） */
function meeting_mr_summary_missing(array $m): array {
    if (!meeting_is_mr($m)) return [];
    $v = json_decode((string)($m['mr_summary_json'] ?? ''), true);
    $miss = [];
    foreach (meeting_mr_summary_questions() as $k => $q) if (trim((string)($v[$k] ?? '')) === '') $miss[] = mb_substr($q, 0, mb_strpos($q, '？') + 1, 'UTF-8');
    return $miss;
}
function meeting_current_user(PDO $db): ?array {
    $uname = $_SESSION['userName'] ?? '';
    if ($uname === '') return null;
    $st = $db->prepare("SELECT id, user_cname, user_status FROM user WHERE user_uname=?");
    $st->execute([$uname]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function meeting_perms(PDO $db, ?array $u): array {
    if (!$u) return ['isAdmin'=>false,'canAdmin'=>false,'canEdit'=>false,'canView'=>false,'canViewAll'=>false,'canPrint'=>false];
    $uid = (int)$u['id'];
    $isAdmin = in_array((int)$u['user_status'], [9, 90], true);
    if (!$isAdmin) {
        $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE ur.user_id=? AND r.role_code='admin' AND r.is_system=1 LIMIT 1");
        $st->execute([$uid]);
        $isAdmin = (bool)$st->fetchColumn();
    }
    $feat = rf_load_user_features_all($db, $uid);
    $codes = array_values(array_intersect($feat, array_column(MEETING_FEATURES, 'code')));
    $has = function(string $code) use ($isAdmin, $codes) { return $isAdmin || in_array('all', $codes, true) || in_array($code, $codes, true); };
    return [
        'isAdmin'    => $isAdmin,
        'canAdmin'   => $has('meeting_admin'),
        'canEdit'    => $has('meeting_edit') || $has('meeting_admin'),
        'canView'    => $has('meeting_view') || $has('meeting_edit') || $has('meeting_admin') || true,   // 每個登入者至少看得到自己的草稿/相關會議
        'canViewAll' => $has('meeting_view_all') || $has('meeting_admin'),
        'canViewProd'=> $has('meeting_view_prod') || $has('meeting_view_all') || $has('meeting_admin'),
        'canPrint'   => $has('meeting_print') || $has('meeting_admin'),
        'canKpiInsert' => $has('meeting_kpi_insert') || $has('meeting_admin'),
    ];
}

/**
 * 單筆會議記錄的檢視授權：草稿只有本人／管理員看得到；送出後才適用「出席者/主席/總經理/canViewAll」等額外規則。
 * 起因：與會者一律用密碼自行簽章、不透過角色勾選，所以簽章者至少要有唯讀權限，不可被角色設定擋在外面。
 */
function meeting_can_view(PDO $db, int $uid, array $perms, array $m): bool {
    if ((int)$m['recorder_user_id'] === $uid) return true;
    if (!empty($perms['canAdmin'])) return true;
    // 歷史掃描檔匯入的會議（is_archive=1）：canViewAll 或指定部門（archive_depts）的成員可看，沒指定部門＝只有前者
    if (!empty($m['is_archive'])) {
        if (!empty($perms['canViewAll'])) return true;
        // archive_depts 的每一項：「部門id」＝該部門任何職稱；「部門id:職稱id」＝只有該部門的該職稱（綁定職稱，兼任逐筆判定）
        $toks = array_filter(array_map('trim', explode(',', (string)($m['archive_depts'] ?? ''))), 'strlen');
        if ($toks) {
            $st = $db->prepare("SELECT department_id, position_id FROM user_department_position_map WHERE user_id=?");
            $st->execute([$uid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (in_array((string)(int)$r['department_id'], $toks, true)) return true;
                if (in_array((int)$r['department_id'] . ':' . (int)$r['position_id'], $toks, true)) return true;
            }
        }
        return false;
    }
    // 草稿是否可看：canViewAll(一般查閱者角色)僅適用已送出的會議紀錄，草稿仍需與此筆有關才看得到，
    // 「有關」＝出席人員／主席／總經理／項目負責部門或指定人員(需簽名的人)，2026-08-14使用者明確要求擴大。
    $isDraft = (($m['status'] ?? '') === 'draft');
    if (!$isDraft && !empty($perms['canViewAll'])) return true;
    // 產銷會議人員：可看全部（已送出的）產銷會議，其他會議仍須與自己有關（下方判斷）
    if (!$isDraft && !empty($perms['canViewProd']) && mb_strpos((string)($m['subject'] ?? ''), '產銷') !== false) return true;
    if ((int)($m['chair_user_id'] ?? 0) === $uid) return true;
    try {
        $st = $db->prepare("SELECT 1 FROM meeting_attendee WHERE meeting_id=? AND user_id=? LIMIT 1");
        $st->execute([(int)$m['meeting_id'], $uid]);
        if ($st->fetchColumn()) return true;
    } catch (Throwable $e) {}
    $gm = eg_org_user($db, 'top_approver');
    if ($gm && (int)$gm['id'] === $uid) return true;
    if (meeting_is_item_signer($db, (int)$m['meeting_id'], $uid)) return true;
    return false;
}

/** 是否為此會議任一項目的負責部門(含兼任)或指定負責人＝「需簽名的人」，草稿階段也要能看到，判斷才不會晚到送出後。 */
function meeting_is_item_signer(PDO $db, int $meetingId, int $uid): bool {
    $st = $db->prepare("SELECT owner_depts, owner_users FROM meeting_item WHERE meeting_id=?");
    $st->execute([$meetingId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return false;
    $userDeptIds = null;
    foreach ($rows as $r) {
        $ownerUsers = array_filter(array_map('intval', explode(',', (string)($r['owner_users'] ?? ''))));
        if ($ownerUsers && in_array($uid, $ownerUsers, true)) return true;
        $ownerDepts = array_filter(array_map('intval', explode(',', (string)($r['owner_depts'] ?? ''))));
        if ($ownerDepts) {
            if ($userDeptIds === null) {
                $ust = $db->prepare("SELECT DISTINCT department_id FROM user_department_position_map WHERE user_id=?");
                $ust->execute([$uid]);
                $userDeptIds = array_map('intval', $ust->fetchAll(PDO::FETCH_COLUMN));
            }
            if (array_intersect($ownerDepts, $userDeptIds)) return true;
        }
    }
    return false;
}

/** 是否可列印此筆會議紀錄：只有建立人／管理員／已完成(status=done)可印，避免他人在草稿/簽核中階段印出未定案內容。 */
function meeting_can_print(int $uid, array $perms, array $m): bool {
    if (!empty($perms['canAdmin'])) return true;
    if ((int)$m['recorder_user_id'] === $uid) return true;
    return ($m['status'] ?? '') === 'done';
}

/* ============================================================
 * 密碼簽章（共用裝置輪流簽）：身分一律用「選人」建立，密碼只用來驗證是本人，
 * 不用密碼反查身分——避免使用者提到的「密碼重複無法辨識」問題。
 * 授權範圍＝該會議的與會者名單（不是共用帳號成員），任何人只要在名單內都可以自己輸入密碼簽到。
 * ============================================================ */
function meeting_verify_own_password(PDO $db, int $forUid, string $password): array {
    if ($forUid <= 0) return ['ok'=>false, 'msg'=>'請先選擇人員'];
    if ($password === '') return ['ok'=>false, 'msg'=>'請輸入密碼'];
    try {
        $st = $db->prepare("SELECT user_password FROM `user` WHERE id=?");
        $st->execute([$forUid]);
        $real = $st->fetchColumn();
        if ($real === false) return ['ok'=>false, 'msg'=>'查無此人員'];
        if (!hash_equals((string)$real, $password)) return ['ok'=>false, 'msg'=>'密碼錯誤，請由本人輸入自己的密碼'];
        return ['ok'=>true, 'msg'=>''];
    } catch (Throwable $e) { return ['ok'=>false, 'msg'=>'驗證失敗']; }
}

/* ============================================================
 * 送審／簽核通知（比照 ai-rules/17：內容要看得到摘要，點進去可直接核准/退回）
 * 借用共用 approval_record（module='meeting'）；主席／總經理缺席時的簽核人一律走 delegate_lib 解析。
 * ============================================================ */

/** 主席簽核人（含代理解析）：主席本人今日有行程忙碌時，改由代理人簽 */
/** 主席簽核人：一律直送主席本人，不走代理判定(使用者明確要求的特例，2026-08-05)。
 *  理由：會議記錄的主席＝該場會議行事曆上實際出席主持的人，delegate_lib 的「今日行程忙碌」判定
 *  對這裡完全不適用(忙碌判定本身可能就是因為他正在開這場會，反而被誤判成沒空)；曾發生代理人被誤轉去某位
 *  當天請假、根本不知情的員工，主席本人反而完全沒收到待簽通知。往後若要恢復代理判定需使用者另外確認。 */
function meeting_chair_signer_effective(PDO $db, int $chairUid, string $chairName): array {
    if ($chairUid <= 0) return ['id'=>0, 'name'=>'', 'is_delegated'=>false];
    return ['id'=>$chairUid, 'name'=>$chairName, 'is_delegated'=>false];
}

/** 總經理（最高核准人員，org_role_lib 'top_approver'）簽核人，含代理解析 */
function meeting_gm_signer_effective(PDO $db): ?array {
    $gm = eg_org_user($db, 'top_approver');
    if (!$gm) return null;
    try {
        require_once __DIR__ . '/delegate_lib.php';
        $r = eg_resolve_signer($db, (int)$gm['id'], ['flow_key'=>'meeting_gm']);
        $sid = (int)($r['signer_id'] ?? $gm['id']);
        if ($sid === (int)$gm['id']) return ['id'=>(int)$gm['id'], 'name'=>$gm['user_cname'], 'is_delegated'=>false];
        $st = $db->prepare("SELECT user_cname FROM user WHERE id=?");
        $st->execute([$sid]);
        return ['id'=>$sid, 'name'=>(string)($st->fetchColumn() ?: $gm['user_cname']), 'is_delegated'=>true];
    } catch (Throwable $e) { return ['id'=>(int)$gm['id'], 'name'=>$gm['user_cname'], 'is_delegated'=>false]; }
}

/** 送審/決行通知（待簽核，通知帶「立即前往」連結；mode='sign'＝點進去可核准/退回） */
function meeting_notify(PDO $db, int $meetingId, int $toUid, string $title, string $content, int $fromUid, string $mode='sign'): int {
    if (!$toUid) return 0;
    try {
        $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                      WHERE ref_type='MEETING_APPROVAL' AND ref_id=? AND (enddate IS NULL OR enddate>=CURDATE())")
           ->execute([$meetingId]);
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '會議記錄簽核', 1, 'MEETING_APPROVAL', ?)")
           ->execute([$title, $content, $fromUid, $meetingId]);
        $eid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, ?)")
           ->execute([$eid, $toUid, $mode]);
        try {
            require_once __DIR__ . '/../push/push_send.php';
            eg_push_send_to_users($db, eg_push_event_recipients($db, $eid), ['title'=>$title, 'body'=>mb_substr($content, 0, 480)]);
        } catch (Throwable $e) {}
        return $eid;
    } catch (Throwable $e) { return 0; }
}

/** 結束此會議記錄目前待簽核的通知（換下一階段或已有結果時關閉舊通知） */
function meeting_close_notice(PDO $db, int $meetingId): void {
    try {
        $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                      WHERE ref_type='MEETING_APPROVAL' AND ref_id=? AND (enddate IS NULL OR enddate>=CURDATE())")
           ->execute([$meetingId]);
    } catch (Throwable $e) {}
}

/** 撤回時一併關閉本次送出所發出的「項目待確認回簽」通知(MEETING_ITEM_CONFIRM，ref_id=item_id) */
function meeting_close_item_notices(PDO $db, int $meetingId): void {
    try {
        $ids = $db->prepare("SELECT item_id FROM meeting_item WHERE meeting_id=?");
        $ids->execute([$meetingId]);
        $itemIds = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        if (!$itemIds) return;
        $in = implode(',', $itemIds);
        $db->exec("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                   WHERE ref_type='MEETING_ITEM_CONFIRM' AND ref_id IN ($in) AND (enddate IS NULL OR enddate>=CURDATE())");
    } catch (Throwable $e) {}
}

/**
 * 這筆會議記錄目前是否還有「項目待確認回覆」的通知還在生效中(2026-08-10使用者明確要求新增)：
 * 「存檔並通知」送出後，在對方回覆確認完成、或記錄人主動撤回之前，畫面應鎖定不可編輯、狀態顯示「回簽中」，
 * 避免記錄人在別人還在看/回覆這份內容時又把內容改掉，讓對方回覆的是舊版內容。
 */
function meeting_has_active_item_notices(PDO $db, int $meetingId): bool {
    meeting_sync_item_notices($db, $meetingId); // 已完成卻漏關的先補關掉，否則會永遠卡在「回簽中」
    try {
        $st = $db->prepare("SELECT 1 FROM live_event le JOIN meeting_item mi ON mi.item_id=le.ref_id
                             WHERE le.ref_type='MEETING_ITEM_CONFIRM' AND mi.meeting_id=?
                             AND (le.enddate IS NULL OR le.enddate>=CURDATE()) LIMIT 1");
        $st->execute([$meetingId]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/**
 * 給畫面顯示用的狀態(2026-08-10使用者明確要求)：在真正的簽核狀態(submitted/chair_done/done/rejected)之外，
 * draft/rejected 階段再細分出兩種一眼可辨的子狀態，避免「全部確認完成、可以送簽核了」跟「什麼都還沒做的
 * 新草稿」在畫面上長得一模一樣(都只顯示「草稿」)：
 *  - notifying(回簽中)：還有生效中的項目回覆通知。
 *  - ready(待送簽核)：出席已全部簽到、負責部門/指定人員也全部確認完成、且已指定主席，只差按下送簽核。
 * $m 需含 meeting_id、status、chair_user_id，以及表頭必填欄位 meeting_date/start_time/end_time/location
 * （兩個呼叫端都是 `SELECT *` 整列傳進來）。
 */
function meeting_display_status(PDO $db, array $m): string {
    $raw = (string)$m['status'];
    if (!in_array($raw, ['draft', 'rejected'], true)) return $raw;
    $meetingId = (int)$m['meeting_id'];
    if (meeting_has_active_item_notices($db, $meetingId)) return 'notifying';
    // 表頭必填欄位沒補齊就還不能送（meeting_submit_blocker 會擋），不可標成「待送簽核」
    if (meeting_head_missing($m)) return $raw;
    if (meeting_mr_summary_missing($m)) return $raw;
    if (!$m['chair_user_id']) return $raw;
    $ac = $db->prepare("SELECT COUNT(*) FROM meeting_attendee WHERE meeting_id=?");
    $ac->execute([$meetingId]);
    if ((int)$ac->fetchColumn() === 0) return $raw;
    $unsigned = $db->prepare("SELECT COUNT(*) FROM meeting_attendee WHERE meeting_id=? AND signed=0");
    $unsigned->execute([$meetingId]);
    if ((int)$unsigned->fetchColumn() > 0) return $raw;
    $itq = $db->prepare("SELECT * FROM meeting_item WHERE meeting_id=?");
    $itq->execute([$meetingId]);
    $items = $itq->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) return $raw;
    // 有項目還沒指定負責人＝根本還不能送（meeting_submit_blocker 會擋下），不可標成「待送簽核」，
    // 否則畫面寫著可以送、按下去卻被擋，使用者只會覺得系統壞了
    if (meeting_items_missing_owner($db, $meetingId)) return $raw;
    foreach ($items as $it) {
        if (!meeting_item_is_confirmed($db, $it)) return $raw;
    }
    return 'ready';
}

/**
 * 項目待確認通知(2026-08-06改版，使用者明確要求)：送出時若負責部門/指定人員尚未現場簽名完成，
 * 一律改發通知請對方回覆確認，不再擋下送出；對象範圍見 meeting_item_pending_notify_targets()
 * （未出席者本身／部門主管／已出席但尚未簽的部門成員或指定人員，任一人回覆即完成該項目）。
 * mode 用 'reply'（不是單純的 sign）：讓對方在通知系統內留下一段回覆文字，畫面上會顯示在項目下方，
 * 而不只是「已回簽」三個字看不到內容；回覆同時視同簽名完成，見 _eventRespond.php 的掛勾。
 */
function meeting_notify_item_owners(PDO $db, int $itemId, array $toUids, string $title, string $content, int $fromUid, string $mode = 'reply'): int {
    $mode = $mode === 'sign' ? 'sign' : 'reply';
    if (!$toUids) return 0;
    try {
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '會議記錄項目確認', 1, 'MEETING_ITEM_CONFIRM', ?)")
           ->execute([$title, $content, $fromUid, $itemId]);
        $eid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, '$mode')");
        foreach (array_unique(array_map('intval', $toUids)) as $tuid) $ins->execute([$eid, $tuid]);
        try {
            require_once __DIR__ . '/../push/push_send.php';
            eg_push_send_to_users($db, eg_push_event_recipients($db, $eid), ['title'=>$title, 'body'=>mb_substr($content, 0, 480)]);
        } catch (Throwable $e) {}
        return $eid;
    } catch (Throwable $e) { return 0; }
}

/**
 * 送出時「尚未簽名完成」要發通知的對象(2026-08-06改版，使用者明確要求，取代原本擋下送出不給送的做法)：
 *  ・指定人員模式：所有尚未回簽的指定人員本人(不論本次是否出席)。
 *  ・部門模式(可多個部門，各自獨立判斷後合併)：該部門「本次所有出席人員」(不限系統挑出的那位現場代表)
 *    ＋該部門主管(不論是否出席，職稱有設職級者皆算，含兼任)；若該部門本次完全沒人出席，就只剩主管，
 *    等同「通知部門主管」。任一人透過通知系統回覆都視同這個部門/這位指定人員已確認，不必是原本被
 *    系統選中代簽的那一位（畫面上用 dept_id 而非 user_id 比對簽名槽，見 meeting_item_confirm_via_notify）。
 *  已經回簽(meeting_item_confirm)的人／離職或特殊帳號一律排除。
 */
function meeting_item_pending_notify_targets(PDO $db, int $meetingId, array $item): array {
    $cst = $db->prepare("SELECT user_id FROM meeting_item_confirm WHERE item_id=?");
    $cst->execute([(int)$item['item_id']]);
    $confirmed = array_map('intval', $cst->fetchAll(PDO::FETCH_COLUMN));

    $ownerUserIds = array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_users'] ?? '')))));
    if ($ownerUserIds) return array_values(array_diff($ownerUserIds, $confirmed));

    $ownerDeptIds = array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_depts'] ?? '')))));
    if (!$ownerDeptIds) return [];

    $targets = [];
    foreach ($ownerDeptIds as $deptId) {
        $ast = $db->prepare("SELECT DISTINCT a.user_id FROM meeting_attendee a
                              JOIN user_department_position_map m ON m.user_id=a.user_id AND m.department_id=?
                              WHERE a.meeting_id=?");
        $ast->execute([$deptId, $meetingId]);
        foreach ($ast->fetchAll(PDO::FETCH_COLUMN) as $u) $targets[] = (int)$u;

        $mst = $db->prepare("SELECT DISTINCT m.user_id FROM user_department_position_map m
                              JOIN position_level pl ON pl.position_id=m.position_id
                              WHERE m.department_id=? AND pl.level IS NOT NULL");
        $mst->execute([$deptId]);
        $deptManagers = $mst->fetchAll(PDO::FETCH_COLUMN);
        // 該部門沒有任何職稱有登記在 position_level 的人(該表只涵蓋經理/副理/課長/副課長/組長/副組長，
        // 董事長室/總經理室/文管中心/採購組等部門的主要職稱不在其中)——退而求其次通知該部門所有「主要角色」
        // 成員，確保至少有人收到通知，不會因為「查無主管」就整個部門都沒人被通知(2026-08-07實測回報的案例：
        // 董事長室指派給未出席，因查無position_level主管而完全沒發出通知)。
        if (!$deptManagers) {
            $fst = $db->prepare("SELECT DISTINCT user_id FROM user_department_position_map WHERE department_id=? AND is_main=1");
            $fst->execute([$deptId]);
            $deptManagers = $fst->fetchAll(PDO::FETCH_COLUMN);
        }
        foreach ($deptManagers as $u) $targets[] = (int)$u;
    }
    $targets = array_values(array_unique($targets));
    if (!$targets) return [];
    $in = implode(',', $targets);
    $active = $db->query("SELECT id FROM `user` WHERE id IN ($in) AND state NOT IN (0,90)")->fetchAll(PDO::FETCH_COLUMN);
    $targets = array_map('intval', $active);
    return array_values(array_diff($targets, $confirmed));
}

/**
 * 依負責部門(可多個)算出「每個部門各一位必須現場簽名的人」(2026-08-05改版，使用者再次明確要求優先序)：
 * ①該部門(主要角色 is_main=1)本次有出席的主管優先(position_level有設level，取level最小＝職級最高)
 * ②該部門完全沒人以「主要角色」出席、或出席的主要角色member都不是主管，才輪到「兼任」(is_main=0)該部門的主管代簽
 * ③連兼任主管都沒有，才依職稱 position.sort_order 由高到低，取該部門(主要優先)出席人員中職稱排序最高者代簽
 * 回傳的 dept_name 一律是「要求簽章的部門」本身名稱(不是簽署人自己的主要部門)，is_main=false 代表這是用兼任身分代簽，
 * 前端需標示清楚(如「生管組(兼)」)避免跟簽署人實際所屬部門搞混。
 * 只回傳「該部門本次確實有人出席(含兼任)」的部門；完全沒人出席的部門不會出現在結果中，
 * 那種情況改走通知系統回覆(meeting_item_pending_notify_targets/meeting_item_confirm_via_notify)。
 * 回傳 [dept_id => ['user_id','user_name','dept_name','is_manager','is_main','dept_id']]。
 */
function meeting_item_required_signers(PDO $db, int $meetingId, array $ownerDeptIds): array {
    $out = [];
    foreach (array_unique(array_map('intval', $ownerDeptIds)) as $deptId) {
        if ($deptId <= 0) continue;
        $st = $db->prepare("SELECT a.user_id, a.user_name, d.name AS dept_name, p.name AS position_name, m.is_main, pl.level
                             FROM meeting_attendee a
                             JOIN user_department_position_map m ON m.user_id=a.user_id AND m.department_id=?
                             JOIN department d ON d.id=m.department_id
                             LEFT JOIN position p ON p.id=m.position_id
                             LEFT JOIN position_level pl ON pl.position_id=m.position_id
                             WHERE a.meeting_id=?
                             ORDER BY
                               CASE WHEN m.is_main=1 AND pl.level IS NOT NULL THEN 0
                                    WHEN m.is_main=0 AND pl.level IS NOT NULL THEN 1
                                    WHEN m.is_main=1 THEN 2
                                    ELSE 3 END ASC,
                               COALESCE(pl.level, 999) ASC,
                               COALESCE(p.sort_order, 999) ASC,
                               a.user_id ASC
                             LIMIT 1");
        $st->execute([$deptId, $meetingId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) $out[$deptId] = ['user_id'=>(int)$r['user_id'], 'user_name'=>(string)$r['user_name'],
                                  'dept_name'=>(string)($r['dept_name'] ?: ''), 'position_name'=>(string)($r['position_name'] ?: ''),
                                  'is_manager'=>$r['level'] !== null,
                                  'is_main'=>(int)$r['is_main'] === 1, 'dept_id'=>$deptId];
    }
    return $out;
}

/**
 * 「指定人員」模式(2026-08-05使用者明確要求，與 owner_depts 部門模式二擇一，完全取代)：
 * 直接列出的人只要本次有出席就是必簽者，不套用主管優先判定(特別指名的，信任記錄人的判斷)。
 * 只回傳「本次有出席」的人；沒出席的人不會出現在結果中，改走通知系統回簽。
 * 回傳 [user_id => ['user_id','user_name','dept_name','is_manager'=true,'is_main'=true]]（is_manager/is_main
 * 固定回true讓前端不顯示「(代)/(兼)」標記，因為是指名而非自動判定出來的代理）。
 */
function meeting_item_required_signers_by_users(PDO $db, int $meetingId, array $userIds): array {
    $out = [];
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$userIds) return $out;
    $in = implode(',', array_fill(0, count($userIds), '?'));
    $st = $db->prepare("SELECT user_id, user_name, dept_name, position_name FROM meeting_attendee WHERE meeting_id=? AND user_id IN ($in)");
    $st->execute(array_merge([$meetingId], $userIds));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['user_id']] = ['user_id'=>(int)$r['user_id'], 'user_name'=>(string)$r['user_name'],
                                     'dept_name'=>(string)($r['dept_name'] ?: ''), 'position_name'=>(string)($r['position_name'] ?: ''),
                                     'is_manager'=>true, 'is_main'=>true, 'dept_id'=>null];
    }
    return $out;
}

/** 統一入口：依項目的 owner_users(指定人員模式，優先/完全取代) 或 owner_depts(部門自動判定模式) 算出必簽名單，兩者擇一。
 *  呼叫端一律用這支，不要自己 if/else 判斷 owner_users 是否有值，避免各處判斷邏輯漏改不一致。$item 需含 owner_users/owner_depts 欄位。 */
function meeting_item_required_signers_for(PDO $db, int $meetingId, array $item): array {
    // 會後確認(later)：出席者也不當場簽，一律走通知回簽
    if (($item['confirm_mode'] ?? 'onsite') === 'later') return [];
    $ownerUserIds = array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_users'] ?? '')))));
    if ($ownerUserIds) return meeting_item_required_signers_by_users($db, $meetingId, $ownerUserIds);
    $ownerDeptIds = array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_depts'] ?? '')))));
    if ($ownerDeptIds) return meeting_item_required_signers($db, $meetingId, $ownerDeptIds);
    return [];
}

/** 透過通知系統回簽/回覆（_eventRespond.php 的 MEETING_ITEM_CONFIRM 掛勾呼叫）：屬補充性質的異步回應留痕，
 *  跟「現場部門代表簽名」(meeting_item_required_signers，只認本次出席者)彼此獨立互不影響，任一人回覆都直接記錄一列。
 *  2026-08-06改版(使用者明確要求)：送出時的通知對象已擴大到「部門所有出席人員＋部門主管」，回覆的人不一定是
 *  當初系統挑出的那位現場必簽代表，因此改存 dept_id(而非只有 dept_name 文字)，讓畫面能用 dept_id 判定「這個
 *  部門的簽名槽是否已經由任何一位代表回覆」；$replyContent 有值時(reply動作)存回覆內容，供項目下方顯示。 */
function meeting_item_confirm_via_notify(PDO $db, int $itemId, int $uid, string $uname, ?string $replyContent = null): void {
    $st = $db->prepare("SELECT meeting_id, owner_depts, owner_users FROM meeting_item WHERE item_id=?");
    $st->execute([$itemId]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) return;
    $ownerUserIds = array_values(array_filter(array_map('intval', explode(',', (string)$item['owner_users']))));
    if ($ownerUserIds) {
        if (!in_array($uid, $ownerUserIds, true)) return; // 指定人員模式：不是被指名的人，不接受回簽
        $deptId = null; $deptName = null; // 指名模式不特別標部門，蓋章不帶部門
    } else {
        $ownerIds = array_values(array_filter(array_map('intval', explode(',', (string)$item['owner_depts']))));
        if (!$ownerIds) return;
        $in = implode(',', array_fill(0, count($ownerIds), '?'));
        $chk = $db->prepare("SELECT d.id, d.name FROM user_department_position_map m JOIN department d ON d.id=m.department_id
                              WHERE m.user_id=? AND m.department_id IN ($in) LIMIT 1");
        $chk->execute(array_merge([$uid], $ownerIds));
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) return; // 不屬於此項目的負責部門，不接受回簽
        $deptId = (int)$row['id']; $deptName = (string)$row['name'];
    }
    $db->prepare("INSERT INTO meeting_item_confirm (item_id, user_id, user_name, dept_name, dept_id, confirmed_at, reply_content)
                  VALUES (?,?,?,?,?,NOW(),?)
                  ON DUPLICATE KEY UPDATE reply_content=VALUES(reply_content)")
       ->execute([$itemId, $uid, $uname, $deptName, $deptId, $replyContent]);

    // 2026-08-10使用者實測回報：一部門/一指定人員只要任一人回覆就完成，但其餘被通知的人開啟同一則通知時
    // 還是看得到完整的回覆表單，容易讓人誤會「這樣回覆會不會蓋掉別人」。此項目所有負責部門(或所有指定人員)
    // 都已有人確認時，關閉這則通知，其餘人之後開啟只會看到已讀/已處理，不再能送出回覆。
    meeting_close_item_notice_if_done($db, $itemId);
    // 這一筆回簽可能就是最後一項——全部到齊就直接送主席簽核，不必記錄人再手動按一次（2026-08-26使用者要求）
    meeting_try_auto_submit($db, (int)$item['meeting_id']);
}

/** 這個項目的「所有負責部門/所有指定人員」是否都已確認(不論現場密碼簽名或通知回覆皆算)。
 *  沒指派負責人時視同已確認(不擋)。用於：①送出主席簽核前的把關(2026-08-10使用者明確要求恢復：負責人未確認不可
 *  送主席簽核) ②通知全部完成時關閉該則通知。多負責部門的項目要「全部部門」都有人確認才算完成。 */
function meeting_item_is_confirmed(PDO $db, array $item): bool {
    $ownerUserIds = array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_users'] ?? '')))));
    $ownerDeptIds = $ownerUserIds ? [] : array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_depts'] ?? '')))));
    if (!$ownerUserIds && !$ownerDeptIds) return true;
    $st = $db->prepare("SELECT user_id, dept_id FROM meeting_item_confirm WHERE item_id=?");
    $st->execute([(int)($item['item_id'] ?? 0)]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($ownerUserIds) {
        $confirmedUserIds = array_map('intval', array_column($rows, 'user_id'));
        return !array_diff($ownerUserIds, $confirmedUserIds);
    }
    $confirmedDeptIds = array_values(array_unique(array_filter(array_map(fn($r) => $r['dept_id'] !== null ? (int)$r['dept_id'] : null, $rows))));
    return !array_diff($ownerDeptIds, $confirmedDeptIds);
}

/** 單一項目的「待確認」通知已全部完成，關閉這則通知(其餘被通知的人之後開啟只會看到唯讀狀態，無法再送出回覆)。 */
function meeting_close_single_item_notice(PDO $db, int $itemId): void {
    try {
        $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                      WHERE ref_type='MEETING_ITEM_CONFIRM' AND ref_id=? AND (enddate IS NULL OR enddate>=CURDATE())")
           ->execute([$itemId]);
    } catch (Throwable $e) {}
}

/**
 * 項目待確認回簽通知的標題與內文（唯一實作）。
 * 「存檔並通知」（notify_pending_items）與「回簽中調整負責人」（owner_adjust）共用同一份，
 * 兩邊各寫一份的話，同一張單在不同時間點發出的通知會長得不一樣，收件人會以為是兩件不同的事。
 * $m 需含 subject/meeting_date；$item 需含 item_id/content/due_date/owner_depts/owner_users。
 */
/** 這個項目的通知要用哪種回應模式：ack(僅通知簽收)＝只簽章不留回覆，其餘＝回簽＋可回覆 */
function meeting_item_notice_mode(array $item): string {
    return ($item['confirm_mode'] ?? 'onsite') === 'ack' ? 'sign' : 'reply';
}
function meeting_item_notice_text(PDO $db, array $m, array $item, array $targets): array {
    $ownerIds = array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_depts'] ?? '')))));
    $ownerUserIds = $ownerIds ? [] : array_values(array_filter(array_map('intval', explode(',', (string)($item['owner_users'] ?? '')))));
    $nameOf = function (array $ids) use ($db): array {
        if (!$ids) return [];
        $st = $db->prepare("SELECT user_cname FROM `user` WHERE id=?");
        return array_map(function ($tid) use ($db, $st) { $st->execute([$tid]); return (string)($st->fetchColumn() ?: $tid); }, $ids);
    };
    // 完成規則兩種模式完全不同，通知上一定要寫對（2026-09-16 使用者回報：指名 11 個人的項目，通知卻寫
    // 「任一人回覆即完成，不需每人都回」——後端 meeting_item_is_confirmed() 其實要求**每一位指定人員都要
    // 各自回簽**才算完成，通知寫反了，收到的人會以為別人回過就不干他的事，這一項就永遠卡在回簽中）。
    //   ・指定人員模式：一人一格簽名，每位都要各自回簽（回覆內容可留白，只按「僅回簽」也算數）
    //   ・部門模式：一個部門一格簽名，該部門任一人回覆即完成該部門的確認
    if ($ownerIds) {
        $inDept = implode(',', $ownerIds);
        $ownerLabel = '負責部門：' . implode('、', $db->query("SELECT name FROM department WHERE id IN ($inDept)")->fetchAll(PDO::FETCH_COLUMN));
        $rule = count($targets) > 1 ? "\n（同一個負責部門只要任一人回覆，即完成該部門的確認）" : '';
    } else {
        // 指名的人全部列出（不是只列「還沒回的那幾位」），對方才看得出這一項總共要幾個人簽、自己是其中之一
        $ownerLabel = '負責人：' . implode('、', $nameOf($ownerUserIds ?: $targets));
        $rule = count($ownerUserIds) > 1
            ? ("\n（本項目指名 " . count($ownerUserIds) . " 位負責人，每一位都要各自回簽才算完成，不是任一人回覆就好；"
               . "回覆內容可以留白，直接按「僅回簽（不留言）」也算完成）")
            : "\n（回覆內容可以留白，直接按「僅回簽（不留言）」也算完成）";
    }
    $cm = (string)($item['confirm_mode'] ?? 'onsite');
    if ($cm === 'ack') $rule = "\n（本項目為通知事項，請直接按「簽收」表示已知悉，不需回覆）";
    elseif ($cm === 'later') $rule .= "\n（本項目於會後確認，請確認內容後回簽，有意見可在回覆中說明）";
    return [
        'title'   => '「' . $m['subject'] . '」會議記錄項目待確認：' . mb_substr((string)$item['content'], 0, 30),
        'content' => '「' . $m['subject'] . '」（' . $m['meeting_date'] . '）會議記錄的以下負責項目請確認並回覆：' . "\n" . $item['content']
                   . ($item['due_date'] ? ("\n應完成日期：" . $item['due_date']) : '')
                   . "\n" . $ownerLabel . $rule,
    ];
}

/**
 * 把某個項目「還在生效中的回簽通知」的收件人，重新對齊目前的負責部門／指定人員（2026-09-01 使用者明確要求）。
 * 用於「回簽中」增減尚未回簽的負責人之後——不這樣做的話會有兩個看不出來的破口：
 *   ①新加進來的人永遠收不到通知（他不在原本那則通知的收件人裡），畫面卻顯示「已通知」；
 *   ②被移除的人手上那則通知還開著，點進去照樣回覆得了，等於移除了個寂寞。
 * 作法：一個項目自始至終**只有一則**通知（ref_type=MEETING_ITEM_CONFIRM、ref_id=item_id，
 * meeting_close_single_item_notice 也是靠這個唯一性關閉的），所以這裡不另發第二則，只增刪它的收件人；
 * 只有在「原本那則已經關閉（該項目一度全部確認完成）」時才會補發一則新的。
 * **已經回覆過的人一律不動**（有 live_event_response 就跳過），否則會把別人的回覆紀錄變成孤兒。
 * 回傳 ['added'=>[user_id…], 'removed'=>[user_id…], 'new_notice'=>bool]。
 */
function meeting_item_notice_sync(PDO $db, array $m, int $itemId, int $fromUid): array {
    $res = ['added'=>[], 'removed'=>[], 'new_notice'=>false];
    $meetingId = (int)$m['meeting_id'];
    $st = $db->prepare("SELECT item_id, content, due_date, owner_depts, owner_users, confirm_mode FROM meeting_item WHERE item_id=? AND meeting_id=?");
    $st->execute([$itemId, $meetingId]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) return $res;

    // 移除之後剩下的負責人剛好都已回簽（或整個項目已無負責人）＝這個項目完成了，關掉通知解除「回簽中」鎖定
    if (meeting_item_is_confirmed($db, $item)) {
        meeting_close_single_item_notice($db, $itemId);
        return $res;
    }
    $pending = meeting_item_pending_notify_targets($db, $meetingId, $item);

    $q = $db->prepare("SELECT id FROM live_event WHERE ref_type='MEETING_ITEM_CONFIRM' AND ref_id=?
                        AND (enddate IS NULL OR enddate>=CURDATE()) ORDER BY id DESC LIMIT 1");
    $q->execute([$itemId]);
    $eid = (int)$q->fetchColumn();

    if (!$eid) {
        // 還沒發過通知（或先前已關閉）：有待回簽對象才補發一則，沿用與「存檔並通知」完全相同的措辭
        if ($pending) {
            $tx = meeting_item_notice_text($db, $m, $item, $pending);
            if (meeting_notify_item_owners($db, $itemId, $pending, $tx['title'], $tx['content'], $fromUid, meeting_item_notice_mode($item))) {
                $res['added'] = $pending; $res['new_notice'] = true;
            }
        }
        return $res;
    }

    $cq = $db->prepare("SELECT target_id FROM live_event_target WHERE live_event_id=? AND target_type='user'");
    $cq->execute([$eid]);
    $cur = array_map('intval', $cq->fetchAll(PDO::FETCH_COLUMN));

    $add = array_values(array_diff($pending, $cur));
    $del = array_values(array_diff($cur, $pending));
    if ($del) {
        // 已讀/已回覆過的人不移除（live_event_response 會變成指不到收件人的孤兒；也保留他看過的軌跡）
        $in  = implode(',', array_fill(0, count($del), '?'));
        $rq  = $db->prepare("SELECT user_id FROM live_event_response WHERE live_event_id=? AND user_id IN ($in)");
        $rq->execute(array_merge([$eid], $del));
        $keep = array_map('intval', $rq->fetchAll(PDO::FETCH_COLUMN));
        $del  = array_values(array_diff($del, $keep));
    }
    if ($del) {
        $in = implode(',', array_fill(0, count($del), '?'));
        $db->prepare("DELETE FROM live_event_target WHERE live_event_id=? AND target_type='user' AND target_id IN ($in)")
           ->execute(array_merge([$eid], $del));
        $res['removed'] = $del;
    }
    if ($add) {
        $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, '" . meeting_item_notice_mode($item) . "')");
        foreach ($add as $tuid) $ins->execute([$eid, $tuid]);
        $res['added'] = $add;
        // 推播只發給這次新加進來的人，不重發給原本就在收件人裡的人（否則每調整一次就轟炸全部人一次）
        try {
            require_once __DIR__ . '/../push/push_send.php';
            $tx = meeting_item_notice_text($db, $m, $item, $pending);
            eg_push_send_to_users($db, $add, ['title'=>$tx['title'], 'body'=>mb_substr($tx['content'], 0, 480)]);
        } catch (Throwable $e) {}
    }
    return $res;
}

/** 這個項目只要已經確認完成，就把它還在生效中的「待確認回簽」通知關掉（2026-08-26 使用者實測回報修正）。
 *  原本只有「透過通知回覆」那條路徑會關通知，**現場密碼簽名(item_confirm)與超管補齊(admin_backfill)都只寫了
 *  meeting_item_confirm 卻沒關通知**，造成兩個症狀：①同部門其他被通知的人一直收到「需要回簽」的通知，開進去
 *  還能再回覆一次（明明畫面上已經蓋好章）②meeting_has_active_item_notices() 永遠為真，整筆會議記錄卡在「回簽中」
 *  不能編輯也送不出簽核。**凡是新增 meeting_item_confirm 的路徑一律呼叫這支**，不要各自再寫一次判定。 */
function meeting_close_item_notice_if_done(PDO $db, int $itemId): void {
    try {
        $st = $db->prepare("SELECT item_id, owner_depts, owner_users FROM meeting_item WHERE item_id=?");
        $st->execute([$itemId]);
        $item = $st->fetch(PDO::FETCH_ASSOC);
        if ($item && meeting_item_is_confirmed($db, $item)) meeting_close_single_item_notice($db, $itemId);
    } catch (Throwable $e) {}
}

/** 補關漏關的通知：把這筆會議記錄「已經確認完成、通知卻還開著」的項目一次關掉。
 *  用意是讓修正前留下來的舊資料（以及日後任何漏呼叫的新路徑）不必人工處理就會自動解除「回簽中」鎖定。
 *  沒有生效中的通知時只花一句查詢，成本可忽略。 */
function meeting_sync_item_notices(PDO $db, int $meetingId): void {
    try {
        $st = $db->prepare("SELECT DISTINCT mi.item_id, mi.owner_depts, mi.owner_users
                             FROM live_event le JOIN meeting_item mi ON mi.item_id=le.ref_id
                             WHERE le.ref_type='MEETING_ITEM_CONFIRM' AND mi.meeting_id=?
                               AND (le.enddate IS NULL OR le.enddate>=CURDATE())");
        $st->execute([$meetingId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
            if (meeting_item_is_confirmed($db, $it)) meeting_close_single_item_notice($db, (int)$it['item_id']);
        }
    } catch (Throwable $e) {}
}

/** 結果通知（核准/退回/項目已確認 都要回報，退回一定帶原因） */
function meeting_notify_result(PDO $db, int $meetingId, int $toUid, string $title, string $content, int $fromUid): void {
    if (!$toUid) return;
    try {
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '會議記錄簽核', 1, 'MEETING_RESULT', ?)")
           ->execute([$title, $content, $fromUid, $meetingId]);
        $eid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')")
           ->execute([$eid, $toUid]);
        try {
            require_once __DIR__ . '/../push/push_send.php';
            eg_push_send_to_users($db, eg_push_event_recipients($db, $eid), ['title'=>$title, 'body'=>mb_substr($content, 0, 480)]);
        } catch (Throwable $e) {}
    } catch (Throwable $e) {}
}

/* ============================================================
 * 會議記錄簽核目前狀態（借用 approval_record，module='meeting'，level='chair'→'gm'）
 * ============================================================ */
function meeting_approval_status(PDO $db, int $meetingId): array {
    $chair = eg_approval_latest($db, 'meeting', $meetingId, 'chair');
    $gm    = eg_approval_latest($db, 'meeting', $meetingId, 'gm');
    $status = 'draft';
    if ($chair) $status = $chair['status'] === 'pending' ? 'submitted'
                        : ($chair['status'] === 'rejected' ? 'rejected' : 'chair_done');
    if ($gm) $status = $gm['status'] === 'pending' ? 'chair_done'
                     : ($gm['status'] === 'rejected' ? 'rejected' : 'done');
    return ['status'=>$status, 'chair'=>$chair, 'gm'=>$gm];
}

/* ============================================================
 * 送出主席簽核（手動按鈕與「回簽完成自動送出」共用同一份實作）
 * 2026-08-26 使用者拍板三項：①模組設定可開關、預設開啟 ②三個條件（全部回簽完成／出席全部簽到／
 * 已指定主席）都滿足的那一刻就自動送 ③簽核紀錄上的送出人一律記「記錄人」，跟手動按送出完全一致。
 * ============================================================ */

/** 自動送簽核開關（模組設定；未設定＝開啟）。 */
function meeting_auto_submit_enabled(PDO $db): bool {
    return meeting_setting_get($db, 'meeting_auto_submit', '1') === '1';
}

/**
 * 「還沒指定負責人／負責部門」的項目（2026-09-16 使用者回報：上級指示要項沒有選負責人也送得出去）。
 * 這種項目 meeting_item_is_confirmed() 一律回 true（沒有負責人＝沒有人要確認），於是整張記錄可以
 * 一路送到主席簽核，紙本上那一格卻是空的，事後沒有人知道這件事該找誰——所以在送出／通知前就要擋下來。
 * **宣布事項（kind=announce）不在此限**：它本來就只是宣布，沒有應完成日期、負責人與確認簽名欄。
 * 回傳每項的顯示標籤，例：['上級指示要項第 1 項「AS 稽核延期…」', …]；空陣列＝全部都有指定。
 */
function meeting_items_missing_owner(PDO $db, int $meetingId): array {
    $st = $db->prepare("SELECT kind, sort_order, item_id, content, owner_depts, owner_users, due_na
                          FROM meeting_item WHERE meeting_id=? ORDER BY kind, sort_order, item_id");
    $st->execute([$meetingId]);
    $seq = []; $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $kind = (string)$it['kind'];
        if ($kind === 'announce') continue;                       // 宣布事項不需要負責人
        $seq[$kind] = ($seq[$kind] ?? 0) + 1;                     // 序號依畫面上各表格自己從 1 開始
        if (trim((string)($it['owner_depts'] ?? '')) !== '' || trim((string)($it['owner_users'] ?? '')) !== '') continue;
        if ((int)($it['due_na'] ?? 0) === 1) continue;            // 應完成日期NA＝僅宣布，不需負責人
        $out[] = ($kind === 'directive' ? '上級指示要項' : '會議要項') . '第 ' . $seq[$kind] . ' 項「'
               . mb_substr((string)$it['content'], 0, 20) . '」';
    }
    return $out;
}

/**
 * 表頭必填欄位（2026-09-16 使用者明確要求）：會議日期／開始時間／結束時間／地點。
 * **草稿階段不檢查**（現場常是先開好單、事後補時間地點），只在「送出／存檔並通知」時擋——
 * 送出代表這份紀錄要進 AS9100 品質紀錄與列印，表頭有空格就是一份不完整的紀錄。
 * 回傳缺少的欄位名稱陣列（空陣列＝都有填）；前端 meetingHeadMissing() 是同一組欄位與措辭。
 */
function meeting_head_missing(array $m): array {
    $out = [];
    if (trim((string)($m['meeting_date'] ?? '')) === '') $out[] = '會議日期';
    if (trim((string)($m['start_time']   ?? '')) === '') $out[] = '開始時間';
    if (trim((string)($m['end_time']     ?? '')) === '') $out[] = '結束時間';
    if (trim((string)($m['location']     ?? '')) === '') $out[] = '地點';
    return $out;
}

/** 可不可以送主席簽核：回傳擋下的原因（空字串＝三個條件都到齊、可以送）。
 *  手動送出用它產生錯誤訊息，自動送出用它判斷時機，兩邊規則保證一致（不要各寫一份）。 */
function meeting_submit_blocker(PDO $db, array $m): string {
    $id = (int)$m['meeting_id'];
    if (!in_array((string)$m['status'], ['draft', 'rejected'], true)) return '此會議記錄已送出過';
    $headMiss = meeting_head_missing($m);
    if ($headMiss) return '尚未填寫：' . implode('、', $headMiss) . '，這幾欄是送出前的必填欄位';
    if (!$m['chair_user_id']) return '請先指定本次會議主席';
    $sumMiss = meeting_mr_summary_missing($m);
    if ($sumMiss) return '管理審查會議送出前，「管理審查結果摘要」5 個問題都要回答，尚未填寫：' . implode('、', $sumMiss);
    $ac = $db->prepare("SELECT COUNT(*) FROM meeting_attendee WHERE meeting_id=?"); $ac->execute([$id]);
    if ((int)$ac->fetchColumn() === 0) return '請先加入出席人員名單';
    $itq = $db->prepare("SELECT * FROM meeting_item WHERE meeting_id=? ORDER BY kind, sort_order, item_id");
    $itq->execute([$id]);
    $items = $itq->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) return '請至少建立一項會議要項或上級指示要項';
    $un = $db->prepare("SELECT COUNT(*) FROM meeting_attendee WHERE meeting_id=? AND signed=0"); $un->execute([$id]);
    if ((int)$un->fetchColumn() > 0) return '尚有出席人員未完成現場簽到，請先完成全部出席人員簽到再送出';
    $miss = meeting_items_missing_owner($db, $id);
    if ($miss) return '下列項目尚未指定負責人／負責部門，請先指定：' . implode('、', $miss);
    // 套用會議範本留下的【待填：…】必須全部填掉才能送出
    require_once __DIR__ . '/meeting_tpl_lib.php';
    foreach ($items as $it) {
        if (meeting_tpl_has_blank((string)$it['content'])) return '項目「' . mb_substr(preg_replace('/\s+/u', ' ', (string)$it['content']), 0, 20) . '…」還有【待填：…】的內容沒有填寫，請先填入';
    }
    foreach ($items as $it) {
        if (!meeting_item_is_confirmed($db, $it)) {
            return '項目「' . mb_substr((string)$it['content'], 0, 20) . '…」尚有負責部門/指定人員未確認回簽，請先「存檔並通知」，待對方回覆確認後再送出';
        }
    }
    return '';
}

/** 真正執行送出：建立主席簽核紀錄＋發通知＋狀態改 submitted。呼叫前請先自行跑過 meeting_submit_blocker()。
 *  $byUid/$byName＝送出人（自動送出時一律傳記錄人，讓主席收到的通知與簽核紀錄跟手動送出長得一樣）。
 *  回傳空字串＝成功，否則為錯誤訊息。 */
function meeting_submit_to_chair(PDO $db, array $m, int $byUid, string $byName): string {
    $id = (int)$m['meeting_id'];
    $chair = meeting_chair_signer_effective($db, (int)$m['chair_user_id'], (string)$m['chair_name']);
    if (!$chair['id']) return '找不到主席簽核人';
    $apId = eg_approval_submit($db, 'meeting', $id, 'chair', $byUid, $byName);
    $ev = meeting_notify($db, $id, $chair['id'],
        '「' . $m['subject'] . '」會議記錄待主席確認簽章',
        $byName . ' 送出「' . $m['subject'] . '」（' . $m['meeting_date'] . '）會議記錄，請確認內容並簽章（點入可看完整會議要項，並直接確認或退回）。'
        . ($chair['is_delegated'] ? '（原主席今日行程忙碌，已轉由代理人處理）' : ''), $byUid);
    if ($ev) eg_approval_set_live_event($db, $apId, $ev);
    $db->prepare("UPDATE meeting_record SET status='submitted', updated_at=NOW() WHERE meeting_id=?")->execute([$id]);
    meeting_create_calendar_if_missing($db, $id);   // 送出後行事曆沒有這場會議就自動建立（手動送出與自動送出共用這一處）
    return '';
}

/** 會議記錄送出後，若尚未連結行事曆事件就自動建立一筆（類別＝會議、備註註明由會議紀錄自動建立），並同步出席人員。 */
function meeting_create_calendar_if_missing(PDO $db, int $meetingId): void {
    try {
        $q = $db->prepare("SELECT cal_event_id, subject, meeting_date, start_time, end_time, location FROM meeting_record WHERE meeting_id=?");
        $q->execute([$meetingId]);
        $m = $q->fetch(PDO::FETCH_ASSOC);
        if (!$m || (int)($m['cal_event_id'] ?? 0) > 0) return;
        $s = $m['start_time'] ?: '09:00'; $e = $m['end_time'] ?: $s;
        $db->prepare("INSERT INTO evenement (title, category_id, start, `end`, allday, remark) VALUES (?,2,?,?,0,?)")
           ->execute([$m['subject'], $m['meeting_date'].' '.$s.':00', $m['meeting_date'].' '.$e.':00',
                      '由會議紀錄自動建立' . ($m['location'] ? '（地點：' . $m['location'] . '）' : '')]);
        $eid = (int)$db->lastInsertId();
        $db->prepare("UPDATE meeting_record SET cal_event_id=? WHERE meeting_id=?")->execute([$eid, $meetingId]);
        meeting_sync_calendar($db, $meetingId);
    } catch (Throwable $ex) { error_log('meeting_create_calendar_if_missing: ' . $ex->getMessage()); }
}

/** 三個條件都到齊時自動送出主席簽核，並回報記錄人一聲（使用者要求：不必再手動按一次送簽核）。
 *  凡是「可能讓最後一個條件成立」的動作做完後都呼叫這支：項目確認（現場密碼簽名／通知回覆）、出席簽到、存檔（指定主席）。
 *  刻意不在超管「補齊簽章日期」時呼叫——那是補歷史紙本用的救濟工具，scope=all 本來就會自己把整條簽核鏈補完，
 *  在那裡自動送出只會多發一則主席通知。回傳 true＝這次真的送出去了。 */
function meeting_try_auto_submit(PDO $db, int $meetingId): bool {
    try {
        if (!meeting_auto_submit_enabled($db)) return false;
        $st = $db->prepare("SELECT * FROM meeting_record WHERE meeting_id=?");
        $st->execute([$meetingId]);
        $m = $st->fetch(PDO::FETCH_ASSOC);
        if (!$m) return false;
        if (meeting_submit_blocker($db, $m) !== '') return false;
        $byUid = (int)$m['recorder_user_id'];
        $byName = (string)$m['recorder_name'];
        if (!$byUid) return false;
        if (meeting_submit_to_chair($db, $m, $byUid, $byName) !== '') return false;
        // 記錄人不一定是觸發的人（多半是別人回簽補上最後一項），一定要讓他知道已經送出去了
        meeting_notify_result($db, $meetingId, $byUid,
            '「' . $m['subject'] . '」會議記錄已自動送出主席簽核',
            '「' . $m['subject'] . '」（' . $m['meeting_date'] . '）的出席簽到與負責部門回簽都已全部完成，系統已自動送交主席確認簽章，不需要再手動送出。',
            $byUid);
        return true;
    } catch (Throwable $e) { return false; }
}

/* ============================================================
 * 出貨目標達成率快照：資料新鮮度檢查（前一個工作天，比照 leave_lib eg_leave_is_workday 的工作日判定）
 * ============================================================ */
function meeting_prev_workday(PDO $db, string $date): string {
    require_once __DIR__ . '/leave_lib.php';
    $d = $date;
    for ($i = 0; $i < 14; $i++) {
        $d = date('Y-m-d', strtotime($d . ' -1 day'));
        if (eg_leave_is_workday($db, $d)) return $d;
    }
    return $d;
}

/** 出貨資料是否已更新至「前一個工作天」；未達標回傳最新日期供前端提示還差幾天 */
function meeting_kpi_freshness(PDO $db, string $today): array {
    $need = meeting_prev_workday($db, $today);
    $latest = null;
    try { $latest = $db->query("SELECT MAX(Order_date) FROM is_list")->fetchColumn(); } catch (Throwable $e) {}
    $ok = $latest && $latest >= $need;
    return ['ok'=>$ok, 'need_asof'=>$need, 'latest'=>$latest ?: null];
}

/**
 * 出貨目標達成率快照，供產銷會議紀錄插入用：直接呼叫共用 kpi_weekly_report()（與
 * views/Sales/Shipping_Analysis_new.php 的 KPI 週報同一套函式），4 週明細＋合計＋大額前三名
 * 全部一併存進快照，畫面/列印顯示的內容才會跟該頁「月份出貨KPI週報」完全一致。
 */
function meeting_kpi_snapshot(PDO $db, int $year, int $month): array {
    return kpi_weekly_report($db, $year, $month);
}

/* ============================================================
 * 附件路徑（比照 ai-rules/07，DB只存檔名，路徑即時組）
 * ============================================================ */
function meeting_attach_dir(PDO $db): string {
    return eg_attach_dir($db, 'meeting_nas_dir', '會議紀錄');
}
function meeting_setting_get(PDO $db, string $key, string $default = ''): string {
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key=?");
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null) ? $default : (string)$v;
    } catch (Throwable $e) { return $default; }
}
function meeting_setting_save(PDO $db, string $key, string $value): void {
    $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                  ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$key, $value]);
}

/* ============================================================
 * 超級管理員：補齊/修改簽章日期（僅員工id=1且state=99；2026-08-05使用者明確要求，比照
 * eg_leave_verify_superadmin_password 慣例不另發明一套）。用途：出席簽到/項目確認簽名/主席
 * 總經理簽核忘記簽或日期需要更正時的救濟，密碼每次呼叫都驗證(fail-closed)，前端只需畫面上輸入一次重複帶入即可。
 * ============================================================ */
function meeting_is_superadmin(PDO $db, int $uid): bool {
    if ($uid !== 1) return false;
    try {
        $st = $db->prepare("SELECT state FROM user WHERE id=1 LIMIT 1");
        $st->execute();
        return (int)$st->fetchColumn() === 99;
    } catch (Throwable $e) { return false; }
}
/* 記錄人員的候選名單（超級管理員更換記錄人用，**唯一實作**，前後端共用同一份）。
   一律依【會議日期當時】解析（ai-rules/22 第5坑）：用 eg_people_posts()/eg_people_list() 的話只會回「今天在職的人」，
   補 2024/2025 的舊紀錄時「當時在職、現已離職」的記錄人一個都挑不到，而且畫面上只是「沒這個人」不報錯。
   一人有兼任就一個職務一列（鐵則⑥），點選時才找得到「主職那個部門底下的他」。 */
function meeting_recorder_candidates(PDO $db, string $meetingDate): array {
    require_once __DIR__ . '/people_lib.php';
    $date = trim($meetingDate);
    $rows = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
          ? eg_people_posts_asof($db, ['states'=>[1,2,3]], $date)
          : eg_people_posts($db, ['states'=>[1,2,3]]);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'         => (int)$r['id'],
            'post_key'   => (string)($r['post_key'] ?? ((int)$r['id'] . ':0')),
            'user_cname' => (string)$r['user_cname'],
            'dept_name'  => (string)($r['dept_name'] ?? ''),
            'position_name' => (string)($r['position_name'] ?? ''),
            'is_former'  => (int)($r['is_former'] ?? 0),
            'display'    => (string)($r['display'] ?? trim(($r['dept_name'] ?? '') . '　' . ($r['position_name'] ?? '') . '　' . $r['user_cname'])),
        ];
    }
    return $out;
}
function meeting_verify_superadmin_password(PDO $db, string $password): array {
    if ($password === '') return ['ok'=>false, 'msg'=>'請輸入超級管理員密碼'];
    try {
        $st = $db->prepare("SELECT user_password FROM `user` WHERE id=1 LIMIT 1");
        $st->execute();
        $real = $st->fetchColumn();
        if ($real === false) return ['ok'=>false, 'msg'=>'查無超級管理員帳號'];
        if (!hash_equals((string)$real, $password)) return ['ok'=>false, 'msg'=>'密碼錯誤'];
    } catch (Throwable $e) { return ['ok'=>false, 'msg'=>'密碼驗證失敗']; }
    return ['ok'=>true, 'msg'=>''];
}

/* ============================================================
 * 【已停用，保留供舊呼叫端相容】2026-08-26 起挑出席人員改走 person_schedule_lib.php：
 * 有行程的人不再「直接消失」，而是列出來並在名字右方顯示當天行程（請假/公出/外訓/其他會議），
 * 與會議時段重疊者提示重疊，只有「請假且重疊」才不可勾選（使用者拍板）。目前站上已無呼叫端。
 *
 * 出席人員候選過濾(2026-08-06使用者明確要求)：不應該選得到「會議當天時段有請假(含留職停薪等)」的人員；
 * 超級管理員(state=99)本身已透過 eg_people_list 的 states 參數在呼叫端排除，這裡只處理請假時段重疊判斷。
 * 沒有會議時間(start/end)時視為整天，用 00:00~23:59 判斷；重用 leave_lib 既有的 eg_leave_user_busy_in_range()
 * （pending/cancel_pending/approved 皆算，跟代理系統判斷忙碌的邏輯一致，不另外發明一套）。
 * ============================================================ */
function meeting_filter_available_people(PDO $db, array $rows, string $meetingDate, ?string $startTime, ?string $endTime): array {
    if (!$rows || $meetingDate === '') return $rows;
    require_once __DIR__ . '/leave_lib.php';
    $start = $meetingDate . ' ' . ($startTime ?: '00:00') . ':00';
    $end   = $meetingDate . ' ' . ($endTime   ?: '23:59') . ':59';
    return array_values(array_filter($rows, function($r) use ($db, $start, $end) {
        $uid = (int)($r['id'] ?? 0);
        return $uid > 0 && !eg_leave_user_busy_in_range($db, $uid, $start, $end);
    }));
}

/* ============================================================
 * 合併列印「製表人」解析：出席者中屬於業務部門(含子部門)、且在職務職稱設定裡職稱有設職級者，
 * 取職級最低(最基層主管)的那一位；同職級多人時全部回傳讓使用者選。
 * ============================================================ */
function meeting_preparer_candidates(PDO $db, int $meetingId): array {
    $deptIds = eg_org_dept_ids($db, 'sales_dept');
    if (!$deptIds) return [];
    $in = implode(',', array_fill(0, count($deptIds), '?'));
    $st = $db->prepare("SELECT a.user_id, a.user_name, MIN(pl.level) AS best_level
                        FROM meeting_attendee a
                        JOIN user_department_position_map m ON m.user_id=a.user_id AND m.department_id IN ($in)
                        JOIN position_level pl ON pl.position_id=m.position_id AND pl.level IS NOT NULL
                        WHERE a.meeting_id=?
                        GROUP BY a.user_id, a.user_name");
    $st->execute(array_merge($deptIds, [$meetingId]));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $maxLevel = max(array_map(fn($r) => (int)$r['best_level'], $rows)); // level 數字越大＝職級越基層
    $out = [];
    foreach ($rows as $r) if ((int)$r['best_level'] === $maxLevel) $out[] = ['id'=>(int)$r['user_id'], 'name'=>$r['user_name']];
    return $out;
}

/* ============================================================
 * 會議通知單（2-GM-05-03）
 *
 * 與會議記錄的關係：**同一筆 meeting_record**，只是多了 notice_* 幾個欄位與自己的簽核關卡
 * （approval_record module='meeting' level='notice'）。表頭（主題／日期／時間／地點／主席／
 * 記錄／出席人員）完全共用，所以要改表頭一律回會議記錄的編輯畫面改，通知單這邊唯讀顯示。
 *
 * 狀態機（notice_status，與 meeting_record.status 各走各的）：
 *   NULL/''   尚未建立
 *   draft     草稿（可改）
 *   submitted 已送出，待主席確認簽章
 *   rejected  主席退回（可改後重送）
 *   done      主席已確認 → 這一刻才把「會議通知」發給應出席人員（使用者拍板的時機）
 * ============================================================ */

/** 通知單上要列出哪些「應出席單位」（管理員設定；留空＝部門主檔全部）。順序一律以部門主檔 sort_order 為準。 */
function meeting_notice_units(PDO $db): array {
    $ids = array_values(array_filter(array_map('intval', explode(',', meeting_setting_get($db, 'meeting_notice_units', '')))));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, name FROM department WHERE id IN ($in) ORDER BY sort_order, id");
        $st->execute($ids);
    } else {
        $st = $db->query("SELECT id, name FROM department ORDER BY sort_order, id");
    }
    return array_map(fn($r) => ['id'=>(int)$r['id'], 'name'=>(string)$r['name']], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** 儲存「應出席單位」設定：一律過部門主檔驗證，不存不存在的 id（鐵律8，前端擋一次這裡再擋一次）。 */
function meeting_notice_units_save(PDO $db, array $ids): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $ok = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id FROM department WHERE id IN ($in) ORDER BY sort_order, id");
        $st->execute($ids);
        $ok = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    meeting_setting_save($db, 'meeting_notice_units', implode(',', $ok));
}

/** 這筆會議的通知單目前狀態（空值一律正規化成 'none'，前端只要判一種寫法） */
function meeting_notice_state(array $m): string {
    $s = trim((string)($m['notice_status'] ?? ''));
    return $s === '' ? 'none' : $s;
}

/** 通知單是否可列印：建立人／管理員／已由主席確認(done) 才可印，比照 meeting_can_print 的理由——
 *  草稿或待簽階段的內容還會變，印出去當正式通知會害現場依舊版時間地點赴會。 */
function meeting_notice_can_print(int $uid, array $perms, array $m): bool {
    if (meeting_notice_state($m) === 'none') return false;
    if (!empty($perms['canAdmin'])) return true;
    if ((int)$m['recorder_user_id'] === $uid) return true;
    return meeting_notice_state($m) === 'done';
}

/** 通知單可不可以編輯（草稿／退回階段，記錄人本人或管理員）。**刻意不看 meeting_record.status**：
 *  會議記錄早就簽核完成的舊場次，也要能補一張通知單上去（補歷史紙本）。 */
function meeting_notice_can_edit(int $uid, array $perms, array $m): bool {
    if (!in_array(meeting_notice_state($m), ['none', 'draft', 'rejected'], true)) return false;
    return (int)$m['recorder_user_id'] === $uid || !empty($perms['canAdmin']);
}

/**
 * 送出前的必填檢查（前端同一份規則先擋一次，這裡是鐵律8 的第二道）。
 * 回傳缺少的欄位中文名陣列，空陣列＝可以送出。
 */
function meeting_notice_missing(PDO $db, array $m): array {
    $miss = [];
    if (trim((string)$m['subject']) === '')            $miss[] = '會議主題';
    if (trim((string)$m['meeting_date']) === '')       $miss[] = '會議日期';
    if (trim((string)($m['start_time'] ?? '')) === '') $miss[] = '會議時間';
    if (trim((string)($m['location'] ?? '')) === '')   $miss[] = '會議地點';
    if (!(int)($m['chair_user_id'] ?? 0))              $miss[] = '主席（請到會議紀錄編輯畫面的出席人員內指定）';
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM meeting_attendee WHERE meeting_id=?");
        $st->execute([(int)$m['meeting_id']]);
        if ((int)$st->fetchColumn() === 0) $miss[] = '出席人員（請到會議紀錄編輯畫面加入）';
    } catch (Throwable $e) {}
    if (trim((string)($m['notice_depts'] ?? '')) === '') $miss[] = '應出席單位';
    if (trim((string)($m['notice_date'] ?? '')) === '')  $miss[] = '通知日期';
    return $miss;
}


/* ============================================================
 * 通知日期（notice_date）＝會議通知單的業務日期，兩格圖章都印這一天（ai-rules/18）。
 * 三條規則都是使用者 2026-09-29 明確指定的：
 *   ①一定要比會議日期早（開會前才叫「通知」，同一天或之後發等於沒有通知到）
 *   ②不可以是假日（沒有人上班，蓋不出那天的章）
 *   ③簽章者當天都要有上班——不可整天休假、不可整天公出、更不可以那天根本還沒到職或已離職
 * 簽章者＝主席（主席確認）與記錄人（製表），也就是紙本上那兩格章的人。
 * ============================================================ */

/** 這張通知單的兩位簽章者（主席／製表）：回傳 [['uid'=>,'name'=>,'role'=>], ...]，沒指定的略過 */
function meeting_notice_signers(array $m): array {
    $out = [];
    if ((int)($m['chair_user_id'] ?? 0) > 0)
        $out[] = ['uid'=>(int)$m['chair_user_id'], 'name'=>(string)($m['chair_name'] ?? ''), 'role'=>'主席'];
    if ((int)($m['recorder_user_id'] ?? 0) > 0)
        $out[] = ['uid'=>(int)$m['recorder_user_id'], 'name'=>(string)($m['recorder_name'] ?? ''), 'role'=>'製表'];
    return $out;
}

/**
 * 某一天某個人「整天不在」的原因（空字串＝這天有上班，可以蓋章）。
 * 行程一律走共用的 person_schedule_lib（請假／公出／教育訓練／其他會議同一套判定），不自己查表。
 * **只有「整天」才算不在**：請半天假、下午公出的人當天還是有到班，章蓋得出來（使用者原話是
 * 「不可外出整天、整天休假」），所以部分時段的行程不擋。
 */
function meeting_notice_absent_reason(PDO $db, int $uid, string $date): string {
    // ① 那天在不在職（還沒到職／已離職）。用共用庫的 asof 判定，不自己解讀 state 欄位。
    $inService = eg_people_list_asof($db, ['user_ids'=>[$uid], 'states'=>[1,2,3]], $date);
    if (!$inService) return '該日不在職（尚未到職或已離職）';
    // ② 整天休假／整天公出
    try {
        require_once __DIR__ . '/person_schedule_lib.php';
        $sched = eg_psched_for_users($db, [$uid], $date);   // 不帶時段＝以整天為比對範圍
        foreach ($sched[$uid] ?? [] as $it) {
            $src = (string)($it['source'] ?? '');
            if ($src !== 'leave' && $src !== 'trip') continue;   // 使用者指定只擋這兩種（外訓等只是提示，不擋）
            if (!meeting_notice_is_allday($it)) continue;        // 半天假、下午才出去的人上午還在，章蓋得出來
            return $src === 'leave' ? ('該日整天請假（' . (string)$it['text'] . '）')
                                    : ('該日整天公出在外（' . (string)$it['text'] . '）');
        }
    } catch (Throwable $e) { /* 行程查不到就不擋，寧可放行也不要因為查詢失敗讓人存不了檔 */ }
    return '';
}

/** 這筆行程算不算「整天不在」。
 *  `eg_psched_for_users()` 的 allday 只有「跨日的假」「完全沒填時間的公出」才會是 1，
 *  但實測公出單多半填 08:30~17:30 ——那就是外出整天，只看 allday 會整批漏掉（2026-09-29 實測）。
 *  故另外判「有沒有橫跨整個上班核心時段」：涵蓋 09:00~16:00 就視為整天不在；
 *  請半天假、下午才出去的人不符合，仍算有上班（使用者原話是「不可外出整天、整天休假」）。 */
const MEETING_NOTICE_CORE_START = '09:00';
const MEETING_NOTICE_CORE_END   = '16:00';
function meeting_notice_is_allday(array $item): bool {
    if (!empty($item['allday'])) return true;
    $t = (string)($item['time'] ?? '');
    if (!preg_match('/^(\d{2}:\d{2})~(\d{2}:\d{2})$/', $t, $mm)) return false;
    return $mm[1] <= MEETING_NOTICE_CORE_START && $mm[2] >= MEETING_NOTICE_CORE_END;
}

/**
 * 檢查一個通知日期合不合法。回傳 ['ok'=>bool, 'errors'=>[中文原因...]]。
 * 前端即時檢查與後端存檔各呼叫一次，**同一份規則**（鐵律8：只擋前端＝直打 API 就繞過去了）。
 */
function meeting_notice_date_check(PDO $db, array $m, string $date): array {
    $err = [];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return ['ok'=>false, 'errors'=>['通知日期格式不正確']];
    $mDate = substr((string)($m['meeting_date'] ?? ''), 0, 10);
    if ($mDate !== '' && $date >= $mDate) {
        $err[] = '通知日期必須早於會議日期（' . eg_fmt_date($mDate) . '），開會前才叫通知';
    }
    try {
        require_once __DIR__ . '/leave_lib.php';
        if (!eg_leave_is_workday($db, $date)) $err[] = '通知日期 ' . eg_fmt_date($date) . ' 不是工作日（假日沒有人上班）';
    } catch (Throwable $e) {}
    foreach (meeting_notice_signers($m) as $s) {
        $why = meeting_notice_absent_reason($db, $s['uid'], $date);
        if ($why !== '') $err[] = $s['role'] . '「' . $s['name'] . '」' . $why . '，無法在這一天蓋章';
    }
    return ['ok'=>!$err, 'errors'=>$err];
}

/**
 * 建議一個可用的通知日期：從「今天」與「會議日期前一天」取較早者往前找，
 * 第一個通過 meeting_notice_date_check() 的就是它（最多往前找 90 天，找不到回空字串）。
 * 用途：①新建通知單時的預設值 ②補歷史紙本時，會議日期早就過了，預設要落在那場會議之前
 * 而不是今天（今天填下去一定違反「通知日期要比會議早」）。
 */
function meeting_notice_suggest_date(PDO $db, array $m): string {
    $mDate = substr((string)($m['meeting_date'] ?? ''), 0, 10);
    if ($mDate === '') return '';
    $today = date('Y-m-d');
    $start = ($today < $mDate) ? $today : date('Y-m-d', strtotime($mDate . ' -1 day'));
    for ($i = 0; $i < 90; $i++) {
        $d = date('Y-m-d', strtotime($start . ' -' . $i . ' day'));
        if ($d >= $mDate) continue;
        if (meeting_notice_date_check($db, $m, $d)['ok']) return $d;
    }
    return '';
}

/** 圖章上要印的日期：一律用通知日期（本單的業務日期）；舊資料沒填過就退回送出日／會議日期 */
function meeting_notice_stamp_date(array $m): string {
    $d = substr((string)($m['notice_date'] ?? ''), 0, 10);
    if ($d !== '') return $d;
    $d = substr((string)($m['notice_submitted_at'] ?? ''), 0, 10);
    return $d !== '' ? $d : substr((string)($m['meeting_date'] ?? ''), 0, 10);
}

/** 通知單的「應出席單位」名稱（依部門主檔即時查，不存冗餘名稱；查不到的 id 直接略過） */
function meeting_notice_dept_names(PDO $db, array $m): array {
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)($m['notice_depts'] ?? '')))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT name FROM department WHERE id IN ($in) ORDER BY sort_order, id");
    $st->execute($ids);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** 通知單內容摘要（待簽通知與會議通知共用同一份措辭，兩邊不會走鐘＝ai-rules/17 要求內容看得完整） */
function meeting_notice_summary(PDO $db, array $m): string {
    return '通知日期：' . eg_fmt_date(meeting_notice_stamp_date($m)) . "\n"
         . '會議主題：' . (string)$m['subject'] . "\n"
         . '日期時間：' . eg_fmt_date((string)$m['meeting_date']) . ' '
           . (string)($m['start_time'] ?? '') . ((string)($m['end_time'] ?? '') !== '' ? '~' . (string)$m['end_time'] : '') . "\n"
         . '地點：' . ((string)($m['location'] ?? '') ?: '—') . "\n"
         . '主席：' . ((string)($m['chair_name'] ?? '') ?: '—') . '　記錄：' . ((string)($m['recorder_name'] ?? '') ?: '—') . "\n"
         . '應出席單位：' . (implode('、', meeting_notice_dept_names($db, $m)) ?: '—') . "\n"
         . '會議要項：' . (trim((string)($m['notice_items'] ?? '')) !== '' ? (string)$m['notice_items'] : '—');
}

/** 通知單待主席確認的通知（ref_type 刻意與會議記錄的 MEETING_APPROVAL 分開）：
 *  兩者可能同時在等主席處理，共用同一個 ref_type 的話 meeting_notify() 的「關掉舊通知」
 *  會把會議記錄那一則一起關掉，主席就永遠收不到其中一則。 */
function meeting_notice_notify_chair(PDO $db, array $m, int $toUid, int $fromUid, bool $isResend = false): int {
    if (!$toUid) return 0;
    $mid = (int)$m['meeting_id'];
    $title = '「' . (string)$m['subject'] . '」會議通知單待主席確認簽章';
    $body  = ($isResend ? '（修改後重新送出）' : '')
           . '會議通知單已送出，請確認內容並簽章。' . "\n"
           . '※ 確認簽章後，系統才會把會議通知發給應出席人員。' . "\n\n"
           . meeting_notice_summary($db, $m);
    try {
        meeting_notice_close_chair_notice($db, $mid);
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '會議通知單簽核', 1, 'MEETING_NOTICE', ?)")
           ->execute([$title, $body, $fromUid, $mid]);
        $eid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'sign')")
           ->execute([$eid, $toUid]);
        try {
            require_once __DIR__ . '/../push/push_send.php';
            eg_push_send_to_users($db, eg_push_event_recipients($db, $eid), ['title'=>$title, 'body'=>mb_substr($body, 0, 480)]);
        } catch (Throwable $e) {}
        return $eid;
    } catch (Throwable $e) { return 0; }
}

/** 關掉這筆會議「通知單待主席確認」還生效中的通知（換階段／撤回／已簽完都要關） */
function meeting_notice_close_chair_notice(PDO $db, int $meetingId): void {
    try {
        $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                      WHERE ref_type='MEETING_NOTICE' AND ref_id=? AND (enddate IS NULL OR enddate>=CURDATE())")
           ->execute([$meetingId]);
    } catch (Throwable $e) {}
}

/**
 * 發「會議通知」給應出席人員（使用者拍板：**主席確認簽章之後**才發，不是送出當下）。
 * 對象＝本次出席名單上的人——「應出席單位」只是紙本上的勾選欄，部門底下實際要來的是誰，
 * 由記錄人在出席名單上指定，所以通知得到的一律是名單上的具體人員。
 * 純資訊型通知（mode='read'）；內容要看得完整（ai-rules/17）。回傳通知到的人數。
 */
function meeting_notice_send_to_attendees(PDO $db, array $m, int $fromUid): int {
    $mid = (int)$m['meeting_id'];
    try {
        $st = $db->prepare("SELECT user_id FROM meeting_attendee WHERE meeting_id=?");
        $st->execute([$mid]);
        $uids = array_values(array_unique(array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)))));
        if (!$uids) return 0;
        $title = '【會議通知】' . eg_fmt_date((string)$m['meeting_date']) . ' ' . (string)$m['subject'];
        $body  = '請於下列時間出席會議：' . "\n\n" . meeting_notice_summary($db, $m);
        // 重新發送時先關掉上一則，否則鈴鐺上會累積好幾則同一場會議的通知
        $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                      WHERE ref_type='MEETING_NOTICE_INFO' AND ref_id=? AND (enddate IS NULL OR enddate>=CURDATE())")
           ->execute([$mid]);
        // 有效期到會議當天為止（會議過了還掛在鈴鐺上只是雜訊）；補歷史資料時會議日期已過，就只留今天
        $end = ((string)$m['meeting_date'] >= date('Y-m-d')) ? (string)$m['meeting_date'] : date('Y-m-d');
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), ?, ?, ?, 0, ?, '會議通知單', 1, 'MEETING_NOTICE_INFO', ?)")
           ->execute([$end, $title, $body, $fromUid, $mid]);
        $eid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')");
        foreach ($uids as $u) $ins->execute([$eid, $u]);
        try {
            require_once __DIR__ . '/../push/push_send.php';
            eg_push_send_to_users($db, eg_push_event_recipients($db, $eid), ['title'=>$title, 'body'=>mb_substr($body, 0, 480)]);
        } catch (Throwable $e) {}
        $db->prepare("UPDATE meeting_record SET notice_sent_at=NOW() WHERE meeting_id=?")->execute([$mid]);
        return count($uids);
    } catch (Throwable $e) { return 0; }
}

/**
 * 超級管理員自動簽章的實際動作（密碼驗證留在 API 那一層，這裡只做事）。
 * 抽成函式的理由有兩個：①API 那一格只剩「驗密碼 → 呼叫這支」，規則只有一份
 * ②密碼是使用者自己設定的、測試時不該去動它，抽出來才能直接對真實資料驗證這段邏輯。
 *
 * 蓋出來的章一律是**主席本人**的（紙本上那一格就是主席的章，蓋超管的章會對不上紙本）；
 * 簽章日期用指定的業務日期、時分秒沿用原值（ai-rules/21：業務日期與精確時間戳分離）。
 * 回傳 ['ok'=>bool, 'msg'=>string, 'sent'=>int]。
 */
function meeting_notice_auto_sign(PDO $db, array $m, string $date, bool $notify, int $byUid): array {
    $id = (int)$m['meeting_id'];
    if (meeting_notice_state($m) === 'none') return ['ok'=>false, 'msg'=>'這筆會議還沒有建立通知單，請先建立並存檔', 'sent'=>0];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return ['ok'=>false, 'msg'=>'日期格式不正確', 'sent'=>0];
    /* 這裡帶進來的 $date 就是**通知日期**（＝本單業務日期，兩格圖章都印它），不是另一個獨立的
       「簽章日期」——補歷史紙本時使用者要的正是「指定那一天」，兩個日期分開只會讓紙上出現
       兩種日期而且對不起來。所以先套用它，再跑與人工送出完全相同的那一份檢查。 */
    $m['notice_date'] = $date;
    $chk = meeting_notice_date_check($db, $m, $date);
    if (!$chk['ok']) return ['ok'=>false, 'msg'=>'通知日期不可用：' . implode('；', $chk['errors']), 'sent'=>0];
    $miss = meeting_notice_missing($db, $m);
    if ($miss) return ['ok'=>false, 'msg'=>'尚未填寫：' . implode('、', $miss), 'sent'=>0];
    $signer = meeting_chair_signer_effective($db, (int)$m['chair_user_id'], (string)$m['chair_name']);
    if (!$signer || !$signer['id']) return ['ok'=>false, 'msg'=>'解析不到主席，請先在會議紀錄的出席人員內指定主席', 'sent'=>0];
    try {
        $db->beginTransaction();
        $rec = eg_approval_latest($db, 'meeting', $id, 'notice');
        if (!$rec) {
            eg_approval_submit($db, 'meeting', $id, 'notice', (int)$m['recorder_user_id'], (string)$m['recorder_name']);
            $rec = eg_approval_latest($db, 'meeting', $id, 'notice');
        }
        if ($rec && $rec['status'] === 'pending') {
            $r = eg_approval_decide($db, (int)$rec['id'], (int)$signer['id'], (string)$signer['name'], 'approved', null);
            if (!$r['success']) throw new RuntimeException($r['message']);
            $rec = eg_approval_latest($db, 'meeting', $id, 'notice');
        }
        if (!$rec || $rec['status'] !== 'approved') throw new RuntimeException('簽核紀錄狀態異常，無法自動簽章');
        $db->prepare("UPDATE approval_record SET decided_at=CONCAT(?,' ',TIME(COALESCE(decided_at,NOW()))) WHERE id=?")
           ->execute([$date, (int)$rec['id']]);
        $db->prepare("UPDATE meeting_record SET notice_status='done', notice_date=?,
                        notice_submitted_at=COALESCE(notice_submitted_at, CONCAT(?,' ',TIME(NOW()))), updated_at=NOW()
                      WHERE meeting_id=?")->execute([$date, $date, $id]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok'=>false, 'msg'=>'自動簽章失敗：' . $e->getMessage(), 'sent'=>0];
    }
    meeting_notice_close_chair_notice($db, $id);
    $sent = $notify ? meeting_notice_send_to_attendees($db, meeting_load_row($db, $id) ?: $m, $byUid) : 0;
    return ['ok'=>true, 'msg'=>'', 'sent'=>$sent];
}

/** 讀一筆會議記錄表頭（查無回 null）。meeting_load() 在 API 內查無會直接 404 結束請求，
 *  共用庫不可以那樣做（CLI 或其他呼叫端會被整個中斷），故另備這支不中斷的版本。 */
function meeting_load_row(PDO $db, int $id): ?array {
    $st = $db->prepare("SELECT * FROM meeting_record WHERE meeting_id=?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
