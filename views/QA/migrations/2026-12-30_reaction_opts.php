<?php
/**
 * 把審查範本裡的反應計畫文字補進常用語主檔 cp_reaction_opt（SOP／SIP 與管制計畫共用）。
 * 只新增不存在的，不動既有列與預設值；可重複執行。
 */
if (PHP_SAPI !== 'cli') exit('CLI only');
require __DIR__ . '/../../../src/common/DBConnection.php';
$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$texts = [
    '暫停收料，隔離並通知客戶／業務確認',
    '標示異常隔離，停止入庫並通知客戶／業務確認處置',
    '標示異常隔離，拍照存證並通知客戶／業務確認',
    '重新清潔基準面與校正偏擺，合格後方可開機加工',
    '立即停機、隔離前次抽檢後可疑品、調整補償或修整砂輪，複測合格方可續做；異常開立 NCR',
    '立即停機、隔離可疑品、確認砂輪修整與參數，複測合格方可續做；異常開立 NCR',
    '立即停機、隔離可疑品、修整砂輪或調整參數，複測合格方可續做；異常開立 NCR',
    '立即停機、隔離可疑品、調整螺旋角補償，複測合格方可續做；異常開立 NCR',
    '立即停機、隔離可疑品、檢查對齒與裝夾，複測合格方可續做；異常開立 NCR',
    '立即停機、隔離可疑品、檢查冷卻液/砂輪平衡狀態，複測合格方可續做；異常開立 NCR',
    '退回重新吹屑／清潔並補塗防鏽油，確認合格後始得移至成品量測',
    '隔離不合格品並開立 NCR，追查同批可疑品；通知主管評估重磨或報廢',
    '隔離並補測產出完整報告，確認合格方可放行包裝',
    '暫停包裝，退回重檢或隔離異常品並通知主管',
    '暫停包裝，更換破損包材並重新執行防鏽防撞防護',
    '暫停封箱，重新列印並核對正確標籤後黏貼',
    '暫停出貨，重新清點補件或更正文件後始得放行',
];

$has  = $db->prepare("SELECT COUNT(*) FROM cp_reaction_opt WHERE opt_text=?");
$ins  = $db->prepare("INSERT INTO cp_reaction_opt (opt_text, sort_order, is_active, is_default) VALUES (?,?,1,0)");
$sort = (int)$db->query("SELECT COALESCE(MAX(sort_order),0) FROM cp_reaction_opt")->fetchColumn();
$n = 0;
foreach ($texts as $t) {
    $has->execute([$t]);
    if ($has->fetchColumn()) continue;
    $ins->execute([$t, ++$sort]);
    $n++;
}
echo "新增 {$n} 筆反應計畫常用語\n";
