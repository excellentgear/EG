<?php
/**
 * sopsip_lib.php — 作業標準書(SOP)／標準檢驗指導書(SIP) 唯一實作
 * 建立：2026-09-21
 *
 * 本模組一頁兩分頁：SOP（生產課為主）／SIP（品管課為主），資料結構共用。
 *
 * ── 三個版面（kind）＝照現行紙本，版面決定欄位與列印長相（使用者 2026-09-21 拍板）
 *   equip   設備操作說明書 3-TD-02-01：機台 SOP。機器編號＝machine_list.asset_no，綁 machine_id。
 *   process 製造製程說明書 3-TD-02-02：通用 SOP 與料號 SOP 都走這個版面，差別只在有沒有綁料號。
 *   sip     標準檢驗指導書 2-QA-02-01：通用 SIP 與料號 SIP。
 *
 * ── 適用範圍（scope）
 *   machine 綁機台（只有 equip 用）／general 通用（不綁）／part 綁特定料號
 *   **料號一律綁 d_setting.d_id（料號主檔 ID）不是料號文字**——同一個料號文字在 d_setting
 *   常常有好幾筆、分屬不同客戶（記憶 bom_client_name_cache 同一條）；part_no_text 只是顯示用快取。
 *   **機台一律綁 machine_list.machine_id**，畫面顯示用 asset_no（機器編號）與 field_no（現場編號）。
 *
 * ── 版次（使用者拍板：同一份文件保留版次歷程）
 *   ss_doc 是「一份文件」，ss_ver 是它的每一個版次。改版＝新增一個 ss_ver（內容由上一版帶過來），
 *   舊版查得到也印得出來，doc.cur_ver_id 指向現行版。紙本上的「修改記錄／修訂履歷」表不另外手打，
 *   由各版次的 ver_no＋form_date＋rev_note＋三個簽章組出來（鐵律4：同一份資訊只有一個來源）。
 *
 * ── 簽核（使用者拍板：三種表單統一成 製表→審核→核准 三關）
 *   關卡代碼與順序的唯一登記處＝ss_slots()。製造製程說明書紙本上的「初審」格因此不印。
 *   簽核人必須：①在**表單日期**當時在職（ai-rules/22 依業務日期回推當時職務與部門職稱）
 *              ②**簽章日期當天沒有請整天假**（半天假仍可簽）＝ss_person_day_ok()
 *   兩條都在前端擋一次、後端存檔時用同一支函式再擋一次（鐵律8）。
 */

require_once __DIR__ . '/people_lib.php';
require_once __DIR__ . '/position_history_lib.php';
require_once __DIR__ . '/asdoc_lib.php';
require_once __DIR__ . '/process_type_lib.php'; // eg_process_type_id()：檢驗項目預設值範本依製程大類退回要用
/* 量具（檢驗設備一覽表）怎麼判在不在用、在別的頁面要顯示哪幾欄：一律走這一支，不自己寫條件。
   **qc_tool.state 是 1＝停用、0/NULL＝在用**，本檔原本寫反了，
   於是在用的 QC-001／QC-002 在挑檢具清單裡一支都看不到、停用的 QC-003 反而一直列出來。 */
require_once __DIR__ . '/qc_tool_display_lib.php';

/** 版面（kind）＝紙本的三種表單。唯一登記處，新增版面只改這裡 */
function ss_kinds(): array
{
    return [
        'equip'   => ['label' => '設備操作說明書', 'tab' => 'sop', 'as_no' => '3-TD-02-01', 'module' => 'sop_equip'],
        'process' => ['label' => '製造製程說明書', 'tab' => 'sop', 'as_no' => '3-TD-02-02', 'module' => 'sop_process'],
        'sip'     => ['label' => '標準檢驗指導書', 'tab' => 'sip', 'as_no' => '2-QA-02-01', 'module' => 'sip'],
    ];
}

/** 適用範圍 */
function ss_scopes(): array
{
    return ['machine' => '機台', 'tool' => '量具／檢驗設備', 'general' => '通用', 'part' => '特定料號'];
}

/**
 * 每個版面允許哪些適用範圍。
 * **三種版面一律四種都給**（使用者 2026-09-22 指定：改綁定對象的下拉要與新增文件完全一樣）——
 * 現場的製造製程說明書與標準檢驗指導書本來就常常是「這一台機器（或這一支量具）怎麼做」，
 * 例：KAPP 心軸備援確認就是綁在機台上的製程說明書；限制成只有設備操作說明書能綁機台，
 * 那種文件就只能改成「通用」再把機台寫進內文，之後誰也查不回來是哪一台。
 * 綁定對象的填寫與驗證一律由 $scope 決定（見 ss_doc_save／ss_dup_find／ss_auto_title），
 * 與版面無關，所以放寬這裡不會讓任何一種版面少驗一道。
 */
function ss_kind_scopes(string $kind): array
{
    return array_keys(ss_scopes());
}

/**
 * **新增文件**時可以挑哪些適用範圍（與上面那支刻意分開，唯一登記處）。
 * 使用者 2026-09-30：「新增文件畫面太複雜，設備操作說明書不需要有對應到特定料號的，
 * 應該也不需要通用的；製造製程說明書應該不需要通用的。」
 *
 * **只限制「能不能新建」，不限制「能不能存在」**——`ss_kind_scopes()` 維持四種全開，
 * 所以既有文件（實測：製造製程說明書＋通用 有 10 份，如 KAPP 心軸上下工件、TTi 自我診斷 SOP）
 * 照常開得起來、改得動、也仍然可以維持原本的適用範圍；只是不會再有人新建同一種。
 * 真的要再開放，把那一列加回來就好。
 */
function ss_kind_scopes_new(string $kind): array
{
    // 設備操作說明書的「特定料號」與「通用」實測 0 份，直接不再開放新建
    if ($kind === 'equip')   return ['machine', 'tool'];
    /* 製造製程說明書的「通用」**目前還有 10 份在用**（KAPP 心軸上下工件、TTi 自我診斷 SOP…），
       使用者 2026-09-30：「那先不要移除，請改黃底並增加小字 待確認是否移除」。
       所以照樣列出來、只是標成待確認（見 ss_kind_scope_note()）。 */
    if ($kind === 'process') return ['machine', 'tool', 'general', 'part'];
    // 標準檢驗指導書不綁機台（也不綁量具——它本來就是「這個料號要怎麼檢驗」）
    if ($kind === 'sip') return ['general', 'part'];
    return array_keys(ss_scopes());
}

/**
 * 某一種「版面×適用範圍」要不要在新增畫面上標註（唯一登記處）。
 * 回 ['flag'=>'warn','note'=>'…'] 或 null。**只是標註，不影響能不能建**。
 */
function ss_kind_scope_note(string $kind, string $scope): ?array
{
    if ($kind === 'process' && $scope === 'general') {
        return ['flag' => 'warn', 'note' => '待確認是否移除（目前仍有既有文件在用）'];
    }
    return null;
}

/**
 * 這個料號的 BOM 上實際出現過的製程（使用者 2026-09-30：製程要顯示 BOM 製程提供選擇）。
 * **料號歸戶一律兩段式**：先用主鍵 `bom.d_setting_id`，再用「料號文字＋客戶」補
 * ——`bom.d_setting_id` 實測八成是 NULL（記憶 bom_d_setting_id_mostly_null），
 * 只比主鍵會查出一片空白而且完全不報錯。
 * 依出現次數多的排前面（現場最常做的那幾關先看到）。
 */
function ss_part_processes(PDO $db, int $partDId): array
{
    if ($partDId <= 0) return [];
    try {
        $st = $db->prepare("SELECT d_id, D_Setting_Id, Customer_Id FROM d_setting WHERE d_id=?");
        $st->execute([$partDId]);
        $part = $st->fetch(PDO::FETCH_ASSOC);
        if (!$part) return [];
        $ptext = (string)$part['D_Setting_Id'];
        /* 同一個料號文字在 d_setting 常常有好幾筆、分屬不同客戶。
           **只有一筆時**才可以放心只比料號文字（沒有別家可以混進來）；
           有好幾筆時一定要再比客戶，否則會把別家同名料號的製程一起列出來。
           `bom.Client_Name` 是文字快取、與客戶主檔的寫法常常不同（記憶 bom_client_name_cache），
           所以比對走會計模組含別名的 acc_customer_by_name()，不要用字串完全相等。 */
        $q = $db->prepare("SELECT COUNT(*) FROM d_setting WHERE D_Setting_Id=?");
        $q->execute([$ptext]);
        $sameText = (int)$q->fetchColumn();

        $sql = "SELECT bi.process_no, p.ProcessName, COUNT(DISTINCT b.bom) bom_n, MAX(b.Created_At) last_at,
                       GROUP_CONCAT(DISTINCT b.Client_Name) cli
                FROM bom b
                JOIN bom_ing bi ON bi.bom = b.bom AND bi.process_no IS NOT NULL AND bi.process_no > 0
                LEFT JOIN process_no p ON p.ProcessNo = bi.process_no
                WHERE b.d_setting_id = ? OR b.d_id = ?";
        $par = [$partDId, $ptext];
        $sql .= " GROUP BY bi.process_no, p.ProcessName ORDER BY bom_n DESC, bi.process_no";
        $st = $db->prepare($sql);
        $st->execute($par);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
    // 同名料號有好幾筆時才過濾客戶（只有一筆就沒有混到別家的風險）
    $wantCus = '';
    if ($sameText > 1 && trim((string)$part['Customer_Id']) !== '') $wantCus = trim((string)$part['Customer_Id']);
    if ($wantCus !== '') {
        require_once __DIR__ . '/acc_lib.php';
        /* acc_customer_by_name() 回的是**整張「名稱→客戶」對照表**（含別名），
           不是查單一筆——第二個參數是 $reload 不是名稱，傳名稱進去會被當成 true 重載整張表。 */
        $cmap = function_exists('acc_customer_by_name') ? acc_customer_by_name($db) : [];
        $keep = [];
        foreach ($rows as $r) {
            $ok = false;
            foreach (explode(',', (string)($r['cli'] ?? '')) as $nm) {
                $nm = trim($nm);
                if ($nm === '') continue;
                $c = $cmap[$nm] ?? null;
                if ($c && (string)($c['customer_id'] ?? '') === $wantCus) { $ok = true; break; }
            }
            if ($ok) $keep[] = $r;
        }
        $rows = $keep;
    }
    $out = [];
    foreach ($rows as $r) {
        $no = (int)$r['process_no'];
        $out[] = ['process_no' => $no,
                  'name' => (string)($r['ProcessName'] ?? '') ?: ('製程 ' . $no),
                  'bom_n' => (int)$r['bom_n'],
                  'known' => $r['ProcessName'] !== null ? 1 : 0];
    }
    return $out;
}

/**
 * 表單日期防呆（使用者 2026-10-01 指定，唯一實作；前端即時提示、後端存檔時再擋一次＝鐵律8）。
 *   · 比今天晚 → **提醒**（還是存得進去：現場常常先把明天要用的 SOP 建好）
 *   · 超過「今天 + N 個工作天」→ **擋下**（預設 5 天，打錯年份最常見，例如 2027 年）
 *   · 今天或更早 → 完全不囉嗦（補歷史紙本是正常作業）
 * 工作天一律走請假系統那一套 `eg_leave_is_workday()`（依行事曆的假日與補班日算），
 * **不要自己數日曆天**——連假前後會差好幾天。
 * 回傳 ['ok'=>bool, 'level'=>''|'warn'|'error', 'msg'=>string, 'limit'=>'YYYY-MM-DD']
 */
function ss_form_date_check(PDO $db, string $date, int $days = 5): array
{
    $out = ['ok' => true, 'level' => '', 'msg' => '', 'limit' => ''];
    $date = trim($date);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['ok' => false, 'level' => 'error', 'msg' => '表單日期格式不正確', 'limit' => ''];
    }
    $today = date('Y-m-d');
    // 往後數 N 個工作天（當天不算）
    $limit = $today;
    $n = 0; $guard = 0;
    require_once __DIR__ . '/leave_lib.php';
    require_once __DIR__ . '/date_fmt_lib.php';   // 訊息裡要用 eg_fmt_date()，不 require 會 fatal
    while ($n < $days && $guard < 90) {
        $guard++;
        $limit = date('Y-m-d', strtotime($limit . ' +1 day'));
        $isWork = true;
        try { $isWork = (bool)eg_leave_is_workday($db, $limit); } catch (Throwable $e) { $isWork = true; }
        if ($isWork) $n++;
    }
    $out['limit'] = $limit;
    if ($date <= $today) return $out;
    if ($date > $limit) {
        return ['ok' => false, 'level' => 'error', 'limit' => $limit,
                'msg' => '表單日期不可以超過今天往後 ' . $days . ' 個工作天（' . eg_fmt_date($limit)
                       . '）。填 ' . eg_fmt_date($date) . ' 多半是年份或月份打錯了。'];
    }
    return ['ok' => true, 'level' => 'warn', 'limit' => $limit,
            'msg' => '表單日期是未來日期（' . eg_fmt_date($date) . '，今天是 ' . eg_fmt_date($today)
                   . '）。確定要先建起來就按存檔，打錯請改掉。'];
}

/* ── 標題鎖（使用者 2026-09-30：參數名稱與硬體步驟要點由範本帶入，改要先驗本人密碼）── */
const SS_UNLOCK_MIN = 30;   // 解鎖有效期，與訂單追蹤客戶欄解鎖同一個數字

function ss_unlock_key(int $uid, int $verId): string { return $uid . ':' . $verId; }

/** 這個人對這一版有沒有在有效期內解過鎖 */
function ss_unlock_valid(int $uid, int $verId): bool
{
    $t = (int)($_SESSION['ss_key_unlock'][ss_unlock_key($uid, $verId)] ?? 0);
    if ($t <= 0) return false;
    if (time() - $t > SS_UNLOCK_MIN * 60) { unset($_SESSION['ss_key_unlock'][ss_unlock_key($uid, $verId)]); return false; }
    return true;
}

function ss_unlock_mark(int $uid, int $verId): void
{
    if (!isset($_SESSION['ss_key_unlock']) || !is_array($_SESSION['ss_key_unlock'])) $_SESSION['ss_key_unlock'] = [];
    $_SESSION['ss_key_unlock'][ss_unlock_key($uid, $verId)] = time();
}

/**
 * 標準作業流程SOP 的檢驗項目擔當者一律固定（使用者 2026-09-30：固定顯示為「生產」）。
 * **不寫死部門 id**：由 `ss_owner_depts()` 依管理員設定的顯示名稱找，改了名稱這裡跟著走。
 * 找不到就回 0，呼叫端維持原值不動（寧可不改，也不要指到錯的部門）。
 */
function ss_gsop_owner_dept(PDO $db): int
{
    foreach (ss_owner_depts($db) as $d) {
        if (empty($d['on'])) continue;
        if (trim((string)($d['label'] ?? '')) === '生產') return (int)$d['dept_id'];
    }
    return 0;
}

/**
 * 這個適用範圍要不要挑機台（可複選）。
 * machine＝綁的就是機台型號；**part＝綁料號時也可以再指定用哪幾台機器**
 * （使用者 2026-09-22：「SOP 必定是此料號在特定機台上的規範」）——料號是主鍵，機台是附帶條件，
 * 所以重複判定仍然只看料號＋製程，不會因為多綁了機台就變成另一份文件。
 */
function ss_scope_has_machines(string $scope, string $kind = ''): bool
{
    /* **標準檢驗指導書一律不綁機台**（使用者 2026-10-01：那是 QC 的檢驗指導書，
       本來就不該跟哪一台機器綁在一起）。既有資料不刪，只是畫面與判定不再用它。 */
    if ($kind === 'sip') return false;
    return $scope === 'machine' || $scope === 'part';
}

/**
 * 版式（唯一登記處）。**與「版面 kind」是兩回事**：kind 決定這是哪一份 AS 文件，
 * 版式只決定同一份 AS 文件要印成哪一種版型。
 *   std ＝ 既有的「項次／參考圖示／操作步驟／說明」逐步驟版型
 *   gsop＝ 紙本「標 準 作 業 流 程 S O P」：左邊圖面＋檢驗項目、右邊軟體步驟＋硬體步驟
 * 使用者 2026-09-30 拍板併進製造製程說明書（3-TD-02-02）底下，不另開第四種版面
 * ——AS 文件編號本來就涵蓋得了，另開一種還要新建四階文件、新角色碼、新權限區塊。
 */
function ss_layouts(): array
{
    return ['std' => '一般版式', 'gsop' => '標準作業流程 SOP'];
}

/**
 * 這個版面／適用範圍允許哪些版式（唯一判定處，前端與後端都吃它）。
 * **gsop 只給「製造製程說明書＋特定料號」**：紙本的表頭第一欄就是產品料號，
 * 通用或綁機台的文件根本填不出那一格；不限制的話就會變成使用者說的
 * 「三種 SOP 混用反而很難用」（2026-09-30 回報）。
 */
function ss_layout_allowed(string $kind, string $scope = ''): array
{
    if ($kind !== 'process') return ['std'];
    if ($scope === '' || $scope === 'part') return ['std', 'gsop'];
    return ['std'];
}

/** 這份文件實際用哪一種版式（不合法或舊資料一律回 std，既有文件因此完全不受影響） */
function ss_layout_of(array $doc): string
{
    $l = trim((string)($doc['layout'] ?? ''));
    if (!isset(ss_layouts()[$l])) return 'std';
    return in_array($l, ss_layout_allowed((string)($doc['kind'] ?? ''), (string)($doc['scope'] ?? '')), true)
         ? $l : 'std';
}

/** 步驟分段（唯一登記處）。空字串＝既有的一般步驟，不在這份清單裡。 */
function ss_sects(): array
{
    return ['soft' => '軟體步驟', 'hard' => '硬體步驟'];
}

/**
 * 簽核關卡（唯一登記處）。陣列順序就是必須依序完成的順序。
 * maker＝製表（填表人本人，送出當下即成立），review＝審核，approve＝核准。
 */
function ss_slots(): array
{
    return [
        'maker'   => ['label' => '製表', 'seq' => 1],
        'review'  => ['label' => '審核', 'seq' => 2],
        'approve' => ['label' => '核准', 'seq' => 3],
    ];
}

/**
 * 簽章格**由左到右的顯示順序**＝核准 → 審核 → 製表（使用者 2026-09-22 指定，職位高的在左，比照紙本）。
 * 只影響「畫面與列印怎麼排」，**簽核的先後順序仍然是 ss_slots() 的製表→審核→核准**
 * （ss_next_slot()／ss_sign_set() 的時間錯開都吃 ss_slots()，不可以改那邊）。
 * 刻意寫成「把 ss_slots() 反過來」而不是另外列一份：日後關卡增減（例如只有兩格）
 * 這裡自動跟著變，不會出現兩份對不起來的順序。
 */
function ss_slots_display(): array
{
    return array_reverse(ss_slots(), true);
}

function ss_statuses(): array
{
    return ['draft' => '草稿', 'submitted' => '簽核中', 'approved' => '已核准', 'obsolete' => '已作廢'];
}

/* ════════════════════════════ schema ════════════════════════════ */

function ss_ensure_col(PDO $db, string $table, string $col, string $ddl): void
{
    try {
        $st = $db->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $st->execute([$col]);
        if (!$st->fetchColumn()) $db->exec("ALTER TABLE `$table` ADD COLUMN `$col` $ddl");
    } catch (Throwable $e) { /* 表還沒建時交給 CREATE TABLE */ }
}

/**
 * 建表。**一定要先確認表不存在、且不在交易中才下 DDL**——MySQL 的 CREATE TABLE 會造成隱式
 * commit，包在交易裡會讓外層 commit() 爆 "There is no active transaction"，而資料其實已經寫進去，
 * 畫面卻顯示失敗（本專案已在 eg_org_save() 與資料稽核踩過兩次）。
 */
function ss_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if ($db->inTransaction()) return;
        $have = [];
        foreach ($db->query("SHOW TABLES LIKE 'ss\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $t) $have[$t] = 1;

        if (empty($have['ss_doc'])) $db->exec("CREATE TABLE ss_doc (
            doc_id INT AUTO_INCREMENT PRIMARY KEY,
            kind VARCHAR(10) NOT NULL COMMENT 'equip/process/sip 三種版面',
            scope VARCHAR(10) NOT NULL COMMENT 'machine/general/part',
            machine_id INT NULL COMMENT '綁 machine_list.machine_id',
            part_d_id INT NULL COMMENT '綁 d_setting.d_id 料號主檔ID，不是料號文字',
            part_no_text VARCHAR(120) NULL COMMENT '料號文字，顯示用快取',
            title VARCHAR(200) NOT NULL DEFAULT '' COMMENT '文件名稱',
            proc_name VARCHAR(120) NULL COMMENT '製程（工程名稱）',
            cur_ver_id INT NULL COMMENT '現行版次',
            is_deleted TINYINT NOT NULL DEFAULT 0,
            created_at DATETIME NULL, created_by INT NULL, created_by_name VARCHAR(60) NULL,
            modified_at DATETIME NULL, modified_by INT NULL,
            INDEX idx_kind (kind, scope), INDEX idx_part (part_d_id), INDEX idx_machine (machine_id)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='SOP／SIP 文件主檔'");

        if (empty($have['ss_ver'])) $db->exec("CREATE TABLE ss_ver (
            ver_id INT AUTO_INCREMENT PRIMARY KEY,
            doc_id INT NOT NULL,
            ver_no VARCHAR(16) NOT NULL DEFAULT '01' COMMENT '版次，照紙本可為 01/02 或 A/D 或 0',
            form_date DATE NULL COMMENT '表單日期（製表日期）＝業務日期',
            rev_note VARCHAR(255) NULL COMMENT '制/修訂事項',
            status VARCHAR(12) NOT NULL DEFAULT 'draft',
            customer_id VARCHAR(20) NULL, customer_name VARCHAR(120) NULL,
            order_no VARCHAR(60) NULL COMMENT '製令單號（SIP 表頭）',
            qty VARCHAR(40) NULL COMMENT '數量（SIP 表頭）',
            m_maker VARCHAR(120) NULL COMMENT '機器製造商（equip）',
            m_name VARCHAR(120) NULL COMMENT '機器名稱（equip）',
            m_spec VARCHAR(200) NULL COMMENT '型式規格（equip）',
            m_range VARCHAR(200) NULL COMMENT '加工適用範圍（equip）',
            op_method TEXT NULL COMMENT '操作方法（equip）',
            cautions TEXT NULL COMMENT '使用注意事項（equip）',
            maintain TEXT NULL COMMENT '保養維修要點（equip）',
            use_equip VARCHAR(200) NULL COMMENT '使用設備（process）',
            est_hours VARCHAR(60) NULL COMMENT '預計工時（process）',
            notice TEXT NULL COMMENT '注意事項（sip）',
            draw_file_id INT NULL COMMENT '帶入的圖面 ss_file.file_id',
            as_doc_id INT NULL COMMENT '綁定的 AS 文件 id，空＝用版面預設',
            created_at DATETIME NULL, created_by INT NULL,
            modified_at DATETIME NULL, modified_by INT NULL,
            INDEX idx_doc (doc_id, ver_id), INDEX idx_status (status)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='SOP／SIP 版次'");

        if (empty($have['ss_step'])) $db->exec("CREATE TABLE ss_step (
            step_id INT AUTO_INCREMENT PRIMARY KEY,
            ver_id INT NOT NULL, seq INT NOT NULL DEFAULT 1,
            step_name VARCHAR(120) NULL COMMENT '項次名稱',
            img_file_id INT NULL COMMENT '參考圖示 ss_file.file_id',
            step_text TEXT NULL COMMENT '操作步驟',
            note TEXT NULL COMMENT '說明',
            INDEX idx_ver (ver_id, seq)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='製造製程說明書操作步驟'");

        if (empty($have['ss_item'])) $db->exec("CREATE TABLE ss_item (
            item_id INT AUTO_INCREMENT PRIMARY KEY,
            ver_id INT NOT NULL, seq INT NOT NULL DEFAULT 1,
            ctrl_point VARCHAR(160) NULL COMMENT '管理重點',
            q_char VARCHAR(200) NULL COMMENT '品質特性',
            up_limit VARCHAR(40) NULL COMMENT '上限',
            lo_limit VARCHAR(40) NULL COMMENT '下限',
            owner VARCHAR(40) NULL COMMENT '擔當者',
            method VARCHAR(120) NULL COMMENT '檢驗方法',
            tool_no VARCHAR(60) NULL COMMENT '檢具編號',
            freq VARCHAR(80) NULL COMMENT '檢驗頻率',
            note VARCHAR(255) NULL COMMENT '備註',
            INDEX idx_ver (ver_id, seq)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='標準檢驗指導書檢驗項目'");

        if (empty($have['ss_sign'])) $db->exec("CREATE TABLE ss_sign (
            sign_id INT AUTO_INCREMENT PRIMARY KEY,
            ver_id INT NOT NULL,
            slot VARCHAR(12) NOT NULL COMMENT 'maker/review/approve',
            user_id INT NULL, user_name VARCHAR(60) NULL,
            dept_name VARCHAR(60) NULL COMMENT '簽核當時的部門',
            position_name VARCHAR(60) NULL COMMENT '簽核當時的職稱',
            sign_date DATE NULL COMMENT '印章日期＝業務日期',
            signed_at DATETIME NULL COMMENT '實際按下的時刻，與業務日期分開存',
            is_auto TINYINT NOT NULL DEFAULT 0 COMMENT '1＝自動簽核，畫面與列印不顯示此字樣',
            by_deputy INT NULL COMMENT '代理人代簽時記被代理人 id',
            note VARCHAR(255) NULL,
            UNIQUE KEY uk_slot (ver_id, slot)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='SOP／SIP 三個簽章格'");

        if (empty($have['ss_file'])) $db->exec("CREATE TABLE ss_file (
            file_id INT AUTO_INCREMENT PRIMARY KEY,
            doc_id INT NOT NULL, ver_id INT NULL,
            usage_kind VARCHAR(10) NOT NULL DEFAULT 'other' COMMENT 'draw/step/scan/other',
            src VARCHAR(10) NOT NULL DEFAULT 'upload' COMMENT 'upload 或 part（料號附件帶入）',
            part_attach_id INT NULL COMMENT 'src=part 時的 part_attachments.id，只記關聯不複製檔',
            file_name VARCHAR(255) NULL COMMENT '實體檔名，只存檔名不存路徑（鐵律5）',
            orig_name VARCHAR(255) NULL,
            mime VARCHAR(80) NULL, file_size INT NULL,
            uploaded_at DATETIME NULL, uploaded_by INT NULL,
            INDEX idx_doc (doc_id), INDEX idx_ver (ver_id, usage_kind)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='SOP／SIP 圖面、步驟圖與紙本掃描檔'");

        /* ── 2026-09-21（二次）使用者交辦那一批的追加結構 ── */

        // 一份設備操作說明書綁的是「機台型號」（同型號好幾台共用一份 SOP），底下掛一對多的機器編號
        if (empty($have['ss_doc_machine'])) $db->exec("CREATE TABLE ss_doc_machine (
            id INT AUTO_INCREMENT PRIMARY KEY,
            doc_id INT NOT NULL, machine_id INT NOT NULL,
            UNIQUE KEY uk_dm (doc_id, machine_id), INDEX idx_m (machine_id)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='文件↔機器編號（同型號多台）'");

        // 文件↔製程（一份文件可綁多個）。建表當下把既有的單一製程回填進來
        if (empty($have['ss_doc_proc'])) {
            $db->exec("CREATE TABLE ss_doc_proc (
                doc_id INT NOT NULL, process_no INT NOT NULL, seq INT NOT NULL DEFAULT 1,
                PRIMARY KEY (doc_id, process_no), INDEX idx_p (process_no)
            ) DEFAULT CHARSET=utf8mb4 COMMENT='SOP／SIP 文件綁定的製程'");
        }

        // 檢驗項目的預設值：std＝全站標準項目（精度等級／外觀／包裝那幾列），proc＝某個製程專屬
        if (empty($have['ss_item_tpl'])) $db->exec("CREATE TABLE ss_item_tpl (
            tpl_id INT AUTO_INCREMENT PRIMARY KEY,
            tpl_kind VARCHAR(8) NOT NULL DEFAULT 'std' COMMENT 'std 標準項目／proc 製程專屬',
            process_no INT NULL COMMENT 'tpl_kind=proc 時的製程',
            seq INT NOT NULL DEFAULT 1,
            ctrl_point VARCHAR(160) NULL, q_char VARCHAR(200) NULL,
            up_limit VARCHAR(40) NULL, lo_limit VARCHAR(40) NULL,
            owner_dept_id INT NULL, owner VARCHAR(40) NULL,
            method VARCHAR(120) NULL, tool_type_id INT NULL, tool_no VARCHAR(60) NULL,
            freq VARCHAR(80) NULL, note VARCHAR(255) NULL,
            is_active TINYINT NOT NULL DEFAULT 1,
            modified_at DATETIME NULL, modified_by INT NULL,
            INDEX idx_k (tpl_kind, process_no, seq)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='SIP 檢驗項目預設值'");

        // 逐製程：要不要自動代入、以及代入時要不要連標準項目一起帶
        if (empty($have['ss_proc_cfg'])) $db->exec("CREATE TABLE ss_proc_cfg (
            process_no INT NOT NULL PRIMARY KEY,
            auto_apply TINYINT NOT NULL DEFAULT 1 COMMENT '新文件綁到這個製程時自動代入專屬項目',
            with_std TINYINT NOT NULL DEFAULT 1 COMMENT '代入時一併帶標準項目',
            modified_at DATETIME NULL, modified_by INT NULL
        ) DEFAULT CHARSET=utf8mb4 COMMENT='製程的檢驗項目代入設定'");

        ss_ensure_col($db, 'ss_doc', 'tool_id', "INT NULL COMMENT '綁 qc_tool.Tool_id（檢驗設備一覽表的量具）'");
        ss_ensure_col($db, 'ss_ver', 'paper', "VARCHAR(4) NULL COMMENT '列印紙張 A4/A3，空＝用預設'");
        ss_ensure_col($db, 'ss_ver', 'orient', "VARCHAR(10) NULL COMMENT '列印方向 portrait/landscape，空＝用預設'");
        ss_ensure_col($db, 'ss_doc', 'process_no', "INT NULL COMMENT '綁定製程 process_no.ProcessNo（工程名稱就是它）'");
        // 多製程：回填舊資料（只補子表裡還沒有任何一列的文件），proc_name 要放得下多個名稱
        $db->exec("INSERT IGNORE INTO ss_doc_proc (doc_id, process_no, seq)
                   SELECT d.doc_id, d.process_no, 1 FROM ss_doc d
                    WHERE d.process_no > 0 AND NOT EXISTS (SELECT 1 FROM ss_doc_proc x WHERE x.doc_id=d.doc_id)");
        try {
            $c = $db->query("SHOW COLUMNS FROM ss_doc LIKE 'proc_name'")->fetch(PDO::FETCH_ASSOC);
            if ($c && stripos((string)$c['Type'], 'varchar(120)') === 0) {
                $db->exec("ALTER TABLE ss_doc MODIFY proc_name VARCHAR(255) NULL COMMENT '製程（工程名稱，多個以、串接）'");
            }
        } catch (Throwable $e) { /* 動不了就維持原樣 */ }
        ss_ensure_col($db, 'ss_doc', 'machine_model', "VARCHAR(100) NULL COMMENT '設備SOP綁的機台型號'");
        /* 2026-09-23：型號可以多選，所以這一欄會存「A、B、C」——100 字不夠，放寬到 255。
           `ss_ensure_col` 只在欄位不存在時建，既有欄位要另外 MODIFY 一次（只加長不縮短，安全）。 */
        try {
            $st = $db->query("SHOW COLUMNS FROM ss_doc LIKE 'machine_model'");
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if ($c && stripos((string)$c['Type'], 'varchar(100)') === 0) {
                $db->exec("ALTER TABLE ss_doc MODIFY machine_model VARCHAR(255) NULL COMMENT '設備SOP綁的機台型號（可多個，以、串接並排序）'");
            }
        } catch (Throwable $e) { /* 動不了就維持原樣，短一點只是會被截斷 */ }
        ss_ensure_col($db, 'ss_doc', 'customer_id', "VARCHAR(20) NULL COMMENT '客戶（綁料號時由料號主檔帶入）'");
        ss_ensure_col($db, 'ss_doc', 'customer_name', "VARCHAR(120) NULL");
        ss_ensure_col($db, 'ss_file', 'rot', "SMALLINT NOT NULL DEFAULT 0 COMMENT '顯示旋轉 0/90/180/270，只影響本文件不動原檔'");
        ss_ensure_col($db, 'ss_file', 'sec_key', "VARCHAR(20) NULL COMMENT 'usage_kind=sec 時屬於哪一個段落'");
        ss_ensure_col($db, 'ss_item', 'owner_dept_id', "INT NULL COMMENT '擔當者部門 id（owner 只是顯示文字）'");
        ss_ensure_col($db, 'ss_item', 'tool_type_id', "INT NULL COMMENT '檢具類型 qc_tool_list.QC_Tool_List_id'");

        /* ── 2026-09-23 使用者交辦那一批 ── */
        // 檢具一律存 qc_tool.Tool_id：存編號文字的話，量具在檢驗設備一覽表改個名字，
        // 這裡的字就對不回主檔了（使用者實測 K-555-P 改名後整個選項不見）。tool_no 降為顯示用快取。
        ss_ensure_col($db, 'ss_item', 'tool_id', "INT NULL COMMENT '綁 qc_tool.Tool_id；tool_no 只是顯示快取'");
        ss_ensure_col($db, 'ss_item_tpl', 'tool_id', "INT NULL COMMENT '綁 qc_tool.Tool_id'");
        // 預設值帶進文件之後，管理重點與品質特性預設鎖住不給改（使用者要求），
        // 要讓現場填數字的地方在文字裡用 {} 標出來（見 ss_slot_parse()）
        ss_ensure_col($db, 'ss_item_tpl', 'lock_ctrl', "TINYINT NOT NULL DEFAULT 1 COMMENT '1＝管理重點帶入後不可改'");
        ss_ensure_col($db, 'ss_item_tpl', 'lock_q', "TINYINT NOT NULL DEFAULT 1 COMMENT '1＝品質特性帶入後不可改（{} 的空格仍可填）'");
        // 帶進文件的那一列是不是從預設值來的（決定要不要鎖），以及鎖的是哪幾欄
        ss_ensure_col($db, 'ss_item', 'tpl_id', "INT NULL COMMENT '這一列是從哪一筆預設值帶進來的'");
        ss_ensure_col($db, 'ss_item', 'lock_ctrl', "TINYINT NOT NULL DEFAULT 0");
        ss_ensure_col($db, 'ss_item', 'lock_q', "TINYINT NOT NULL DEFAULT 0");
        // 帶 {} 可填空的原始樣板文字（ctrl_point／q_char 存的是填完之後的完整字串）
        ss_ensure_col($db, 'ss_item', 'ctrl_pat', "VARCHAR(200) NULL COMMENT '管理重點的可填空樣板，例 跨珠Ø{}'");
        ss_ensure_col($db, 'ss_item', 'q_pat', "VARCHAR(255) NULL COMMENT '品質特性的可填空樣板'");
        // 品質特性的輸入方式：空＝自由文字，gear_grade＝只能從齒輪等級對照表挑（見 ss_input_kinds）
        ss_ensure_col($db, 'ss_item', 'input_kind', "VARCHAR(16) NULL COMMENT '品質特性輸入方式'");
        ss_ensure_col($db, 'ss_item_tpl', 'input_kind', "VARCHAR(16) NULL COMMENT '品質特性輸入方式'");
        // 逐檢驗項目的反應計畫（轉管制計畫時直接帶入；常用語與 CP 共用 cp_reaction_opt）
        ss_ensure_col($db, 'ss_item', 'reaction_plan', "VARCHAR(500) NULL COMMENT '反應計畫'");
        ss_ensure_col($db, 'ss_item_tpl', 'reaction_plan', "VARCHAR(500) NULL COMMENT '反應計畫'");
        ss_ensure_col($db, 'ss_step', 'reaction_plan', "VARCHAR(500) NULL COMMENT '反應計畫'");
        // 同一個料號＋製程＋機台底下可以再分「型式」（有隆齒／無隆齒…），使用者 2026-09-23 指定最多三種
        ss_ensure_col($db, 'ss_doc', 'variant', "VARCHAR(60) NULL COMMENT '型式（同料號同製程同機台底下的分版，最多三種）'");

        /* ── 2026-09-30：標準作業流程 SOP（紙本 as-sop 那一批 xlsx）──
           使用者拍板併進「製造製程說明書 3-TD-02-02」底下當成一種版式，不另開第四種版面，
           所以既有 14 份製程說明書一行都不必動（layout 預設 'std' 就是它們現在的樣子）。 */
        ss_ensure_col($db, 'ss_doc', 'layout',
            "VARCHAR(10) NOT NULL DEFAULT 'std' COMMENT '版式 std=一般／gsop=標準作業流程SOP（見 ss_layouts）'");
        /* 步驟分成「軟體步驟」與「硬體步驟」兩段（紙本右半邊就是這兩塊）。
           空字串＝既有的一般操作步驟，所以舊資料不受影響。 */
        ss_ensure_col($db, 'ss_step', 'sect',
            "VARCHAR(8) NOT NULL DEFAULT '' COMMENT '空=一般步驟／soft=軟體步驟／hard=硬體步驟'");
        /* 軟體步驟的「要點」在紙本上是一格一格的參數（模數 4.5／螺旋角 0／跨齒厚 …），
           一列最多三組，所以存成 [[[k,v],[k,v],[k,v]], …]。硬體步驟不用這一欄，走 step_text。 */
        ss_ensure_col($db, 'ss_step', 'kv_json',
            "TEXT NULL COMMENT '軟體步驟的參數格 [[[鍵,值],…],…]，一列最多三組'");

        /* 機種步驟範本：硬體步驟與軟體步驟的項目**本來就隨機種不同**
           （更換砂輪的要點 KX500 與 LHG-3040 完全不一樣；KAPP 的軟體步驟連項目名稱都不同），
           所以逐機種維護一套範本，建立文件選了機台就自動帶入、之後仍可逐份修改。
           **鍵是「機種型號」不是「機台」**——臥式A 3040 與臥式B 3040 同型號本來就共用同一套。 */
        if (empty($have['ss_msop_tpl'])) $db->exec("CREATE TABLE ss_msop_tpl (
            tpl_id INT AUTO_INCREMENT PRIMARY KEY,
            machine_model VARCHAR(120) NOT NULL COMMENT '機種型號，對 machine_list.machine_model',
            sect VARCHAR(8) NOT NULL COMMENT 'soft／hard',
            seq INT NOT NULL DEFAULT 1,
            step_name VARCHAR(120) NOT NULL DEFAULT '' COMMENT '項目名稱，例 工件規格／更換砂輪',
            kv_json TEXT NULL COMMENT 'soft：參數格的鍵（值留空給現場填）',
            step_text TEXT NULL COMMENT 'hard：要點',
            note TEXT NULL COMMENT '備註',
            is_active TINYINT NOT NULL DEFAULT 1,
            modified_at DATETIME NULL, modified_by INT NULL,
            INDEX idx_model (machine_model, sect, seq)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='標準作業流程SOP 的機種步驟範本'");
    } catch (Throwable $e) { /* 交給呼叫端失敗得明確一點 */ }
}

/* ════════════════════════ 設定（system_parameters） ════════════════════════ */

const SS_PARAM_GROUP = 'SOP_SIP';

function ss_setting_get(PDO $db, string $key, $default = null)
{
    try {
        $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
        $st->execute([SS_PARAM_GROUP, $key]);
        $v = $st->fetchColumn();
        if ($v === false || $v === null || $v === '') return $default;
        $d = json_decode((string)$v, true);
        return $d === null ? $default : $d;
    } catch (Throwable $e) { return $default; }
}

function ss_setting_set(PDO $db, string $key, $val): void
{
    $st = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value)
                        VALUES (?,?,?) ON DUPLICATE KEY UPDATE param_value=VALUES(param_value)");
    $st->execute([SS_PARAM_GROUP, $key, json_encode($val, JSON_UNESCAPED_UNICODE)]);
}

/**
 * 圖章模板：逐關卡可各自綁一個模板（ai-rules/18）。
 * 沒綁＝用預設回墨印；**有模板時前端一定要連 eg_stamp_tpl.js 一起載**，只載 eg_stamp.js 會靜默退回預設章。
 */
function ss_stamp_tpl(PDO $db, string $slot): ?array
{
    $id = (int)ss_setting_get($db, 'stamp_tpl_' . $slot, 0);
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT id, tpl_name, schema_json FROM stamp_template WHERE id=? AND is_active=1");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

/** 自動簽核是否開啟（逐版面各自可設；ai-rules/21） */
function ss_auto_sign_on(PDO $db, string $kind): bool
{
    return (int)ss_setting_get($db, 'auto_sign_' . $kind, 0) === 1;
}

/** 各關卡的預設簽核人（逐版面各自可設，存 user_id；0＝未設定） */
function ss_default_signer(PDO $db, string $kind, string $slot): int
{
    return (int)ss_setting_get($db, 'signer_' . $kind . '_' . $slot, 0);
}

/* ════════════════════════════ 權限 ════════════════════════════ */

function ss_user_role_codes(PDO $db, int $uid): array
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

function ss_user_dept_ids(PDO $db, int $uid): array
{
    static $cache = [];
    if (isset($cache[$uid])) return $cache[$uid];
    $ids = [];
    try {
        // 人與部門的對照表是 user_department_position_map（**不是** user_position，那張表不存在；
        // 查錯表名會被 try/catch 吞掉，變成「部門判定永遠 false」而且完全不報錯）
        $st = $db->prepare("SELECT DISTINCT department_id FROM user_department_position_map
                            WHERE user_id=? AND department_id IS NOT NULL");
        $st->execute([$uid]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {}
    return $cache[$uid] = $ids;
}

/** 這個人是不是屬於某個全站組織角色綁定的部門（含子部門） */
function ss_in_org_dept(PDO $db, int $uid, string $key): bool
{
    require_once __DIR__ . '/org_role_lib.php';
    $ids = eg_org_dept_ids($db, $key);
    if (!$ids) return false;
    foreach (ss_user_dept_ids($db, $uid) as $d) if (in_array($d, $ids, true)) return true;
    return false;
}

/**
 * 權限。SOP（生產課）與 SIP（品管課）分開授權——兩個分頁是不同課室在用，
 * 生產課不該改得動檢驗指導書、品管課也不該改設備操作說明書。
 * 組織角色的部門綁定與 RBAC 角色並用：本來就在那個課的人不必再指派角色。
 */
function ss_perms(PDO $db, int $uid): array
{
    $none = ['uid' => 0, 'name' => '', 'isAdmin' => false, 'canAdmin' => false,
             'canViewSop' => false, 'canEditSop' => false, 'canSignSop' => false,
             'canViewSip' => false, 'canEditSip' => false, 'canSignSip' => false, 'canView' => false];
    if ($uid <= 0) return $none;
    $st = $db->prepare("SELECT id, user_cname, user_uname, state, user_status FROM `user` WHERE id=?");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) return $none;
    if ((int)$u['state'] === 0 || (int)$u['user_status'] === 90) return $none;   // 離職／特殊帳號 fail-closed

    $codes = ss_user_role_codes($db, $uid);
    $has = function (array $c) use ($codes) { return (bool)array_intersect($c, $codes); };
    $isAdmin  = $uid === 1 || $has(['admin', 'superadmin']);
    $canAdmin = $isAdmin || $has(['sopsip_admin']);

    $prodDept = ss_in_org_dept($db, $uid, 'prod_dept') || ss_in_org_dept($db, $uid, 'pm_dept');
    $qcDept   = ss_in_org_dept($db, $uid, 'qc_dept');

    // 技術課也算數：設備操作說明書與製造製程說明書是 3-TD-* 的文件，本來就由技術課制訂
    $rdDept   = ss_in_org_dept($db, $uid, 'rd_dept');
    $canEditSop = $canAdmin || $has(['sop_edit']) || $prodDept || $rdDept;
    $canSignSop = $canAdmin || $has(['sop_sign']) || $prodDept || $rdDept;
    $canViewSop = $canEditSop || $canSignSop || $has(['sop_view', 'sip_view', 'sopsip_view']) || $qcDept;

    $canEditSip = $canAdmin || $has(['sip_edit']) || $qcDept || $has(['qc_manage_settings']);
    $canSignSip = $canAdmin || $has(['sip_sign']) || $qcDept || $has(['qc_manage_settings']);
    $canViewSip = $canEditSip || $canSignSip || $has(['sip_view', 'sop_view', 'sopsip_view']) || $prodDept;

    return ['uid' => $uid, 'name' => (string)($u['user_cname'] ?: $u['user_uname']),
            'isAdmin' => $isAdmin, 'canAdmin' => $canAdmin,
            'canViewSop' => $canViewSop, 'canEditSop' => $canEditSop, 'canSignSop' => $canSignSop,
            'canViewSip' => $canViewSip, 'canEditSip' => $canEditSip, 'canSignSip' => $canSignSip,
            'canView' => $canViewSop || $canViewSip];
}

/** 這個版面屬於哪一個分頁的權限（equip/process→sop，sip→sip） */
function ss_perm_for_kind(array $P, string $kind, string $what): bool
{
    $tab = ss_kinds()[$kind]['tab'] ?? 'sop';
    $key = ($what === 'view' ? 'canView' : ($what === 'edit' ? 'canEdit' : 'canSign')) . ($tab === 'sip' ? 'Sip' : 'Sop');
    return !empty($P[$key]);
}

/* ══════════════════ 人員：當時在職 ＋ 當天沒請整天假 ══════════════════ */

/** 上班時段（判定「請整天假」用，管理員可改）。預設 08:00~17:00 */
function ss_work_window(PDO $db): array
{
    $s = (string)ss_setting_get($db, 'work_start', '08:00');
    $e = (string)ss_setting_get($db, 'work_end', '17:00');
    if (!preg_match('/^\d{2}:\d{2}$/', $s)) $s = '08:00';
    if (!preg_match('/^\d{2}:\d{2}$/', $e)) $e = '17:00';
    return [$s, $e];
}

/**
 * 一批人在某一天「有沒有請整天假」。
 *
 * 判定走全站共用的 person_schedule_lib，不自己查 leave_request（假別、時數、代理的規則都在那裡）。
 * **但它的 `allday` 只有跨日的假才會是 1**——單日的整天假（08:00~17:30）回來的是時間區間，
 * 只看 allday 會把整天請假的人判成可以簽章。所以這裡改判「這筆假有沒有涵蓋整個上班時段」，
 * 半天假不涵蓋、仍可簽（現場半天假那半天還是有來）。
 *
 * @return array user_id => 原因文字（沒請整天假的人不會出現在回傳裡）
 */
/**
 * 上班「核心時段」＝上班時段各往內縮一小時（08:00~17:00 → 09:00~16:00）。
 * 用來判定「這個人那一天整天不在」——見 ss_leave_allday_map() 裡的說明。
 */
function ss_core_window(string $ws, string $we): array
{
    $shift = function (string $hhmm, int $min): string {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $hhmm, $m)) return $hhmm;
        $t = ((int)$m[1] * 60 + (int)$m[2]) + $min;
        $t = max(0, min(24 * 60 - 1, $t));
        return sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
    };
    return [$shift($ws, 60), $shift($we, -60)];
}

function ss_leave_allday_map(PDO $db, array $userIds, string $date): array
{
    $out = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$ids || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return $out;
    require_once __DIR__ . '/person_schedule_lib.php';
    [$ws, $we] = ss_work_window($db);
    try {
        $map = eg_psched_for_users($db, $ids, $date, $ws, $we);
    } catch (Throwable $e) { return $out; }
    foreach ($map as $uid => $items) {
        foreach ($items as $it) {
            /* **請假與公出都算「那天不在」**（使用者 2026-09-30：自動簽核要注意
               簽核人員當天是否在職與是否有請假、公出之類的）。原本只看 'leave'，
               所以一整天在外面跑的人照樣會被蓋章。
               ★ 公出**不能只看 allday 旗標**：實測公出單多半填 08:30~17:30、旗標是 0，
                 但那就是整天在外面——所以下面那段「有沒有橫跨上班核心時段」的判斷才是關鍵
                 （會議通知單那次踩過同一個坑，寫在 CLAUDE.md 2026-09-29）。 */
            $src = (string)($it['source'] ?? '');
            if ($src !== 'leave' && $src !== 'trip') continue;
            $txt = (string)($it['text'] ?? ($src === 'trip' ? '公出' : '請假'));
            if (!empty($it['allday'])) { $out[(int)$uid] = $txt; break; }
            /* 判「整天不在」**不可以要求完全涵蓋整個上班時段**：
               實測公出單多半填 08:30~17:30，而上班時段是 08:00~17:00，
               嚴格比對就永遠不成立（08:30 > 08:00），一整天在外面的人照樣會被蓋章。
               改成看有沒有橫跨**核心時段**（上班時段各往內縮一小時，＝09:00~16:00），
               與會議通知單那一支 meeting_notice_is_allday() 同一個判準。
               半天假（08:00~12:00）不會涵蓋核心時段，所以仍然不擋——那是刻意的。 */
            [$cs, $ce] = ss_core_window($ws, $we);
            if (preg_match('/^(\d{2}:\d{2})~(\d{2}:\d{2})/', (string)($it['time'] ?? ''), $m)
                && $m[1] <= $cs && $m[2] >= $ce) {
                $out[(int)$uid] = $txt;
                break;
            }
        }
    }
    return $out;
}

/**
 * 某個日期當天，這個人是不是「有上班」＝沒有請整天假（使用者要求）。
 * @return array [ok, why]  ok=false 時 why 講清楚是哪一天請了什麼假
 */
function ss_person_day_ok(PDO $db, int $uid, string $date): array
{
    if ($uid <= 0) return [false, '未指定人員'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return [true, ''];   // 沒有日期就不判定
    $m = ss_leave_allday_map($db, [$uid], $date);
    if (isset($m[$uid])) return [false, $date . ' 整天不在（' . $m[$uid] . '）'];
    return [true, ''];
}

/**
 * 某個表單日期當時「可以簽這一格的人」。
 * ①以表單日期回推當時在職者與當時的部門職稱（ai-rules/22 第5坑：用現況清單會讓補歷史文件時
 *   當時在職、現已離職的人一個都挑不到，而且完全不報錯）
 * ②再把「簽章日期當天請整天假」的標成不可選（仍列出來並寫明原因，不是安靜消失）
 *
 * @param string $formDate 表單日期（決定在職與職稱）
 * @param string $signDate 簽章日期（決定當天有沒有上班），空＝同表單日期
 */
function ss_signer_candidates(PDO $db, string $formDate, string $signDate = ''): array
{
    $formDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $formDate) ? $formDate : date('Y-m-d');
    $signDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $signDate) ? $signDate : $formDate;
    $rows = eg_people_posts_asof($db, [], $formDate);
    $ids  = [];
    foreach ($rows as $r) $ids[] = (int)$r['id'];
    $ids = array_values(array_unique(array_filter($ids)));

    $leave = ss_leave_allday_map($db, $ids, $signDate);

    $out = [];
    foreach ($rows as $r) {
        $uid = (int)$r['id'];
        $out[] = [
            'id'        => $uid,
            'post_key'  => (string)($r['post_key'] ?? ($uid . ':0')),
            'name'      => (string)($r['user_cname'] ?? $r['name'] ?? ''),
            'dept_id'   => (int)($r['dept_id'] ?? 0),
            'is_former' => (int)($r['is_former'] ?? 0),
            'dept'      => (string)($r['dept_name'] ?? ''),
            'position'  => (string)($r['position_name'] ?? ''),
            'blocked'   => isset($leave[$uid]) ? 1 : 0,
            'block_why' => $leave[$uid] ?? '',
        ];
    }
    return $out;
}

/**
 * 存檔前驗一次「這個人那一天能不能簽這一格」（鐵律8：前端擋過了後端仍要再擋）。
 * @return array [ok, why, snap]  snap＝當時的部門職稱，直接寫進 ss_sign 當圖章快照
 */
function ss_signer_check(PDO $db, int $uid, string $formDate, string $signDate, int $deptId = 0): array
{
    if ($uid <= 0) return [false, '未指定簽核人員', []];
    $hit = null; $any = null;
    foreach (ss_signer_candidates($db, $formDate, $signDate) as $c) {
        if ($c['id'] !== $uid) continue;
        $any = $any ?: $c;
        // 兼任者有好幾列（一個職務一列），呼叫端有指定是哪一個部門就取那一列，
        // 否則取第一列——**絕不可回推時自己挑職級最高的那個兼任**（ai-rules/22 第3坑）
        if ($deptId > 0 && (int)($c['dept_id'] ?? 0) === $deptId) { $hit = $c; break; }
    }
    $c = $hit ?: $any;
    if (!$c) return [false, '該人員在表單日期 ' . $formDate . ' 當時不在職，無法列為簽核人', []];
    if ($c['blocked']) return [false, $c['name'] . ' 在 ' . $signDate . ' ' . $c['block_why'] . '，不可簽章', []];
    return [true, '', ['dept_name' => $c['dept'], 'position_name' => $c['position'], 'user_cname' => $c['name']]];
}

/* ════════════════════════════ 讀取 ════════════════════════════ */

/* ────────────────────────── 文件↔製程（一份文件可綁多個） ──────────────────────────
 * 唯一來源是 ss_doc_proc；ss_doc.process_no 降為「第一個製程」快取、proc_name 是全部名稱以「、」串接
 * （清單／列印直接印這一欄）。查「哪些文件綁了某製程」一律用 ss_proc_pairs_sql()，不要直接比 ss_doc.process_no。 */

/** 前端送來的製程清單：陣列／JSON／"12,168"／單一數字都收；去重、保留順序 */
function ss_proc_ids($v): array
{
    if (is_string($v)) {
        $d = json_decode($v, true);
        $v = is_array($d) ? $d : explode(',', $v);
    }
    return array_values(array_unique(array_filter(array_map('intval', (array)$v), fn($n) => $n > 0)));
}

function ss_doc_proc_has_table(PDO $db): bool
{
    static $has = false;
    if (!$has) {
        try { $has = (bool)$db->query("SHOW TABLES LIKE 'ss\\_doc\\_proc'")->fetchColumn(); }
        catch (Throwable $e) { $has = false; }
    }
    return $has;
}

/** (doc_id, process_no) 的衍生表；還沒建子表時退回 ss_doc.process_no */
function ss_proc_pairs_sql(PDO $db): string
{
    $own = "SELECT doc_id, process_no FROM ss_doc WHERE process_no > 0";
    return ss_doc_proc_has_table($db)
         ? "(SELECT doc_id, process_no FROM ss_doc_proc UNION $own)"
         : "($own)";
}

/** 「這份文件綁了其中任一個製程」的條件式；$col＝外層的 doc_id 欄位 */
function ss_proc_match_sql(PDO $db, string $col, array $nos): string
{
    $nos = ss_proc_ids($nos);
    if (!$nos) return '1=0';
    return "$col IN (SELECT dpm.doc_id FROM " . ss_proc_pairs_sql($db) . " dpm WHERE dpm.process_no IN ("
         . implode(',', $nos) . "))";
}

/** 一份文件綁的製程編號（第一個在前） */
function ss_doc_proc_ids(PDO $db, int $docId): array
{
    if ($docId <= 0) return [];
    if (ss_doc_proc_has_table($db)) {
        $st = $db->prepare("SELECT process_no FROM ss_doc_proc WHERE doc_id=? ORDER BY seq, process_no");
        $st->execute([$docId]);
        $ids = ss_proc_ids($st->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) return $ids;
    }
    $st = $db->prepare("SELECT process_no FROM ss_doc WHERE doc_id=?");
    $st->execute([$docId]);
    return ss_proc_ids([(int)$st->fetchColumn()]);
}

/** 同上，帶名稱（畫面的標籤用） */
function ss_doc_procs(PDO $db, int $docId): array
{
    $out = [];
    foreach (ss_doc_proc_ids($db, $docId) as $no) {
        $r = ss_proc_row($db, $no);
        $out[] = ['process_no' => $no, 'process_name' => (string)($r['process_name'] ?? ('製程 ' . $no))];
    }
    return $out;
}

function ss_doc_procs_set(PDO $db, int $docId, array $nos): void
{
    if (!ss_doc_proc_has_table($db)) return;
    $db->prepare("DELETE FROM ss_doc_proc WHERE doc_id=?")->execute([$docId]);
    $ins = $db->prepare("INSERT INTO ss_doc_proc (doc_id, process_no, seq) VALUES (?,?,?)");
    foreach (ss_proc_ids($nos) as $i => $no) $ins->execute([$docId, $no, $i + 1]);
}

/** 多個製程名稱串成一句（doc 的 proc_name／自動文件名稱共用） */
function ss_proc_names(PDO $db, array $nos): string
{
    $names = [];
    foreach (ss_proc_ids($nos) as $no) {
        $r = ss_proc_row($db, $no);
        if ($r) $names[] = (string)$r['process_name'];
    }
    return mb_substr(implode('、', array_unique($names)), 0, 250);
}

/** 多製程的代入設定：任一個製程設了自動代入就代入 */
function ss_proc_cfg_multi(PDO $db, array $nos): array
{
    $nos = ss_proc_ids($nos);
    if (!$nos) return ss_proc_cfg($db, 0);
    $cfg = ss_proc_cfg($db, $nos[0]);
    foreach (array_slice($nos, 1) as $no) {
        $c = ss_proc_cfg($db, $no);
        $cfg['auto_apply'] = max((int)$cfg['auto_apply'], (int)$c['auto_apply']);
        $cfg['with_std']   = max((int)$cfg['with_std'], (int)$c['with_std']);
    }
    return $cfg;
}

/**
 * 多製程的檢驗項目預設值：各製程的專屬項目合併、內容相同的只留一列。
 * 任一製程有專屬項目時，其他沒設定的製程不會再把全站標準項目帶進來（除非有勾「另外再帶」）。
 */
function ss_default_items_multi(PDO $db, array $nos, ?bool $withStd = null, string $use = 'sip'): array
{
    $nos = ss_proc_ids($nos);
    if (count($nos) <= 1) return ss_default_items($db, $nos[0] ?? 0, $withStd, $use);

    $fam = ss_tpl_family($use);
    $all = [];
    foreach ($nos as $no) foreach (ss_default_items($db, $no, $withStd, $use) as $r) $all[] = $r;

    $hasProc = (bool)array_filter($all, fn($r) => $r['tpl_kind'] === $fam['proc']);
    $std     = $withStd === null ? (int)ss_proc_cfg_multi($db, $nos)['with_std'] === 1 : $withStd;

    $out = []; $seen = [];
    foreach ($all as $r) {
        if ($hasProc && !$std && $r['tpl_kind'] === $fam['std']) continue;
        $key = implode('|', [$r['ctrl_point'], $r['q_char'], $r['up_limit'], $r['lo_limit'], $r['method']]);
        if (isset($seen[$key])) continue;
        $seen[$key] = 1;
        $out[] = $r;
    }
    return $out;
}

function ss_doc_get(PDO $db, int $docId): ?array
{
    $st = $db->prepare("SELECT * FROM ss_doc WHERE doc_id=? AND is_deleted=0");
    $st->execute([$docId]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    return $d ?: null;
}

function ss_ver_get(PDO $db, int $verId): ?array
{
    $st = $db->prepare("SELECT * FROM ss_ver WHERE ver_id=?");
    $st->execute([$verId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    return $v ?: null;
}

/**
 * 修改記錄／修訂履歷的「說明」怎麼印（唯一實作，畫面與列印共用同一份說法）。
 * 使用者 2026-09-22 指定：**第一筆（最舊的那一版）固定是「制訂」，其餘一律「修訂」＋說明內容**，
 * 而且**不可以印出「紙本匯入」**——那是匯入程式自己寫的備註，不是修訂事項
 * （實測全庫 53 筆 rev_note 全是系統寫的「紙本匯入／紙本掃描匯入／初訂」，沒有一筆是人填的）。
 */
function ss_rev_text(bool $isFirst, string $note): string
{
    $note = trim($note);
    // 系統自己填的字樣一律不印；使用者自己打的內容才留下來
    if (preg_match('/^(紙本匯入|紙本掃描匯入|匯入|初訂|制訂|制定|修訂)$/u', $note)) $note = '';
    if ($isFirst) return '制訂';
    // 使用者自己已經寫了「修訂…」就不要再前綴一次
    if ($note !== '' && preg_match('/^修訂/u', $note)) return $note;
    return $note !== '' ? '修訂　' . $note : '修訂';
}

/**
 * 一份文件的全部版次，新→舊（修訂履歷表就是它反過來印）。
 * 每一列附上 rev_text＝該列在修改記錄上要印的說明，畫面與列印一律讀它，不要各自再組一次。
 */
function ss_ver_rows(PDO $db, int $docId): array
{
    $st = $db->prepare("SELECT * FROM ss_ver WHERE doc_id=? ORDER BY ver_id DESC");
    $st->execute([$docId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    // 新→舊，所以最後一列才是最舊的那一版＝修改記錄上印在第一行的那一筆
    $last = count($rows) - 1;
    foreach ($rows as $i => $r) $rows[$i]['rev_text'] = ss_rev_text($i === $last, (string)($r['rev_note'] ?? ''));
    return $rows;
}

function ss_sign_map(PDO $db, int $verId): array
{
    $st = $db->prepare("SELECT * FROM ss_sign WHERE ver_id=?");
    $st->execute([$verId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(string)$r['slot']] = $r;
    return $out;
}

function ss_step_rows(PDO $db, int $verId): array
{
    $st = $db->prepare("SELECT * FROM ss_step WHERE ver_id=? ORDER BY seq, step_id");
    $st->execute([$verId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * 檢驗項目的「跨齒厚／跨銷徑」管理重點跟著工件規格那一格的型式走（讀取時校正，不改存檔資料）。
 * 編輯畫面的自動同步只在可編輯的草稿上跑，已核准版次會停在舊名稱。
 * 只校正預設樣板產生的列，自己手打的文字不動。
 */
function ss_span_fix_items(PDO $db, int $verId, array $rows): array
{
    $st = $db->prepare("SELECT kv_json FROM ss_step WHERE ver_id=? AND kv_json LIKE '%\"st\"%' ORDER BY seq, step_id");
    $st->execute([$verId]);
    $span = null;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
        foreach ((array)json_decode((string)$json, true) as $line) {
            foreach ((array)$line as $p) {
                if (!empty($p['st'])) { $span = $p; break 3; }
            }
        }
    }
    if (!$span) return $rows;
    $sn = trim((string)($span['sn'] ?? ''));
    foreach ($rows as &$r) {
        $pat = (string)($r['ctrl_pat'] ?? '');
        if ($span['st'] === 'p' && strpos($pat, '跨齒厚({') === 0) {
            $r['ctrl_pat'] = '跨銷徑Ø{銷徑}'; $r['ctrl_point'] = '跨銷徑Ø' . $sn;
        } elseif ($span['st'] === 'w' && strpos($pat, '跨銷徑Ø{') === 0) {
            $r['ctrl_pat'] = '跨齒厚({跨幾齒}齒)'; $r['ctrl_point'] = '跨齒厚(' . $sn . '齒)';
        }
    }
    unset($r);
    return $rows;
}

function ss_item_rows(PDO $db, int $verId): array
{
    $st = $db->prepare("SELECT * FROM ss_item WHERE ver_id=? ORDER BY seq, item_id");
    $st->execute([$verId]);
    $rows = ss_span_fix_items($db, $verId, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    /* 檢具：**編號與顯示文字一律即時由 qc_tool 主檔查**（鐵律4）。
       存文字的話量具在檢驗設備一覽表改個名字，這裡就會繼續顯示舊名而且不報錯
       （使用者實測 K-555-P 改名之後整個選項不見）。tool_no 欄位只當舊資料的退路。 */
    foreach ($rows as &$r) {
        $tid = (int)($r['tool_id'] ?? 0);
        $r['tool_label'] = '';
        $r['tool_off']   = 0;
        if ($tid > 0) {
            $t = qc_tool_pick_one($db, $tid);
            if ($t) {
                $r['tool_no']    = $t['tool_no'];
                $r['tool_label'] = $t['label'];
                $r['tool_off']   = $t['disabled'];
                if (!(int)($r['tool_type_id'] ?? 0)) $r['tool_type_id'] = $t['type_id'];
            } else {
                // 主檔那一支被刪掉了：留著原本的文字並標出來，不可以安靜變成空白
                $r['tool_label'] = trim((string)($r['tool_no'] ?? '')) . '（已不在量具主檔）';
            }
        } else {
            $r['tool_label'] = (string)($r['tool_no'] ?? '');
        }
    }
    return $rows;
}

function ss_file_rows(PDO $db, int $docId, int $verId = 0): array
{
    if ($verId > 0) {
        $st = $db->prepare("SELECT * FROM ss_file WHERE doc_id=? AND (ver_id IS NULL OR ver_id=?) ORDER BY file_id");
        $st->execute([$docId, $verId]);
    } else {
        $st = $db->prepare("SELECT * FROM ss_file WHERE doc_id=? ORDER BY file_id");
        $st->execute([$docId]);
    }
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** 一個版次的完整內容（表頭＋明細＋簽章＋檔案），畫面與列印共用同一份 */
function ss_ver_full(PDO $db, int $verId): ?array
{
    $v = ss_ver_get($db, $verId);
    if (!$v) return null;
    $d = ss_doc_get($db, (int)$v['doc_id']);
    if (!$d) return null;
    $kind  = (string)$d['kind'];
    $docId = (int)$d['doc_id'];
    /* 標準作業流程SOP（gsop）的紙本左半邊就是檢驗項目表，所以它也要算 items
       ——只認 kind==='sip' 的話那張表會整片空白而且不報錯。 */
    $layout = ss_layout_of($d);
    $items = ($kind === 'sip' || $layout === 'gsop') ? ss_item_rows($db, $verId) : [];
    // 擔當者顯示文字一律由部門 id 重算（管理員改了別名，既有文件跟著改，不會留著舊字）
    foreach ($items as &$it) {
        $it['owner_label'] = ss_owner_label($db, (int)($it['owner_dept_id'] ?? 0), (string)($it['owner'] ?? ''));
    }
    unset($it);
    /* 機台資料（機器編號 asset_text 就在裡面）：**綁機台的一律要算**，不能只算設備操作說明書——
       製造製程說明書與標準檢驗指導書現在也綁得了機台（ss_kind_scopes 四種全開），
       只看版面的話畫面上「機器編號」會是空白，看起來像綁定沒有成功（使用者 2026-09-22 回報）。 */
    /* **綁量具（scope=tool）也一定要算**——使用者 2026-09-23 回報「綁定了量具但量具編號沒有顯示出來」，
       根因就是這一行原本只認 equip 版面與 machine 範圍，製造製程說明書綁量具時 meta 是 null，
       畫面上那一格就永遠空白（而且完全不報錯，看起來像綁定沒有成功）。 */
    $sc   = (string)($d['scope'] ?? '');
    $meta = ($kind === 'equip' || $sc === 'machine' || $sc === 'tool') ? ss_equip_meta($db, $d) : null;
    return [
        'doc'   => $d,
        'ver'   => $v,
        'kind'  => $kind,
        'layout' => $layout,
        'steps' => $kind === 'sip' ? [] : ss_step_rows($db, $verId),
        // gsop 的軟／硬體步驟；一般版式用不到，但一律算好，畫面與列印才不必各自再分一次
        'sects' => $layout === 'gsop' ? ss_steps_by_sect($db, $verId) : null,
        // 發行日期一律即時由所選圖面的發行章日期推導（ai-rules/15），不存第二份
        'issue' => ss_issue_date($db, $v),
        'items' => $items,
        'signs' => ss_sign_map($db, $verId),
        'files' => ss_file_rows($db, $docId, $verId),
        'machine'  => ss_machine_row($db, (int)($d['machine_id'] ?? 0)),
        // 綁料號時也可能綁了機台（使用者 2026-09-22），所以依「適用範圍」判斷不是依版面
        'machines' => ss_scope_has_machines((string)($d['scope'] ?? ''), $kind) ? ss_doc_machines($db, $docId) : [],
        'machine_missing' => (string)($d['scope'] ?? '') === 'machine' ? ss_doc_machines_missing($db, $d) : [],
        'machine_meta'    => $meta,
        'sections'      => ss_sections($kind),
        'section_files' => ss_section_files($db, $docId, $verId),
    ];
}

/** 機台資料（機器編號一律取 asset_no，現場編號 field_no 只是輔助顯示） */
function ss_machine_row(PDO $db, int $machineId): ?array
{
    if ($machineId <= 0) return null;
    try {
        $st = $db->prepare("SELECT machine_id, machine, field_no, asset_no, machine_model, manufacturer, spec
                            FROM machine_list WHERE machine_id=?");
        $st->execute([$machineId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

/* ════════════════════════════ 版次 ════════════════════════════ */

/**
 * 下一個版次號。紙本上版次寫法不統一（01/02、A/D、0），所以規則是「看得懂就遞增，看不懂就照抄加1」：
 * 純數字 → 補零遞增（01→02）；單一英文字母 → A→B；其餘 → 後面接 -2、-3。
 */
function ss_next_ver_no(string $cur): string
{
    $cur = trim($cur);
    if ($cur === '') return '01';
    if (preg_match('/^\d+$/', $cur)) {
        $n = (int)$cur + 1;
        return str_pad((string)$n, max(2, strlen($cur)), '0', STR_PAD_LEFT);
    }
    if (preg_match('/^[A-Za-z]$/', $cur)) {
        return strtoupper($cur) === 'Z' ? 'AA' : chr(ord(strtoupper($cur)) + 1);
    }
    if (preg_match('/^(.*)-(\d+)$/', $cur, $m)) return $m[1] . '-' . ((int)$m[2] + 1);
    return $cur . '-2';
}

/** 現行版次＝最新一個已核准的版次；一份都還沒核准時退回最新的那一版（草稿也看得到） */
function ss_current_ver(PDO $db, int $docId): ?array
{
    $st = $db->prepare("SELECT * FROM ss_ver WHERE doc_id=? AND status='approved' ORDER BY ver_id DESC LIMIT 1");
    $st->execute([$docId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if ($v) return $v;
    $st = $db->prepare("SELECT * FROM ss_ver WHERE doc_id=? ORDER BY ver_id DESC LIMIT 1");
    $st->execute([$docId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** 重算 doc.cur_ver_id（任何會改變版次狀態的動作之後都要呼叫，唯一實作） */
function ss_refresh_cur_ver(PDO $db, int $docId): void
{
    $v = ss_current_ver($db, $docId);
    $st = $db->prepare("UPDATE ss_doc SET cur_ver_id=? WHERE doc_id=?");
    $st->execute([$v ? (int)$v['ver_id'] : null, $docId]);
}

/* ════════════════════════════ 簽核 ════════════════════════════ */

/**
 * 自動簽核的時間戳（ai-rules/21）：業務日期＝sign_date，實際時刻刻意錯開 5~30 分、**不跨日**，
 * 所以不會印出「核准早於製表」。$prev＝前一格的時刻（Y-m-d H:i:s），空＝從 08:30 起算。
 */
function ss_auto_time(string $signDate, string $prev = ''): string
{
    $base = ($prev !== '' && strpos($prev, $signDate) === 0) ? strtotime($prev) : strtotime($signDate . ' 08:30:00');
    $t    = $base + random_int(5 * 60, 30 * 60);
    $end  = strtotime($signDate . ' 23:59:00');
    if ($t > $end) $t = $end;
    return date('Y-m-d H:i:s', $t);
}

/**
 * 寫一格簽章（唯一寫入點）。人員與日期一律先過 ss_signer_check()，前端擋過了這裡仍要再擋（鐵律8）。
 * @throws RuntimeException 人員當時不在職、或當天請整天假
 */
function ss_sign_set(PDO $db, int $verId, string $slot, int $uid, string $signDate, bool $isAuto = false,
                     string $note = '', int $byDeputy = 0, int $deptId = 0): void
{
    if (!isset(ss_slots()[$slot])) throw new RuntimeException('簽核關卡代碼不正確');
    $v = ss_ver_get($db, $verId);
    if (!$v) throw new RuntimeException('找不到這個版次');
    $formDate = (string)($v['form_date'] ?: date('Y-m-d'));
    $signDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $signDate) ? $signDate : $formDate;
    if ($signDate < $formDate) throw new RuntimeException('簽章日期不可早於表單日期 ' . $formDate);
    if ($signDate > date('Y-m-d')) throw new RuntimeException('簽章日期不可以是未來');

    [$ok, $why, $snap] = ss_signer_check($db, $uid, $formDate, $signDate, $deptId);
    if (!$ok) throw new RuntimeException($why);

    // 同一天多格時接在前一格之後，避免印出「核准早於製表」
    $prev = '';
    foreach (ss_slots() as $k => $def) {
        if ($k === $slot) break;
        $s = ss_sign_map($db, $verId)[$k] ?? null;
        if ($s && !empty($s['signed_at'])) $prev = (string)$s['signed_at'];
    }
    $signedAt = $isAuto ? ss_auto_time($signDate, $prev) : date('Y-m-d H:i:s');

    $st = $db->prepare("INSERT INTO ss_sign (ver_id, slot, user_id, user_name, dept_name, position_name,
                            sign_date, signed_at, is_auto, by_deputy, note)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?)
                        ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), user_name=VALUES(user_name),
                            dept_name=VALUES(dept_name), position_name=VALUES(position_name),
                            sign_date=VALUES(sign_date), signed_at=VALUES(signed_at),
                            is_auto=VALUES(is_auto), by_deputy=VALUES(by_deputy), note=VALUES(note)");
    $st->execute([$verId, $slot, $uid, (string)($snap['user_cname'] ?? ''), (string)($snap['dept_name'] ?? ''),
                  (string)($snap['position_name'] ?? ''), $signDate, $signedAt, $isAuto ? 1 : 0,
                  $byDeputy > 0 ? $byDeputy : null, $note !== '' ? $note : null]);
}

/** 三格都簽完了嗎 */
function ss_sign_complete(PDO $db, int $verId): bool
{
    $map = ss_sign_map($db, $verId);
    foreach (array_keys(ss_slots()) as $k) if (empty($map[$k]['user_id'])) return false;
    return true;
}

/** 下一個還沒簽的關卡代碼；全簽完回空字串 */
function ss_next_slot(PDO $db, int $verId): string
{
    $map = ss_sign_map($db, $verId);
    foreach (array_keys(ss_slots()) as $k) if (empty($map[$k]['user_id'])) return $k;
    return '';
}

/** 簽完三格就把版次改成已核准，並重算現行版 */
function ss_maybe_approve(PDO $db, int $verId): void
{
    if (!ss_sign_complete($db, $verId)) return;
    $st = $db->prepare("UPDATE ss_ver SET status='approved' WHERE ver_id=? AND status<>'obsolete'");
    $st->execute([$verId]);
    $v = ss_ver_get($db, $verId);
    if ($v) ss_refresh_cur_ver($db, (int)$v['doc_id']);
}

/* ════════════════════════════ 寫入 ════════════════════════════ */

/** 版次表頭可寫入的欄位（唯一登記處；不在這份清單上的欄位一律不給前端寫） */
function ss_ver_fields(): array
{
    /* 2026-09-21（二次）：使用者指定「不需要設定製令單號與數量」，所以 order_no／qty 不再開放寫入
       （欄位留著不刪，既有匯入資料還在，只是畫面與列印都不再出現）。
       客戶改由 ss_doc 決定（綁料號時自動帶、通用型才可自己挑），所以也不在這裡寫。
       機器那四欄**維持可寫**：實測匯入的紙本比 machine_list 完整（製造商 KAPP NILES／LUREN
       在主檔多半是空的），強制改成唯讀會把紙本上的資料洗掉；改成「建立時自動代入、之後仍可改」。 */
    return ['ver_no', 'form_date', 'rev_note', 'paper', 'orient',
            'm_maker', 'm_name', 'm_spec', 'm_range', 'op_method', 'cautions', 'maintain',
            'use_equip', 'est_hours', 'notice', 'draw_file_id', 'as_doc_id'];
}

/**
 * 建立／更新文件主檔。
 * 料號一律存 d_setting.d_id，part_no_text 由主檔即時回查（不採信前端送的料號文字）；
 * 機台一律存 machine_list.machine_id。綁定對象不存在就擋下（鐵律8）。
 */
function ss_doc_save(PDO $db, array $in, int $uid, string $uname): int
{
    $docId = (int)($in['doc_id'] ?? 0);
    $kind  = (string)($in['kind'] ?? '');
    if (!isset(ss_kinds()[$kind])) throw new RuntimeException('表單版面代碼不正確');
    $scope = (string)($in['scope'] ?? '');
    if (!in_array($scope, ss_kind_scopes($kind), true)) {
        throw new RuntimeException(ss_kinds()[$kind]['label'] . ' 不適用「' . (ss_scopes()[$scope] ?? $scope) . '」這個適用範圍');
    }

    /* 表單日期＝業務日期。機台／量具「在不在用」一律以它為準，不是以今天為準
       （使用者 2026-09-23：停用的機台一樣要可以補資料，那份表單日期是 2022）。
       沒送就用這份文件現行版次的表單日期，再沒有才退回今天。 */
    $asof = trim((string)($in['form_date'] ?? ''));
    if ($asof !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $asof)) $asof = '';
    if ($asof === '' && $docId > 0) {
        $cur = ss_current_ver($db, $docId);
        $asof = (string)($cur['form_date'] ?? '');
    }
    if ($asof === '') $asof = date('Y-m-d');

    $machineId = 0; $partDId = 0; $partNo = null; $model = null; $toolId = 0;
    $machineIds = [];
    /* **這一行要在前面**：下面「沒挑機台就沿用原本的機台型號」那一段用得到它。
       原本宣告在後面，`elseif ($old)` 永遠是未定義變數（只噴 notice 不報錯），
       結果「更新時沒送 machine_ids」會把 machine_model 清成 NULL——而型號一不見，
       機種步驟範本與參數選單就全部比不中，畫面上完全看不出原因。 */
    $old = $docId > 0 ? ss_doc_get($db, $docId) : null;
    if ($scope === 'tool') {
        $toolId = (int)($in['tool_id'] ?? 0);
        if (!ss_tool_row($db, $toolId)) throw new RuntimeException('請選擇量具（在檢驗設備一覽表裡找不到這一支）');
    } elseif ($scope === 'machine') {
        /* 綁的是**型號**（同型號好幾台共用一份 SOP），機器編號是底下的一對多明細。
           2026-09-23 起型號**可以多選**（使用者要求）：`machine_models` 收陣列、
           `machine_model` 仍收單一型號的舊寫法，兩者都會正規化成排序後的「A、B」字串。 */
        $machineIds = $in['machine_ids'] ?? [];
        if (is_string($machineIds)) { $d = json_decode($machineIds, true); $machineIds = is_array($d) ? $d : []; }
        $machineIds = array_values(array_unique(array_filter(array_map('intval', (array)$machineIds))));

        $model = ss_models_join($in['machine_models'] ?? ($in['machine_model'] ?? ''));
        /* 勾好的機器編號才是真的：型號一律由它們回推，畫面上多選了卻一台都沒勾的型號自動不算。
           不這樣做的話會留下「綁著某個型號、底下一台機器都沒有」的文件，
           清單上只會顯示「還有 N 台未納入」，看不出是怎麼來的。 */
        if ($machineIds) {
            $in2 = implode(',', array_fill(0, count($machineIds), '?'));
            $st = $db->prepare("SELECT DISTINCT machine_model FROM machine_list
                                WHERE machine_id IN ($in2) AND machine_model IS NOT NULL AND machine_model<>''");
            $st->execute($machineIds);
            $fromIds = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if ($fromIds) $model = ss_models_join($fromIds);
        }
        if ($model === '') throw new RuntimeException('請選擇機台型號');
        // 以表單日期判在不在用：2025 年才停用的機台，2022 年的舊 SOP 當然要補得進來
        if (!ss_machines_by_model($db, $model, $asof)) {
            throw new RuntimeException('找不到這些機台型號（' . $model . '）——表單日期 ' . $asof
                . ' 當時沒有這些型號在用的機台');
        }
        // 主檔上的 machine_id 降為「代表機台」快取，方便既有查詢沿用；真正的清單在 ss_doc_machine
        $machineId = $machineIds ? (int)$machineIds[0] : 0;
    } elseif ($scope === 'part') {
        $partDId = (int)($in['part_d_id'] ?? 0);
        $st = $db->prepare("SELECT d_id, D_Setting_Id FROM d_setting WHERE d_id=?");
        $st->execute([$partDId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new RuntimeException('請選擇料號（找不到這筆料號主檔）');
        $partNo = (string)$p['D_Setting_Id'];
        /* 綁料號時還可以再指定「用哪幾台機器」（可複選，使用者 2026-09-22）。
           **料號才是主鍵、機台只是附帶條件**：重複判定仍然只看料號＋製程，
           不然同一個料號換一台機器就會被當成另一份文件，同一支料號會冒出好幾份 SOP。
           沒送 machine_ids＝舊呼叫端，既有綁定原樣不動（送空陣列才是真的清掉）。 */
        $machineIds = $in['machine_ids'] ?? [];
        if (is_string($machineIds)) { $mj = json_decode($machineIds, true); $machineIds = is_array($mj) ? $mj : []; }
        $machineIds = array_values(array_unique(array_filter(array_map('intval', (array)$machineIds))));
        /* 綁料號時的「機台型號」由挑到的機台回推（標準作業流程SOP 的表頭第一欄「加工機種」
           印的就是它，機種步驟範本也是以型號為鍵）。**不讓人另外打一次**——打的字跟機台主檔
           對不起來時，範本會永遠比不中而且完全不報錯。沒挑機台就維持原值不動。 */
        if ($machineIds) {
            $in2 = implode(',', array_fill(0, count($machineIds), '?'));
            $st = $db->prepare("SELECT DISTINCT machine_model FROM machine_list
                                WHERE machine_id IN ($in2) AND machine_model IS NOT NULL AND machine_model<>''");
            $st->execute($machineIds);
            $ms = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if ($ms) $model = ss_models_join($ms);
        } elseif ($old) {
            $model = (string)($old['machine_model'] ?? '') ?: null;
        }
    }

    /* 製程＝紙本上的「工程名稱」（同一件事，只留一欄）。存編號，名稱只是顯示用快取。
       **綁量具的文件不綁製程**（使用者 2026-09-23：「量具也不需要製程欄位」）——
       量具的說明書講的是「這支量具怎麼用」，跟走到哪一關無關；
       在這裡歸零是刻意的：只把畫面上的欄位藏起來，舊值會一直留著，
       重複判定還會把它算進鍵裡，看起來就像「明明沒設製程卻說撞到」。 */
    /* 製程可以綁多個：`process_nos` 為準；舊呼叫端只送 `process_no`（單一）——
       送來的就是原本的第一個製程時，視為「沒有要改」，不可以把其他幾個洗掉。 */
    $oldProcs = $old ? ss_doc_proc_ids($db, $docId) : [];
    if (array_key_exists('process_nos', $in)) {
        $procNos = ss_proc_ids($in['process_nos']);
    } elseif (array_key_exists('process_no', $in)) {
        $one = (int)$in['process_no'];
        $procNos = ($oldProcs && $one === (int)($old['process_no'] ?? 0)) ? $oldProcs : ss_proc_ids([$one]);
    } else {
        $procNos = $oldProcs;
    }
    if ($scope === 'tool') $procNos = [];
    foreach ($procNos as $pn) {
        if (!ss_proc_row($db, $pn)) throw new RuntimeException('請從清單挑製程（找不到製程編號 ' . $pn . '）');
    }
    $procNo = $procNos[0] ?? 0;          // ss_doc.process_no 只放第一個（快取）
    // 本來就沒綁製程的文件（固定製程「出貨」等）保留原本的工程名稱，不在存檔時洗掉
    $procNm = $procNos ? ss_proc_names($db, $procNos)
            : (($old && !$oldProcs && $scope !== 'tool') ? ($old['proc_name'] ?: null) : null);

    /* 沒送的欄位一律不動（`array_key_exists` 判「有沒有送這個欄位」，送空字串才是清空）。
       本專案已經踩過好幾次：「調整機器編號」「改綁定對象」那兩支只送了一部分欄位，
       沒送的客戶／型式就被一起寫成 NULL，畫面上完全看不出是什麼時候不見的。 */

    // 客戶：綁料號就由料號主檔決定（使用者要求不給手打）；通用型才採用送進來的值
    $cusId = null; $cusNm = null;
    if ($scope === 'part') {
        $c = ss_customer_of_part($db, $partDId);
        $cusId = $c['id'] !== '' ? $c['id'] : null;
        $cusNm = $c['name'] !== '' ? $c['name'] : null;
    } elseif (!array_key_exists('customer_id', $in) && $old) {
        $cusId = $old['customer_id'] !== '' ? $old['customer_id'] : null;
        $cusNm = $old['customer_name'] !== '' ? $old['customer_name'] : null;
    } else {
        $cid = trim((string)($in['customer_id'] ?? ''));
        if ($cid !== '') {
            $st = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE customer_id=?");
            $st->execute([$cid]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c) throw new RuntimeException('請從清單挑客戶（找不到這個客戶編號）');
            $cusId = (string)$c['customer_id']; $cusNm = (string)$c['customer'];
        }
    }

    // 型式（有隆齒／無隆齒…）：同一個料號＋製程＋機台＋客戶底下的分版，最多三種。
    // 沒送＝舊的呼叫端，原樣不動；送空字串才是真的清成「未分型式」
    $variant = array_key_exists('variant', $in)
             ? trim((string)$in['variant'])
             : trim((string)($old['variant'] ?? ''));
    if (mb_strlen($variant) > 30) throw new RuntimeException('型式請在 30 字以內');

    /* 版式：沒送＝舊的呼叫端，維持原值（新文件預設 std，所以既有行為完全不變）。
       這個版面不支援的版式一律退回 std（鐵律8：前端擋過了，這裡用同一支再判一次）。 */
    $layout = array_key_exists('layout', $in)
            ? trim((string)$in['layout'])
            : trim((string)($old['layout'] ?? 'std'));
    if (!in_array($layout, ss_layout_allowed($kind, $scope), true)) $layout = 'std';

    // 文件名稱自動產生，但使用者自己打過就以他打的為準
    $title = trim((string)($in['title'] ?? ''));
    if ($title === '') {
        $title = ss_auto_title($db, $kind, $scope, [
            'process_nos' => $procNos, 'machine_model' => $model, 'machine_id' => $machineId,
            'part_d_id' => $partDId, 'tool_id' => $toolId, 'variant' => $variant,
        ]);
    }
    if ($title === '') throw new RuntimeException('請填寫文件名稱');

    /* 重複判定（使用者 2026-09-23 重新定調）：
       **料號（或機台型號／量具）＋製程＋機台明細＋客戶＋型式，五個全部相同才算重複。**
       原本只比「對象＋製程」，所以同一台 KAPP 的「心軸偏擺確認」與「上下料」被判成同一份，
       第二份永遠建不起來。

       **只有新建、或判定鍵真的被改過時才檢查**——匯入的資料裡本來就有重複
       （EG-002／EG-027 各兩份），每次存檔都擋的話那幾份會變成連改都改不動。 */
    $keyChanged = true;
    if ($docId > 0) {
        $oldM = ss_machine_key(array_column(ss_doc_machines($db, $docId), 'machine_id'));
        $newM = array_key_exists('machine_ids', $in) ? ss_machine_key($machineIds) : $oldM;
        $oldP = $oldProcs; $newP = $procNos; sort($oldP); sort($newP);
        $keyChanged = !$old || (string)($old['scope'] ?? '') !== $scope
            || trim((string)($old['machine_model'] ?? '')) !== (string)$model
            || (int)($old['part_d_id'] ?? 0) !== $partDId
            || (int)($old['tool_id'] ?? 0) !== $toolId
            || $oldP !== $newP
            || trim((string)($old['customer_id'] ?? '')) !== trim((string)$cusId)
            || ss_variant_norm((string)($old['variant'] ?? '')) !== ss_variant_norm($variant)
            || $oldM !== $newM;
    }
    if ($keyChanged) {
        $scan = ss_dup_scan($db, $kind, $scope, [
            'machine_model' => $model, 'machine_id' => $machineId, 'part_d_id' => $partDId,
            'tool_id' => $toolId, 'process_nos' => $procNos, 'machine_ids' => $machineIds,
            'customer_id' => (string)$cusId, 'variant' => $variant,
        ], $docId);
        $dup = array_values(array_filter($scan, fn($r) => !empty($r['is_dup'])));
        if ($dup && empty($in['_dup_ok'])) {
            $d0 = $dup[0];
            throw new RuntimeException('已經有一份完全一樣的文件了（' . (string)$d0['title'] . '，版次 '
                . (string)$d0['ver_no'] . '、' . (string)$d0['status_label'] . '）。'
                . '料號／機台型號、製程、機台明細、客戶、型式五項都相同時只能有一份，'
                . '請直接更新那一份（doc:' . (int)$d0['doc_id'] . '）；'
                . '如果這是不同的作業內容，請在「型式」填上分別（例如 上下料／偏擺確認／架機）。');
        }
        // 型式上限（使用者指定最多三種）：含這一份在內算
        $vs = [ss_variant_norm($variant) => 1];
        foreach ($scan as $r) $vs[ss_variant_norm((string)$r['variant'])] = 1;
        if (count($vs) > ss_variant_max($db) && empty($in['_dup_ok'])) {
            throw new RuntimeException('同一個料號＋製程＋機台＋客戶底下最多只能有 ' . ss_variant_max($db)
                . ' 種型式，目前已經有：' . implode('、', array_map(
                    fn($v) => $v === '' ? '（未分型式）' : $v,
                    array_values(array_diff(array_keys($vs), [ss_variant_norm($variant)])))));
        }
    }

    if ($docId > 0) {
        if (!$old) throw new RuntimeException('找不到這份文件');
        $st = $db->prepare("UPDATE ss_doc SET scope=?, machine_id=?, machine_model=?, tool_id=?, part_d_id=?, part_no_text=?,
                                title=?, process_no=?, proc_name=?, customer_id=?, customer_name=?, variant=?, layout=?,
                                modified_at=NOW(), modified_by=? WHERE doc_id=?");
        $st->execute([$scope, $machineId ?: null, $model ?: null, $toolId ?: null, $partDId ?: null, $partNo, $title,
                      $procNo ?: null, $procNm, $cusId, $cusNm, $variant !== '' ? $variant : null, $layout, $uid, $docId]);
        if (ss_scope_has_machines($scope, $kind) && array_key_exists('machine_ids', $in)) ss_doc_machines_set($db, $docId, $machineIds, $asof);
        ss_doc_procs_set($db, $docId, $procNos);
        return $docId;
    }
    $st = $db->prepare("INSERT INTO ss_doc (kind, scope, machine_id, machine_model, tool_id, part_d_id, part_no_text, title,
                            process_no, proc_name, customer_id, customer_name, variant, layout, created_at, created_by, created_by_name)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?,?)");
    $st->execute([$kind, $scope, $machineId ?: null, $model ?: null, $toolId ?: null, $partDId ?: null, $partNo, $title,
                  $procNo ?: null, $procNm, $cusId, $cusNm, $variant !== '' ? $variant : null, $layout, $uid, $uname]);
    $newId = (int)$db->lastInsertId();
    if (ss_scope_has_machines($scope, $kind)) ss_doc_machines_set($db, $newId, $machineIds, $asof);
    ss_doc_procs_set($db, $newId, $procNos);
    return $newId;
}

/**
 * 建立一個版次。$in 沒送的欄位一律不動（array_key_exists 判「有沒有送這個欄位」，
 * 送空字串才是清空——本專案已踩過好幾次「沒送的欄位被一起寫成 NULL」）。
 */
function ss_ver_save(PDO $db, int $verId, array $in, int $uid): void
{
    $v = ss_ver_get($db, $verId);
    if (!$v) throw new RuntimeException('找不到這個版次');
    if ((string)$v['status'] === 'approved') throw new RuntimeException('已核准的版次不可修改，請建立新版次');
    if ((string)$v['status'] === 'obsolete') throw new RuntimeException('已作廢的版次不可修改');

    $set = []; $par = [];
    foreach (ss_ver_fields() as $f) {
        if (!array_key_exists($f, $in)) continue;
        $val = $in[$f];
        if ($f === 'form_date') {
            $val = trim((string)$val);
            if ($val !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) throw new RuntimeException('表單日期格式不正確');
            if ($val !== '' && $val > date('Y-m-d')) throw new RuntimeException('表單日期不可以是未來');
            $val = $val !== '' ? $val : null;
        } elseif ($f === 'draw_file_id' || $f === 'as_doc_id') {
            $val = (int)$val ?: null;
        } else {
            $val = is_string($val) ? trim($val) : $val;
            if ($val === '') $val = null;
        }
        $set[] = "`$f`=?"; $par[] = $val;
    }
    if (!$set) return;
    $set[] = 'modified_at=NOW()'; $set[] = 'modified_by=?'; $par[] = $uid;
    $par[] = $verId;
    $db->prepare("UPDATE ss_ver SET " . implode(',', $set) . " WHERE ver_id=?")->execute($par);
}

/** 建立第一個版次（新文件用） */
function ss_ver_create(PDO $db, int $docId, array $in, int $uid): int
{
    $formDate = trim((string)($in['form_date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $formDate)) $formDate = date('Y-m-d');
    $verNo = trim((string)($in['ver_no'] ?? '')) ?: '01';
    $st = $db->prepare("INSERT INTO ss_ver (doc_id, ver_no, form_date, rev_note, status, created_at, created_by)
                        VALUES (?,?,?,?, 'draft', NOW(), ?)");
    $st->execute([$docId, $verNo, $formDate, trim((string)($in['rev_note'] ?? '初訂')) ?: null, $uid]);
    $verId = (int)$db->lastInsertId();

    $doc = ss_doc_get($db, $docId);
    // 設備操作說明書：機台那四欄建立當下就由機台主檔帶進來（使用者要求），之後仍可自己改
    if ($doc && (string)$doc['kind'] === 'equip') {
        $meta = ss_equip_meta($db, $doc);
        foreach (['m_maker', 'm_name', 'm_spec', 'm_range'] as $k) {
            if (!array_key_exists($k, $in) && ($meta[$k] ?? '') !== '') $in[$k] = $meta[$k];
        }
    }
    ss_ver_save($db, $verId, $in, $uid);

    /* 注意事項：這家客戶有設專屬範本就在建立當下自動帶入（使用者 2026-09-23）。
       只在「使用者自己沒填」的時候帶，填過的一個字都不動。 */
    if ($doc && (string)$doc['kind'] === 'sip' && trim((string)($in['notice'] ?? '')) === '') {
        $auto = ss_notice_auto($db, (string)($doc['customer_id'] ?? ''));
        if ($auto !== '') $db->prepare("UPDATE ss_ver SET notice=? WHERE ver_id=?")->execute([$auto, $verId]);
    }

    /* 綁到的製程有設「自動代入」時，檢驗項目直接帶一份進來（代入後仍可逐列刪）。
       **標準檢驗指導書與標準作業流程SOP 都要**——後者的紙本左下角就是這張檢驗項目表
       （使用者 2026-09-30：檢驗項目請自動設定為該料號製程的預設項目）。 */
    $isGsop = $doc && ss_layout_of($doc) === 'gsop';
    if ($doc && ((string)$doc['kind'] === 'sip' || $isGsop) && empty($in['_no_default_items'])) {
        $pnos = ss_doc_proc_ids($db, $docId);
        $cfg = ss_proc_cfg_multi($db, $pnos);
        $want = array_key_exists('apply_default', $in) ? (int)$in['apply_default'] : (int)$cfg['auto_apply'];
        if ($want === 1) {
            $rows = ss_default_items_multi($db, $pnos, null, $isGsop ? 'gsop' : 'sip');
            // 標準作業流程SOP 的擔當者固定「生產」（使用者 2026-09-30）
            if ($isGsop && $rows && ($own = ss_gsop_owner_dept($db)) > 0) {
                foreach ($rows as &$r) { $r['owner_dept_id'] = $own; $r['owner'] = '生產'; }
                unset($r);
            }
            if ($rows) ss_items_replace($db, $verId, $rows);
        }
    }
    /* 標準作業流程SOP：建立當下就把「機種步驟範本」整套帶進來（含範本裡填好的**機台預設值**）。
       使用者 2026-10-01：「修砂參數跟研磨參數要可以設定機台預設值，於建立時自動帶入」。
       mode='fill' ＝只有那一段完全是空的才帶，所以不會蓋掉使用者自己已經填的內容；
       範本沒建就什麼都不做（ss_msop_apply 自己會回 0）。 */
    if ($isGsop) {
        $models = ss_msop_models_of($doc ?: []);
        if ($models) foreach (array_keys(ss_sects()) as $sk) {
            if ($sk === '') continue;
            try { ss_msop_apply($db, $verId, $models, $sk, 'fill'); } catch (Throwable $e) { /* 範本帶不進來不可以害建立失敗 */ }
        }
    }
    ss_refresh_cur_ver($db, $docId);
    return $verId;
}

/**
 * 改版：以某一版為底複製出新版次（內容全部帶過來，明細也複製），狀態回到草稿。
 * 舊版不動——修訂履歷就是靠舊版一列一列留著才印得出來。
 */
function ss_ver_clone(PDO $db, int $fromVerId, array $in, int $uid): int
{
    $src = ss_ver_get($db, $fromVerId);
    if (!$src) throw new RuntimeException('找不到要改版的版次');
    $docId  = (int)$src['doc_id'];
    $verNo  = trim((string)($in['ver_no'] ?? '')) ?: ss_next_ver_no((string)$src['ver_no']);
    $formDate = trim((string)($in['form_date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $formDate)) $formDate = date('Y-m-d');
    $revNote = trim((string)($in['rev_note'] ?? ''));

    $cols = ss_ver_fields();
    $copy = array_values(array_diff($cols, ['ver_no', 'form_date', 'rev_note']));
    $names = implode(',', array_map(fn($c) => "`$c`", $copy));
    $sel   = [];
    foreach ($copy as $c) $sel[] = $src[$c] ?? null;

    $st = $db->prepare("INSERT INTO ss_ver (doc_id, ver_no, form_date, rev_note, status, created_at, created_by, $names)
                        VALUES (?,?,?,?, 'draft', NOW(), ?" . str_repeat(',?', count($copy)) . ")");
    $st->execute(array_merge([$docId, $verNo, $formDate, $revNote ?: null, $uid], $sel));
    $newId = (int)$db->lastInsertId();

    foreach (ss_step_rows($db, $fromVerId) as $s) {
        // sect／kv_json 一定要一起複製，否則改版之後 gsop 的軟／硬體步驟會整段不見
        $db->prepare("INSERT INTO ss_step (ver_id, seq, sect, step_name, img_file_id, step_text, note, kv_json, reaction_plan)
                      VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$newId, (int)$s['seq'], (string)($s['sect'] ?? ''), $s['step_name'], $s['img_file_id'],
                      $s['step_text'], $s['note'], $s['kv_json'] ?? null, $s['reaction_plan'] ?? null]);
    }
    foreach (ss_item_rows($db, $fromVerId) as $i) {
        // 新版次要連「檢具綁定」與「鎖定／可填空樣板」一起帶過去，
        // 漏帶的話改版之後那幾欄會突然變成可以亂改、檢具也會退化成純文字
        $db->prepare("INSERT INTO ss_item (ver_id, seq, ctrl_point, q_char, up_limit, lo_limit, owner, owner_dept_id,
                          method, tool_type_id, tool_id, tool_no, freq, note, tpl_id, lock_ctrl, lock_q,
                          ctrl_pat, q_pat, input_kind, reaction_plan)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([$newId, (int)$i['seq'], $i['ctrl_point'], $i['q_char'], $i['up_limit'], $i['lo_limit'],
                      $i['owner'], $i['owner_dept_id'] ?? null, $i['method'], $i['tool_type_id'] ?? null,
                      $i['tool_id'] ?? null, $i['tool_no'], $i['freq'], $i['note'],
                      $i['tpl_id'] ?? null, (int)($i['lock_ctrl'] ?? 0), (int)($i['lock_q'] ?? 0),
                      $i['ctrl_pat'] ?? null, $i['q_pat'] ?? null, $i['input_kind'] ?? null,
                      $i['reaction_plan'] ?? null]);
    }
    // 段落附件與圖面：新版次要看得到同一批圖（ver_id 指到新版，舊版原本掛的那幾列不動）
    foreach (ss_file_rows($db, $docId, $fromVerId) as $fl) {
        if (!in_array((string)$fl['usage_kind'], ['sec', 'draw'], true)) continue;
        if ((int)($fl['ver_id'] ?? 0) !== $fromVerId) continue;
        $db->prepare("INSERT INTO ss_file (doc_id, ver_id, usage_kind, sec_key, src, part_attach_id, file_name,
                          orig_name, mime, file_size, rot, uploaded_at, uploaded_by)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),?)")
           ->execute([$docId, $newId, $fl['usage_kind'], $fl['sec_key'] ?? null, $fl['src'], $fl['part_attach_id'],
                      $fl['file_name'], $fl['orig_name'], $fl['mime'], $fl['file_size'], (int)($fl['rot'] ?? 0), $uid]);
        if ((int)($src['draw_file_id'] ?? 0) === (int)$fl['file_id']) {
            $db->prepare("UPDATE ss_ver SET draw_file_id=? WHERE ver_id=?")->execute([(int)$db->lastInsertId(), $newId]);
        }
    }
    ss_refresh_cur_ver($db, $docId);
    return $newId;
}

/**
 * 把某個檔案清單（ss_file）整批搬到另一個版次底下，已經有同一份（同
 * part_attach_id+usage_kind+sec_key）的不重複搬，回傳「搬之前的 file_id → 搬之後/比對到
 * 既有的 file_id」對照表，供呼叫端接手 draw_file_id（唯一實作，供合併版次與其他改版流程共用）。
 */
function ss_file_merge_into(PDO $db, int $docId, int $targetVerId, int $fromVerId): array
{
    $matchKey = fn($r) => ($r['usage_kind'] ?? '') . '|' . ($r['part_attach_id'] ?? '') . '|' . ($r['sec_key'] ?? '');
    $st = $db->prepare("SELECT file_id, usage_kind, part_attach_id, sec_key FROM ss_file WHERE ver_id=?");
    $st->execute([$targetVerId]);
    $have = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) $have[$matchKey($f)][] = (int)$f['file_id'];

    $st = $db->prepare("SELECT * FROM ss_file WHERE ver_id=?");
    $st->execute([$fromVerId]);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $k = $matchKey($f);
        if (!empty($have[$k])) { $map[(int)$f['file_id']] = (int)array_shift($have[$k]); continue; }
        $db->prepare("INSERT INTO ss_file (doc_id, ver_id, usage_kind, sec_key, src, part_attach_id, file_name,
                          orig_name, mime, file_size, rot, uploaded_at, uploaded_by)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([$docId, $targetVerId, $f['usage_kind'], $f['sec_key'], $f['src'], $f['part_attach_id'],
                      $f['file_name'], $f['orig_name'], $f['mime'], $f['file_size'], (int)($f['rot'] ?? 0),
                      $f['uploaded_at'], $f['uploaded_by']]);
        $map[(int)$f['file_id']] = (int)$db->lastInsertId();
    }
    return $map;
}

/**
 * 管理員工具：把這一版的內容合併進「上一版」（同一份文件裡 ver_id 比它小、最接近的那一筆），
 * 合併完這一版就整筆刪除（使用者 2026-10-05：遷移腳本/手動修正常把不想要的內容複製成新版次，
 * 給一個通用鈕直接收回去，不必每次都請人另寫一支一次性腳本）。
 * **目標版次的狀態／簽核一律不動**——合併視為「同一次修改」而不是新的簽核事件，
 * 已核准的目標版次合併完仍是已核准，不必重新送簽。
 */
function ss_ver_merge_into_prev(PDO $db, int $verId, int $uid): array
{
    $src = ss_ver_get($db, $verId);
    if (!$src) throw new RuntimeException('找不到要合併的版次');
    $docId = (int)$src['doc_id'];

    $st = $db->prepare("SELECT * FROM ss_ver WHERE doc_id=? AND ver_id<? ORDER BY ver_id DESC LIMIT 1");
    $st->execute([$docId, $verId]);
    $target = $st->fetch(PDO::FETCH_ASSOC);
    if (!$target) throw new RuntimeException('這已經是最早的一版，沒有上一版可以合併');
    $targetId = (int)$target['ver_id'];

    $db->prepare("DELETE FROM ss_item WHERE ver_id=?")->execute([$targetId]);
    $db->prepare("INSERT INTO ss_item (ver_id, seq, ctrl_point, q_char, up_limit, lo_limit, owner, owner_dept_id,
                      method, tool_type_id, tool_id, tool_no, freq, note, tpl_id, lock_ctrl, lock_q,
                      ctrl_pat, q_pat, input_kind, reaction_plan)
                  SELECT ?, seq, ctrl_point, q_char, up_limit, lo_limit, owner, owner_dept_id,
                      method, tool_type_id, tool_id, tool_no, freq, note, tpl_id, lock_ctrl, lock_q,
                      ctrl_pat, q_pat, input_kind, reaction_plan
                  FROM ss_item WHERE ver_id=?")->execute([$targetId, $verId]);

    $db->prepare("DELETE FROM ss_step WHERE ver_id=?")->execute([$targetId]);
    $db->prepare("INSERT INTO ss_step (ver_id, seq, sect, step_name, img_file_id, step_text, note, kv_json, reaction_plan)
                  SELECT ?, seq, sect, step_name, img_file_id, step_text, note, kv_json, reaction_plan
                  FROM ss_step WHERE ver_id=?")->execute([$targetId, $verId]);

    $fileMap = ss_file_merge_into($db, $docId, $targetId, $verId);
    $srcDrawId = (int)($src['draw_file_id'] ?? 0);
    if ($srcDrawId > 0 && isset($fileMap[$srcDrawId])) {
        $db->prepare("UPDATE ss_ver SET draw_file_id=? WHERE ver_id=?")->execute([$fileMap[$srcDrawId], $targetId]);
    }

    $db->prepare("DELETE FROM ss_item WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_step WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_sign WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_file WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_ver WHERE ver_id=?")->execute([$verId]);

    ss_refresh_cur_ver($db, $docId);
    return ['target_ver_id' => $targetId];
}

/**
 * 管理員工具：永久刪除一筆版次（連同它的明細／簽章／檔案），任何狀態都可以刪
 * （已核准的也能刪——呼叫端務必先驗過操作確認密碼，這裡不重複驗，鐵律8 的「後端同規則再擋
 * 一次」在這支指的是「不可以是這份文件唯一的一筆」這一條）。
 * **版次號不會自動往前遞補**：其他版次如果已經核准／已經印出去過，號碼不該因為刪掉別筆
 * 而事後被改掉，刪除後版次歷程上原本的號碼會留一個缺口，是刻意的。
 */
function ss_ver_delete(PDO $db, int $verId, int $uid): void
{
    $v = ss_ver_get($db, $verId);
    if (!$v) throw new RuntimeException('找不到這個版次');
    $docId = (int)$v['doc_id'];
    $st = $db->prepare("SELECT COUNT(*) FROM ss_ver WHERE doc_id=?");
    $st->execute([$docId]);
    if ((int)$st->fetchColumn() <= 1) {
        throw new RuntimeException('這是這份文件唯一的版次，不能刪除；要整份刪除請用「刪除文件」');
    }
    $db->prepare("DELETE FROM ss_item WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_step WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_sign WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_file WHERE ver_id=?")->execute([$verId]);
    $db->prepare("DELETE FROM ss_ver WHERE ver_id=?")->execute([$verId]);
    ss_refresh_cur_ver($db, $docId);
}

/**
 * 操作步驟的項次編號一律由系統重編成同一種格式「1.內容」（使用者 2026-09-22 指定：
 * 原本已經打好的也要一起統一，而且不要人工維護編號——手打最容易跳號或重號）。
 * 認得出來的舊寫法一律先剝掉再重編：`1.` `1、` `1,` `1)` `(1)` `１.`（全形數字）、後面可有空白。
 * **唯一實作**：前端（打字當下）與後端（存檔）都走同一套，兩邊才不會編出不同的號。
 */
function ss_renumber_lines(string $text): string
{
    $raw = preg_split("/\r\n|\r|\n/", $text);
    $half = ['０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9'];
    $pat  = '/^\(?\s*\d{1,3}\s*[\.、,．)）]\s*/u';

    // 先看這一欄本來有沒有人打編號
    $numbered = false;
    foreach ($raw as $l) if (preg_match($pat, strtr(trim($l), $half))) { $numbered = true; break; }

    $out = []; $n = 0;
    foreach ($raw as $line) {
        $t = trim($line);
        if ($t === '') continue;                        // 空行不佔號，也不印
        $t = strtr($t, $half);                          // 全形數字轉半形，不然「１.」剝不掉
        if ($numbered && !preg_match($pat, $t)) {
            /* **沒有編號的那一行是「上一項被折行的下半段」，不是新的一項**
               （實測既有資料：「4.加工中注意火花是否過大，並依需要更改加工設」換行「定。」）。
               一律原樣留著——硬編成新的一項會把一句話拆成兩項，比格式不統一還糟。 */
            if ($out) { $out[] = $t; continue; }
        }
        $t = trim(preg_replace($pat, '', $t));
        if ($t === '') continue;
        $out[] = (++$n) . '.' . $t;
    }
    return implode("\n", $out);
}

/**
 * 內容裡有沒有提到 AS 文件編號（例「3-TD-02-02」）。使用者 2026-09-22 指定：
 * 只要內容寫到 AS 編號就要自動綁定那份文件、顯示文件名稱，**而且編號之後改了要跟著變**。
 * 所以一律**存 as_document.id**，畫面與列印再即時把當初打的那串字換成現行編號＋名稱。
 * @return array [['raw'=>當初打的字, 'doc_id'=>id, 'no'=>現行編號, 'name'=>文件名稱]]
 */
function ss_asdoc_scan(PDO $db, string $text): array
{
    if (trim($text) === '') return [];
    // AS 編號長相：階(1~4)-部門2碼-2碼[-2碼]，四階後面可能再帶一個版次英文字母
    if (!preg_match_all('/\b([1-4]-[A-Za-z]{2}-\d{2}(?:-\d{2})?)([A-Za-z]?)\b/u', $text, $m, PREG_SET_ORDER)) return [];
    $out = []; $seen = [];
    foreach ($m as $x) {
        $raw = $x[0]; $no = strtoupper($x[1]);
        if (isset($seen[$raw])) continue;
        $seen[$raw] = 1;
        try {
            $st = $db->prepare("SELECT id, doc_no, doc_name, doc_level, current_version
                                FROM as_document WHERE doc_no=? LIMIT 1");
            $st->execute([$no]);
            $d = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $d = null; }
        if (!$d) continue;                              // 對不到主檔就當它只是一串字，不亂綁
        $out[] = ['raw' => $raw, 'doc_id' => (int)$d['id'], 'no' => eg_asdoc_no($d),
                  'name' => (string)$d['doc_name']];
    }
    return $out;
}

/**
 * 把內容裡的 AS 編號換成「現行編號　文件名稱」。
 * 比對用的是**當初打進去的那串字**，所以編號改版之後舊資料照樣換得掉（這就是「自動連動」）。
 */
function ss_asdoc_expand(PDO $db, string $text): string
{
    foreach (ss_asdoc_scan($db, $text) as $r) {
        $text = str_replace($r['raw'], $r['no'] . '　' . $r['name'], $text);
    }
    return $text;
}

/** 覆寫某一版的步驟明細（整批取代；呼叫端已在交易中） */
function ss_steps_replace(PDO $db, int $verId, array $rows, string $sect = '', array $naKeys = []): void
{
    /* $sect 留空＝覆寫「一般步驟」那一段（既有呼叫端的行為完全不變，
       因為 gsop 的軟／硬體步驟是存在 sect='soft'/'hard'，不會被這一句掃到）。 */
    $sect = isset(ss_sects()[$sect]) ? $sect : '';
    $db->prepare("DELETE FROM ss_step WHERE ver_id=? AND sect=?")->execute([$verId, $sect]);
    $seq = 0;
    foreach ($rows as $r) {
        // 項次編號一律由系統重編（鐵律8：前端編過了，這裡仍然用同一支再編一次）
        $txt = ss_renumber_lines((string)($r['step_text'] ?? ''));
        $nm  = trim((string)($r['step_name'] ?? ''));
        $nt  = trim((string)($r['note'] ?? ''));
        /* 軟體步驟的內容在參數格裡（step_text 常常整個空白），所以「這一列是不是空的」
           一定要連 kv 與備註一起看——只看 step_name/step_text 會把填好參數的那一列安靜丟掉。 */
        $kv  = $sect === 'soft' ? ss_kv_decode($r['kv'] ?? ($r['kv_json'] ?? '')) : [];
        /* 齒型/導程修整這類步驟：範本帶進來的參數沒填值的一律補 NA（使用者 2026-10-01）。
           前端離開欄位時就補一次，這裡是後端用同一套規則再補一次（鐵律8）；
           $naKeys 沒給（SIP 等其他呼叫端）就完全不處理。 */
        if ($kv && $naKeys && ss_is_na_step($nm)) $kv = ss_kv_fill_na($kv, $naKeys);
        $rp  = mb_substr(trim((string)($r['reaction_plan'] ?? '')), 0, 500);
        if ($txt === '' && $nm === '' && $nt === '' && $rp === '' && !$kv) continue;   // 整列空白的不存
        $seq++;
        $db->prepare("INSERT INTO ss_step (ver_id, seq, sect, step_name, img_file_id, step_text, note, kv_json, reaction_plan)
                      VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$verId, $seq, $sect, $nm ?: null, (int)($r['img_file_id'] ?? 0) ?: null,
                      $txt ?: null, $nt ?: null,
                      $kv ? json_encode($kv, JSON_UNESCAPED_UNICODE) : null, $rp ?: null]);
    }
}

/**
 * 已送簽／核准的版次補填反應計畫（管理員）。**只動 reaction_plan 一欄**，內容、簽章、狀態都不變。
 * @param array $in ['items'=>[[id,reaction_plan]…], 'steps'=>[…]]；@return 實際有變動的清單
 */
function ss_reaction_fill(PDO $db, int $verId, array $in): array
{
    $changed = [];
    foreach (['items' => ['ss_item', 'item_id'], 'steps' => ['ss_step', 'step_id']] as $k => [$table, $key]) {
        $get = $db->prepare("SELECT reaction_plan FROM $table WHERE $key=? AND ver_id=?");
        $set = $db->prepare("UPDATE $table SET reaction_plan=? WHERE $key=? AND ver_id=?");
        foreach ((array)($in[$k] ?? []) as $r) {
            $id = (int)($r['id'] ?? 0);
            $new = mb_substr(trim((string)($r['reaction_plan'] ?? '')), 0, 500);
            $get->execute([$id, $verId]);
            $row = $get->fetch(PDO::FETCH_ASSOC);
            if (!$row || (string)$row['reaction_plan'] === $new) continue;   // 不屬於這一版的 id 一律略過
            $set->execute([$new !== '' ? $new : null, $id, $verId]);
            $changed[] = [$key => $id, 'old' => (string)$row['reaction_plan'], 'new' => $new];
        }
    }
    return $changed;
}

/** 覆寫某一版的檢驗項目明細 */
function ss_items_replace(PDO $db, int $verId, array $rows): void
{
    $db->prepare("DELETE FROM ss_item WHERE ver_id=?")->execute([$verId]);
    $seq = 0;
    $f = fn($k, $r) => (($s = trim((string)($r[$k] ?? ''))) !== '' ? $s : null);
    foreach ($rows as $r) {
        /* 鎖住的欄位一律由「樣板＋現場填的空格」在後端重新組一次字，不採信前端送來的完整字串。
           樣板本身以**預設值那一筆**為準（tpl_id），前端連樣板都改不了；
           預設值被刪掉時才退回用前端送的樣板（不然舊文件會整列變空白）。 */
        foreach ([['ctrl', 'ctrl_point', 'ctrl_pat'], ['q', 'q_char', 'q_pat']] as [$k, $fld, $patFld]) {
            if ((int)($r['lock_' . $k] ?? 0) !== 1) continue;
            $pat = trim((string)($r[$patFld] ?? ''));
            $tpl = (int)($r['tpl_id'] ?? 0) > 0 ? ss_tpl_one($db, (int)$r['tpl_id']) : null;
            if ($tpl) $pat = trim((string)($tpl[$fld] ?? '')) ?: $pat;
            if ($pat === '') { $r['lock_' . $k] = 0; continue; }   // 沒有樣板就不鎖，免得整列被清空
            $r[$patFld] = $pat;
            $vals = $r[$k . '_slots'] ?? [];
            if (is_string($vals)) { $d = json_decode($vals, true); $vals = is_array($d) ? $d : []; }
            $r[$fld] = ss_slot_has($pat) ? ss_slot_compose($pat, (array)$vals) : $pat;
        }
        if (trim((string)($r['ctrl_point'] ?? '')) === '' && trim((string)($r['q_char'] ?? '')) === '') continue;
        $seq++;
        // 擔當者存部門 id，owner 只是當下的顯示文字快取（管理員改別名之後由 ss_owner_label 重算）
        $deptId = (int)($r['owner_dept_id'] ?? 0);
        $owner  = $deptId > 0 ? ss_owner_label($db, $deptId, (string)($r['owner'] ?? '')) : $f('owner', $r);
        /* 檢具一律存 Tool_id；tool_no 只是顯示快取，由主檔即時回填（改名不會失聯）。
           前端限定點選、不給手打，所以 tool_id 是 0 就表示「沒有指定檢具」，
           這時一律寫成 N/A（使用者 2026-09-23：未選擇自動代入 N/A），
           不可以留空白——空白在紙本上看起來像漏填。 */
        $toolId = (int)($r['tool_id'] ?? 0);
        $toolNo = null; $toolTt = (int)($r['tool_type_id'] ?? 0) ?: null;
        if ($toolId > 0) {
            $t = qc_tool_pick_one($db, $toolId);
            if ($t) { $toolNo = $t['tool_no']; $toolTt = $t['type_id'] ?: $toolTt; }
            else    { $toolId = 0; }
        }
        if ($toolId <= 0) {
            $txt = trim((string)($r['tool_no'] ?? ''));
            $toolNo = ($txt === '' || $txt === 'N/A') ? 'N/A' : $txt;   // 舊資料的手打文字仍留著
        }
        $db->prepare("INSERT INTO ss_item (ver_id, seq, ctrl_point, q_char, up_limit, lo_limit, owner, owner_dept_id,
                          method, tool_type_id, tool_id, tool_no, freq, note, tpl_id, lock_ctrl, lock_q,
                          ctrl_pat, q_pat, input_kind, reaction_plan)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([$verId, $seq, $f('ctrl_point', $r), $f('q_char', $r), $f('up_limit', $r), $f('lo_limit', $r),
                      $owner ?: null, $deptId ?: null, $f('method', $r), $toolTt,
                      $toolId ?: null, $toolNo, $f('freq', $r), $f('note', $r),
                      (int)($r['tpl_id'] ?? 0) ?: null,
                      (int)($r['lock_ctrl'] ?? 0) === 1 ? 1 : 0, (int)($r['lock_q'] ?? 0) === 1 ? 1 : 0,
                      $f('ctrl_pat', $r), $f('q_pat', $r),
                      isset(ss_input_kinds()[(string)($r['input_kind'] ?? '')]) ? ((string)$r['input_kind'] ?: null) : null,
                      mb_substr((string)$f('reaction_plan', $r), 0, 500) ?: null]);
    }
}

/* ════════════════════════════ 送簽 ════════════════════════════ */

/**
 * 送簽前的必填檢查。前端會即時標紅，這裡是後端同規則再擋一次（鐵律8）。
 * @return array 缺什麼的清單，空陣列＝可以送
 */
function ss_submit_check(PDO $db, int $verId): array
{
    $full = ss_ver_full($db, $verId);
    if (!$full) return ['找不到這個版次'];
    $v = $full['ver']; $d = $full['doc']; $bad = [];
    if (empty($v['form_date'])) $bad[] = '表單日期';
    if (trim((string)$d['title']) === '') $bad[] = '文件名稱';
    if (trim((string)$v['ver_no']) === '') $bad[] = '版次';

    // 紙本掃描檔就是這份文件的全部內容（品保課那幾份量測儀器操作說明只有 PDF），
    // 這種文件本來就沒有逐列資料，不放行的話它永遠送不出去、也就永遠簽不了核
    $hasScan = false;
    foreach ($full['files'] as $f) if ((string)$f['usage_kind'] === 'scan') { $hasScan = true; break; }

    if ($full['kind'] === 'equip') {
        if (!$hasScan && trim((string)$v['op_method']) === '') $bad[] = '操作方法（或上傳紙本掃描檔）';
    } elseif ($full['kind'] === 'process') {
        if (!$hasScan && !$full['steps']) $bad[] = '至少一列操作步驟（或上傳紙本掃描檔）';
    } else {
        if (!$hasScan && !$full['items']) $bad[] = '至少一列檢驗項目（或上傳紙本掃描檔）';
    }
    /* 綁料號的一律要有圖面才送得出去（使用者 2026-09-22 指定：圖面是送簽前的必填欄位，
       但**存檔時可以先不放**——所以只在這裡擋，不在 ss_ver_save 擋）。 */
    if ((string)$d['scope'] === 'part' && !$hasScan && (int)($v['draw_file_id'] ?? 0) <= 0) {
        $bad[] = '圖面（綁料號的文件一定要帶一張圖才送得出去）';
    }
    return $bad;
}

/**
 * 送簽。maker（製表）在送出當下就成立，業務日期＝表單日期（ai-rules/21：業務日期與精確時間戳分離）。
 * 管理員可在 $opt 指定填表人與各關簽核人、以及自動簽核（$opt['auto']）。
 * 自動簽核會把 review／approve 一起簽完，時間依 ss_auto_time() 錯開且不跨日。
 *
 * @param array $opt maker_id / review_id / approve_id / sign_date / auto(bool)
 */
function ss_submit(PDO $db, int $verId, int $uid, array $opt = []): array
{
    $v = ss_ver_get($db, $verId);
    if (!$v) throw new RuntimeException('找不到這個版次');
    if ((string)$v['status'] !== 'draft') throw new RuntimeException('這個版次已經送簽過了，請重新整理頁面');
    $bad = ss_submit_check($db, $verId);
    if ($bad) throw new RuntimeException('這些欄位還沒填：' . implode('、', $bad));

    $d    = ss_doc_get($db, (int)$v['doc_id']);
    $kind = (string)($d['kind'] ?? '');
    $formDate = (string)$v['form_date'];
    $signDate = trim((string)($opt['sign_date'] ?? '')) ?: $formDate;

    $makerId = (int)($opt['maker_id'] ?? 0) ?: $uid;
    try {
        ss_sign_set($db, $verId, 'maker', $makerId, $signDate, !empty($opt['auto']));
    } catch (RuntimeException $e) {
        /* 最常見的是「用超級管理員（特殊帳號）按送出」——它不是真的員工，不可以列為簽核人。
           原本的訊息只說「當時不在職」，看不出該怎麼辦，所以在這裡講清楚要指定製表人。 */
        if ($makerId === $uid) {
            throw new RuntimeException('你的帳號不能列為製表人（' . $e->getMessage() . '）。'
                . '請在送簽視窗的「製表（填表人）」挑一位當時在職的人員。');
        }
        throw $e;
    }
    $db->prepare("UPDATE ss_ver SET status='submitted' WHERE ver_id=?")->execute([$verId]);

    $done = ['maker'];
    if (!empty($opt['auto']) || ss_auto_sign_on($db, $kind)) {
        foreach (['review', 'approve'] as $slot) {
            $sid = (int)($opt[$slot . '_id'] ?? 0);
            // 沒指定人就依「部門＋職稱」以**簽章日期當時**的職務解析（找不到再用代理）
            if ($sid <= 0) [$sid, ] = ss_resolve_signer($db, $kind, $slot, $signDate);
            if ($sid <= 0) break;                       // 兩邊都找不到就停在這一關，不亂猜人
            ss_sign_set($db, $verId, $slot, $sid, $signDate, true);
            $done[] = $slot;
        }
    }
    ss_maybe_approve($db, $verId);
    $after = ss_ver_get($db, $verId);
    return ['signed' => $done, 'status' => (string)($after['status'] ?? 'submitted')];
}

/** 作廢一個版次（不刪資料；作廢後重算現行版） */
function ss_ver_obsolete(PDO $db, int $verId, int $uid): void
{
    $v = ss_ver_get($db, $verId);
    if (!$v) throw new RuntimeException('找不到這個版次');
    $db->prepare("UPDATE ss_ver SET status='obsolete', modified_at=NOW(), modified_by=? WHERE ver_id=?")
       ->execute([$uid, $verId]);
    ss_refresh_cur_ver($db, (int)$v['doc_id']);
}

/* ════════════════════════════ 清單 ════════════════════════════ */

/**
 * 清單查詢。$f 支援：tab(sop/sip)、kind、scope、status、keyword、machine_id、part_d_id、
 * customer、year、only_current(只列現行版)。
 * 回傳的是「文件」一列一份，帶現行版的版次／日期／狀態／簽核進度。
 */
function ss_list(PDO $db, array $f): array
{
    $tab = (string)($f['tab'] ?? 'sop');
    $kinds = [];
    foreach (ss_kinds() as $k => $def) if ($def['tab'] === $tab) $kinds[] = $k;
    if (!empty($f['kind']) && isset(ss_kinds()[$f['kind']])) $kinds = [(string)$f['kind']];
    if (!$kinds) return [];

    $w = ["d.is_deleted=0", "d.kind IN (" . implode(',', array_fill(0, count($kinds), '?')) . ")"];
    $p = $kinds;
    if (!empty($f['scope']) && isset(ss_scopes()[$f['scope']])) { $w[] = "d.scope=?"; $p[] = (string)$f['scope']; }
    if (!empty($f['machine_id'])) { $w[] = "d.machine_id=?"; $p[] = (int)$f['machine_id']; }
    if (!empty($f['part_d_id'])) { $w[] = "d.part_d_id=?"; $p[] = (int)$f['part_d_id']; }
    if (!empty($f['status']) && isset(ss_statuses()[$f['status']])) { $w[] = "v.status=?"; $p[] = (string)$f['status']; }
    if (!empty($f['year'])) { $w[] = "YEAR(v.form_date)=?"; $p[] = (int)$f['year']; }
    if (!empty($f['process_no'])) $w[] = ss_proc_match_sql($db, 'd.doc_id', [(int)$f['process_no']]);
    if (!empty($f['customer'])) {
        $w[] = "(d.customer_name LIKE ? OR v.customer_name LIKE ?)";
        $p[] = '%' . (string)$f['customer'] . '%'; $p[] = '%' . (string)$f['customer'] . '%';
    }

    // 全表搜尋：畫面上看得到的欄位都要搜得到，多個關鍵字每個都要命中（可分散在不同欄位）
    $kw = trim((string)($f['keyword'] ?? ''));
    if ($kw !== '') {
        foreach (preg_split('/\s+/u', $kw) as $word) {
            if ($word === '') continue;
            $w[] = "(d.title LIKE ? OR d.part_no_text LIKE ? OR d.proc_name LIKE ? OR v.ver_no LIKE ?
                     OR d.customer_name LIKE ? OR v.customer_name LIKE ? OR v.m_name LIKE ? OR v.use_equip LIKE ?
                     OR d.machine_model LIKE ? OR m.asset_no LIKE ? OR m.field_no LIKE ? OR m.machine LIKE ?
                     OR EXISTS (SELECT 1 FROM qc_tool qt WHERE qt.Tool_id=d.tool_id AND qt.Tool_No LIKE ?)
                     OR EXISTS (SELECT 1 FROM ss_doc_machine dm JOIN machine_list m2 ON m2.machine_id=dm.machine_id
                                WHERE dm.doc_id=d.doc_id AND (m2.asset_no LIKE ? OR m2.field_no LIKE ?)))";
            for ($i = 0; $i < 15; $i++) $p[] = '%' . $word . '%';
        }
    }

    // v.customer_name 一定要取別名：d.* 現在也有 customer_name，同名欄位在 FETCH_ASSOC 會被後者蓋掉
    $sql = "SELECT d.*, v.ver_id, v.ver_no, v.form_date, v.status, v.customer_name AS ver_customer_name,
                   v.use_equip, v.m_name, v.rev_note,
                   m.asset_no, m.field_no, m.machine AS machine_name,
                   (SELECT COUNT(*) FROM ss_ver v2 WHERE v2.doc_id=d.doc_id) AS ver_cnt,
                   (SELECT COUNT(*) FROM ss_sign s WHERE s.ver_id=v.ver_id AND s.user_id IS NOT NULL) AS sign_cnt
            FROM ss_doc d
            JOIN ss_ver v ON v.ver_id = COALESCE(d.cur_ver_id, (SELECT MAX(ver_id) FROM ss_ver x WHERE x.doc_id=d.doc_id))
            LEFT JOIN machine_list m ON m.machine_id = d.machine_id
            WHERE " . implode(' AND ', $w) . "
            /* 表單日期由新到舊（使用者 2026-09-21 指定）。
               MySQL 的 DESC 會把 NULL 排在最後，所以沒填日期的落在最底下，正合適。
               後面一定要再接一個決定性的排序鍵（doc_id）——同一天好幾份時順序若不穩定，
               翻頁會出現「同一筆在兩頁都看得到、或整筆被跳過」。 */
            ORDER BY v.form_date DESC, d.doc_id DESC";
    $st = $db->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $slotCnt = count(ss_slots());
    foreach ($rows as &$r) {
        $r['kind_label']  = ss_kinds()[$r['kind']]['label'] ?? $r['kind'];
        $r['tab']         = ss_kinds()[$r['kind']]['tab'] ?? 'sop';
        $r['tab_label']   = $r['tab'] === 'sip' ? 'SIP' : 'SOP';
        $r['scope_label'] = ss_scopes()[$r['scope']] ?? $r['scope'];
        $r['status_label'] = ss_statuses()[$r['status']] ?? $r['status'];
        $r['sign_total']  = $slotCnt;
        // 客戶以文件主檔為準（綁料號時由料號主檔帶入），舊資料才退回版次上那一欄
        if (($r['customer_name'] ?? '') === '' || $r['customer_name'] === null) {
            $r['customer_name'] = $r['ver_customer_name'] ?? '';
        }
        // 設備操作說明書：機器編號是一對多，清單上要看得到這份文件涵蓋哪幾台
        $r['asset_text'] = (string)($r['asset_no'] ?? '');
        if ((string)$r['scope'] === 'tool') {
            $t = ss_tool_row($db, (int)($r['tool_id'] ?? 0));
            $r['asset_text'] = (string)($t['tool_no'] ?? '');
            $r['tool_type']  = (string)($t['tool_type'] ?? '');
        }
        // 只看綁定對象、不看版面：三種版面都綁得了機台（ss_kind_scopes 四種全開）
        if ((string)$r['scope'] === 'machine') {
            $ms = ss_doc_machines($db, (int)$r['doc_id']);
            if ($ms) {
                $t = [];
                foreach ($ms as $m) $t[] = (string)($m['asset_no'] ?: $m['field_no']);
                $r['asset_text'] = implode('、', array_filter($t));
            }
            $r['machine_missing_cnt'] = count(ss_doc_machines_missing($db, $r));
        }
    }
    return $rows;
}

/* ════════════════════ AS 文件綁定與列印 ════════════════════ */

/**
 * 這一版要印哪一個 AS 編號。逐版次可覆寫綁定（as_doc_id），沒覆寫就用該版面的模組綁定。
 *
 * **版次一律依這一版的「表單日期」回推當時生效的版次**（ai-rules/16 第三之四節）——
 * 不分現行版或歷史版，每一版 SOP／SIP 都是「某一天定案的那一份文件」，印出來的 AS 表單版次
 * 就該是那一天在用的版次。（2026-09-22 曾短暫改成「現行版印最新版」，同日使用者指正：
 * 一律依表單日期，已改回。不要再改成「現行版看今天」。）
 */
function ss_as_no(PDO $db, string $kind, ?int $verAsDocId, ?string $formDate): string
{
    $docId = (int)($verAsDocId ?: 0);
    if ($docId <= 0) $docId = eg_asdoc_id($db, ss_kinds()[$kind]['module'] ?? '');
    if ($docId > 0) {
        $no = eg_asdoc_no_asof_id($db, $docId, $formDate);
        if ($no !== '') return $no;
    }
    return (string)(ss_kinds()[$kind]['as_no'] ?? '');
}

/** 表頭要印的表單名稱＝綁定 AS 文件的 doc_name（ai-rules/16：禁寫死） */
function ss_as_title(PDO $db, string $kind, ?int $verAsDocId): string
{
    $docId = (int)($verAsDocId ?: 0);
    if ($docId <= 0) $docId = eg_asdoc_id($db, ss_kinds()[$kind]['module'] ?? '');
    if ($docId > 0) {
        try {
            $st = $db->prepare("SELECT doc_name FROM as_document WHERE id=?");
            $st->execute([$docId]);
            $n = (string)$st->fetchColumn();
            if ($n !== '') return $n;
        } catch (Throwable $e) {}
    }
    return (string)(ss_kinds()[$kind]['label'] ?? '');
}

/** 本公司全名（列印大標題；動態取自客戶主檔標記為本公司的那一筆，禁寫死） */
function ss_company_name(PDO $db): string
{
    try {
        $n = (string)$db->query("SELECT customer_full FROM customer_list WHERE is_own_company=1 LIMIT 1")->fetchColumn();
        if ($n !== '') return $n;
    } catch (Throwable $e) {}
    return '';
}

/* ════════════════════════════ 檔案 ════════════════════════════ */

/** 本模組自己上傳的檔案放哪（鐵律5：全站統一根資料夾＋以頁面名稱為子資料夾，只存檔名不存路徑） */
function ss_attach_dir(PDO $db): string
{
    require_once __DIR__ . '/attach_lib.php';
    $dir = eg_attach_dir($db, 'sopsip_attach_dir', 'SOP_SIP');
    eg_attach_ensure_dir($dir);
    return $dir;
}

/**
 * 把 ss_file 一列解析成實體檔案路徑。
 * src=part 的一律轉呼叫 bom_view_file_lib 的既有解析（料號附件的實體位置只有它一個來源，
 * 在這裡再寫一份就會在 NAS 搬家時漏改）；src=upload 才是本模組自己的資料夾。
 */
function ss_file_path(PDO $db, array $f): ?string
{
    if ((string)($f['src'] ?? '') === 'part') {
        require_once __DIR__ . '/bom_view_file_lib.php';
        $r = eg_bvf_resolve($db, ['src' => 'part', 'ref' => ['id' => (int)($f['part_attach_id'] ?? 0)]]);
        return $r['fs'] ?? null;
    }
    $name = (string)($f['file_name'] ?? '');
    if ($name === '' || strpbrk($name, "/\\") !== false || strpos($name, '..') !== false) return null;
    return rtrim(ss_attach_dir($db), "/\\") . DIRECTORY_SEPARATOR . $name;
}

/** 這個副檔名適合當「帶入的圖面」嗎（圖片與 PDF；PDF 列印時轉成連結不內嵌） */
function ss_is_image(string $name): bool
{
    return (bool)preg_match('/\.(jpe?g|png|gif|bmp|webp)$/i', $name);
}

/**
 * 某個料號可以帶入的圖面候選＝該料號的料號附件（使用者要求可自己選要帶哪一個檔案）。
 * 批圖暫存檔一律不列（那不是正式圖面，見 imgedit_visibility）。
 */
function ss_part_draw_candidates(PDO $db, int $partDId): array
{
    if ($partDId <= 0) return [];
    require_once __DIR__ . '/imgedit_visibility.php';
    try {
        $st = $db->prepare("SELECT pa.id, pa.filename, pa.original_name, pa.category_ids, pa.revision,
                                   DATE(pa.uploaded_at) AS uploaded_on, pa.issue_stamp_date
                            FROM part_attachments pa
                            WHERE pa.d_id=? AND pa.deleted_at IS NULL AND " . imgedit_sql_not_draft('pa') . "
                            ORDER BY pa.uploaded_at DESC, pa.id DESC");
        $st->execute([$partDId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }

    $cats = [];
    try {
        foreach ($db->query("SELECT id, category_name FROM quotation_file_categories")->fetchAll(PDO::FETCH_ASSOC) as $c)
            $cats[(int)$c['id']] = (string)$c['category_name'];
    } catch (Throwable $e) {}

    $out = [];
    foreach ($rows as $r) {
        $name = (string)($r['original_name'] ?: $r['filename']);
        if (!ss_is_image($name) && !preg_match('/\.pdf$/i', $name)) continue;
        $tags = [];
        foreach (preg_split('/\s*,\s*/', (string)$r['category_ids']) as $cid) {
            $cid = (int)$cid;
            if ($cid > 0 && isset($cats[$cid])) $tags[] = $cats[$cid];
        }
        /* 發行章日期一定要跟著回去（ai-rules/15 的判準就是它，也是 SOP 表頭「發行日期」的來源）。
           原本 SQL 有撈卻沒有回傳，所以畫面上挑圖面時完全看不出哪一張登錄過發行日。 */
        $isd = (string)($r['issue_stamp_date'] ?? '');
        if (strpos($isd, '0000') === 0) $isd = '';
        $out[] = ['id' => (int)$r['id'], 'name' => $name, 'tags' => $tags,
                  'revision' => (string)($r['revision'] ?? ''),
                  'uploaded_on' => (string)($r['uploaded_on'] ?? ''),
                  'issue_date' => substr($isd, 0, 10),
                  'is_image' => ss_is_image($name) ? 1 : 0];
    }
    return $out;
}

/* ════════════════════════════ 搜尋 ════════════════════════════ */

/** 料號搜尋（綁定用；一律回傳料號主檔 id，同名料號用客戶分辨） */
function ss_search_part(PDO $db, string $kw, int $limit = 30): array
{
    $kw = trim($kw);
    if ($kw === '') return [];
    $st = $db->prepare("SELECT d.d_id, d.D_Setting_Id, d.Customer_Id, c.customer
                        FROM d_setting d LEFT JOIN customer_list c ON c.customer_id=d.Customer_Id
                        WHERE d.D_Setting_Id LIKE ? ORDER BY d.D_Setting_Id, d.d_id LIMIT $limit");
    $st->execute(['%' . $kw . '%']);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * 機台搜尋（機器編號 asset_no／現場編號 field_no／名稱都搜得到）。
 * $asof＝表單日期，有給時「那一天還沒停用」的也列出來（補舊資料用，使用者 2026-09-23）。
 */
function ss_search_machine(PDO $db, string $kw, int $limit = 30, string $asof = ''): array
{
    $kw = trim($kw);
    $p  = [];
    $w  = [ss_machine_active_cond($asof, $p, 'm')];   // state='1' 才是停用（見 kpi_main 的機台資產設定）
    if ($kw !== '') {
        $w[] = "(m.asset_no LIKE ? OR m.field_no LIKE ? OR m.machine LIKE ? OR m.machine_model LIKE ?)";
        for ($i = 0; $i < 4; $i++) $p[] = '%' . $kw . '%';
    }
    /* 一併帶回「這台機器屬於哪一個製程」給畫面分組用（使用者 2026-09-22：挑使用設備要依製程分類）。
       **機台的製程掛在 machine_list.machine_type_id，對到的是 process_type 表**
       （不是那張早就沒在用的 machine_type，記憶 machine_asset_process_type）。 */
    $st = $db->prepare("SELECT m.machine_id, m.machine, m.field_no, m.asset_no, m.machine_model,
                               m.manufacturer, m.spec, m.machine_type_id, m.state, m.disabled_date,
                               pt.process_type AS proc_type_name,
                               COALESCE(pt.sort_order, 9999) AS proc_sort
                        FROM machine_list m
                        LEFT JOIN process_type pt ON pt.process_type_id = m.machine_type_id
                        WHERE " . implode(' AND ', $w) . "
                        ORDER BY (m.state='1'), proc_sort, pt.process_type, m.asset_no, m.field_no LIMIT $limit");
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$r) {
        $r['off']      = ((string)($r['state'] ?? '') === '1') ? 1 : 0;
        $r['off_date'] = (string)($r['disabled_date'] ?? '');
    }
    return $rows;
}

/* ══════════════════════════════════════════════════════════════════════════
 *  以下是 2026-09-21（二次）使用者交辦那一批
 *  ──────────────────────────────────────────────────────────────────────
 *  ① 製程（＝紙本上的「工程名稱」，同一件事所以只留一欄，唯一來源是 process_no 主檔）
 *  ② 機台：設備操作說明書綁「型號」，底下一對多掛機器編號（同型號好幾台共用一份 SOP）
 *  ③ 客戶：綁料號時一律由料號主檔帶出來，不給手打（通用型才可自己挑）
 *  ④ 重複判定：版面＋綁定對象＋製程（使用者拍板）
 *  ⑤ 檢驗項目的預設值：標準項目＋製程專屬項目兩層
 *  ⑥ 擔當者存部門 id，顯示文字可由管理員改（現場講「包裝」，組織上卻沒有包裝這個部門）
 * ══════════════════════════════════════════════════════════════════════════ */

/* ────────────────────────────── 製程 ────────────────────────────── */

/** 製程一筆（回 null＝這個製程編號不存在，綁定時一律擋下） */
function ss_proc_row(PDO $db, int $no): ?array
{
    if ($no <= 0) return null;
    try {
        $st = $db->prepare("SELECT p.ProcessNo AS process_no, p.ProcessName AS process_name, t.process_type
                            FROM process_no p
                            LEFT JOIN process_type t ON t.process_type_id = p.process_type_id
                            WHERE p.ProcessNo=?");
        $st->execute([$no]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

/**
 * 製程模糊搜尋（編號與名稱都搜得到）。製程有 209 筆，不可以用一個攤開的下拉讓人用眼睛找
 * （CLAUDE.md 的長清單下拉鐵則）。
 */
function ss_search_process(PDO $db, string $kw, int $limit = 40): array
{
    $kw = trim($kw);
    $w = []; $p = [];
    if ($kw !== '') {
        $w[] = "(p.ProcessName LIKE ? OR p.ProcessNo LIKE ? OR t.process_type LIKE ?)";
        for ($i = 0; $i < 3; $i++) $p[] = '%' . $kw . '%';
    }
    $sql = "SELECT p.ProcessNo AS process_no, p.ProcessName AS process_name, t.process_type
            FROM process_no p LEFT JOIN process_type t ON t.process_type_id = p.process_type_id"
         . ($w ? " WHERE " . implode(' AND ', $w) : '')
         . " ORDER BY p.ProcessNo LIMIT $limit";
    try {
        $st = $db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/* ────────────────────────────── 客戶 ────────────────────────────── */

/**
 * 綁了料號就由**料號主檔**決定客戶（使用者要求：客戶不給手打）。
 * 同一個料號文字在 d_setting 常常分屬好幾家客戶，所以一定是從 d_id 這一筆去查，
 * 不是拿料號文字去猜（記憶 bom_client_name_cache 同一條）。
 */
function ss_customer_of_part(PDO $db, int $partDId): array
{
    if ($partDId <= 0) return ['id' => '', 'name' => ''];
    try {
        $st = $db->prepare("SELECT d.Customer_Id, c.customer
                            FROM d_setting d
                            LEFT JOIN customer_list c ON c.customer_id = d.Customer_Id
                            WHERE d.d_id=?");
        $st->execute([$partDId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['id' => '', 'name' => ''];
        return ['id' => (string)($r['Customer_Id'] ?? ''), 'name' => (string)($r['customer'] ?? '')];
    } catch (Throwable $e) { return ['id' => '', 'name' => '']; }
}

/** 客戶模糊搜尋（客戶編號與簡稱都搜得到；只有通用型文件用得到） */
function ss_search_customer(PDO $db, string $kw, int $limit = 30): array
{
    $kw = trim($kw);
    $w = []; $p = [];
    if ($kw !== '') {
        $w[] = "(customer LIKE ? OR customer_id LIKE ? OR customer_full LIKE ?)";
        for ($i = 0; $i < 3; $i++) $p[] = '%' . $kw . '%';
    }
    try {
        $sql = "SELECT customer_id, customer, customer_full FROM customer_list"
             . ($w ? " WHERE " . implode(' AND ', $w) : '')
             . " ORDER BY customer_id LIMIT $limit";
        $st = $db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/* ────────────────────────────── 機台 ────────────────────────────── */

/** 在用的機台（state='1' 才是停用，見 kpi_main 的機台資產設定） */
const SS_MACHINE_ACTIVE = "(state IS NULL OR state <> '1')";

/**
 * 「這台機器在**表單日期那一天**還算不算在用」的 SQL 條件（唯一實作）。
 *
 * 使用者 2026-09-23 明講：**停用的機台一樣要可以補資料**——他要補的那份表單日期是 2022，
 * 而 KNe3G（EG-004）是 2025-01-14 才停用的，畫面卻回「找不到這個機台型號（可能已全部停用）」。
 * 停用日期沒填的（實測 8 台停用的有 1 台沒填）一律只當「現在不可用」，
 * 補舊資料時仍然列得出來、只是會標示出來要人自己確認。
 *
 * @param string $asof 空＝只要現在在用的；有給＝現在在用的 ＋ 那一天還沒停用的
 */
function ss_machine_active_cond(string $asof, array &$p, string $a = ''): string
{
    $pre = $a !== '' ? preg_replace('/[^A-Za-z0-9_]/', '', $a) . '.' : '';
    $live = "({$pre}state IS NULL OR {$pre}state <> '1')";
    $asof = trim($asof);
    if ($asof === '') return $live;
    $p[] = $asof;
    return "($live OR ({$pre}disabled_date IS NOT NULL AND ? < {$pre}disabled_date))";
}

/** 機台型號清單（同型號幾台一起回；設備 SOP 綁的就是型號） */
function ss_machine_models(PDO $db, string $kw = '', int $limit = 60, string $asof = ''): array
{
    $kw = trim($kw);
    $p  = [];
    $w  = [ss_machine_active_cond($asof, $p), "machine_model IS NOT NULL", "machine_model <> ''"];
    if ($kw !== '') {
        $w[] = "(machine_model LIKE ? OR machine LIKE ? OR asset_no LIKE ? OR field_no LIKE ?)";
        for ($i = 0; $i < 4; $i++) $p[] = '%' . $kw . '%';
    }
    try {
        $st = $db->prepare("SELECT machine_model, COUNT(*) AS cnt,
                                   MIN(machine) AS machine, MIN(manufacturer) AS manufacturer,
                                   SUM(state='1') AS off_cnt,
                                   GROUP_CONCAT(asset_no ORDER BY asset_no SEPARATOR '、') AS asset_nos
                            FROM machine_list WHERE " . implode(' AND ', $w) . "
                            GROUP BY machine_model ORDER BY machine_model LIMIT $limit");
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/* ── 機台型號可以綁「好幾個」（使用者 2026-09-23：「機台要可以多選型號」）──────────
   `ss_doc.machine_model` 因此變成「一個或多個型號，以『、』串起來」的字串；
   真正的機台清單一直都在 ss_doc_machine（一對多），型號只是給畫面與重複判定用的鍵。
   **串接前一定要排序**，否則同樣兩個型號換個順序就會被當成不同的鍵，重複判定跟著失效。 */
const SS_MODEL_SEP = '、';

/** 把存起來的型號字串拆回陣列 */
function ss_models_split(string $s): array
{
    $out = [];
    foreach (preg_split('/[、,]+/u', trim($s)) ?: [] as $m) {
        $m = trim($m);
        if ($m !== '' && !in_array($m, $out, true)) $out[] = $m;
    }
    return $out;
}

/** 陣列 → 存起來的型號字串（排序後串接，唯一實作） */
function ss_models_join($models): string
{
    if (is_string($models)) {
        $d = json_decode($models, true);
        $models = is_array($d) ? $d : ss_models_split($models);
    }
    $out = [];
    foreach ((array)$models as $m) {
        $m = trim((string)$m);
        if ($m !== '' && !in_array($m, $out, true)) $out[] = $m;
    }
    sort($out, SORT_STRING);
    return implode(SS_MODEL_SEP, $out);
}

/**
 * 某幾個型號的全部機台（使用者拍板：選型號就全部帶進來，再逐台勾掉不要的）。
 * $model 可以是單一型號，也可以是「A、B」這種多型號字串（2026-09-23 起）。
 * $asof＝表單日期：那一天還沒停用的也會回，並標 `off`／`off_date`，
 * 讓畫面明白寫出「這台已經停用，是因為表單日期在停用之前才列出來的」。
 */
function ss_machines_by_model(PDO $db, string $model, string $asof = ''): array
{
    $models = ss_models_split($model);
    if (!$models) return [];
    $p = $models;
    $cond = ss_machine_active_cond($asof, $p);
    $in = implode(',', array_fill(0, count($models), '?'));
    try {
        $st = $db->prepare("SELECT machine_id, machine, field_no, asset_no, machine_model, manufacturer, spec,
                                   machine_type_id, state, disabled_date
                            FROM machine_list
                            WHERE machine_model IN ($in) AND $cond
                            ORDER BY (state='1'), machine_model, asset_no, field_no");
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['off']      = ((string)($r['state'] ?? '') === '1') ? 1 : 0;
            $r['off_date'] = (string)($r['disabled_date'] ?? '');
        }
        return $rows;
    } catch (Throwable $e) { return []; }
}

/** 這份文件掛了哪幾台機器（一對多明細，依機器編號排序） */
function ss_doc_machines(PDO $db, int $docId): array
{
    if ($docId <= 0) return [];
    try {
        $st = $db->prepare("SELECT m.machine_id, m.machine, m.field_no, m.asset_no, m.machine_model,
                                   m.manufacturer, m.spec, m.state
                            FROM ss_doc_machine dm
                            JOIN machine_list m ON m.machine_id = dm.machine_id
                            WHERE dm.doc_id=? ORDER BY m.asset_no, m.field_no");
        $st->execute([$docId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/**
 * 覆寫這份文件掛的機器編號（唯一寫入點）。
 * 不存在的機台一律不寫進去；**已停用的要看表單日期**——補 2022 年的舊 SOP 時，
 * 2025 年才停用的那台當然要掛得上去（使用者 2026-09-23）。
 */
function ss_doc_machines_set(PDO $db, int $docId, array $ids, string $asof = ''): void
{
    $db->prepare("DELETE FROM ss_doc_machine WHERE doc_id=?")->execute([$docId]);
    $seen = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id <= 0 || isset($seen[$id])) continue;
        $seen[$id] = 1;
        $p = [$id];
        $cond = ss_machine_active_cond($asof, $p);
        $st = $db->prepare("SELECT 1 FROM machine_list WHERE machine_id=? AND $cond");
        $st->execute($p);
        if (!$st->fetchColumn()) continue;
        $db->prepare("INSERT IGNORE INTO ss_doc_machine (doc_id, machine_id) VALUES (?,?)")->execute([$docId, $id]);
    }
}

/**
 * 同型號有新機台、這份文件卻還沒掛上去的那幾台。
 * 一定要標出來——不標的話新買的同型號機器永遠不會被納入既有的 SOP，而且完全看不出來。
 */
function ss_doc_machines_missing(PDO $db, array $doc): array
{
    $model = trim((string)($doc['machine_model'] ?? ''));
    if ($model === '') return [];
    $have = [];
    foreach (ss_doc_machines($db, (int)$doc['doc_id']) as $m) $have[(int)$m['machine_id']] = 1;
    $out = [];
    foreach (ss_machines_by_model($db, $model) as $m) if (empty($have[(int)$m['machine_id']])) $out[] = $m;
    return $out;
}

/**
 * 設備操作說明書表頭那四格一律由機台主檔帶出來（使用者要求）。
 * 鐵律4：機器製造商／名稱／型式規格／加工適用範圍在 machine_list 本來就有，
 * 在 ss_ver 再存一份文字，主檔改了這裡不會跟著改而且不報錯。
 */
function ss_machine_meta(PDO $db, array $doc): array
{
    $rows = ss_doc_machines($db, (int)($doc['doc_id'] ?? 0));
    if (!$rows && (int)($doc['machine_id'] ?? 0) > 0) {        // 舊資料：只綁單台
        $one = ss_machine_row($db, (int)$doc['machine_id']);
        if ($one) $rows = [$one];
    }
    $pick = function (string $k) use ($rows) {
        foreach ($rows as $r) { $v = trim((string)($r[$k] ?? '')); if ($v !== '') return $v; }
        return '';
    };
    $assets = [];
    foreach ($rows as $r) {
        $a = trim((string)($r['asset_no'] ?? ''));
        $f = trim((string)($r['field_no'] ?? ''));
        $assets[] = $a !== '' ? ($a . ($f !== '' ? '（' . $f . '）' : '')) : $f;
    }
    return [
        'machines'   => $rows,
        'asset_text' => implode('、', array_filter($assets)),
        'm_maker'    => $pick('manufacturer'),
        'm_name'     => $pick('machine'),
        'm_spec'     => trim((string)($doc['machine_model'] ?? '')) ?: $pick('machine_model'),
        'm_range'    => $pick('spec'),
    ];
}

/* ────────────────────── 文件名稱自動產生 ────────────────────── */

/**
 * 文件名稱自動產生（使用者要求：自動設定、但可手動改）。
 * 規則刻意簡單看得懂；前端只有在「使用者沒有自己打過名稱」時才套用，改過就不再蓋掉。
 */
function ss_auto_title(PDO $db, string $kind, string $scope, array $in): string
{
    $t = ss_auto_title_base($db, $kind, $scope, $in);
    // 型式（有隆齒／無隆齒／上下料…）接在名稱最後面——同一個對象底下好幾份時，
    // 清單上不接型式就會看到好幾列一模一樣的名稱，根本分不出哪一份是哪一份
    $v = trim((string)($in['variant'] ?? ''));
    if ($v !== '' && mb_strpos($t, $v) === false) $t = trim($t . ' ' . $v);
    return $t;
}

function ss_auto_title_base(PDO $db, string $kind, string $scope, array $in): string
{
    $proc = ss_proc_names($db, ss_proc_ids($in['process_nos'] ?? ($in['process_no'] ?? [])));

    if ($scope === 'tool') {
        $t = ss_tool_row($db, (int)($in['tool_id'] ?? 0));
        if (!$t) return '';
        return trim(((string)$t['tool_type'] !== '' ? $t['tool_type'] . ' ' : '') . (string)$t['tool_no']);
    }
    /* 依 **綁定對象**判斷，不是依版面——製造製程說明書與標準檢驗指導書也綁得了機台
       （ss_kind_scopes 四種全開）。原本寫成 $kind==='equip' 時，設備操作說明書改綁料號
       會走進這裡然後回一個空字串，名稱就變成空白。 */
    if ($scope === 'machine') {
        $model = trim((string)($in['machine_model'] ?? ''));
        $name  = '';
        // 多選型號時名稱只取第一台機器的機種名稱，型號則整串接上去（例「展成磨削機床 KNe3G、KX500」）
        foreach (ss_machines_by_model($db, $model) as $m0) { $name = (string)$m0['machine']; break; }
        if ($name === '' && (int)($in['machine_id'] ?? 0) > 0) {
            $one   = ss_machine_row($db, (int)$in['machine_id']);
            $name  = (string)($one['machine'] ?? '');
            $model = $model !== '' ? $model : (string)($one['machine_model'] ?? '');
        }
        $m = trim($name . ($model !== '' ? ' ' . $model : '')) ?: $model;
        // 設備操作說明書不綁製程，名稱就是機台；另兩種版面以製程為主、機台接在後面
        return ($kind === 'equip' || $proc === '') ? $m : trim($proc . ' ' . $m);
    }

    $part = '';
    if ($scope === 'part') {
        $st = $db->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
        $st->execute([(int)($in['part_d_id'] ?? 0)]);
        $part = (string)($st->fetchColumn() ?: '');
    }
    if ($kind === 'sip') {
        return trim(($part !== '' ? $part : '通用') . ($proc !== '' ? ' ' . $proc : ''));
    }
    // process：料號在前、製程在後，與 SIP 同一順序（2026-10-05 使用者回報：同一料號同一製程
    // 的 SOP／SIP 在型態識別文件管制表上順序不一致，要以 SIP 的順序為準統一）
    if ($proc !== '' && $part !== '') return $part . ' ' . $proc;
    return $proc !== '' ? $proc : $part;
}

/* ────────────────────────── 重複判定 ────────────────────────── */

/**
 * 「同一個料號／機台不可以有兩份」。使用者拍板的判定鍵＝**版面＋綁定對象＋製程**：
 * 同一個料號的「粗滾」與「齒研」可以各有一份，同製程就不行。
 * 綁定對象：equip＝機台型號（型號空白的舊資料退回比 machine_id）、part＝料號主檔 d_id、
 * general＝不綁對象（只比製程）。
 *
 * @return array 撞到的文件（空陣列＝沒撞到）
 */
function ss_dup_find(PDO $db, string $kind, string $scope, array $in, int $exceptDocId = 0): array
{
    foreach (ss_dup_scan($db, $kind, $scope, $in, $exceptDocId) as $r) if (!empty($r['is_dup'])) $out[] = $r;
    return $out ?? [];
}

/**
 * 同一組「對象」底下的全部文件（撞到的與沒撞到的都回，`is_dup` 標出真正算重複的那幾份）。
 *
 * **判定鍵＝料號（或機台型號／量具）＋製程＋機台明細＋客戶＋型式，五個全部相同才算重複**
 * ——使用者 2026-09-23 原話：「不可重複建立 SOP SIP 的是特定料號＋特定製程＋設定機台
 * 都完全相同者的相同 SIP 或相同 SOP 不可重複」，
 * 並補充「SIP SOP 要可以設定為特定客戶，又可以分最多三種型式（例如有隆齒、無隆齒…）」。
 *
 * 原本只比「對象＋製程」，所以同一台 KAPP 上的「心軸偏擺確認」與「上下料」被判成同一份，
 * 第二份永遠建不起來（畫面只回「已經有一份同樣的文件了」，看不出是哪裡一樣）。
 *
 * 機台明細（ss_doc_machine）刻意在 PHP 端比，而不是寫成一句 SQL：
 * 要比的是「集合完全相同」，用 JOIN 只比得出「有沒有交集」，
 * 同一個料號掛 3 台與掛 1 台會被判成重複。
 *
 * `sibling` ＝ 對象與製程相同、但客戶或型式不同的既有文件；畫面要列出來讓人確認
 * （不列的話使用者會以為系統沒在管重複）。型式上限也由這份清單算出來。
 */
function ss_dup_scan(PDO $db, string $kind, string $scope, array $in, int $exceptDocId = 0): array
{
    $w = ["d.is_deleted=0", "d.kind=?"];
    $p = [$kind];

    if ($scope === 'tool') {
        $tid = (int)($in['tool_id'] ?? 0);
        if ($tid <= 0) return [];
        $w[] = "d.tool_id=?"; $p[] = $tid;
    } elseif ($scope === 'machine') {
        $model = trim((string)($in['machine_model'] ?? ''));
        if ($model !== '')                             { $w[] = "d.machine_model=?"; $p[] = $model; }
        elseif ((int)($in['machine_id'] ?? 0) > 0)     { $w[] = "d.machine_id=?";    $p[] = (int)$in['machine_id']; }
        else return [];
    } elseif ($scope === 'part') {
        $pid = (int)($in['part_d_id'] ?? 0);
        if ($pid <= 0) return [];
        $w[] = "d.part_d_id=?"; $p[] = $pid;
    } else {
        $w[] = "d.scope='general'";
    }

    // 多製程：有任何一個製程重疊就算同一組（同一對象的同一道製程不該有兩份文件講它）
    $pnos = ss_proc_ids($in['process_nos'] ?? ($in['process_no'] ?? []));
    if ($pnos) $w[] = ss_proc_match_sql($db, 'd.doc_id', $pnos);
    else       $w[] = "(d.process_no IS NULL OR d.process_no=0)";

    if ($exceptDocId > 0) { $w[] = "d.doc_id<>?"; $p[] = $exceptDocId; }

    try {
        $st = $db->prepare("SELECT d.doc_id, d.title, d.kind, d.scope, d.part_no_text, d.machine_model,
                                   d.proc_name, d.customer_id, d.customer_name, d.variant,
                                   d.created_by_name, d.created_at,
                                   v.ver_id, v.ver_no, v.form_date, v.status
                            FROM ss_doc d
                            LEFT JOIN ss_ver v ON v.ver_id = COALESCE(d.cur_ver_id,
                                    (SELECT MAX(ver_id) FROM ss_ver x WHERE x.doc_id=d.doc_id))
                            WHERE " . implode(' AND ', $w) . "
                            ORDER BY d.doc_id");
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }

    $myM   = ss_machine_key($in['machine_ids'] ?? []);
    $myCus = trim((string)($in['customer_id'] ?? ''));
    $myVar = ss_variant_norm((string)($in['variant'] ?? ''));

    foreach ($rows as &$r) {
        $r['status_label'] = ss_statuses()[$r['status']] ?? (string)$r['status'];
        $r['variant']      = (string)($r['variant'] ?? '');
        $theirM = ss_machine_key(array_column(ss_doc_machines($db, (int)$r['doc_id']), 'machine_id'));
        $sameM  = ($theirM === $myM);
        $sameC  = (trim((string)($r['customer_id'] ?? '')) === $myCus);
        $sameV  = (ss_variant_norm($r['variant']) === $myVar);
        $r['same_machines'] = $sameM ? 1 : 0;
        $r['same_customer'] = $sameC ? 1 : 0;
        $r['same_variant']  = $sameV ? 1 : 0;
        $r['is_dup']        = ($sameM && $sameC && $sameV) ? 1 : 0;
        // 哪裡不一樣——畫面要講得出來，不然使用者只看到「有一份一樣的」卻找不到差在哪
        $why = [];
        if (!$sameM) $why[] = '機台不同';
        if (!$sameC) $why[] = '客戶不同';
        if (!$sameV) $why[] = '型式不同';
        $r['diff_why'] = implode('、', $why);
    }
    return $rows;
}

/** 機台集合的比較鍵（排序後串起來；空集合也是一種值，不可以當成「不比」） */
function ss_machine_key($ids): string
{
    if (is_string($ids)) { $d = json_decode($ids, true); $ids = is_array($d) ? $d : []; }
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
    sort($ids);
    return implode(',', $ids);
}

/** 型式的正規化（前後空白與全形空白一律吃掉；空字串＝沒分型式，本身也是一種型式） */
function ss_variant_norm(string $v): string
{
    return trim(preg_replace('/[\s\x{3000}]+/u', '', $v) ?? '');
}

/** 型式上限沒設定過時的預設值（使用者 2026-09-23 一開始指定 3，之後要求改成管理員可設定） */
const SS_VARIANT_MAX_DEFAULT = 3;

/**
 * 同一個對象＋製程＋機台＋客戶底下最多幾種型式。
 * **不可以寫死**（使用者 2026-09-23：「型式最多?種的種類上限要改成讓管理員可以設定」）——
 * 現場哪天多出第四種型式，寫死的話就變成「系統擋著不給建」而且只能改程式。
 * 1~20 之間；設定成 0 或超出範圍一律退回預設值。
 */
function ss_variant_max(PDO $db): int
{
    $v = (int)ss_setting_get($db, 'variant_max', 0);
    return ($v >= 1 && $v <= 20) ? $v : SS_VARIANT_MAX_DEFAULT;
}

/* ────────────────── 擔當者部門（顯示文字可改） ────────────────── */

/**
 * 擔當者只能挑部門（使用者要求），但現場講的是「品管／生產／包裝」——
 * 組織上根本沒有「包裝」這個部門，所以顯示文字要能由管理員逐部門改寫。
 * 設定：owner_depts = [{dept_id, label, on}]；沒設定過就退回「課級以下全部部門，顯示部門原名」。
 * 部門名稱一律即時查，**不存第二份**（部門改名時這裡會跟著改）。
 */
function ss_owner_depts(PDO $db): array
{
    $cfg = ss_setting_get($db, 'owner_depts', null);
    $all = [];
    try {
        $st = $db->query("SELECT id, name, level FROM department ORDER BY level, sort_order, id");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $all[(int)$r['id']] = $r;
    } catch (Throwable $e) { return []; }

    if (!is_array($cfg) || !$cfg) {
        $out = [];
        foreach ($all as $id => $r) {
            if ((int)$r['level'] < 3) continue;          // 董事長室／總經理室不會是擔當者
            $out[] = ['dept_id' => $id, 'name' => (string)$r['name'], 'label' => (string)$r['name'], 'on' => 1];
        }
        return $out;
    }
    $out = [];
    foreach ($cfg as $c) {
        $id = (int)($c['dept_id'] ?? 0);
        if ($id <= 0 || empty($all[$id])) continue;      // 部門被刪掉了就自動不列
        $lab = trim((string)($c['label'] ?? ''));
        $out[] = ['dept_id' => $id, 'name' => (string)$all[$id]['name'],
                  'label'   => $lab !== '' ? $lab : (string)$all[$id]['name'],
                  'on'      => empty($c['on']) ? 0 : 1];
    }
    return $out;
}

/** 部門 id → 要印出來的擔當者文字（唯一實作，畫面與列印共用） */
function ss_owner_label(PDO $db, int $deptId, string $fallback = ''): string
{
    if ($deptId <= 0) return $fallback;
    foreach (ss_owner_depts($db) as $d) if ((int)$d['dept_id'] === $deptId) return (string)$d['label'];
    return $fallback;
}

/* ─────────────────── 檢驗方法與檢具（量具主檔） ─────────────────── */

/** 量具類型（唯一主檔＝qc_tool_list，本模組絕不自己再存一份類型名稱） */
function ss_tool_types(PDO $db): array
{
    try {
        $st = $db->query("SELECT QC_Tool_List_id AS id, QC_Tool AS name, has_tool_no
                          FROM qc_tool_list ORDER BY sort_order, QC_Tool_List_id");
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/**
 * 某個量具類型底下的編號（唯一實作已收斂到 qc_tool_display_lib）。
 *
 * 兩件事一定要記住：
 * ① **state 1＝停用、0/NULL＝在用**。本函式原本寫成 `(state IS NULL OR state<>0)`，
 *    把在用的整批當成停用——QC-001／QC-002 一支都挑不到，停用的 QC-003 反而列出來，
 *    而且完全不報錯。判定一律交給 qc_tool_pick_rows()。
 * ② **停用的量具要列得出來**（使用者 2026-09-23：「停用的機台一樣要可以補資料，
 *    表單日期是 2022，那時候根本還沒停用」）。給 $asof＝這份文件的表單日期，
 *    停用日期晚於表單日期的照樣可挑（usable=1），其餘標成停用且不可挑。
 */
function ss_tools_by_type(PDO $db, int $typeId, string $asof = ''): array
{
    if ($typeId <= 0) return [];
    $rows = qc_tool_pick_rows($db, ['type_id' => $typeId, 'asof' => $asof, 'with_off' => 1]);
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['id' => $r['tool_id'], 'tool_no' => $r['tool_no'], 'label' => $r['label'],
                  'spec_desc' => $r['spec_desc'], 'machine' => $r['machine'],
                  'disabled' => $r['disabled'], 'disabled_date' => $r['disabled_date'],
                  'usable' => $r['usable']];
    }
    return $out;
}

/**
 * 檢驗方法的可選清單（使用者要求：可以指定其中幾個量具類型混合，再加上自建的項目）。
 * 量具類型的名稱一律即時取自 qc_tool_list，這裡只存「挑了哪幾個 id」——
 * 存名稱的話類型改名之後這裡會繼續顯示舊名而且不報錯（鐵律4）。
 */
function ss_method_options(PDO $db): array
{
    $ids   = ss_setting_get($db, 'method_tool_types', null);
    $extra = ss_setting_get($db, 'method_extra', []);
    $extra = is_array($extra) ? $extra : [];

    $types = [];
    foreach (ss_tool_types($db) as $t) $types[(int)$t['id']] = $t;

    // 從來沒設定過就先列出全部量具類型（值域一律取自 qc_tool_list，不在這裡自己發明一份清單）；
    // 管理員在設定頁勾掉不要的之後才會存成明確的清單，那時存的是空陣列也會被尊重。
    if (!is_array($ids)) $ids = array_keys($types);
    else $ids = array_map('intval', $ids);

    $list = [];
    foreach ($ids as $id) {
        if (empty($types[$id])) continue;               // 類型被刪掉就自動不列
        $list[] = ['text' => (string)$types[$id]['name'], 'tool_type_id' => $id,
                   'has_tool_no' => (int)$types[$id]['has_tool_no']];
    }
    foreach ($extra as $e) {
        $e = trim((string)$e);
        if ($e === '') continue;
        $list[] = ['text' => $e, 'tool_type_id' => 0, 'has_tool_no' => 0];
    }
    $clean = [];
    foreach ($extra as $e) { $e = trim((string)$e); if ($e !== '') $clean[] = $e; }
    return ['tool_type_ids' => $ids, 'extra' => $clean, 'list' => $list];
}

/* ═══════════ 軟體步驟：未填自動帶「NA」的步驟 ═══════════
   使用者 2026-10-01：「軟體步驟 的 齒型/導程修整 未填自動帶入 NA」。
   紙本上這一段沒有要調整時就是寫 NA（不是留白），留白會讓現場不知道是「不用做」還是「忘了填」。
   **只有這幾個步驟適用**，其餘步驟留白就是留白（別一律填 NA，那會把「還沒填」蓋掉）。 */
function ss_na_steps(): array
{
    return ['齒型/導程修整', '齒型／導程修整', '齒型/導程修正'];
}
function ss_is_na_step(string $name): bool
{
    $n = trim($name);
    foreach (ss_na_steps() as $t) if ($n === $t) return true;
    // 寫法不一（全半形斜線、修整/修正）一律歸戶
    $x = str_replace(['／', ' '], ['/', ''], $n);
    return $x === '齒型/導程修整' || $x === '齒型/導程修正';
}
/**
 * 這些機種的範本在「要填 NA 的步驟」裡定義了哪些參數名稱。
 * **NA 只補範本帶進來的那幾格**——實測有文件把匯入 Excel 時的註記（「±一個模數」）
 * 存成了參數名稱，那種格子補 NA 會印成「±一個模數 NA」，意思整個跑掉。
 */
function ss_na_keys(PDO $db, array $models): array
{
    $keys = [];
    foreach ($models as $m) {
        foreach (ss_msop_tpl_rows($db, trim((string)$m), 'soft') as $t) {
            if (!ss_is_na_step((string)$t['step_name'])) continue;
            foreach (($t['kv'] ?? []) as $row) foreach ($row as $p) {
                $k = trim((string)($p['k'] ?? ''));
                if ($k !== '' && !in_array($k, $keys, true)) $keys[] = $k;
            }
        }
    }
    return $keys;
}

/**
 * 把該步驟參數格裡「有名稱卻沒有值」的格子填成 NA（已經有值的一律不動）。
 * @param array $onlyKeys 只處理這幾個參數名稱（空陣列＝全部，僅供工具程式用）
 */
function ss_kv_fill_na(array $kv, array $onlyKeys = []): array
{
    foreach ($kv as $ri => $row) {
        foreach ($row as $ci => $p) {
            $kk = trim((string)($p['k'] ?? ''));
            if ($kk === '') continue;
            if ($onlyKeys && !in_array($kk, $onlyKeys, true)) continue;
            if (!empty($p['st'])) continue;                      // 跨齒厚那種格子不填 NA
            if (!empty($p['slots'])) {                           // 有填空樣板：每一格空的都填 NA
                $any = false;
                foreach ($p['slots'] as $i => $sv) {
                    if (trim((string)$sv) === '') { $kv[$ri][$ci]['slots'][$i] = 'NA'; }
                    else $any = true;
                }
                if (!$any) { /* 整組都空 → 已全部填成 NA */ }
                continue;
            }
            if (trim((string)($p['v'] ?? '')) === '') $kv[$ri][$ci]['v'] = 'NA';
        }
    }
    return $kv;
}

/* ═══════════ 砂輪／修砂／研磨參數：數值的候選選單 ═══════════
   使用者 2026-10-01：「砂輪參數要自動把此機台設定過的都存成選單，管理員可以手動增加、
   也可以設定自動收集到的哪一項不顯示，亦可設定固定提供選擇的項目；修砂參數與研磨參數一樣」。

   **選項一律即時從既有文件算出來，不另外存一份清單**（存一份就會跟實際文件對不起來＝鐵律4）；
   資料庫裡只存管理員的「加這幾個」與「這幾個不要出現」。
   機台預設值是另一件事——那是「機種範本」（設定→機種範本）裡填的值，建立文件時自動帶入。 */

/** 哪幾個步驟的數值要給選單（紙本上就這三段是反覆沿用同幾組參數的） */
function ss_kv_opt_steps(): array
{
    return ['砂輪參數', '修砂參數', '研磨參數'];
}
function ss_is_kv_opt_step(string $name): bool
{
    return in_array(trim($name), ss_kv_opt_steps(), true);
}

/** 管理員設定：['機種']['步驟']['參數名稱'] => ['hide'=>[...], 'add'=>[...]] */
function ss_kv_opt_cfg(PDO $db): array
{
    $v = ss_setting_get($db, 'kv_opt_cfg', []);
    return is_array($v) ? $v : [];
}
function ss_kv_opt_cfg_save(PDO $db, array $cfg): void
{
    $out = [];
    foreach ($cfg as $model => $steps) {
        $model = trim((string)$model);
        if ($model === '' || !is_array($steps)) continue;
        foreach ($steps as $st => $keys) {
            $st = trim((string)$st);
            if (!ss_is_kv_opt_step($st) || !is_array($keys)) continue;
            foreach ($keys as $k => $one) {
                $k = trim((string)$k);
                if ($k === '' || !is_array($one)) continue;
                $hide = []; $add = [];
                foreach ((array)($one['hide'] ?? []) as $x) {
                    $x = trim((string)$x);
                    if ($x !== '' && !in_array($x, $hide, true)) $hide[] = mb_substr($x, 0, 80);
                }
                foreach ((array)($one['add'] ?? []) as $x) {
                    $x = trim((string)$x);
                    if ($x !== '' && !in_array($x, $add, true)) $add[] = mb_substr($x, 0, 80);
                }
                if (!$hide && !$add) continue;
                $out[$model][$st][$k] = ['hide' => $hide, 'add' => $add];
            }
        }
    }
    ss_setting_set($db, 'kv_opt_cfg', $out);
}

/**
 * 自動收集：同機種既有文件（含已核准版）在這三個步驟裡真的填過的值。
 * 回 ['步驟']['參數名稱'] => [值 => 用過幾次]，次數多的排前面。
 */
function ss_kv_opt_auto(PDO $db, array $models): array
{
    $models = array_values(array_unique(array_filter(array_map(fn($m) => trim((string)$m), $models))));
    if (!$models) return [];
    $in = implode(',', array_fill(0, count($models), '?'));
    $sql = "SELECT s.step_name, s.kv_json
              FROM ss_step s
              JOIN ss_ver v ON v.ver_id = s.ver_id
              JOIN ss_doc d ON d.doc_id = v.doc_id
             WHERE d.layout='gsop' AND d.is_deleted=0 AND s.sect='soft'
               AND d.machine_model IN ($in)";
    $st = $db->prepare($sql);
    $st->execute($models);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $name = (string)$r['step_name'];
        if (!ss_is_kv_opt_step($name)) continue;
        foreach (ss_kv_decode($r['kv_json'] ?? '') as $row) {
            foreach ($row as $p) {
                $k = trim((string)($p['k'] ?? ''));
                if ($k === '') continue;
                // 有填空樣板時要把固定文字與空格組回完整的值（畫面上看到的就是那一串）
                $v = (!empty($p['p']) && !empty($p['slots']))
                   ? trim(ss_slot_compose((string)$p['p'], (array)$p['slots']))
                   : trim((string)($p['v'] ?? ''));
                if ($v === '' || $v === 'NA') continue;
                $out[$name][$k][$v] = ($out[$name][$k][$v] ?? 0) + 1;
            }
        }
    }
    foreach ($out as $stn => $keys) foreach ($keys as $k => $vs) { arsort($vs); $out[$stn][$k] = $vs; }
    return $out;
}

/**
 * 畫面上要給的候選清單＝管理員固定提供的 ＋（自動收集 − 管理員隱藏的）。
 * @return array ['步驟']['參數名稱'] => [值, …]
 */
function ss_kv_options(PDO $db, array $models): array
{
    $auto = ss_kv_opt_auto($db, $models);
    $cfg  = ss_kv_opt_cfg($db);
    $out  = [];
    // 管理員固定提供的要出現在最前面（那是他希望大家優先選的）
    foreach ($models as $m) {
        $m = trim((string)$m);
        foreach (($cfg[$m] ?? []) as $stn => $keys) {
            foreach ($keys as $k => $one) {
                foreach ((array)($one['add'] ?? []) as $v) {
                    if (!in_array($v, $out[$stn][$k] ?? [], true)) $out[$stn][$k][] = $v;
                }
            }
        }
    }
    foreach ($auto as $stn => $keys) {
        foreach ($keys as $k => $vs) {
            $hide = [];
            foreach ($models as $m) {
                $h = $cfg[trim((string)$m)][$stn][$k]['hide'] ?? [];
                foreach ((array)$h as $x) $hide[$x] = 1;
            }
            foreach (array_keys($vs) as $v) {
                if (isset($hide[$v])) continue;
                if (!in_array($v, $out[$stn][$k] ?? [], true)) $out[$stn][$k][] = $v;
            }
        }
    }
    return $out;
}

/* ═══════════ 跨齒厚／跨銷徑：預設檢驗方法 ＋ 依量測值自動對應量具 ═══════════
   使用者 2026-10-01：「檢驗方式可以提供管理員設定，選定跨齒厚自動顯示哪個、
   選定跨銷自動顯示哪個嗎? 一樣要可以人工修改。這個量具編號也要可以自動對應出來，
   因為量具都有設定規格——像 A-002-Q (25-50mm) 就是量測 25~50 之間」。 */

/**
 * 跨齒厚（w）／跨銷徑（p）各自預設用哪一種檢驗方法。
 * **存的是量具類型 id 不是名稱**（類型改名這裡要跟著改，存名稱會繼續顯示舊名而且不報錯＝鐵律4）；
 * 自建的文字項目才存文字。沒設定過就兩邊都留白（不猜，猜錯會讓每一份文件都填錯方法）。
 *
 * @return array ['w'=>['tt'=>int,'text'=>string], 'p'=>[...]]  text 已解析成目前的名稱
 */
function ss_span_methods(PDO $db): array
{
    $raw = ss_setting_get($db, 'span_methods', []);
    $raw = is_array($raw) ? $raw : [];
    $types = [];
    foreach (ss_tool_types($db) as $t) $types[(int)$t['id']] = (string)$t['name'];
    $out = [];
    foreach (['w', 'p'] as $k) {
        $r  = is_array($raw[$k] ?? null) ? $raw[$k] : [];
        $tt = (int)($r['tt'] ?? 0);
        $tx = trim((string)($r['text'] ?? ''));
        if ($tt > 0) $tx = $types[$tt] ?? '';      // 類型被刪掉就自動失效（不留一個對不到的名字）
        if ($tt > 0 && $tx === '') $tt = 0;
        $out[$k] = ['tt' => $tt, 'text' => $tx];
    }
    return $out;
}

/**
 * 從量具的編號／規格文字抓出「量測範圍」。
 * 現場兩種寫法都有：範圍寫在編號裡（`A-002-Q (25-50mm)`）或寫在規格欄（`0-600mm`）。
 *
 * **一定要有 mm 這個單位才算數**——不要求單位的話，`M-001~041-Q`（圓棒的編號區間）
 * 與 `G-001-Q~G-101-Q (1-100)`（塊規的件號）會被當成量測範圍，自動對應就會挑到完全不相干的東西。
 *
 * @return array|null [下限, 上限]；抓不到回 null（**不可以回 [0,0] 當成「什麼都量得到」**）
 */
function ss_tool_range(array $t): ?array
{
    foreach ([(string)($t['spec_desc'] ?? ''), (string)($t['tool_no'] ?? ''), (string)($t['label'] ?? '')] as $src) {
        if ($src === '') continue;
        // 定界字元**不可以用 ~**——樣式裡本來就有 ~（記憶 preg_slash_delimiter_trap 同一種坑）
        if (preg_match('/(\d+(?:\.\d+)?)\s*[-~～至]\s*(\d+(?:\.\d+)?)\s*mm/iu', $src, $m)) {
            $a = (float)$m[1]; $b = (float)$m[2];
            if ($b < $a) [$a, $b] = [$b, $a];
            return [$a, $b];
        }
    }
    return null;
}

/**
 * 依量測值挑量具：量測範圍涵蓋這個值的就是候選，**範圍最小的那一支優先**
 * （量程愈小解析度愈好，現場本來就是這樣挑的）。
 *
 * @param float|null $v 量測值（公釐）；null＝不比範圍，只回清單
 * @return array ['rows'=>[...每一支都帶 lo/hi/fit...], 'best'=>?array]
 */
function ss_tool_match(PDO $db, int $typeId, ?float $v, string $asof = ''): array
{
    $rows = ss_tools_by_type($db, $typeId, $asof);
    $out = []; $best = null;
    foreach ($rows as $r) {
        $rg = ss_tool_range($r);
        $r['lo'] = $rg[0] ?? null;
        $r['hi'] = $rg[1] ?? null;
        // 量不到的（停用）一律不自動挑，但仍回給前端顯示
        $r['fit'] = ($v !== null && $rg && (int)$r['usable'] === 1 && $v >= $rg[0] && $v <= $rg[1]) ? 1 : 0;
        $out[] = $r;
        if ($r['fit'] === 1) {
            $w = $rg[1] - $rg[0];
            if ($best === null || $w < ($best['hi'] - $best['lo'])) $best = $r;
        }
    }
    return ['rows' => $out, 'best' => $best];
}

/* ═══════════ 檢驗頻率選項／注意事項預設值／型式選項（管理員可維護） ═══════════ */

/**
 * 檢驗頻率的下拉選項（使用者 2026-09-23：「檢驗頻率要有下拉選單」）。
 * 從來沒設定過就給一組現場真的在用的預設值；管理員改過之後一律以設定為準。
 * **仍然可以自行輸入**——現場一定有「每 4 hr」這種還沒登記的寫法，
 * 只給固定選項會變成填不下去（畫面上的「其他…」就是這個用途）。
 */
function ss_freq_options(PDO $db): array
{
    $v = ss_setting_get($db, 'freq_options', null);
    if (is_array($v)) {
        $out = [];
        foreach ($v as $s) { $s = trim((string)$s); if ($s !== '' && !in_array($s, $out, true)) $out[] = $s; }
        return $out;
    }
    return ['每顆', '每批', '首件', '每 1 hr', '每 2 hr', '每 4 hr', '1 pc / 1 hr', '抽驗', '全檢', '每箱'];
}

/**
 * 「注意事項」的可儲存範本（使用者 2026-09-23：
 * 「注意事項要可以設定儲存值（要可以綁定客戶或不綁），方便可以點開帶入，
 *   有綁定此客戶之預設值時請自動帶入」）。
 * 一筆＝['name'=>標題, 'body'=>內容, 'customer_id'=>客戶編號或空字串]。
 * **客戶編號是 char(11) 文字不是整數**（C2005、T2001…），一律當字串比，不可 intval。
 *
 * @param string $customerId 有給時只回「綁這家客戶的 ＋ 沒綁客戶的通用範本」，綁定的排前面
 */
function ss_notice_tpls(PDO $db, string $customerId = ''): array
{
    $v = ss_setting_get($db, 'notice_tpls', []);
    if (!is_array($v)) $v = [];
    $cid = trim($customerId);
    $mine = []; $common = [];
    foreach ($v as $r) {
        $row = ['name' => trim((string)($r['name'] ?? '')),
                'body' => (string)($r['body'] ?? ''),
                'customer_id' => trim((string)($r['customer_id'] ?? '')),
                'customer_name' => trim((string)($r['customer_name'] ?? ''))];
        if ($row['name'] === '' && trim($row['body']) === '') continue;
        if ($row['customer_id'] === '')                       { $common[] = $row; continue; }
        if ($cid !== '' && $row['customer_id'] === $cid)      { $mine[] = $row; continue; }
        if ($cid === '')                                      { $common[] = $row; }   // 設定頁要看得到全部
    }
    foreach ($mine as &$m) $m['for_customer'] = 1;
    foreach ($common as &$c) $c['for_customer'] = 0;
    return array_merge($mine, $common);
}

/** 這家客戶有沒有專屬的注意事項範本（有就在建立文件時自動帶入第一筆） */
function ss_notice_auto(PDO $db, string $customerId): string
{
    if (trim($customerId) === '') return '';
    foreach (ss_notice_tpls($db, $customerId) as $t) {
        if (!empty($t['for_customer'])) return (string)$t['body'];
    }
    return '';
}

/** 型式的建議選項（有隆齒／無隆齒…；只是建議，仍可自行輸入） */
function ss_variant_options(PDO $db): array
{
    $v = ss_setting_get($db, 'variant_options', null);
    if (is_array($v)) {
        $out = [];
        foreach ($v as $s) { $s = trim((string)$s); if ($s !== '' && !in_array($s, $out, true)) $out[] = $s; }
        return $out;
    }
    return ['有隆齒', '無隆齒', '上下料', '架機', '偏擺確認'];
}

/* ═══════════════════ 可填空樣板（{} 變數）唯一實作 ═══════════════════
 * 使用者 2026-09-23：「檢驗項目預設值的管理重點跟品質特性不可修改內容，
 * 除非有設定可填空——品質特性要增加設定是否可填空在特定位置，可以使用變數之類的方式，
 * 變數要可以固定帶前綴或後綴。」
 *
 * 寫法刻意選最好懂的一種：**在文字裡用 {} 圈出「要現場填」的位置**，
 * 大括號外面的字就是固定的前綴／後綴。
 *   跨珠Ø{}        → 固定「跨珠Ø」＋一個空格讓人填 7.3152
 *   {}±0.05        → 先填數字，後面固定「±0.05」
 *   硬度 {HRC} 以上 → 大括號裡可以寫提示字，畫面上當 placeholder（**不會印出來**）
 *
 * 三件事一定要記住：
 * ① 文件上存的是**填完之後的完整字串**（ctrl_point／q_char），列印與其他模組一行都不必改。
 * ② 樣板另外存在 ctrl_pat／q_pat，畫面才畫得出「固定文字＋輸入格」。
 * ③ **鎖住的那幾列，後端一律拿樣板重新組一次字**（ss_items_replace），
 *    不採信前端送來的完整字串——只擋前端等於沒擋（鐵律8）。
 */

/** 樣板拆成 [固定文字, 空格, 固定文字, …]。回 ['parts'=>[], 'hints'=>[], 'n'=>空格數] */
function ss_slot_parse(string $pat): array
{
    $parts = []; $hints = [];
    $buf = ''; $len = mb_strlen($pat);
    for ($i = 0; $i < $len; $i++) {
        $ch = mb_substr($pat, $i, 1);
        if ($ch === '{') {
            $end = mb_strpos($pat, '}', $i);
            if ($end === false) { $buf .= $ch; continue; }       // 沒收尾的 { 當一般文字
            $parts[] = $buf; $buf = '';
            $hints[] = trim(mb_substr($pat, $i + 1, $end - $i - 1));
            $i = $end;
        } else { $buf .= $ch; }
    }
    $parts[] = $buf;
    return ['parts' => $parts, 'hints' => $hints, 'n' => count($hints)];
}

/** 這段文字有沒有可填空 */
function ss_slot_has(string $pat): bool { return mb_strpos($pat, '{') !== false && mb_strpos($pat, '}') !== false; }

/** 樣板＋填進去的值 → 完整字串（值不足時補空字串） */
function ss_slot_compose(string $pat, array $vals): string
{
    $p = ss_slot_parse($pat);
    $out = '';
    foreach ($p['parts'] as $i => $txt) {
        $out .= $txt;
        if ($i < $p['n']) $out .= trim((string)($vals[$i] ?? ''));
    }
    return trim($out);
}

/**
 * 反過來把「已經填好的完整字串」拆回各個空格的值（重新打開文件時要把值放回輸入格）。
 * 固定文字對不起來時回 null，呼叫端就當成自由文字處理（不可以硬拆，會把使用者的字切爛）。
 */
function ss_slot_extract(string $pat, string $full): ?array
{
    $p = ss_slot_parse($pat);
    if ($p['n'] === 0) return [];
    $vals = []; $pos = 0;
    $head = $p['parts'][0];
    if ($head !== '' && mb_strpos($full, $head) !== 0) return null;
    $pos = mb_strlen($head);
    for ($i = 0; $i < $p['n']; $i++) {
        $next = $p['parts'][$i + 1] ?? '';
        if ($next === '') { $vals[] = mb_substr($full, $pos); $pos = mb_strlen($full); continue; }
        $at = mb_strpos($full, $next, $pos);
        if ($at === false) return null;
        $vals[] = mb_substr($full, $pos, $at - $pos);
        $pos = $at + mb_strlen($next);
    }
    return $vals;
}

/**
 * 符號面板的清單（唯一實作）。兩個來源合併、重複的只出現一次（使用者 2026-09-23 指定）：
 *   ① 工程符號＝批圖編輯器那一條（Ø ° ± ▽ ↧ ⌴ ⌵ □ ⌒ Ra ×）
 *   ② 幾何公差與特殊項目＝線上檢驗的 **qc_special_characteristic 主檔**
 *      （鐵律4：那張表就是唯一主檔，這裡不另外抄一份符號清單）
 */
function ss_symbols(PDO $db): array
{
    $out = []; $seen = [];
    $add = function (string $sym, string $name, string $grp) use (&$out, &$seen) {
        $sym = trim($sym);
        if ($sym === '' || isset($seen[$sym])) return;
        $seen[$sym] = 1;
        $out[] = ['sym' => $sym, 'name' => $name, 'group' => $grp];
    };
    foreach (ss_eng_symbols() as $s) $add($s[0], $s[1], '工程符號');
    try {
        $st = $db->query("SELECT name, symbol, description FROM qc_special_characteristic
                          WHERE COALESCE(is_active,1)=1 ORDER BY characteristic_id");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $add((string)$r['symbol'], (string)$r['name'], '幾何公差');
        }
    } catch (Throwable $e) { /* 表不存在就只給工程符號 */ }
    return $out;
}

/**
 * 齒輪精度等級（唯一來源＝主檔管理的「齒輪等級對照表」dict_gear_quality_ref）。
 *
 * 使用者 2026-09-23：「精度等級可以固定只能選取 master_data_management 內設定之齒輪等級嗎？
 * 要跟選擇機台一樣先出現大選項（像是 ISO、DIN…標題），才進去點數字」。
 *
 * **絕對不可以在這裡另外寫一份等級清單**（鐵律4）——對照表在主檔管理那邊可以增修，
 * 抄一份過來的話那邊改了這裡不會跟著改，而且完全不報錯。
 *
 * @return array [['std'=>'ISO','col'=>'iso_grade','grades'=>[1,2,…]], …] ＋ 預設值
 */
function ss_gear_grades(PDO $db): array
{
    $cols = ['ISO' => 'iso_grade', 'DIN' => 'din_grade', 'JIS' => 'jis_grade', 'AGMA' => 'agma_grade'];
    $out = [];
    try {
        $rows = $db->query("SELECT iso_grade, din_grade, jis_grade, agma_grade
                            FROM dict_gear_quality_ref ORDER BY sort_order, quality_ref_id")
                   ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { $rows = []; }
    foreach ($cols as $std => $col) {
        $g = [];
        foreach ($rows as $r) {
            $v = $r[$col];
            if ($v === null || $v === '') continue;          // 該標準沒有對應等級就不列（JIS 前幾階是空的）
            $v = (string)(int)$v;
            if (!in_array($v, $g, true)) $g[] = $v;
        }
        if ($g) $out[] = ['std' => $std, 'grades' => $g];
    }
    // 主檔管理設的「未設定時套用的預設等級」，畫面上標出來讓人一眼看到常用的是哪一個
    $def = ['std' => '', 'grade' => ''];
    try {
        $st = $db->prepare("SELECT setting_key, setting_value FROM system_settings
                            WHERE setting_key IN ('gear_quality_default_std','gear_quality_default_grade')");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) ?: [] as $k => $v) {
            if ($k === 'gear_quality_default_std')   $def['std'] = trim((string)$v);
            if ($k === 'gear_quality_default_grade') $def['grade'] = trim((string)$v);
        }
    } catch (Throwable $e) { /* 沒設定就留空 */ }
    return ['stds' => $out, 'default' => $def];
}

/** 品質特性的輸入方式（唯一登記處；新增一種只改這裡） */
function ss_input_kinds(): array
{
    return [
        ''               => '自由文字',
        'gear_grade'     => '齒輪精度等級（只能從對照表挑）',
        /* 使用者 2026-10-01：「品質特性可以使用相同方式填寫嗎? 像 SIP 精度等級 是可以用選的」
           ——標準作業流程SOP 的齒型／導程／節距精度紙本上寫的是「依圖面」，
           如果設成上面那種「只能挑」，依圖面就再也打不進去。所以多一種可挑也可打的。 */
        'gear_grade_opt' => '齒輪精度等級（可挑也可自己打，例如 依圖面）',
    ];
}

/** 工程符號（與批圖編輯器 EG_SYMBOLS 同一份內容；改這裡兩邊一起改） */
function ss_eng_symbols(): array
{
    return [
        ['Ø', '直徑'], ['°', '度'], ['±', '正負公差'], ['▽', '加工符號'],
        ['↧', '深度'], ['⌴', '沉頭孔／柱坑'], ['⌵', '錐坑'], ['□', '正方形'],
        ['⌒', '圓弧'], ['Ra', '表面粗糙度'], ['×', '乘號'],
    ];
}

/* ─────────────────── 檢驗項目的預設值（兩層） ─────────────────── */

/** 樣板列（tpl_kind=std 全站標準項目／proc 某個製程專屬） */
/**
 * tpl_kind 正規化（唯一判定處）。
 * **不可以寫成「不是 proc 就當成 std」**——那會讓打錯或新加的 kind 安靜地落到全站共用那一組上。
 * 2026-09-30 實測踩過：用 'gproc' 呼叫 ss_tpl_replace()，被當成 'std'，
 * 直接把全站共用的標準項目整組覆蓋掉（而且完全不報錯，是事後查 DB 才發現的）。
 * 認不得的 kind 一律丟例外，讓呼叫端當場知道。
 */
function ss_tpl_kind_norm(string $kind): string
{
    $ok = [];
    foreach (ss_tpl_kinds() as $f) { $ok[$f['proc']] = 1; $ok[$f['std']] = 1; }
    if (!isset($ok[$kind])) {
        throw new InvalidArgumentException('不認得的檢驗項目預設值分組：' . $kind
            . '（可用的有 ' . implode('／', array_keys($ok)) . '）');
    }
    return $kind;
}

/** 這個 kind 是不是「逐製程」那一種（要帶 process_no） */
function ss_tpl_kind_is_proc(string $kind): bool
{
    foreach (ss_tpl_kinds() as $f) if ($f['proc'] === $kind) return true;
    return false;
}

function ss_tpl_rows(PDO $db, string $kind, int $processNo = 0): array
{
    try { $kind = ss_tpl_kind_norm($kind); } catch (Throwable $e) { return []; }
    $isProc = ss_tpl_kind_is_proc($kind);
    try {
        if ($isProc) {
            $st = $db->prepare("SELECT * FROM ss_item_tpl WHERE tpl_kind=? AND process_no=? ORDER BY seq, tpl_id");
            $st->execute([$kind, $processNo]);
        } else {
            $st = $db->prepare("SELECT * FROM ss_item_tpl WHERE tpl_kind=? ORDER BY seq, tpl_id");
            $st->execute([$kind]);
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['owner_label'] = ss_owner_label($db, (int)$r['owner_dept_id'], (string)($r['owner'] ?? ''));
            // 檢具顯示文字一律即時由主檔查（鐵律4；改名不會失聯）
            $t = qc_tool_pick_one($db, (int)($r['tool_id'] ?? 0));
            $r['tool_label'] = $t ? $t['label'] : (string)($r['tool_no'] ?? '');
            if ($t) $r['tool_no'] = $t['tool_no'];
        }
        return $rows;
    } catch (Throwable $e) { return []; }
}

/** 單筆預設值（鎖定判定要以主檔那一筆為準，不採信前端送的樣板） */
function ss_tpl_one(PDO $db, int $tplId): ?array
{
    if ($tplId <= 0) return null;
    try {
        $st = $db->prepare("SELECT * FROM ss_item_tpl WHERE tpl_id=?");
        $st->execute([$tplId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

/** 覆寫一組樣板（整批取代，唯一寫入點） */
function ss_tpl_replace(PDO $db, string $kind, int $processNo, array $rows, int $uid): void
{
    $kind = ss_tpl_kind_norm($kind);          // 認不得的 kind 直接丟例外，不可以安靜落到 std
    $isProc = ss_tpl_kind_is_proc($kind);
    if ($isProc && $processNo <= 0) throw new RuntimeException('請先選製程');
    if ($isProc && !ss_proc_row($db, $processNo)) throw new RuntimeException('找不到這個製程');

    if ($isProc) $db->prepare("DELETE FROM ss_item_tpl WHERE tpl_kind=? AND process_no=?")->execute([$kind, $processNo]);
    else         $db->prepare("DELETE FROM ss_item_tpl WHERE tpl_kind=?")->execute([$kind]);

    $f = function ($k, $r) { $s = trim((string)($r[$k] ?? '')); return $s !== '' ? $s : null; };
    $seq = 0;
    foreach ($rows as $r) {
        if (trim((string)($r['ctrl_point'] ?? '')) === '' && trim((string)($r['q_char'] ?? '')) === '') continue;
        $seq++;
        $deptId = (int)($r['owner_dept_id'] ?? 0);
        // 檢具一律存 Tool_id（改名不會失聯）；tool_no 只是顯示快取
        $toolId = (int)($r['tool_id'] ?? 0);
        $toolNo = $f('tool_no', $r); $toolTt = (int)($r['tool_type_id'] ?? 0) ?: null;
        if ($toolId > 0) {
            $t = qc_tool_pick_one($db, $toolId);
            if ($t) { $toolNo = $t['tool_no']; $toolTt = $t['type_id'] ?: $toolTt; } else { $toolId = 0; }
        }
        $db->prepare("INSERT INTO ss_item_tpl (tpl_kind, process_no, seq, ctrl_point, q_char, up_limit, lo_limit,
                          owner_dept_id, owner, method, tool_type_id, tool_id, tool_no, freq, note,
                          lock_ctrl, lock_q, input_kind, reaction_plan, is_active, modified_at, modified_by)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NOW(),?)")
           ->execute([$kind, $isProc ? $processNo : null, $seq,
                      $f('ctrl_point', $r), $f('q_char', $r), $f('up_limit', $r), $f('lo_limit', $r),
                      $deptId ?: null, $deptId > 0 ? ss_owner_label($db, $deptId) : $f('owner', $r),
                      $f('method', $r), $toolTt, $toolId ?: null, $toolNo,
                      $f('freq', $r), $f('note', $r),
                      (int)($r['lock_ctrl'] ?? 1) === 1 ? 1 : 0, (int)($r['lock_q'] ?? 1) === 1 ? 1 : 0,
                      // 輸入方式一律過白名單（ss_input_kinds），前端亂送的代碼不寫進去
                      isset(ss_input_kinds()[(string)($r['input_kind'] ?? '')])
                          ? ((string)($r['input_kind'] ?? '') ?: null) : null,
                      mb_substr((string)$f('reaction_plan', $r), 0, 500) ?: null,
                      $uid]);
    }
}

/**
 * 逐製程的代入設定。
 * `with_std` 的意思在 2026-09-23 改過：**「這個製程已經有專屬項目時，要不要『另外再』帶全站共用項目」**，
 * 預設 **0＝不帶**（使用者要求「有製程預設的要優先帶入，沒有才帶入全站共用」）。
 * 製程一列專屬項目都沒設時，不管這個旗標怎麼設都一律退回全站共用（見 ss_default_items）。
 */
function ss_proc_cfg(PDO $db, int $processNo): array
{
    $out = ['process_no' => $processNo, 'auto_apply' => 1, 'with_std' => 0];
    if ($processNo <= 0) return $out;
    try {
        $st = $db->prepare("SELECT auto_apply, with_std FROM ss_proc_cfg WHERE process_no=?");
        $st->execute([$processNo]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) { $out['auto_apply'] = (int)$r['auto_apply']; $out['with_std'] = (int)$r['with_std']; }
    } catch (Throwable $e) { /* 表還沒建：用預設 */ }
    return $out;
}

function ss_proc_cfg_set(PDO $db, int $processNo, int $autoApply, int $withStd, int $uid): void
{
    if ($processNo <= 0 || !ss_proc_row($db, $processNo)) throw new RuntimeException('找不到這個製程');
    $db->prepare("INSERT INTO ss_proc_cfg (process_no, auto_apply, with_std, modified_at, modified_by)
                  VALUES (?,?,?,NOW(),?)
                  ON DUPLICATE KEY UPDATE auto_apply=VALUES(auto_apply), with_std=VALUES(with_std),
                                          modified_at=NOW(), modified_by=VALUES(modified_by)")
       ->execute([$processNo, $autoApply ? 1 : 0, $withStd ? 1 : 0, $uid]);
}

/** 哪些製程已經設過專屬項目（209 個製程，不標出來沒人知道設過哪幾個） */
function ss_tpl_processes(PDO $db): array
{
    try {
        $st = $db->query("SELECT t.process_no, COUNT(*) AS cnt, p.ProcessName AS process_name,
                                 COALESCE(c.auto_apply,1) AS auto_apply, COALESCE(c.with_std,1) AS with_std
                          FROM ss_item_tpl t
                          LEFT JOIN process_no p ON p.ProcessNo = t.process_no
                          LEFT JOIN ss_proc_cfg c ON c.process_no = t.process_no
                          WHERE t.tpl_kind='proc' AND t.process_no IS NOT NULL
                          GROUP BY t.process_no ORDER BY t.process_no");
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/**
 * 組出「要代入的檢驗項目」＝製程專屬項目（在前）＋標準項目（在後）。
 * $withStd = null 時照該製程的設定（使用者要求：製程設定專屬項目後，也可預設是否代入標準項目）。
 * 代入之後使用者仍然可以逐列刪掉不要的，所以這裡只負責「給一份建議」。
 */
/**
 * 檢驗項目預設值分成兩套（使用者 2026-09-30：「綁定機台的特定料號SOP 的檢驗項目預設
 * 跟 SIP 的檢驗項目不同，請注意要分開」）。唯一登記處。
 *   proc／std   ＝ 標準檢驗指導書 SIP 用
 *   gproc／gstd ＝ 標準作業流程 SOP（gsop）用
 * 兩套各自獨立維護，互不影響。
 */
function ss_tpl_kinds(): array
{
    return [
        'sip'  => ['proc' => 'proc',  'std' => 'std',  'label' => '標準檢驗指導書 SIP'],
        'gsop' => ['proc' => 'gproc', 'std' => 'gstd', 'label' => '標準作業流程 SOP'],
    ];
}

/** 由用途代碼取那一套的 tpl_kind（不認得的一律回 SIP 那一套＝既有行為） */
function ss_tpl_family(string $use = 'sip'): array
{
    $k = ss_tpl_kinds();
    return $k[$use] ?? $k['sip'];
}

/**
 * 同一個製程大類底下、別的製程代號已經設過的「逐製程」範本（proc／gproc）。
 * 只在 ss_tpl_rows() 精準比對這個 process_no 本身一無所獲時才派上用場——
 * 製程代號本來就常常一類好幾個（包裝 168／169 同屬「雷刻與包裝」大類，
 * 齒研還有 156/165/167/205/209 五個兄弟代號），逐一替每個代號各設一份範本只會
 * 讓同一套標準在系統裡放好幾份、改一份忘了改另一份；設定一次、同大類全部代號
 * 自動吃到，往後現場再加新代號只要掛進同一個 process_type 即可，不必回頭補範本。
 * 多個兄弟代號都各自設過範本時，取 process_no 最小的那份（與其他「同大類退回」
 * 邏輯一致的決定性規則）。
 */
function ss_tpl_rows_by_type(PDO $db, string $kind, int $processNo): array
{
    try { $kind = ss_tpl_kind_norm($kind); } catch (Throwable $e) { return []; }
    if (!ss_tpl_kind_is_proc($kind)) return [];
    $typeId = eg_process_type_id($db, $processNo);
    if (!$typeId) return [];
    try {
        $st = $db->prepare(
            "SELECT t.process_no
               FROM ss_item_tpl t
               JOIN process_no pn ON pn.ProcessNo = t.process_no AND pn.process_type_id = ?
              WHERE t.tpl_kind=? AND t.process_no<>? AND t.is_active=1
              ORDER BY t.process_no LIMIT 1"
        );
        $st->execute([$typeId, $kind, $processNo]);
        $srcNo = $st->fetchColumn();
        if (!$srcNo) return [];
        return ss_tpl_rows($db, $kind, (int)$srcNo);
    } catch (Throwable $e) { return []; }
}

function ss_default_items(PDO $db, int $processNo, ?bool $withStd = null, string $use = 'sip'): array
{
    $fam  = ss_tpl_family($use);
    $cfg  = ss_proc_cfg($db, $processNo);
    $proc = ss_tpl_rows($db, $fam['proc'], $processNo);
    if (!$proc) $proc = ss_tpl_rows_by_type($db, $fam['proc'], $processNo);   // 自己沒設，退回同製程大類

    /* 使用者 2026-09-23：「有製程預設的檢驗項目預設值要優先帶入，沒有才帶入全站共用。」
       原本是「製程專屬 ＋ 全站共用」一律兩份都帶，所以綁齒研時會同時帶進齒研與全站兩套，
       現場要一列一列刪。改成：**這個製程自己有設，就只帶它自己的**；
       真的兩套都要的才在該製程的設定勾「另外再帶全站共用項目」（預設不勾）。 */
    $std = $withStd === null ? ((int)$cfg['with_std'] === 1) : $withStd;
    $rows = $proc;
    if (!$proc)      foreach (ss_tpl_rows($db, $fam['std']) as $r) $rows[] = $r;   // 製程沒設 → 退回全站共用
    elseif ($std)    foreach (ss_tpl_rows($db, $fam['std']) as $r) $rows[] = $r;   // 製程有設、又明講要一起帶

    $out = [];
    foreach ($rows as $r) {
        $ctrl = (string)($r['ctrl_point'] ?? '');
        $q    = (string)($r['q_char'] ?? '');
        $lc   = (int)($r['lock_ctrl'] ?? 1) === 1 ? 1 : 0;
        $lq   = (int)($r['lock_q'] ?? 1) === 1 ? 1 : 0;
        $out[] = [
            'tpl_id'     => (int)($r['tpl_id'] ?? 0),
            'tpl_kind'   => (string)($r['tpl_kind'] ?? ''),
            // 鎖住的欄位：ctrl_pat／q_pat 是原始樣板（可能含 {}），ctrl_point／q_char 是先填空的結果
            'ctrl_pat'   => $lc ? $ctrl : '', 'q_pat' => $lq ? $q : '',
            'lock_ctrl'  => $lc, 'lock_q' => $lq,
            'ctrl_point' => $lc && ss_slot_has($ctrl) ? ss_slot_compose($ctrl, []) : $ctrl,
            'q_char'     => $lq && ss_slot_has($q)    ? ss_slot_compose($q, [])    : $q,
            'input_kind' => (string)($r['input_kind'] ?? ''),
            'up_limit'   => (string)($r['up_limit'] ?? ''),   'lo_limit' => (string)($r['lo_limit'] ?? ''),
            'owner_dept_id' => (int)($r['owner_dept_id'] ?? 0), 'owner' => (string)($r['owner_label'] ?? ''),
            'method'     => (string)($r['method'] ?? ''),     'tool_type_id' => (int)($r['tool_type_id'] ?? 0),
            'tool_id'    => (int)($r['tool_id'] ?? 0),
            'tool_no'    => (string)($r['tool_no'] ?? ''),    'tool_label' => (string)($r['tool_label'] ?? ''),
            'freq'       => (string)($r['freq'] ?? ''),
            'note'       => (string)($r['note'] ?? ''),       'from_tpl' => 1,
            'reaction_plan' => (string)($r['reaction_plan'] ?? ''),
        ];
    }
    return $out;
}

/* ─────────────────────── 段落附件與旋轉 ─────────────────────── */

/**
 * 哪些段落可以加附件（唯一登記處）。使用者要求「操作方法、使用注意事項…全部都要可以加附件，
 * 上傳後畫面要更新顯示縮圖」，列印時接在該段文字下方。
 */
function ss_sections(string $kind): array
{
    if ($kind === 'equip') {
        return ['op_method' => '操作方法', 'cautions' => '使用注意事項', 'maintain' => '保養維修要點'];
    }
    if ($kind === 'sip') return ['notice' => '注意事項'];
    return ['use_equip' => '使用設備說明'];
}

/** 某一版的段落附件：段落代碼 => 檔案列 */
function ss_section_files(PDO $db, int $docId, int $verId): array
{
    $out = [];
    foreach (ss_file_rows($db, $docId, $verId) as $f) {
        if ((string)$f['usage_kind'] !== 'sec') continue;
        $k = (string)($f['sec_key'] ?? '');
        if ($k === '') continue;
        $out[$k][] = $f;
    }
    return $out;
}

/** 旋轉角度正規化（只收 0/90/180/270） */
function ss_rot_norm(int $deg): int
{
    $d = ((int)$deg % 360 + 360) % 360;
    return in_array($d, [0, 90, 180, 270], true) ? $d : 0;
}

/**
 * 取得「要送給瀏覽器的那個檔案路徑」。
 * 使用者拍板：旋轉**只影響這份文件**，原檔一個位元組都不動——所以這裡是把旋轉後的結果
 * 產生成一份快取檔，原始檔留在原地（同一張圖在圖面查閱、料號主檔仍然是原來的方向）。
 * 快取檔名帶原檔的 mtime，原檔一換就自動失效。
 */
function ss_file_view_path(PDO $db, array $f): ?string
{
    $src = ss_file_path($db, $f);
    if (!$src || !is_file($src)) return null;
    $rot = ss_rot_norm((int)($f['rot'] ?? 0));
    if ($rot === 0) return $src;

    require_once __DIR__ . '/image_rotate_lib.php';
    $ext = strtolower((string)pathinfo($src, PATHINFO_EXTENSION));
    if (!in_array($ext, eg_rotate_exts(), true)) return $src;

    $dir = rtrim(sys_get_temp_dir(), "/\\") . DIRECTORY_SEPARATOR . 'eg_ss_rot';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $dst = $dir . DIRECTORY_SEPARATOR . 'f' . (int)$f['file_id'] . '_' . $rot . '_' . (int)@filemtime($src) . '.' . $ext;
    if (is_file($dst) && filesize($dst) > 0) return $dst;

    $ok = ($ext === 'pdf') ? eg_rotate_pdf_to($src, $dst, $rot) : eg_rotate_image_to($src, $dst, $rot);
    if (!$ok || !is_file($dst)) { @unlink($dst); return $src; }   // 轉不動就照原圖出，不要變成破圖
    return $dst;
}

/* ────────────────────────── 刪除 ────────────────────────── */

/**
 * 這個人可不可以刪掉這份文件。
 * 管理員一律可刪；一般使用者只能刪**自己建立、而且一個版次都還沒核准**的
 * （使用者要求：「使用者可刪除自行建立之未核准之案件」）。
 * @return array [ok, why]
 */
function ss_can_delete_doc(PDO $db, array $doc, int $uid, array $P): array
{
    if (!empty($P['canAdmin'])) return [true, ''];
    if (!ss_perm_for_kind($P, (string)$doc['kind'], 'edit')) return [false, '沒有修改這一類文件的權限'];
    if ((int)($doc['created_by'] ?? 0) !== $uid) {
        return [false, '這份文件是「' . (string)($doc['created_by_name'] ?: '別人') . '」建立的，只有建立者本人或管理員可以刪除'];
    }
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM ss_ver WHERE doc_id=? AND status='approved'");
        $st->execute([(int)$doc['doc_id']]);
        if ((int)$st->fetchColumn() > 0) return [false, '已經有版次核准過了，核准的文件不可以刪除（要停用請把該版次作廢）'];
    } catch (Throwable $e) { return [false, '無法確認核准狀態，請重新整理後再試']; }
    return [true, ''];
}

/**
 * 從既有文件反推「建議的預設項目」。
 * 設定頁一開始是空的，要人工把那幾列標準項目打一遍很不切實際；而既有 18 份匯入的檢驗指導書裡，
 * 精度等級／成品檢驗報告／外觀／包裝那幾列本來就每一份都一樣，直接統計出來當建議最省事。
 *
 * **刻意排除有上下限的列**：那是某個料號自己的尺寸（跨齒厚 21.836），不可能當共用的預設值。
 * 這裡只「建議」，要不要存下來由使用者按儲存決定。
 */
function ss_tpl_suggest(PDO $db, string $kind, int $processNo = 0): array
{
    $w = ["d.is_deleted=0", "d.kind='sip'",
          "(i.up_limit IS NULL OR i.up_limit='')", "(i.lo_limit IS NULL OR i.lo_limit='')",
          "(i.ctrl_point IS NOT NULL AND i.ctrl_point<>'')"];
    $p = [];
    if ($kind === 'proc') {
        if ($processNo <= 0) return [];
        $w[] = "d.process_no=?"; $p[] = $processNo;
    }
    try {
        $st = $db->prepare("SELECT i.ctrl_point, i.q_char, i.owner, i.owner_dept_id, i.method, i.tool_type_id,
                                   i.tool_no, i.freq, i.note, i.reaction_plan, COUNT(DISTINCT d.doc_id) AS docs
                            FROM ss_item i
                            JOIN ss_ver v ON v.ver_id = i.ver_id
                            JOIN ss_doc d ON d.doc_id = v.doc_id
                            WHERE " . implode(' AND ', $w) . "
                            GROUP BY i.ctrl_point, i.q_char, i.owner, i.owner_dept_id, i.method, i.tool_type_id,
                                     i.tool_no, i.freq, i.note, i.reaction_plan
                            HAVING docs >= 2
                            ORDER BY docs DESC, i.ctrl_point LIMIT 40");
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // 擔當者：舊資料只有文字（品管／生產／包裝），對得回部門就順便帶上部門 id
        $byLabel = [];
        foreach (ss_owner_depts($db) as $o) $byLabel[(string)$o['label']] = (int)$o['dept_id'];
        foreach ($rows as &$r) {
            if ((int)($r['owner_dept_id'] ?? 0) <= 0 && isset($byLabel[(string)$r['owner']])) {
                $r['owner_dept_id'] = $byLabel[(string)$r['owner']];
            }
            $r['owner_label'] = (string)($r['owner'] ?? '');
        }
        return $rows;
    } catch (Throwable $e) { return []; }
}

/* ══════════════════════════════════════════════════════════════════════════
 *  2026-09-22 使用者交辦那一批
 *  ① 設備操作說明書除了機台，也要能綁「檢驗設備一覽表」裡的量具
 *  ② 列印紙張大小與方向可預先設定（機台／量具＝A4 直式，料號相關＝A3 橫式）
 *  ③ 自動簽核改成設「部門＋職稱」不是設人——設人的話補歷史單據時那個人可能還沒到職，
 *     之後也可能離職；職稱才是穩定的。另可各設一位「代理部門職稱」。
 *  ④ 管理員可以在核准後補附件，或把「自動核准」的那幾張退回草稿
 * ══════════════════════════════════════════════════════════════════════════ */

/* ────────────────────── 量具（檢驗設備一覽表） ────────────────────── */

/** 一支量具（機器編號欄印 Tool_No，規格印 spec_desc） */
function ss_tool_row(PDO $db, int $toolId): ?array
{
    if ($toolId <= 0) return null;
    try {
        $st = $db->prepare("SELECT t.Tool_id AS tool_id, t.Tool_No AS tool_no, t.manufacturer, t.spec_desc,
                                   t.machine, t.machine_model, t.note, t.state,
                                   l.QC_Tool AS tool_type, l.QC_Tool_List_id AS tool_type_id
                            FROM qc_tool t
                            LEFT JOIN qc_tool_list l ON l.QC_Tool_List_id = t.QC_Tool_List_id
                            WHERE t.Tool_id=?");
        $st->execute([$toolId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

/**
 * 量具搜尋（編號、種類、製造商、規格都搜得到）。
 * 在不在用一律交給 qc_tool_active_cond()——**state 1 才是停用**，自己寫條件已經寫反過一次。
 * $asof 有給時連停用的也列出來（那一天還沒停用的 usable=1），補歷史文件用。
 */
function ss_search_tool(PDO $db, string $kw, int $limit = 40, string $asof = ''): array
{
    $rows = qc_tool_pick_rows($db, ['kw' => $kw, 'limit' => $limit, 'asof' => $asof,
                                    'with_off' => $asof !== '']);
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['tool_id' => $r['tool_id'], 'tool_no' => $r['tool_no'], 'label' => $r['label'],
                  'manufacturer' => $r['manufacturer'], 'spec_desc' => $r['spec_desc'],
                  'tool_type' => $r['type_name'], 'machine' => $r['machine'],
                  'disabled' => $r['disabled'], 'usable' => $r['usable']];
    }
    return $out;
}

/**
 * 「挑使用設備」的清單（唯一實作，畫面只負責排版）。使用者 2026-09-22 交辦兩件：
 *   ① 平鋪 34 台機器看不出哪台是哪一關的，一律**依綁定的製程分組**
 *      （機台的製程在 machine_list.machine_type_id → process_type，見 ss_search_machine()）
 *   ② **量具也要挑得到**——製造製程說明書的「使用設備」本來就常常是量具（三次元、投影機…），
 *      原本只查 machine_list，量具一支都選不到。
 * 沒有分到製程的機台收在「未分類」，不可以整批不見。
 *
 * @return array [['kind'=>'machine|tool','group'=>組名,'rows'=>[['value'=>勾起來要填的字,'no'=>編號,'name'=>名稱,'sub'=>補充]]]]
 */
function ss_equip_pick_groups(PDO $db, string $kw, string $asof = ''): array
{
    return array_merge(ss_pick_groups($db, 'machine', $kw, $asof), ss_pick_groups($db, 'tool', $kw, $asof));
}

/**
 * 「先點分類、再點項目」那種兩層挑選器的資料（唯一實作，四個地方共用：
 * 新增文件的機台型號／量具、改綁定對象、以及製造製程說明書的使用設備）。
 * 分類一律**依綁定的製程**（機台）或**量具種類**（量具）——使用者 2026-09-22 指定。
 *
 * @param string $mode machine＝個別機台／model＝機台型號／tool＝量具
 * @return array [['kind'=>…,'group'=>組名,'rows'=>[['value','no','name','sub']]]]
 */
function ss_pick_groups(PDO $db, string $mode, string $kw, string $asof = ''): array
{
    $out = [];
    if ($mode === 'tool') {
        $t = [];
        foreach (ss_search_tool($db, $kw, 500, $asof) as $r) {
            $key = trim((string)($r['tool_type'] ?? '')) ?: '未分類';
            $t[$key][] = [
                // value＝編號（填進「使用設備」那種文字欄位用）、id＝Tool_id（真的要綁定量具時用）
                'value' => (string)$r['tool_no'],
                'id'    => (int)$r['tool_id'],
                'no'    => (string)$r['tool_no'],
                // name＝這個類別設定要顯示的欄位組出來的文字（ai-rules/25），不是只印類別名稱
                'name'  => (string)($r['label'] ?? ''),
                'sub'   => trim(implode('　', array_filter([(string)($r['spec_desc'] ?? ''), (string)($r['manufacturer'] ?? '')]))),
                'off'   => (int)($r['disabled'] ?? 0),
                'usable'=> (int)($r['usable'] ?? 1),
            ];
        }
        foreach ($t as $name => $rows) $out[] = ['kind' => 'tool', 'group' => $name, 'rows' => $rows];
        return $out;
    }
    if ($mode === 'model') {
        // 機台型號：一樣依製程分組（同型號的機台製程一定相同，取第一台的就好）
        $g = [];
        foreach (ss_search_machine($db, $kw, 500, $asof) as $m) {
            $key   = trim((string)($m['proc_type_name'] ?? '')) ?: '未分類';
            $model = trim((string)$m['machine_model']);
            if ($model === '') continue;
            $g[$key]['sort'] = (int)($m['proc_sort'] ?? 9999);
            if (!isset($g[$key]['rows'][$model])) {
                $g[$key]['rows'][$model] = ['value' => $model, 'no' => $model,
                                            'name' => trim((string)$m['machine']), 'cnt' => 0, 'nos' => []];
            }
            $g[$key]['rows'][$model]['cnt']++;
            $g[$key]['rows'][$model]['nos'][] = (string)($m['asset_no'] ?: $m['field_no']);
        }
        uasort($g, fn($a, $b) => [$a['sort']] <=> [$b['sort']]);
        foreach ($g as $name => $x) {
            $rows = [];
            foreach ($x['rows'] as $r) {
                $r['sub'] = $r['cnt'] . ' 台：' . implode('、', array_slice(array_filter($r['nos']), 0, 6));
                unset($r['cnt'], $r['nos']);
                $rows[] = $r;
            }
            $out[] = ['kind' => 'model', 'group' => $name, 'rows' => $rows];
        }
        return $out;
    }
    // machine：個別機台，依製程分組
    $g = [];
    foreach (ss_search_machine($db, $kw, 500, $asof) as $m) {
        $key = trim((string)($m['proc_type_name'] ?? '')) ?: '未分類';
        $g[$key]['sort'] = (int)($m['proc_sort'] ?? 9999);
        $g[$key]['rows'][] = [
            'value' => (string)($m['asset_no'] ?: ($m['field_no'] ?: $m['machine'])),
            'id'    => (int)$m['machine_id'],          // 要綁定機台時用 id，填文字欄位時才用 value
            'no'    => (string)($m['asset_no'] ?: '(未編號)'),
            'name'  => trim((string)($m['field_no'] ?: $m['machine'])),
            'sub'   => trim(implode('　', array_filter([(string)$m['machine'], (string)$m['machine_model']]))),
            'off'   => (int)($m['off'] ?? 0),
            'off_date' => (string)($m['off_date'] ?? ''),
        ];
    }
    uasort($g, fn($a, $b) => [$a['sort']] <=> [$b['sort']]);
    foreach ($g as $name => $x) $out[] = ['kind' => 'machine', 'group' => $name, 'rows' => $x['rows']];
    return $out;
}

/**
 * 設備操作說明書表頭那四格的來源（機台或量具，唯一實作）。
 * 綁量具時：機器名稱＝量具種類、型式規格＝規格說明、機器編號＝量具編號。
 */
function ss_equip_meta(PDO $db, array $doc): array
{
    if ((string)($doc['scope'] ?? '') === 'tool') {
        $t = ss_tool_row($db, (int)($doc['tool_id'] ?? 0));
        return [
            'machines'   => [],
            'asset_text' => (string)($t['tool_no'] ?? ''),
            'm_maker'    => (string)($t['manufacturer'] ?? ''),
            'm_name'     => (string)($t['tool_type'] ?? ''),
            'm_spec'     => (string)($t['spec_desc'] ?? $t['machine_model'] ?? ''),
            'm_range'    => (string)($t['note'] ?? ''),
        ];
    }
    return ss_machine_meta($db, $doc);
}

/* ────────────────────────── 列印紙張 ────────────────────────── */

/** 可選的紙張與方向（唯一登記處） */
function ss_papers(): array   { return ['A4' => 'A4', 'A3' => 'A3']; }
function ss_orients(): array  { return ['portrait' => '直式', 'landscape' => '橫式']; }

/**
 * 這份文件要印在什麼紙上。使用者定的預設（2026-09-22）：
 *   綁機台或量具 → A4 直式；**料號相關 → A3 橫式**（左邊要放圖面，直式塞不下）。
 * 管理員可以逐版面覆寫（設定頁），逐份文件也可以自己指定（ss_ver.paper／orient）。
 */
function ss_paper(PDO $db, array $doc, array $ver = []): array
{
    $size = strtoupper(trim((string)($ver['paper'] ?? '')));
    $ori  = strtolower(trim((string)($ver['orient'] ?? '')));
    if (isset(ss_papers()[$size]) && isset(ss_orients()[$ori])) return ['size' => $size, 'orient' => $ori];

    $kind  = (string)($doc['kind'] ?? '');
    $scope = (string)($doc['scope'] ?? '');
    /* 標準作業流程SOP 紙本就是 A3 橫式（左邊圖面＋檢驗項目、右邊軟／硬體步驟，A4 塞不下），
       所以只要版式是 gsop 就一律 A3 橫式，不受「綁機台一律 A4 直式」那條的影響。
       逐份文件仍可用 ss_ver.paper／orient 覆寫（上面第一段已經先判掉了）。 */
    if (ss_layout_of($doc) === 'gsop') return ['size' => 'A3', 'orient' => 'landscape'];
    $cfg   = ss_setting_get($db, 'paper_' . $kind, null);
    if (is_array($cfg) && isset(ss_papers()[strtoupper((string)($cfg['size'] ?? ''))])
        && isset(ss_orients()[strtolower((string)($cfg['orient'] ?? ''))])) {
        // 版面層級的設定只有在「沒有更明確的規則」時才用——綁機台／量具一律 A4 直式
        if ($scope !== 'machine' && $scope !== 'tool') {
            return ['size' => strtoupper((string)$cfg['size']), 'orient' => strtolower((string)$cfg['orient'])];
        }
    }
    if ($scope === 'machine' || $scope === 'tool') return ['size' => 'A4', 'orient' => 'portrait'];
    return ['size' => 'A3', 'orient' => 'landscape'];
}

/** 紙張的可印寬度（mm）；邊界由 .sheet 自己給，這裡回的是整張紙的尺寸 */
function ss_paper_mm(array $paper): array
{
    $w = $paper['size'] === 'A3' ? 297 : 210;
    $h = $paper['size'] === 'A3' ? 420 : 297;
    return $paper['orient'] === 'landscape' ? [$h, $w] : [$w, $h];
}

/* ──────────────── 簽核人：設部門＋職稱，不設人 ──────────────── */

/**
 * 某一關的簽核人設定。存的是 部門＋職稱（可留白＝不限），外加一組「代理」。
 * **刻意不存 user_id**（使用者 2026-09-22 指定）：補歷史單據時那個人可能還沒到職，
 * 之後也可能離職；職稱才是穩定的，人是會換的。
 */
function ss_signer_cfg(PDO $db, string $kind, string $slot): array
{
    $c = ss_setting_get($db, 'signercfg_' . $kind . '_' . $slot, null);
    $out = ['dept_id' => 0, 'position_id' => 0, 'dep_dept_id' => 0, 'dep_position_id' => 0];
    if (is_array($c)) foreach ($out as $k => $_) $out[$k] = (int)($c[$k] ?? 0);
    if ($out['dept_id'] <= 0 && $out['position_id'] <= 0) {
        // 舊設定是直接存 user_id 的，沒轉成部門職稱之前仍然要能用（不然設定會憑空消失）
        $out['legacy_user_id'] = ss_default_signer($db, $kind, $slot);
    } else {
        $out['legacy_user_id'] = 0;
    }
    return $out;
}

function ss_signer_cfg_set(PDO $db, string $kind, string $slot, array $c): void
{
    ss_setting_set($db, 'signercfg_' . $kind . '_' . $slot, [
        'dept_id'         => (int)($c['dept_id'] ?? 0),
        'position_id'     => (int)($c['position_id'] ?? 0),
        'dep_dept_id'     => (int)($c['dep_dept_id'] ?? 0),
        'dep_position_id' => (int)($c['dep_position_id'] ?? 0),
    ]);
}

/**
 * 依「部門＋職稱」在某個日期找出可以簽的人。
 * 一律以**簽章日期當時**的職務回推（ai-rules/22）——用現況清單的話，補歷史單據時
 * 當時在職、現已離職的人一個都挑不到，而且完全不報錯。
 * 同時排除當天請整天假的人（與手動簽章同一條規則）。
 *
 * @return array 候選人（一個職務一列），照職級排序
 */
function ss_people_by_post(PDO $db, int $deptId, int $positionId, string $date): array
{
    if ($deptId <= 0 && $positionId <= 0) return [];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    require_once __DIR__ . '/people_lib.php';
    /* 以「那一天」的職務回推（ai-rules/22）：當時在職、現已離職的人也要找得到，
       不然補歷史單據時自動簽核會一個人都解析不到，而且完全不報錯。

       **一定要用 eg_people_posts_asof()（一個職務一列），不可以用 eg_people_list_asof()**
       （2026-09-22 修；使用者把核准設成「總經理室＋總經理」卻解析不到人才發現）：
       後者是「一個人一列」，dept_id／position_id 只放它挑出來的**單一代表職務**，
       而 dept_ids 是那個人**全部部門的聯集**。於是
         ⑴「總經理室＋總經理」比不中——陳俊宏那一列的代表職務是「董事長室／董事長」；
         ⑵「總經理室＋不限職稱」反而撈出三列「董事長室／董事長」（他有三個職務，但每一列的
            dept_id 都被覆寫成同一個代表職務，只是靠 dept_ids 命中）。
       實測後果：核准那一關正選解析不到人→退到代理，紙上「審核」與「核准」蓋成同一個人。
       逐職務比對 dept_id／position_id 才是「這個部門底下的這個職稱」的正確語意。 */
    $rows = eg_people_posts_asof($db, [], $date);
    $out = [];
    foreach ($rows as $r) {
        if ($positionId > 0 && (int)($r['position_id'] ?? 0) !== $positionId) continue;
        if ($deptId > 0 && (int)($r['dept_id'] ?? 0) !== $deptId) continue;
        $out[] = $r;
    }
    if (!$out) return [];
    $block = ss_leave_allday_map($db, array_map(fn($r) => (int)$r['id'], $out), $date);
    $ok = [];
    foreach ($out as $r) if (empty($block[(int)$r['id']])) $ok[] = $r;
    return $ok ?: $out;      // 全部都請假時仍回原名單，讓呼叫端自己決定要不要擋
}

/**
 * 部門清單，**依組織樹的順序**（董事長室→總經理室→各課→各組），每一列帶 depth 供縮排顯示。
 * 不做 level 過濾——總經理與董事長就掛在最上面那兩個單位，過濾掉就選不到（使用者 2026-09-22 回報）。
 * **前端一定要照這個順序輸出**：把它轉成「id 當鍵」的物件會被 JS 依數字大小重排，
 * 下拉就會變成依 department.id 排序（技術課 1、品管課 2…），完全看不出是哪裡排錯的。
 */
function ss_dept_tree_rows(PDO $db): array
{
    try {
        $rows = $db->query("SELECT id, name, level, parent_id, sort_order FROM department
                            ORDER BY COALESCE(sort_order, 9999), id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    $byParent = [];
    foreach ($rows as $r) $byParent[(int)($r['parent_id'] ?? 0)][] = $r;
    $out = [];
    $walk = function ($pid, $depth) use (&$walk, &$out, $byParent) {
        foreach ($byParent[$pid] ?? [] as $r) {
            $r['depth'] = $depth;
            $out[] = $r;
            $walk((int)$r['id'], $depth + 1);
        }
    };
    $walk(0, 0);
    // 掛在不存在的上層底下的孤兒也要列出來，不然那個部門會整個選不到
    if (count($out) < count($rows)) {
        $seen = [];
        foreach ($out as $r) $seen[(int)$r['id']] = true;
        foreach ($rows as $r) if (empty($seen[(int)$r['id']])) { $r['depth'] = 0; $out[] = $r; }
    }
    return $out;
}

/**
 * 每個部門底下**實際登記了哪些職稱**（department_position），職稱依 position.sort_order 排。
 * 用來把「職稱」下拉收斂成「這個部門裡真的存在的職稱」（使用者 2026-09-22 要求）——
 * 一次列出全公司 18 個職稱，挑到部門裡根本沒有的那個，解析當然一個人都找不到。
 */
function ss_dept_position_map(PDO $db): array
{
    try {
        $rows = $db->query("SELECT dp.department_id, dp.position_id
                            FROM department_position dp
                            JOIN position p ON p.id = dp.position_id
                            ORDER BY COALESCE(p.sort_order, 999), p.id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    $map = [];
    foreach ($rows as $r) {
        $d = (int)$r['department_id']; $p = (int)$r['position_id'];
        if ($d <= 0 || $p <= 0) continue;
        if (!in_array($p, $map[$d] ?? [], true)) $map[$d][] = $p;
    }
    return $map;
}

/**
 * 自動簽核要蓋誰的章：先用正選（部門＋職稱），找不到人才用代理。
 * 兩個都找不到就回 0——**不亂猜人**，那一關停著等人工簽，比蓋錯人好。
 *
 * @return array [user_id, why] why 講清楚是正選還是代理、或為什麼找不到
 */
function ss_resolve_signer(PDO $db, string $kind, string $slot, string $date): array
{
    $c = ss_signer_cfg($db, $kind, $slot);
    $rows = ss_people_by_post($db, (int)$c['dept_id'], (int)$c['position_id'], $date);
    if ($rows) return [(int)$rows[0]['id'], '正選'];

    $rows = ss_people_by_post($db, (int)$c['dep_dept_id'], (int)$c['dep_position_id'], $date);
    if ($rows) return [(int)$rows[0]['id'], '代理'];

    // 還沒改成部門職稱的舊設定
    if ((int)($c['legacy_user_id'] ?? 0) > 0) return [(int)$c['legacy_user_id'], '舊設定（指定人員）'];
    return [0, '這個日期找不到符合「部門＋職稱」的在職人員'];
}

/* ─────────── 取消送簽：整版退回草稿，沒有「只取消某一格」 ─────────── */

/**
 * 退回草稿（清掉**全部**簽章，人工蓋的也一起清）。呼叫端負責權限（管理員限定）。
 * 2026-09-22 刪掉了原本的 ss_all_auto_signed() 前置判定：那條規則會在管理員清掉其中一格之後
 * 不成立，於是退回鈕跟著消失、版次卡在「簽核中、零個章」再也救不回來（使用者實際踩到）。
 */
function ss_unsubmit(PDO $db, int $verId, int $uid): void
{
    $v = ss_ver_get($db, $verId);
    if (!$v) throw new RuntimeException('找不到這個版次');
    if ((string)$v['status'] === 'obsolete') throw new RuntimeException('已作廢的版次不可退回');
    $db->prepare("DELETE FROM ss_sign WHERE ver_id=?")->execute([$verId]);
    $db->prepare("UPDATE ss_ver SET status='draft', modified_at=NOW(), modified_by=? WHERE ver_id=?")
       ->execute([$uid, $verId]);
    ss_refresh_cur_ver($db, (int)$v['doc_id']);
}

/* ════════════ 標準作業流程 SOP（gsop 版式）：參數格／發行日期／機種步驟範本 ════════════
   2026-09-30 使用者交辦：把紙本 as-sop 那一批 xlsx 做成系統 SOP。
   四項指定：①工件參數改稱「工件規格」②取消數量欄、版次之外另外顯示發行日期
   ③發行日期自動帶入所選圖面的發行日 ④硬體步驟依機種不同。 */

/**
 * 軟體步驟的參數格：一律正規化成「列 → 每列 1~3 組 [鍵,值]」。
 * 紙本上就是這個形狀（模數 4.5｜螺旋角 0｜跨齒厚 132.722-132.684 一列三組），
 * 只有一組的那一列（例：粗修砂＝單趟0.03mm/8次/轉速100rpm）值會自己佔滿整列。
 */
function ss_kv_max_cols(): int { return 3; }

function ss_kv_decode($json): array
{
    if (is_array($json)) { $raw = $json; }
    else {
        $s = trim((string)$json);
        if ($s === '') return [];
        $raw = json_decode($s, true);
        if (!is_array($raw)) return [];
    }
    $out = [];
    foreach ($raw as $row) {
        if (!is_array($row)) continue;
        $pairs = [];
        foreach ($row as $p) {
            $pat = ''; $slots = null; $ext = [];
            if (is_array($p)) {
                /* 工件規格那一列的特殊格子（使用者 2026-10-01）：
                     st ＝ 量測型式 w=跨齒厚／p=跨銷徑（點一下切換，跨銷徑前面自動帶不可刪的 Ø）
                     sn ＝ 跨幾齒 或 銷徑
                     vm ＝ 值的寫法 lim=上下限／rng=範圍（點一下切換）
                     v2 ＝ 第二個數字（下限 或 範圍迄）
                   都只是「這一格怎麼填、怎麼印」的設定，不影響既有沒有這些欄位的資料。 */
                foreach (['st', 'sn', 'vm', 'v2'] as $ek) {
                    if (array_key_exists($ek, $p)) $ext[$ek] = trim((string)$p[$ek]);
                }
                // 收 ['k'=>,'v'=>] 與 [鍵, 值] 兩種寫法（前端送物件、匯入送陣列）
                $k = array_key_exists('k', $p) ? $p['k'] : ($p[0] ?? '');
                $v = array_key_exists('v', $p) ? $p['v'] : ($p[1] ?? '');
                $pat = trim((string)($p['p'] ?? ''));
                if (isset($p['slots']) && is_array($p['slots'])) $slots = $p['slots'];
            } else { $k = (string)$p; $v = ''; }
            $k = trim((string)$k); $v = trim((string)$v);
            /* 值樣板（例「單趟{}mm/{}次/轉速{}rpm」）：只有 {} 那幾格開放填。
               **完整字串一律由後端用同一支 ss_slot_compose() 再組一次**（鐵律8）——
               前端已經組過，但只信前端的話，繞過畫面直接送就能把固定文字改掉。
               樣板與既有檢驗項目的 ctrl_pat／q_pat 走完全同一套（鐵律4，不另造一種填空語法）。 */
            if ($pat !== '' && ss_slot_has($pat) && is_array($slots)) {
                $v = ss_slot_compose($pat, array_map(fn($x) => (string)$x, $slots));
            }
            // 上下限／範圍那一種，第二個數字有值也算「這一格有東西」
            $hasExt = trim((string)($ext['v2'] ?? '')) !== '' || trim((string)($ext['sn'] ?? '')) !== '';
            if ($k === '' && $v === '' && $pat === '' && !$hasExt) continue;
            $one = ['k' => mb_substr($k, 0, 60), 'v' => mb_substr($v, 0, 160),
                    'p' => mb_substr($pat, 0, 160)];
            foreach ($ext as $ek => $ev) {
                if ($ev === '') continue;
                $one[$ek] = mb_substr($ev, 0, ($ek === 'v2' ? 160 : 30));
            }
            // 量測型式只收 w／p，值的寫法只收 lim／rng（前端亂送的一律不採信）
            if (isset($one['st']) && !in_array($one['st'], ['w', 'p'], true)) unset($one['st']);
            if (isset($one['vm']) && !in_array($one['vm'], ['lim', 'rng'], true)) unset($one['vm']);
            $pairs[] = $one;
            if (count($pairs) >= ss_kv_max_cols()) break;
        }
        if ($pairs) $out[] = $pairs;
        if (count($out) >= 20) break;   // 一個步驟最多 20 列，防前端亂送
    }
    return $out;
}

/**
 * 把參數格補上「這一格的空格目前填了什麼」（重新打開文件時要把值放回各個輸入格）。
 * 樣板對不起來時 slots 回空陣列並標 `free=1`，呼叫端就當自由文字處理
 * ——**不可以硬拆**，會把使用者原本打的字切爛（ss_slot_extract 的既有約定）。
 */
function ss_kv_fill_slots(array $rows): array
{
    foreach ($rows as &$row) {
        foreach ($row as &$p) {
            $pat = (string)($p['p'] ?? '');
            $p['slots'] = []; $p['free'] = 0;
            if ($pat === '' || !ss_slot_has($pat)) { $p['free'] = 1; continue; }
            $ex = ss_slot_extract($pat, (string)($p['v'] ?? ''));
            if ($ex === null) {
                // 值是在樣板還沒設定之前填的（或樣板後來改過），保留原文字不硬拆
                $p['free'] = ((string)($p['v'] ?? '') !== '') ? 1 : 0;
                $p['slots'] = array_fill(0, ss_slot_parse($pat)['n'], '');
            } else {
                $p['slots'] = $ex;
            }
        }
        unset($p);
    }
    unset($row);
    return $rows;
}

function ss_kv_encode(array $rows): string
{
    $n = ss_kv_decode($rows);
    return $n ? json_encode($n, JSON_UNESCAPED_UNICODE) : '';
}

/** 參數格有沒有填過任何東西（判斷這一列步驟是不是空的用） */
function ss_kv_has(array $rows): bool
{
    foreach ($rows as $r) foreach ($r as $p) {
        if (trim((string)($p['k'] ?? '')) !== '' || trim((string)($p['v'] ?? '')) !== '') return true;
    }
    return false;
}

/**
 * 發行日期＝這一版**所選圖面**那張料號附件的「發行章日期」。
 * 一律即時查 part_attachments.issue_stamp_date（ai-rules/15 的判準就是發行章日期），
 * **不另存一份**——存下來的話，之後在料號附件補登或更正發行章日期，
 * SOP 上會繼續顯示舊的而且不報錯（鐵律4）。
 *
 * 取不到時一律留白並回報原因，**不可以退回用附件上傳日或製表日湊一個出來**：
 * 發行日期是拿去對「圖面是哪一版」的，湊出來的日期比沒有更糟（使用者 2026-09-30 拍板留白）。
 * 回傳 ['date'=>'YYYY-MM-DD'|'', 'why'=>留白原因, 'attach_id'=>int]
 */
function ss_issue_date(PDO $db, array $ver): array
{
    $out = ['date' => '', 'why' => '', 'attach_id' => 0];
    $fid = (int)($ver['draw_file_id'] ?? 0);
    if ($fid <= 0) { $out['why'] = '尚未選定圖面'; return $out; }
    try {
        $st = $db->prepare("SELECT src, part_attach_id FROM ss_file WHERE file_id=?");
        $st->execute([$fid]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $f = null; }
    if (!$f) { $out['why'] = '所選圖面已不存在'; return $out; }
    $aid = (int)($f['part_attach_id'] ?? 0);
    if ((string)$f['src'] !== 'part' || $aid <= 0) {
        // 例：從 xlsx 抽出來的內嵌圖，它不是料號附件，本來就沒有發行章日期可查
        $out['why'] = '所選圖面不是料號附件，沒有發行章日期可查';
        return $out;
    }
    $out['attach_id'] = $aid;
    try {
        $st = $db->prepare("SELECT issue_stamp_date FROM part_attachments WHERE id=? AND deleted_at IS NULL");
        $st->execute([$aid]);
        $d = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) { $d = ''; }
    if ($d === '' || strpos($d, '0000') === 0) { $out['why'] = '該圖面尚未登錄發行章日期'; return $out; }
    $out['date'] = substr($d, 0, 10);
    return $out;
}

/* ──────────────── 機種步驟範本 ──────────────── */

/** 這份文件要吃哪幾個機種型號的範本（ss_doc.machine_model 可能是「A、B」多型號） */
function ss_msop_models_of(array $doc): array
{
    return ss_models_split((string)($doc['machine_model'] ?? ''));
}

/** 已經建過範本的機種型號清單 */
function ss_msop_models(PDO $db): array
{
    try {
        return $db->query("SELECT machine_model, SUM(sect='soft') soft_n, SUM(sect='hard') hard_n
                           FROM ss_msop_tpl WHERE is_active=1
                           GROUP BY machine_model ORDER BY machine_model")
                  ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/** 某機種的步驟範本（$sect 留空＝兩段都回） */
function ss_msop_tpl_rows(PDO $db, string $model, string $sect = ''): array
{
    $model = trim($model);
    if ($model === '') return [];
    $sql = "SELECT * FROM ss_msop_tpl WHERE machine_model=? AND is_active=1";
    $p = [$model];
    if ($sect !== '' && isset(ss_sects()[$sect])) { $sql .= " AND sect=?"; $p[] = $sect; }
    $sql .= " ORDER BY FIELD(sect,'soft','hard'), seq, tpl_id";
    try { $st = $db->prepare($sql); $st->execute($p); $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: []; }
    catch (Throwable $e) { return []; }
    foreach ($rows as &$r) $r['kv'] = ss_kv_fill_slots(ss_kv_decode($r['kv_json'] ?? ''));
    unset($r);
    return $rows;
}

/**
 * 覆寫某機種某一段的範本。**改範本不會動到已經建立的文件**（使用者 2026-09-30 指定）：
 * 範本只在「建立文件／按下帶入」那一刻複製過去，之後兩邊各自獨立。
 */
function ss_msop_tpl_replace(PDO $db, string $model, string $sect, array $rows, int $uid): int
{
    $model = trim($model);
    if ($model === '') throw new InvalidArgumentException('請先選機種型號');
    if (!isset(ss_sects()[$sect])) throw new InvalidArgumentException('步驟分段不正確');
    $db->prepare("DELETE FROM ss_msop_tpl WHERE machine_model=? AND sect=?")->execute([$model, $sect]);
    $seq = 0;
    foreach ($rows as $r) {
        $nm  = trim((string)($r['step_name'] ?? ''));
        $kv  = ss_kv_decode($r['kv'] ?? ($r['kv_json'] ?? ''));
        $txt = trim((string)($r['step_text'] ?? ''));
        $nt  = trim((string)($r['note'] ?? ''));
        if ($nm === '' && !$kv && $txt === '' && $nt === '') continue;   // 整列空白的不存
        $seq++;
        $db->prepare("INSERT INTO ss_msop_tpl
                      (machine_model, sect, seq, step_name, kv_json, step_text, note, is_active, modified_at, modified_by)
                      VALUES (?,?,?,?,?,?,?,1,NOW(),?)")
           ->execute([$model, $sect, $seq, mb_substr($nm, 0, 120),
                      $kv ? json_encode($kv, JSON_UNESCAPED_UNICODE) : null,
                      $txt !== '' ? $txt : null, $nt !== '' ? $nt : null, $uid]);
    }
    return $seq;
}

/**
 * 把機種範本帶進某一版的步驟。
 * $mode='fill' ＝只在該段目前**完全沒有內容**時才帶（建立文件時自動帶用這個，
 *                不會把人家已經填好的洗掉）；'replace' ＝該段整段換掉（畫面上按「重新帶入」用）。
 * 軟體步驟帶入時**只帶鍵不帶值**（值是這個料號自己的參數，範本給的是欄位長相）。
 */
function ss_msop_apply(PDO $db, int $verId, array $models, string $sect, string $mode = 'fill'): int
{
    if (!isset(ss_sects()[$sect])) return 0;
    $cur = [];
    foreach (ss_step_rows($db, $verId) as $s) $cur[(string)($s['sect'] ?? '')][] = $s;
    if ($mode === 'fill' && !empty($cur[$sect])) return 0;

    $tpl = [];
    foreach ($models as $m) foreach (ss_msop_tpl_rows($db, (string)$m, $sect) as $t) $tpl[] = $t;
    if (!$tpl) return 0;

    $db->prepare("DELETE FROM ss_step WHERE ver_id=? AND sect=?")->execute([$verId, $sect]);
    $seq = 0;
    foreach ($tpl as $t) {
        $seq++;
        /* 軟體步驟**連範本裡的預設值一起帶**（使用者 2026-09-30：機台預設值在綁定機台後
           自動帶入、但可手動修改）。原本刻意只帶鍵不帶值，那是還沒有機台預設值時的做法。 */
        $kv = $t['kv'] ?? [];
        $db->prepare("INSERT INTO ss_step (ver_id, seq, sect, step_name, kv_json, step_text, note)
                      VALUES (?,?,?,?,?,?,?)")
           ->execute([$verId, $seq, $sect, (string)$t['step_name'],
                      $kv ? json_encode($kv, JSON_UNESCAPED_UNICODE) : null,
                      $t['step_text'] ?: null, $t['note'] ?: null]);
    }
    return $seq;
}

/** 某一版的步驟依分段整理好（gsop 版式的畫面與列印共用同一份） */
function ss_steps_by_sect(PDO $db, int $verId): array
{
    $out = ['' => [], 'soft' => [], 'hard' => []];
    foreach (ss_step_rows($db, $verId) as $s) {
        $k = (string)($s['sect'] ?? '');
        if (!isset($out[$k])) $k = '';
        $s['kv'] = ss_kv_fill_slots(ss_kv_decode($s['kv_json'] ?? ''));
        $out[$k][] = $s;
    }
    return $out;
}
