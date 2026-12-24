<?php
/**
 * 製令號碼導向：未完工(仍在 BOM 總覽範圍) → OreadyReply_ForPm_BaseOfTime.php?bom_only=
 *               否則（已完工／結案）          → OreadyReply_completed_query.php?bom=
 * 由「訂單履約與成本」頁的製令號碼連結（另開新分頁）呼叫。
 */
session_start();
if (!isset($_SESSION['userName'])) { header("Location:../../index.php"); exit; }
include_once '../../src/common/DBConnection.php';
$bom = (string)($_GET['bom'] ?? '');
if (!preg_match('/^[A-Za-z0-9\-]{3,40}$/', $bom)) { http_response_code(400); echo '製令號碼格式錯誤'; exit; }
$db = (new DBConnection())->getPDO();
$st = $db->prepare("SELECT COUNT(*) FROM bom WHERE bom = ? AND d_id <> '' AND processing_state IS NULL");
$st->execute([$bom]);
if ((int)$st->fetchColumn() > 0) header('Location: ../pm/OreadyReply_ForPm_BaseOfTime.php?bom_only=' . rawurlencode($bom));
else header('Location: ../pm/OreadyReply_completed_query.php?bom=' . rawurlencode($bom));
exit;
