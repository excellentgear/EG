<?php
/**
 * 傳票覆核 — 唯一實作（請款傳票 acc_voucher／收款傳票·入帳傳票 acc_rcpt_voucher／付款傳票 acc_pay_voucher 共用）。
 *
 * 覆核後傳票鎖定（才會用來產出資產負債表）：不可修改、不可作廢、不可簽章異動。
 * 只有「覆核人員」(role_code acc_reviewer，會計模組) 或系統管理員可以覆核／取消覆核；
 * 取消覆核後才可修改，改完再重新覆核。覆核人員與日期存在傳票上（reviewed_by／reviewed_at）。
 * 合併傳票（同一 batch_id 的多列）一起覆核、一起取消。
 */
require_once __DIR__ . '/acc_lib.php';

/** kind => [表名, 主鍵, 批次欄位或 null, 有效狀態值] */
function acc_vr_kinds(): array
{
    return ['voucher' => ['acc_voucher', 'voucher_id', null, 'open'],
            'rcpt'    => ['acc_rcpt_voucher', 'rv_id', 'batch_id', 'ok'],
            'pay'     => ['acc_pay_voucher', 'pv_id', 'batch_id', 'ok']];
}

function acc_vr_ensure(PDO $db, string $kind): void
{
    static $done = [];
    if (isset($done[$kind])) return;
    $k = acc_vr_kinds()[$kind] ?? null; if (!$k) return;
    $t = $k[0];
    if (!$db->query("SHOW TABLES LIKE '$t'")->fetchColumn()) return;
    $have = [];
    foreach ($db->query("SHOW COLUMNS FROM $t")->fetchAll(PDO::FETCH_ASSOC) as $c) $have[$c['Field']] = 1;
    if (!isset($have['reviewed_by']) || !isset($have['reviewed_at'])) {
        if ($db->inTransaction()) return;   // DDL 會隱式 commit，交易中不做，下次請求再補
        if (!isset($have['reviewed_by'])) $db->exec("ALTER TABLE $t ADD COLUMN reviewed_by VARCHAR(30) NULL COMMENT '覆核人員（登入帳號）'");
        if (!isset($have['reviewed_at'])) $db->exec("ALTER TABLE $t ADD COLUMN reviewed_at DATETIME NULL COMMENT '覆核時間'");
    }
    if ($kind !== 'voucher' && !isset($have['stale']) && !$db->inTransaction())
        $db->exec("ALTER TABLE $t ADD COLUMN stale TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=對應的收款／付款單已修改，傳票需要重作'");
    $done[$kind] = true;
    static $role = false;
    if (!$role) {
        $role = true;
        $q = $db->prepare("SELECT 1 FROM roles WHERE role_code='acc_reviewer' AND module=?"); $q->execute([ACC_MODULE]);
        if (!$q->fetchColumn())
            $db->prepare("INSERT INTO roles (role_code, role_name, module, is_system, note, created_at) VALUES ('acc_reviewer','覆核人員',?,0,'覆核／取消覆核傳票（覆核後傳票鎖定，不可修改）',NOW())")->execute([ACC_MODULE]);
    }
}

function acc_vr_cname(PDO $db, ?string $uname): string
{
    $uname = trim((string)$uname); if ($uname === '') return '';
    try { $q = $db->prepare("SELECT user_cname FROM user WHERE user_uname=? LIMIT 1"); $q->execute([$uname]); $n = (string)$q->fetchColumn(); return $n !== '' ? $n : $uname; }
    catch (Throwable $e) { return $uname; }
}

/** 覆核資訊：['by'=>姓名,'date'=>Y-m-d,'at'=>datetime] 或 null（未覆核） */
function acc_vr_info(PDO $db, string $kind, int $id): ?array
{
    $k = acc_vr_kinds()[$kind] ?? null; if (!$k || $id <= 0) return null;
    acc_vr_ensure($db, $kind);
    try {
        $q = $db->prepare("SELECT reviewed_by, reviewed_at FROM {$k[0]} WHERE {$k[1]}=?"); $q->execute([$id]);
    } catch (Throwable $e) { return null; }
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r || trim((string)$r['reviewed_by']) === '') return null;
    return ['by' => acc_vr_cname($db, $r['reviewed_by']), 'date' => substr((string)$r['reviewed_at'], 0, 10), 'at' => (string)$r['reviewed_at']];
}

/** 已覆核就回鎖定訊息（呼叫端：修改／作廢／簽章前先問），未覆核回 null */
function acc_vr_lock(PDO $db, string $kind, int $id): ?string
{
    $i = acc_vr_info($db, $kind, $id);
    return $i ? '此傳票已於 ' . str_replace('-', '.', $i['date']) . ' 由 ' . $i['by'] . ' 覆核鎖定，請先由覆核人員取消覆核才能修改' : null;
}

/**
 * 收款單／付款單被修改（含沖帳）後呼叫：把它已開的傳票標成「需要重作」。
 * 回傳已覆核而不能改的傳票訊息（呼叫端在修改「之前」用 acc_vr_edit_lock 先擋）。
 */
function acc_vr_mark_stale(PDO $db, string $kind, int $docId): void
{
    if ($docId <= 0 || !in_array($kind, ['rcpt', 'pay'], true)) return;
    acc_vr_ensure($db, $kind);
    if ($kind === 'rcpt') $db->prepare("UPDATE acc_rcpt_voucher SET stale=1 WHERE receipt_id=? AND status='ok'")->execute([$docId]);
    else $db->prepare("UPDATE acc_pay_voucher SET stale=1 WHERE payment_id=? AND status='ok'")->execute([$docId]);
}

/** 這張收款／付款單的傳票若已覆核就不可修改（要先取消覆核）；未覆核回 null（可修改，修改後傳票標「需重作」） */
function acc_vr_edit_lock(PDO $db, string $kind, int $docId): ?string
{
    if ($docId <= 0 || !in_array($kind, ['rcpt', 'pay'], true)) return null;
    acc_vr_ensure($db, $kind);
    $t = $kind === 'rcpt' ? 'acc_rcpt_voucher' : 'acc_pay_voucher'; $c = $kind === 'rcpt' ? 'receipt_id' : 'payment_id'; $pk = $kind === 'rcpt' ? 'rv_id' : 'pv_id';
    $q = $db->prepare("SELECT $pk FROM $t WHERE $c=? AND status='ok' AND reviewed_by IS NOT NULL AND reviewed_by<>'' LIMIT 1"); $q->execute([$docId]);
    $id = (int)$q->fetchColumn();
    return $id > 0 ? acc_vr_lock($db, $kind, $id) : null;
}

/** 覆核／取消覆核（$on=true 覆核）；合併傳票整批一起 */
function acc_vr_set(PDO $db, string $kind, int $id, bool $on, string $uname): array
{
    $k = acc_vr_kinds()[$kind] ?? null; if (!$k) return ['success' => false, 'message' => '傳票類型不正確'];
    acc_vr_ensure($db, $kind);
    [$t, $pk, $bc, $stOk] = $k;
    $q = $db->prepare("SELECT " . ($bc ? $bc : "NULL") . " AS b, status FROM $t WHERE $pk=?"); $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['success' => false, 'message' => '找不到傳票'];
    if ((string)$r['status'] !== $stOk) return ['success' => false, 'message' => '已作廢的傳票不可覆核'];
    $cur = acc_vr_info($db, $kind, $id);
    if ($on && $cur) return ['success' => false, 'message' => '此傳票已覆核（' . $cur['by'] . '），請重新整理'];
    if (!$on && !$cur) return ['success' => false, 'message' => '此傳票尚未覆核，請重新整理'];
    $where = ($bc && (int)$r['b'] > 0) ? "$bc=" . (int)$r['b'] . " AND status='$stOk'" : "$pk=" . (int)$id;
    if ($on) $db->prepare("UPDATE $t SET reviewed_by=?, reviewed_at=NOW() WHERE $where")->execute([$uname]);
    else     $db->exec("UPDATE $t SET reviewed_by=NULL, reviewed_at=NULL WHERE $where");
    return ['success' => true, 'message' => $on ? '已覆核，傳票已鎖定' : '已取消覆核，傳票可修改', 'review' => acc_vr_info($db, $kind, $id)];
}
