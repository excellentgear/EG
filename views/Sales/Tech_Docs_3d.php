<?php
/**
 * 技術文件 3D 檢視（2026-12-23）— 入口：技術文件列表點 3D 檔（stp/step/stl/obj/igs/iges/ipt/x_t）
 * 檢視器與圖面查閱／料號主檔同一套（o3dv）；ipt/x_t 由 API 先轉成 STEP（沿用 inventor_preview_lib）。
 * 本頁只讀，權限與可見度（私人只有上傳者）沿用 tech_doc_lib 的判定。
 */
ini_set('session.gc_maxlifetime', 43200);
session_set_cookie_params(43200);
session_start();
if (!isset($_SESSION['userName'])) { header("Location:../../index.php"); exit; }
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
require_once '../../src/common/tech_doc_lib.php';

$db  = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
$err = ''; $doc = null; $ext = '';
if (!td_can_use($db, $uid)) $err = '沒有使用技術文件的權限';
else {
    td_ensure($db);
    $doc = td_fetch_visible($db, $uid, (int)($_GET['id'] ?? 0));
    if (!$doc || (int)$doc['is_group'] === 1) $err = '找不到這個檔案';
    else {
        $ext = strtolower(pathinfo($doc['orig_name'], PATHINFO_EXTENSION));
        if (!td_is_3d($ext)) $err = '這不是 3D 檔案';
    }
}
$conv = in_array($ext, td_3d_convert(), true);
$loadName = $doc ? ($conv ? pathinfo($doc['orig_name'], PATHINFO_FILENAME) . '.stp' : $doc['orig_name']) : '';
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($doc ? $doc['title'] : '3D 檢視', ENT_QUOTES, 'UTF-8') ?></title>
<link rel="stylesheet" href="../../resource/js/o3dv.min.css">
<style>
html,body { height:100%; margin:0; background:#F6F1EA; font-family:"Microsoft JhengHei",sans-serif; color:#4A3524; }
.bar { height:38px; line-height:38px; padding:0 14px; background:#F7E0BD; font-weight:600; display:flex; gap:10px; align-items:center; }
.bar a { color:#4A3524; font-weight:normal; font-size:12px; border:1px solid #E4D3BC; background:#fff; border-radius:12px; padding:0 10px; line-height:22px; text-decoration:none; }
#v { position:absolute; top:38px; left:0; right:0; bottom:0; }
.msg { position:absolute; z-index:5; top:38px; left:0; right:0; bottom:0; display:flex; align-items:center; justify-content:center; color:#a08a6f; font-size:14px; }
</style>
</head>
<body>
<div class="bar"><span style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars($doc ? $doc['title'] : '3D 檢視', ENT_QUOTES, 'UTF-8') ?></span>
<?php if ($doc): ?><a href="../../src/store/TechDocs_API.php?action=file&id=<?= (int)$doc['id'] ?>&dl=1">下載原檔</a><?php endif; ?></div>
<?php if ($err): ?>
<div class="msg"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
<?php else: ?>
<div class="msg" id="loading"><?= $conv ? '正在轉換 3D 模型（第一次約需 10 秒）…' : '載入 3D 模型…' ?></div>
<div id="v"></div>
<script src="../../resource/js/o3dv.min.js"></script>
<script>
(function(){
  var url = '../../src/store/TechDocs_API.php?action=model&id=<?= (int)$doc['id'] ?>';
  var name = <?= json_encode($loadName, JSON_UNESCAPED_UNICODE) ?>;
  var box = document.getElementById('v'), ld = document.getElementById('loading');
  function fail(m){ ld.style.display='flex'; ld.textContent = m; }
  if (typeof OV === 'undefined') { fail('3D 檢視器尚未載入，請稍後再試'); return; }
  var viewer = null;
  window.addEventListener('resize', function(){ if (viewer && viewer.Resize) viewer.Resize(); });
  fetch(url, {credentials:'same-origin'})
    .then(function(r){ if (!r.ok) throw new Error('HTTP '+r.status); return r.blob(); })
    .then(function(b){
      ld.style.display='none';
      viewer = new OV.EmbeddedViewer(box, {
        backgroundColor: new OV.RGBAColor(248, 249, 250, 255),
        defaultColor: new OV.RGBColor(180, 180, 180),
        edgeSettings: new OV.EdgeSettings(false, new OV.RGBColor(0,0,0), 1)
      });
      viewer.LoadModelFromFileList([new File([b], name)]);
      setTimeout(function(){ if (viewer.Resize) viewer.Resize(); }, 150);
      setTimeout(function(){ if (viewer.Resize) viewer.Resize(); }, 600);
    })
    .catch(function(e){ fail('3D 模型載入失敗（' + e.message + '）' + <?= $conv ? "'；轉檔暫時無法使用時請改下載原檔'" : "''" ?>); });
})();
</script>
<?php endif; ?>
</body>
</html>
