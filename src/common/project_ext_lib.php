<?php
/**
 * project_ext_lib.php — 專案管理的延伸功能（2026-12-30）
 *   ① 客戶告知紀錄（取代客戶首件確認書；只回填日期與方式，不收檔案）
 *   ② 出貨後彙整標記與實際輸入時間
 *   ③ 事前審查（報價審查／訂單審查）
 *   ④ 缺件負責單位、「首件後建立」、日期矛盾警示
 *   ⑤ 每半年各稽核製程至少一個專案
 * 由 project_lib.php 載入；本檔不單獨使用。
 */

const PRJ_NOTICE_METHODS = ['onsite' => '現場確認', 'phone' => '電話確認'];
const PRJ_CAN_PROCESS    = ['yes' => '可加工', 'no' => '不可加工'];
const PRJ_FIXTURES       = ['std' => '通用治具', 'special' => '特製治具'];

/* 缺件項目 → 顯示名稱（負責單位由模組設定指定，程式不寫死部門） */
const PRJ_MISS_KEYS = [
    'insp' => '各製程線上檢驗', 'pack' => '包裝檢驗', 'fai' => 'FAI 首件檢驗', 'work' => '報工紀錄',
    'report' => '製程報告', 'ship' => '出貨單', 'scrap' => '報廢單', 'notice' => '客戶告知紀錄',
    'dev_eval' => '產品開發評估表', 'type_id' => '型態識別文件管制表', 'pfmea' => 'PFMEA',
    'ext_doc' => '外來文件', 'sop' => 'SOP', 'sip' => 'SIP',
];

function prjx_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $db->exec("CREATE TABLE IF NOT EXISTS project_customer_notice (
        id INT AUTO_INCREMENT PRIMARY KEY,
        project_id INT NOT NULL,
        method VARCHAR(10) NOT NULL COMMENT 'onsite=現場確認 / phone=電話確認',
        notice_date DATE NOT NULL,
        customer_person VARCHAR(60) NULL,
        note VARCHAR(200) NULL,
        created_by INT NULL, created_by_name VARCHAR(60) NULL, created_at DATETIME NULL,
        deleted_at DATETIME NULL, deleted_by VARCHAR(60) NULL,
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案客戶告知紀錄'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_retro_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        project_id INT NOT NULL,
        item_type VARCHAR(20) NOT NULL,
        item_name VARCHAR(300) NULL,
        deleted_by VARCHAR(60) NULL, deleted_at DATETIME NULL,
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='出貨後彙整專案的刪除紀錄（不可隱藏）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_quota_notify_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        period VARCHAR(8) NOT NULL COMMENT '例 2026H2',
        proc_name VARCHAR(60) NOT NULL,
        sent_date DATE NOT NULL,
        UNIQUE KEY uq_once (period, proc_name, sent_date)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='半年專案案數提醒的發送紀錄'");

    prj_ensure_col($db, 'project', 'is_retro', "TINYINT NOT NULL DEFAULT 0 COMMENT '1=出貨後彙整（不可取消）'");
    prj_ensure_col($db, 'project', 'retro_date', "DATE NULL COMMENT '彙整日期'");
    prj_ensure_col($db, 'project', 'retro_by_name', "VARCHAR(60) NULL");
    prj_ensure_col($db, 'project', 'retro_at', "DATETIME NULL COMMENT '實際標記時間'");
    prj_ensure_col($db, 'project', 'approve_input_at', "DATETIME NULL COMMENT '核准的實際輸入時間（核准日可能是事後指定）'");
    prj_ensure_col($db, 'project', 'approve_input_by', "VARCHAR(60) NULL");

    /* 實際建立／修改時間：先加可為空的欄位（舊列維持 NULL＝無紀錄，不推算），再掛預設值 */
    foreach (['project_task', 'project_goal', 'project_cosign'] as $t) {
        $st = $db->prepare("SHOW COLUMNS FROM `$t` LIKE 'input_at'");
        $st->execute();
        if (!$st->fetchColumn()) {
            $db->exec("ALTER TABLE `$t` ADD COLUMN input_at DATETIME NULL COMMENT '實際輸入／最後修改時間（系統寫入）'");
            $db->exec("ALTER TABLE `$t` MODIFY input_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP
                       ON UPDATE CURRENT_TIMESTAMP COMMENT '實際輸入／最後修改時間（系統寫入）'");
        }
        prj_ensure_col($db, $t, 'input_by', "VARCHAR(60) NULL COMMENT '實際輸入人員'");
    }
    prj_ensure_col($db, 'project_card', 'input_by_name', "VARCHAR(60) NULL COMMENT '實際建立人（製表固定是專案負責人）'");

    prj_ensure_col($db, 'project_order', 'quote_id', "INT NULL COMMENT '事前審查採用的報價單'");
    prj_ensure_col($db, 'project_order', 'drawing_rev', "VARCHAR(40) NULL COMMENT '接單時圖面版次'");
    prj_ensure_col($db, 'project_order', 'review_by', "VARCHAR(60) NULL");
    prj_ensure_col($db, 'project_order', 'review_at', "DATETIME NULL");

    prj_ensure_col($db, 'quotation_list', 'can_process', "VARCHAR(4) NULL COMMENT '可否加工 yes/no'");
    prj_ensure_col($db, 'quotation_list', 'fixture_type', "VARCHAR(8) NULL COMMENT '治具 std/special'");
    prj_ensure_col($db, 'quotation_list', 'review_date', "DATE NULL COMMENT '可行性審查日期'");
    prj_ensure_col($db, 'quotation_list', 'reviewer_name', "VARCHAR(60) NULL COMMENT '可行性審查人'");
    prj_ensure_col($db, 'quotation_list', 'review_input_at', "DATETIME NULL");
    prj_ensure_col($db, 'quotation_list', 'review_input_by', "VARCHAR(60) NULL");

    prj_ensure_col($db, 'project_shipment', 'is_number', "VARCHAR(20) NULL COMMENT '出貨單號（重匯後用來對回）'");
    prj_ensure_col($db, 'project_shipment', 'ds_pk', "INT NULL");
    prj_ensure_col($db, 'project_shipment', 'qty', "INT NULL");

    /* 一次性：專案性質只留 P 生產／S 服務（2-GM-02 2.0 §6.11）。旗標存下來，日後管理員重新啟用不會被蓋回去 */
    if (prj_setting_get($db, 'types_ps_only_done', '') !== '1') {
        $db->exec("UPDATE project_type_opt SET is_active=0 WHERE type_code IN ('C','D')");
        prj_setting_save($db, 'types_ps_only_done', '1', '專案性質已收斂為 P/S', 'system');
    }
}

/* ══ 客戶告知紀錄 ═════════════════════════════════════════════ */

function prj_notices(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT id, method, notice_date, customer_person, note, created_by_name, created_at
                          FROM project_customer_notice
                         WHERE project_id=? AND deleted_at IS NULL ORDER BY notice_date, id");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ══ 出貨後彙整 ═══════════════════════════════════════════════ */

function prj_is_retro(?array $prj): bool { return (int)($prj['is_retro'] ?? 0) === 1; }

function prj_retro_log(PDO $db, int $projectId, string $type, string $name, string $by): void
{
    $db->prepare("INSERT INTO project_retro_log (project_id, item_type, item_name, deleted_by, deleted_at)
                  VALUES (?,?,?,?,NOW())")->execute([$projectId, $type, mb_substr($name, 0, 300), $by]);
}

function prj_retro_deleted(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT item_type, item_name, deleted_by, deleted_at FROM project_retro_log
                         WHERE project_id=? ORDER BY id");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 本專案料號在訂單日之後的第一筆出貨日（用來提醒「出貨後才建立、卻沒標彙整」） */
function prj_first_ship_date(PDO $db, int $projectId): ?string
{
    $st = $db->prepare("SELECT MIN(s.Order_date) FROM project_order po
                          JOIN order_track o ON o.Order_id=po.order_id
                          JOIN is_list s ON s.d_setting_id=o.d_id_ID AND s.Order_date>=o.Order_date
                         WHERE po.project_id=?");
    $st->execute([$projectId]);
    return $st->fetchColumn() ?: null;
}

/* ══ 事前審查 ═════════════════════════════════════════════════ */

/** 每張專案訂單一組：報價審查（取自所選報價單）＋訂單審查。查不到的欄位回 null，畫面顯示「無紀錄」 */
function prj_pre_reviews(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT po.order_id, po.quote_id, po.drawing_rev, po.review_by, po.review_at,
                               o.Order_oo, o.quote_no AS order_quote_no, o.d_id AS part_no, o.d_id_ID AS ds_pk,
                               o.Order_date, o.Qty, o.Delivery_date
                          FROM project_order po JOIN order_track o ON o.Order_id=po.order_id
                         WHERE po.project_id=? ORDER BY o.Order_date, o.Order_id");
    $st->execute([$projectId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $cands = [];
        if ((int)$r['ds_pk'] > 0) {
            $q = $db->prepare("SELECT DISTINCT q.quote_id, q.quote_no, q.quote_date
                                 FROM quotation_item i JOIN quotation_list q ON q.quote_id=i.quote_id
                                WHERE i.d_setting_d_id=? ORDER BY q.quote_date DESC, q.quote_id DESC LIMIT 30");
            $q->execute([(int)$r['ds_pk']]);
            $cands = $q->fetchAll(PDO::FETCH_ASSOC);
        }
        $quote = null;
        $sel = (int)$r['quote_id'];
        $no  = trim((string)$r['order_quote_no']);   // 訂單本身有綁報價單就用它，沒有不代挑
        if ($sel > 0 || $no !== '') {
            $q = $db->prepare("SELECT quote_id, quote_no, quote_date, can_process, fixture_type, review_date, reviewer_name
                                 FROM quotation_list WHERE " . ($sel > 0 ? 'quote_id=?' : 'quote_no=?') . " LIMIT 1");
            $q->execute([$sel > 0 ? $sel : $no]);
            $quote = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $r['quote'] = $quote;
        $r['quote_candidates'] = $cands;
    }
    unset($r);
    return $rows;
}

/* ══ 缺件負責單位 ═════════════════════════════════════════════ */

/** key => 部門名稱（沒設定或部門已刪除＝空字串，畫面顯示「未設定」） */
function prj_missing_owners(PDO $db): array
{
    $cfg = json_decode(prj_setting_get($db, 'missing_owner_depts', ''), true) ?: [];
    $names = [];
    foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d) $names[(int)$d['id']] = $d['name'];
    $out = [];
    foreach (PRJ_MISS_KEYS as $k => $lbl) $out[$k] = (string)($names[(int)($cfg[$k] ?? 0)] ?? '');
    return $out;
}

/* ══ 首件後建立 ═══════════════════════════════════════════════ */

/**
 * PFMEA／SOP／SIP 的「系統建檔日」晚於首件通過日。
 * 回傳 ['pfmea'=>[ds_pk=>建檔日], 'sop'=>[...], 'sip'=>[...]]；只列晚於首件的。
 * 建檔日取最早的那一份：只要有任何一份在首件前就存在，就不標。
 */
function prj_docs_after_fai(PDO $db, int $projectId, ?string $passDate): array
{
    $out = ['pfmea' => [], 'sop' => [], 'sip' => []];
    if (!$passDate) return $out;
    $parts = $db->prepare("SELECT ds_pk FROM project_part WHERE project_id=?");
    $parts->execute([$projectId]);
    $bind = $db->prepare("SELECT doc_id FROM project_ss_bind WHERE project_id=? AND (ds_pk=0 OR ds_pk=?)");
    $procs = $db->prepare("SELECT DISTINCT process_no FROM project_process WHERE project_id=? AND ds_pk=? AND process_no>0");
    $scope = prj_scope_process_ids(prj_get($db, $projectId));
    foreach (array_map('intval', $parts->fetchAll(PDO::FETCH_COLUMN)) as $pk) {
        try {
            $st = $db->prepare("SELECT MIN(DATE(created_at)) FROM pfmea_doc WHERE is_deleted=0 AND part_d_id=?");
            $st->execute([$pk]);
            $d = (string)$st->fetchColumn();
            if ($d !== '' && $d > $passDate) $out['pfmea'][$pk] = $d;
        } catch (Throwable $e) {}
        try {
            $bind->execute([$projectId, $pk]);
            $ids = array_map('intval', $bind->fetchAll(PDO::FETCH_COLUMN));
            $procs->execute([$projectId, $pk]);
            $nos = array_values(array_filter(array_map('intval', $procs->fetchAll(PDO::FETCH_COLUMN)),
                                             static fn($n) => prj_in_scope($scope, $n)));
            foreach (['sop' => "kind<>'sip'", 'sip' => "kind='sip'"] as $k => $kw) {
                $w = ["(scope='part' AND part_d_id=" . $pk . ")"];
                if ($ids) $w[] = 'doc_id IN (' . implode(',', $ids) . ')';
                if ($nos) { require_once __DIR__ . '/sopsip_lib.php'; $w[] = ss_proc_match_sql($db, 'doc_id', $nos); }
                $d = (string)$db->query("SELECT MIN(DATE(created_at)) FROM ss_doc
                                          WHERE is_deleted=0 AND $kw AND (" . implode(' OR ', $w) . ")")->fetchColumn();
                if ($d !== '' && $d > $passDate) $out[$k][$pk] = $d;
            }
        } catch (Throwable $e) {}
    }
    return $out;
}

/* ══ 日期矛盾（只警示，不修正） ═══════════════════════════════ */

function prj_date_warnings(PDO $db, int $projectId): array
{
    $d = static fn($v) => str_replace('-', '.', substr((string)$v, 0, 10));
    $st = $db->prepare("SELECT MIN(s.Order_date) FROM project_order po
                          JOIN order_track o ON o.Order_id=po.order_id
                          JOIN is_list s ON s.d_setting_id=o.d_id_ID AND s.Order_date>=o.Order_date
                         WHERE po.project_id=?");
    $st->execute([$projectId]);
    $ship = (string)$st->fetchColumn();
    $out = [];
    if ($ship === '') return $out;

    $st = $db->prepare("SELECT process_name, outsource_date, return_date FROM project_process
                         WHERE project_id=? AND source='bom' ORDER BY bom_sn");
    $st->execute([$projectId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $x = (string)($r['return_date'] ?: $r['outsource_date']);
        if ($x !== '' && $x > $ship) {
            $out[] = '出貨日 ' . $d($ship) . ' 早於「' . $r['process_name'] . '」的'
                   . ($r['return_date'] ? '回廠日 ' : '發包日 ') . $d($x);
        }
    }
    $fai = (string)prj_fai_pass_date($db, $projectId);
    if ($fai !== '' && $fai > $ship) $out[] = '出貨日 ' . $d($ship) . ' 早於首件通過日 ' . $d($fai);
    $st = $db->prepare("SELECT task_name, act_end FROM project_task WHERE project_id=? AND act_end>?
                         AND (task_name LIKE '%最終檢驗%' OR task_name LIKE '%整批%' OR task_kind IN ('massqc','mass','finalqc'))");
    $st->execute([$projectId, $ship]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = '出貨日 ' . $d($ship) . ' 早於任務「' . $r['task_name'] . '」的實際完成日 ' . $d($r['act_end']);
    }
    return $out;
}

/* ══ 每半年各稽核製程至少一案 ═════════════════════════════════ */

const PRJ_QUOTA_FROM = '2027-01-01';   // 使用者指定：2027 年起算（上半年 1/1~6/30、下半年 7/1~12/31）

/** 稽核製程名稱全部清單（設定畫面的勾選項） */
function prj_quota_process_options(PDO $db): array
{
    require_once __DIR__ . '/order_as_tag_lib.php';
    $out = [];
    foreach (ot_astag_audit_process_nos($db) as $info) foreach ((array)$info['tags'] as $nm) $out[(string)$nm] = true;
    return array_keys($out);
}

/** 要檢查案數的製程名稱（管理員勾選） */
function prj_quota_processes(PDO $db): array
{
    return array_values(array_filter(array_map('trim', explode(',', prj_setting_get($db, 'quota_processes', '齒研,插齒')))));
}

/** 管理員可設定：啟用、每半年第幾個月第幾日開始提醒、之後每幾天一次 */
function prj_quota_config(PDO $db): array
{
    return [
        'enabled'     => prj_setting_get($db, 'quota_enabled', '1') === '1',
        'start_month' => max(1, min(6, (int)prj_setting_get($db, 'quota_start_month', '4'))),
        'start_day'   => max(1, min(28, (int)prj_setting_get($db, 'quota_start_day', '1'))),
        'repeat_days' => max(1, min(180, (int)prj_setting_get($db, 'quota_repeat_days', '14'))),
    ];
}

/**
 * 回傳 ['period'=>'2026H2','from','to','rows'=>[['name'=>'齒研','count'=>2,'projects'=>[...]], …]]
 * 稽核製程沿用訂單追蹤設定；案子歸屬看專案起日（接單日）；只算已核准／已結案。
 */
function prj_quota_status(PDO $db, string $today): array
{
    require_once __DIR__ . '/order_as_tag_lib.php';
    $y = (int)substr($today, 0, 4);
    $h = ((int)substr($today, 5, 2) <= 6) ? 1 : 2;
    $from = $y . ($h === 1 ? '-01-01' : '-07-01');
    $to   = $y . ($h === 1 ? '-06-30' : '-12-31');

    $nameOf = [];   // process_no => 稽核製程名稱
    foreach (ot_astag_audit_process_nos($db) as $no => $info) {
        foreach ((array)$info['tags'] as $nm) $nameOf[(int)$no] = (string)$nm;
    }
    $want = prj_quota_processes($db);
    $nameOf = array_filter($nameOf, static fn($nm) => in_array($nm, $want, true));
    $rows = [];
    foreach (array_unique(array_values($nameOf)) as $nm) $rows[$nm] = ['name' => $nm, 'count' => 0, 'projects' => []];

    $st = $db->prepare("SELECT project_id, project_no, scope_process_no FROM project
                         WHERE is_deleted=0 AND status IN ('approved','closed') AND start_date BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $pp = $db->prepare("SELECT DISTINCT process_no FROM project_process WHERE project_id=?");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $nos = prj_scope_process_ids($p);
        if (!$nos) {
            $pp->execute([(int)$p['project_id']]);
            $nos = array_map('intval', $pp->fetchAll(PDO::FETCH_COLUMN));
        }
        $hit = [];
        foreach ($nos as $n) if (isset($nameOf[(int)$n])) $hit[$nameOf[(int)$n]] = true;
        foreach (array_keys($hit) as $nm) { $rows[$nm]['count']++; $rows[$nm]['projects'][] = $p['project_no']; }
    }
    $c = prj_quota_config($db);
    $remindOn = date('Y-m-d', mktime(0, 0, 0, ($h === 1 ? 0 : 6) + $c['start_month'], $c['start_day'], $y));
    return ['active' => $from >= PRJ_QUOTA_FROM, 'remind_on' => $remindOn,
            'period' => $y . 'H' . $h, 'label' => $y . ($h === 1 ? ' 上半年' : ' 下半年'),
            'from' => $from, 'to' => $to, 'rows' => array_values($rows)];
}

/** 提醒收件人（模組設定；沒設定＝專案負責人順序的第一位） */
function prj_quota_recipients(PDO $db): array
{
    $ids = array_values(array_filter(array_map('intval', explode(',', prj_setting_get($db, 'quota_notify_users', '')))));
    if (!$ids) {
        $ord = json_decode(prj_setting_get($db, 'owner_order', ''), true) ?: [];
        if ($ord) $ids = [(int)$ord[0]];
    }
    return $ids;
}
