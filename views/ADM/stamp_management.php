<?php
// 圖章管理 — 清冊登記（AS9100 圖章管理紀錄）＋ 掃描實體章上傳（去背＋日期帶框選）
// 印模：resource/js/eg_stamp.js（報價單/CAR/AS表單簽核同一套章）；掃描章上傳後三處簽核顯示自動改壓真章。
// 權限：檢閱=所有登入者；登記/上傳/停用/刪除=管理者 or「圖章管理員」角色（user_permissions.php 指派，module=stamp）。
session_start();
if (!isset($_SESSION['userName'])) { header("Location:../../index.php"); exit; }
include_once '../../src/common/_config.php';
include ("../../src/common/DBConnection.php");
$db = (new DBConnection())->getPDO();
$ownCompany = '';
try {
    $r = $db->query("SELECT customer_full, customer FROM customer_list WHERE is_own_company=1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($r) $ownCompany = $r['customer_full'] ?: ($r['customer'] ?? '');
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>圖章管理 | 清冊登記與掃描章</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
  html{overflow-x:hidden;}
  .right_col{background:#efe7da;font-family:"Microsoft JhengHei","微軟正黑體",Arial,sans-serif;color:#3a2a17;padding:16px;min-height:100vh;}
  .panel-warm{max-width:1100px;margin:0 auto 16px;background:#fff;border:1px solid #d8c19a;border-radius:6px;padding:14px 18px;box-shadow:0 2px 8px rgba(90,61,30,.12);}
  .panel-warm h4{margin:0 0 10px;font-size:15px;color:#7a4e17;border-bottom:2px solid #f0a24b;padding-bottom:6px;}
  table.list{width:100%;border-collapse:collapse;font-size:13px;}
  table.list th{background:#f7e0bd;color:#5a3d1e;padding:6px 8px;border:1px solid #e0cba0;}
  table.list td{padding:5px 8px;border:1px solid #e8d9b8;vertical-align:middle;}
  .status-chip{display:inline-block;padding:1px 8px;border-radius:9px;font-size:11px;font-weight:bold;}
  .st-active{background:#f7e0bd;color:#5a3d1e;} .st-revoked{background:#e8dcc3;color:#8a7455;}
  input[type=number]::-webkit-inner-spin-button,input[type=number]::-webkit-outer-spin-button{-webkit-appearance:none;margin:0;}
  input[type=number]{-moz-appearance:textfield;appearance:textfield;}
  .pager{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:6px;}
  .pager .btn{min-width:30px;}
  /* 日期帶框選 */
  #bandBox{position:relative;width:300px;height:300px;border:1px solid #d8c19a;background:
      repeating-conic-gradient(#f3ece0 0 25%, #fff 0 50%) 0 0/20px 20px;user-select:none;margin:0 auto;}
  #bandBox img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;pointer-events:none;}
  .band-line{position:absolute;left:0;right:0;height:0;border-top:2px dashed #dd5138;cursor:ns-resize;}
  .band-line::after{content:attr(data-lb);position:absolute;right:2px;top:-16px;font-size:11px;color:#dd5138;background:rgba(255,255,255,.85);padding:0 3px;border-radius:3px;}
  .band-shade{position:absolute;left:0;right:0;background:rgba(240,162,75,.18);pointer-events:none;}
  #roleBadge{float:right;font-size:12px;color:#7a4e17;font-weight:normal;}
  #roleBadge .fa-question-circle{cursor:pointer;color:#f0a24b;font-size:14px;}
  /* 內頁頁籤（暖色系） */
  .warm-tabs{list-style:none;margin:0 0 12px;padding:0;display:flex;gap:4px;border-bottom:2px solid #f0a24b;}
  .warm-tabs li{padding:6px 16px;font-size:13.5px;font-weight:bold;color:#8a7455;background:#f3ece0;border:1px solid #e0cba0;border-bottom:none;border-radius:6px 6px 0 0;cursor:pointer;user-select:none;}
  .warm-tabs li.active{background:#f0a24b;color:#4a2c0a;}
  .warm-tabs li:hover:not(.active){background:#f7e0bd;color:#5a3d1e;}
  /* 新增登記＋篩選列凍結（捲動清冊時固定在上方） */
  #stickyBar{position:sticky;top:0;z-index:30;background:#fff;padding-top:2px;box-shadow:0 4px 6px -4px rgba(90,61,30,.25);}
  /* 模板設計器分割列表格：欄位窄，縮小格內留白讓數字完整顯示，不被截斷 */
  #tplRowsTbl td{padding:3px 4px;}
  #tplRowsTbl input[type=number]{padding:3px 2px;text-align:center;font-size:12px;}
  #tplRowsTbl select{padding:3px 2px;font-size:12px;}
  .page-help-btn{margin-left:4px;}
  @media print{ .page-help-btn{display:none!important;} }
</style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
<?php include '../partPage/sideAndTopBarMenu.html' ?>
<div class="right_col" role="main">

<div class="panel-warm">
  <h4><i class="fa fa-certificate"></i> 圖章管理
    <span id="roleBadge">
      <button class="btn btn-info btn-xs" id="btnBatchAdd" style="display:none;" title="多選部門全選成員，可跨模板一次建立多種章"><i class="fa fa-object-group"></i> 批次建立</button>
      <button class="btn btn-default btn-xs" id="btnCheckIssueDate" style="display:none;" title="比對持有人最早一次實際核准的日期，找出登記得不合理的核發日期"><i class="fa fa-stethoscope"></i> 核發日期健檢</button>
      <button class="btn btn-default btn-xs" id="btnSettings" style="display:none;" data-toggle="modal" data-target="#settingsModal"><i class="fa fa-cog"></i> 設定</button>
      <button class="btn btn-default btn-xs page-help-btn" id="btnPageHelp"><i class="fa fa-book"></i> 使用說明</button>
      　目前角色：<strong id="myRole">…</strong>　<i class="fa fa-question-circle" data-toggle="modal" data-target="#permModal" title="權限說明"></i></span>
  </h4>
  <div id="noPermMsg" style="display:none;padding:18px;text-align:center;color:#8a7455;font-size:14px;">
    <i class="fa fa-lock" style="font-size:26px;color:#f0a24b;"></i><br>
    您沒有圖章清冊的檢閱權限。<br>
    <span style="font-size:12px;">為避免圖章被瀏覽轉存，清冊僅開放「圖章檢閱」「圖章管理員」角色與管理者。如有需要請洽管理者至「人員權限設定 → 圖章管理」指派。</span>
  </div>
  <div id="mainArea">
  <ul class="warm-tabs">
    <li class="active" data-tab="reg"><i class="fa fa-list-alt"></i> 圖章清冊（核發/停用登記）</li>
    <li data-tab="tpl"><i class="fa fa-magic"></i> 線上圖章設計（模板）</li>
  </ul>
  <div id="tab-reg">
  <div id="stickyBar">
  <div id="addBar" style="display:none;margin-bottom:10px;padding:8px;background:#fdf6ea;border:1px solid #e8d9b8;border-radius:4px;">
    <strong style="color:#7a4e17;"><i class="fa fa-plus-circle"></i> 新增登記：</strong>
    模板 <select id="addTpl" class="form-control input-sm" style="width:150px;display:inline-block;" title="選模板，種類自動帶入（模板請到「線上圖章設計」頁建立）"></select>
    種類：<span id="addTypeShow" class="text-muted" style="font-size:12.5px;">（請先選模板）</span>
    <select id="addType" style="display:none;"></select>
    <span id="addKindWrap">
      對象別 <select id="addKind" class="form-control input-sm" style="width:96px;display:inline-block;" title="此種類允許的持有對象"></select>
    </span>
    <span id="wrapAddUser" style="display:none;vertical-align:top;"><select id="addUser" class="form-control input-sm" style="width:140px;" data-eg-filter="輸入姓名篩選…"></select></span>
    <span id="wrapAddDept" style="display:none;vertical-align:top;"><select id="addDept" class="form-control input-sm" style="width:140px;" data-eg-filter="輸入課室篩選…"></select></span>
    <span id="wrapAddDeptUser" style="display:none;vertical-align:top;"><select id="addDeptUser" class="form-control input-sm" style="width:140px;" title="僅列出該部門的在職人員" data-eg-filter="輸入姓名篩選…"></select></span>
    <select id="addPosition" class="form-control input-sm" style="width:120px;display:none;" title="該部門的職稱（現任者異動蓋章自動帶新任者）"></select>
    <input type="date" id="addDate" class="form-control input-sm" style="width:150px;display:inline-block;" max="9999-12-31">
    <input type="text" id="addNote" class="form-control input-sm" style="width:180px;display:inline-block;" placeholder="備註（選填）">
    <button class="btn btn-primary btn-sm" id="btnAdd"><i class="fa fa-plus"></i> 登記核發</button>
    <div class="text-muted" style="font-size:12px;margin-top:4px;">同一持有對象＋同一「模板」，同時只能有一筆「使用中」；同種類不同模板可同時持有。各種類可綁定的持有對象請按右上「設定」維護。</div>
  </div>
  <!-- 需留意的人員（新進還沒登記圖章／復職後待人工建立）。使用者 2026-10-16 要求常駐提示：
       原本只有員工管理存檔後 confirm 問一次，按掉就沒有第二次提醒。沒有要處理的就整區不出現。 -->
  <div id="attnBar" style="display:none;margin-bottom:10px;padding:8px 10px;background:#FFF3DF;
       border:1px solid #e8d9b8;border-left:4px solid #F0A24B;border-radius:4px;">
    <strong style="color:#8a5a1a;"><i class="fa fa-exclamation-triangle"></i>
      需留意：<span id="attnCnt">0</span> 位人員應該登記圖章卻還沒有</strong>
    <button class="btn btn-default btn-xs" id="btnAttnToggle" style="margin-left:8px;">展開／收合</button>
    <button class="btn btn-default btn-xs" id="btnAttnNoNeed" style="margin-left:4px;">已標記為不需要圖章的人員</button>
    <div id="attnBody" style="margin-top:8px;display:none;"></div>
    <div class="text-muted" style="font-size:11.5px;margin-top:4px;">
      不需要圖章的人員（例如不會在單據上簽章的現場人員）請按該列「不需要」，之後就不再出現在這裡，
      避免這個提示變成每天看到卻沒人處理的雜訊。</div>
  </div>
  <div id="batchDateBar" style="display:none;margin-bottom:10px;padding:8px;background:#fdf6ea;border:1px solid #e8d9b8;border-radius:4px;">
    <strong style="color:#7a4e17;"><i class="fa fa-calendar"></i> 批次改核發日期：</strong>
    已勾選 <span id="batchDateCnt">0</span> 筆（僅本頁，勾選框在最左欄）
    新核發日期 <input type="date" id="batchDateVal" class="form-control input-sm" style="width:150px;display:inline-block;" max="9999-12-31">
    <button class="btn btn-warning btn-sm" id="btnBatchDateApply" disabled><i class="fa fa-check"></i> 套用到勾選的登記</button>
    <button class="btn btn-default btn-sm" id="btnBatchDateClear"><i class="fa fa-times"></i> 取消勾選</button>
    <div class="text-muted" style="font-size:11.5px;margin-top:4px;">會直接覆蓋這幾筆登記的核發日期（清冊上顯示與印章的日期戳都會跟著換），請先確認勾對筆數再套用。</div>
  </div>
  <div class="pager">
    <span style="font-size:12.5px;">
      篩選：<input type="text" id="fltName" class="form-control input-sm" style="width:120px;display:inline-block;" placeholder="持有人姓名">
      <select id="fltType" class="form-control input-sm" style="width:130px;display:inline-block;"></select>
      <select id="fltStatus" class="form-control input-sm" style="width:110px;display:inline-block;">
        <option value="">全部狀態</option><option value="active">使用中</option><option value="revoked">已停用</option>
      </select>
      　<span id="sumInfo" class="text-muted"></span>
    </span>
    <span>
      <button class="btn btn-default btn-xs" id="btnCsv"><i class="fa fa-file-excel-o"></i> CSV</button>
      <button class="btn btn-default btn-xs" id="btnPrint"><i class="fa fa-print"></i> 列印/PDF</button>
      每頁 <select id="perSel" class="form-control input-sm" style="width:62px;display:inline-block;">
        <option>5</option><option selected>10</option><option>20</option><option>50</option></select> 筆
      <span id="pageBtns"></span>
    </span>
  </div>
  </div><!-- /stickyBar -->
  <table class="list"><thead><tr>
    <th class="reg-chk-col" style="width:26px;display:none;"><input type="checkbox" id="regChkAll" title="全選本頁"></th>
    <th style="width:90px;">印模</th><th style="width:100px;">持有人</th><th style="width:100px;">種類</th><th style="width:95px;">核發日期</th>
    <th style="width:100px;">停用/繳回日</th><th style="width:75px;">狀態</th><th style="width:120px;">備註</th>
    <th style="width:85px;">掃描實體章</th><th style="width:190px;">操作</th>
  </tr></thead><tbody id="regBody"></tbody></table>
  </div><!-- /tab-reg -->

  <div id="tab-tpl" style="display:none;">
    <div style="margin-bottom:8px;">
      <span class="text-muted" style="font-size:12px;">設計參數化圖章（外框/分割/固定字樣/變數/日期/編號）。批圖編輯器的「蓋章」功能會依<strong>種類</strong>列出模板，變數（部門/職稱/姓名）帶入被登記者資料，編號依跳號規則自動遞增。</span>
      <button class="btn btn-primary btn-sm" id="btnTplNew" style="display:none;float:right;"><i class="fa fa-plus"></i> 新增模板</button>
      <div style="clear:both;"></div>
    </div>
    <table class="list"><thead><tr>
      <th style="width:120px;">預覽</th><th>模板名稱</th><th style="width:110px;">種類</th><th style="width:170px;">編號規則</th>
      <th style="width:70px;">狀態</th><th style="width:150px;">操作</th>
    </tr></thead><tbody id="tplBody"></tbody></table>
  </div><!-- /tab-tpl -->
  </div><!-- /mainArea -->
</div>

<!-- 設定 Modal（種類管理／掃描章儲存路徑，跳窗內分頁） -->
<div class="modal fade" id="settingsModal" tabindex="-1"><div class="modal-dialog" style="width:640px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title"><i class="fa fa-cog"></i> 圖章管理設定</h4></div>
  <div class="modal-body">
    <ul class="warm-tabs">
      <li class="active" data-stab="type"><i class="fa fa-tags"></i> 印章種類管理</li>
      <li data-stab="auto" id="stabAuto" style="display:none;"><i class="fa fa-magic"></i> 新進人員自動建章</li>
      <li data-stab="asdoc"><i class="fa fa-bookmark-o"></i> 列印文件（AS 編號）</li>
      <li data-stab="base" id="stabBase" style="display:none;"><i class="fa fa-folder-open-o"></i> 掃描章儲存路徑</li>
    </ul>
    <div id="stab-type">
      <p class="text-muted" style="font-size:12px;">種類做成主檔統一下拉選擇，避免備註各打各的；停用後新登記選不到、舊資料照常顯示。<br>
        <strong>綁定對象</strong>：勾選此種類的登記只能綁哪些持有對象（個人/課室/職稱可複選）；<strong>都不勾＝不綁定（不限制，登記時三種都可選）</strong>。</p>
      <table class="list"><thead><tr><th>種類名稱</th><th style="width:150px;">綁定對象</th><th style="width:60px;">狀態</th><th style="width:150px;">操作</th></tr></thead>
        <tbody id="typeBody"></tbody></table>
      <div style="margin-top:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <input type="text" id="newTypeName" class="form-control input-sm" style="flex:1;min-width:140px;" placeholder="新種類名稱（如：檢驗章）">
        <label style="font-size:12px;font-weight:normal;"><input type="checkbox" class="newType-bt" value="user"> 個人</label>
        <label style="font-size:12px;font-weight:normal;"><input type="checkbox" class="newType-bt" value="dept"> 課室</label>
        <label style="font-size:12px;font-weight:normal;"><input type="checkbox" class="newType-bt" value="position"> 職稱</label>
        <button class="btn btn-primary btn-sm" id="btnTypeAdd" style="white-space:nowrap;"><i class="fa fa-plus"></i> 新增</button>
      </div>
    </div>
    <div id="stab-auto" style="display:none;">
      <p class="text-muted" style="font-size:12px;">新增員工時，系統依下表<strong>自動建立圖章登記</strong>，<strong>核發日期＝到職日</strong>（沒填到職日用當天），HR 不需要有圖章管理權限。<br>
        <strong>所有部門</strong>＝任何新進人員都建（個人章）；指定部門＝新進人員<strong>屬於該部門（主職或兼任）</strong>才建。「部門人員章」會把該部門寫進登記，章面的 {部門} 才印得出來。<strong>沒有任何符合的規則時，新增員工後仍會提醒去圖章管理頁。</strong></p>
      <table class="list"><thead><tr><th>部門</th><th>模板（種類）</th><th style="width:100px;">建立方式</th><th style="width:60px;">操作</th></tr></thead>
        <tbody id="autoBody"></tbody></table>
      <div style="margin-top:10px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
        <select id="autoDept" class="form-control input-sm" style="width:150px;" data-eg-filter="輸入部門篩選…"></select>
        <select id="autoTpl" class="form-control input-sm" style="width:190px;"></select>
        <select id="autoKind" class="form-control input-sm" style="width:120px;"><option value="user">個人章</option><option value="user_dept">部門人員章</option></select>
        <button class="btn btn-primary btn-sm" id="btnAutoAdd" style="white-space:nowrap;"><i class="fa fa-plus"></i> 新增規則</button>
      </div>
    </div>
    <div id="stab-base" style="display:none;">
      <div style="display:flex;gap:8px;align-items:center;">
        <input type="text" id="baseDir" class="form-control input-sm" style="flex:1;font-family:Consolas,monospace;" placeholder="\\excellentnas\...\圖章（留空＝專案內 uploads\stamps）">
        <button class="btn btn-primary btn-sm" id="btnBaseSave"><i class="fa fa-save"></i> 儲存</button>
      </div>
      <p id="baseState" style="font-size:11.5px;margin:6px 0 0;"></p>
      <p class="text-muted" style="font-size:11.5px;margin:4px 0 0;">DB 只存檔名，路徑讀取時即時組出（鐵律5）；更換路徑後請自行把既有 PNG 檔搬到新資料夾。僅管理者可見此分頁。</p>
    </div>
    <div id="stab-asdoc" style="display:none;">
      <p class="text-muted" style="font-size:12px;">綁定之後，圖章清冊列印版的<strong>表頭</strong>會自動取該 AS 文件的表單名稱、<strong>頁尾右下角</strong>印文件編號（四階表單另附版次），依 ai-rules/16 的列印文件標準。未綁定時表頭退回「圖章清冊」、右下角不印編號。</p>
      <div style="display:flex;gap:8px;align-items:center;">
        <input type="text" id="asDocShow" class="form-control input-sm" style="flex:1;" readonly placeholder="尚未綁定" title="由 AS 文件主檔帶入，不可手填（ai-rules/16 第一之三節）">
        <button class="btn btn-primary btn-sm" id="btnPickAsDoc" style="white-space:nowrap;"><i class="fa fa-search"></i> 選擇</button>
        <button class="btn btn-default btn-sm" id="btnClearAsDoc" style="white-space:nowrap;"><i class="fa fa-times"></i> 取消綁定</button>
      </div>
      <p class="text-muted" style="font-size:11.5px;margin:6px 0 0;">表頭與編號一律由綁定的 AS 文件主檔推導，文件改名或改版時列印自動跟著換，不需要回來改這裡。</p>
    </div>
  </div>
</div></div></div>

<!-- 掃描章管理 Modal -->
<div class="modal fade" id="scanModal" tabindex="-1"><div class="modal-dialog" style="width:720px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title">掃描實體章：<span id="scanUserName"></span></h4></div>
  <div class="modal-body">
    <p class="text-muted" style="font-size:12px;">上傳實際蓋章的掃描圖（JPG/PNG，紅色印泥、建議 300dpi），系統自動抽取紅色去背。上傳後拖拉兩條虛線框選「日期帶」位置——簽核顯示時該區域會鋪白蓋掉舊日期、改壓當次簽核日期。</p>
    <div style="margin-bottom:10px;">
      <input type="file" id="scanFile" accept=".jpg,.jpeg,.png" style="display:inline-block;">
      <button class="btn btn-primary btn-sm" id="btnUpload"><i class="fa fa-upload"></i> 上傳並去背</button>
      <button class="btn btn-danger btn-sm" id="btnAssetDel" style="display:none;"><i class="fa fa-trash"></i> 刪除掃描章（回退電子章）</button>
    </div>
    <div id="bandArea" style="display:none;">
      <div style="display:flex;gap:18px;justify-content:center;flex-wrap:wrap;">
        <div>
          <div id="bandBox">
            <img id="bandImg" alt="去背後掃描章">
            <div class="band-shade" id="bandShade"></div>
            <div class="band-line" id="lineTop" data-lb="日期帶上緣"></div>
            <div class="band-line" id="lineBot" data-lb="日期帶下緣"></div>
          </div>
          <p style="text-align:center;font-size:12px;margin-top:4px;">上緣 <span id="pctTop"></span>%　下緣 <span id="pctBot"></span>%</p>
        </div>
        <div style="text-align:center;">
          <p style="font-size:12px;color:#7a4e17;margin-bottom:4px;">簽核顯示預覽（壓今日日期）</p>
          <div id="scanPreview"></div>
          <button class="btn btn-primary btn-sm" id="btnBandSave" style="margin-top:10px;"><i class="fa fa-check"></i> 儲存日期帶位置</button>
        </div>
      </div>
    </div>
  </div>
</div></div></div>

<!-- 編輯登記 Modal -->
<div class="modal fade" id="editModal" tabindex="-1"><div class="modal-dialog" style="width:420px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title">編輯登記：<span id="editUserName"></span></h4></div>
  <div class="modal-body">
    <div class="form-group"><label style="font-size:12.5px;">印章種類</label>
      <select id="editType" class="form-control input-sm"></select></div>
    <div class="form-group"><label style="font-size:12.5px;">核發日期</label>
      <input type="date" id="editDate" class="form-control input-sm" max="9999-12-31"></div>
    <div class="form-group"><label style="font-size:12.5px;">備註</label>
      <input type="text" id="editNote" class="form-control input-sm"></div>
    <div style="text-align:right;"><button class="btn btn-primary btn-sm" id="btnEditSave"><i class="fa fa-check"></i> 儲存</button></div>
  </div>
</div></div></div>

<!-- 批次建立登記 Modal（僅超級管理員 員工ID=1）-->
<div class="modal fade" id="batchModal" tabindex="-1"><div class="modal-dialog" style="width:760px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title"><i class="fa fa-object-group"></i> 批次建立登記</h4></div>
  <div class="modal-body">
    <p class="text-muted" style="font-size:12px;">先多選部門與圖章模板（可複選多種），按「產生名單」列出候選清單，可再手動取消勾選不需要的人。
      <strong>個人章</strong>（種類綁定對象為個人、或未限制，且模板內容沒有部門變數）同一人只會出現一次；<strong>部門所屬人員章</strong>（種類同時綁定個人＋課室，或模板內容本身有 {部門}/{部門簡稱} 變數）同一人若身兼多部門主/兼任職位，主職位部門、兼任職位部門各自一筆——因為印出來的部門文字不同，不能只算一顆。
      重複檢查依「模板」而非「種類」：同一人已持有某模板的使用中登記才會略過，同種類的不同模板可同時持有。</p>
    <div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:10px;">
      <div style="flex:1;min-width:200px;">
        <strong style="color:#7a4e17;font-size:13px;">部門（可複選）</strong>
        <div id="batchDeptWrap" style="max-height:160px;overflow-y:auto;border:1px solid #e8d9b8;border-radius:4px;padding:6px 8px;margin-top:4px;"></div>
      </div>
      <div style="flex:1;min-width:220px;">
        <strong style="color:#7a4e17;font-size:13px;">圖章模板（可複選）</strong>
        <div id="batchTplWrap" style="max-height:160px;overflow-y:auto;border:1px solid #e8d9b8;border-radius:4px;padding:6px 8px;margin-top:4px;"></div>
      </div>
    </div>
    <div style="margin-bottom:8px;">
      核發日期 <input type="date" id="batchDate" class="form-control input-sm" style="width:150px;display:inline-block;" max="9999-12-31">
      <button class="btn btn-default btn-sm" id="btnBatchGen" style="margin-left:8px;"><i class="fa fa-list"></i> 產生名單</button>
    </div>
    <div style="max-height:320px;overflow-y:auto;border:1px solid #e8d9b8;">
      <table class="list"><thead><tr>
        <th style="width:36px;"><input type="checkbox" id="batchChkAll" checked title="全選/全不選"></th>
        <th>圖章模板／種類</th><th style="width:150px;">部門</th><th style="width:120px;">持有人</th>
      </tr></thead><tbody id="batchPreviewBody"><tr><td colspan="4" class="text-muted">請先選部門與模板後按「產生名單」。</td></tr></tbody></table>
    </div>
    <div style="text-align:right;margin-top:10px;">
      <span id="batchResult" style="color:#7a4e17;font-size:12.5px;margin-right:10px;"></span>
      <button class="btn btn-primary btn-sm" id="btnBatchSave"><i class="fa fa-check"></i> 確認批次建立</button>
    </div>
  </div>
</div></div></div>

<!-- 圖章模板設計 Modal -->
<div class="modal fade" id="tplModal" tabindex="-1" data-backdrop="static"><div class="modal-dialog" style="width:860px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title"><i class="fa fa-magic"></i> 圖章模板設計</h4></div>
  <div class="modal-body">
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="flex:1;min-width:430px;">
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:2px;">
          <span>名稱 <input type="text" id="tplName" class="form-control input-sm" style="width:150px;display:inline-block;" title="僅供你在模板清單中辨識/挑選，不會印在章上"></span>
          <span>種類 <select id="tplType" class="form-control input-sm" style="width:120px;display:inline-block;"></select></span>
          <span>外框 <select id="tplShape" class="form-control input-sm" style="width:100px;display:inline-block;">
            <option value="circle">圓形</option><option value="ellipse">橢圓</option>
            <option value="rect">方形</option><option value="roundrect">圓角方形</option></select></span>
        </div>
        <p class="text-muted" style="font-size:11px;margin:0 0 8px;"><i class="fa fa-info-circle"></i> 「名稱」只是方便你在清單中辨識、挑選模板用，<strong>不會印在圖章上</strong>；章上實際印出的文字，要靠下方每一列自己輸入固定字樣或插入變數。</p>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
          <span>顏色 <input type="color" id="tplColor" value="#cf3a2b" style="width:44px;height:28px;vertical-align:middle;border:1px solid #d8c19a;">
            <button class="btn btn-default btn-xs tpl-color" data-c="#cf3a2b">紅</button>
            <button class="btn btn-default btn-xs tpl-color" data-c="#1a4f9c">藍</button></span>
          <span>大小(px) <input type="number" id="tplSize" class="form-control input-sm" style="width:70px;display:inline-block;" value="100" min="24" max="600">
            <span style="color:#8a6d45;font-size:11.5px;margin-left:4px;" title="兩個輸入框互相連動，改任一個另一個自動換算（96px＝1英吋＝2.54公分，比照全站列印高度換算同一套公式）">＝
            <input type="number" id="tplSizeCm" class="form-control input-sm" style="width:56px;display:inline-block;" step="0.1" min="0.5" max="16"> 公分外徑</span></span>
          <span>高/寬比 <input type="number" id="tplRatio" class="form-control input-sm" style="width:64px;display:inline-block;" value="1" min="0.3" max="3" step="0.1"></span>
          <span>線寬 <input type="number" id="tplStroke" class="form-control input-sm" style="width:60px;display:inline-block;" value="2.6" min="0.5" max="8" step="0.1"></span>
          <span>字體 <select id="tplFont" class="form-control input-sm" style="width:80px;display:inline-block;">
            <option value="kai">楷體</option><option value="ming">明體</option><option value="hei">黑體</option></select></span>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:8px;">
          <span title="蓋在有固定列高的表格/欄位裡時(如簽到表)，自動縮放成填滿該格高度的比例；不影響本設計器預覽與有充足空間的簽核欄位">
            填滿列高比例 <input type="number" id="tplFillRatio" class="form-control input-sm" style="width:60px;display:inline-block;" value="90" min="10" max="100" step="1">%</span>
          <label style="font-weight:normal;margin:0;" title="勾選後蓋章一律用本模板設計的實際大小(大小(px)×高/寬比)，即使蓋出超過欄位高度也不縮小">
            <input type="checkbox" id="tplNoScale"> 不可縮放（可蓋出格子欄位外）</label>
        </div>
        <div style="margin-bottom:6px;">
          <strong style="color:#7a4e17;font-size:13px;">分割列（由上而下；高度為比例）</strong>
          <span class="text-muted" style="font-size:11.5px;">　點內容框後按變數鈕插入：</span>
          <span id="tokenBtns">
            <button class="btn btn-default btn-xs tok" data-t="{公司}">公司</button>
            <button class="btn btn-default btn-xs tok" data-t="{部門}">部門</button>
            <button class="btn btn-default btn-xs tok" data-t="{部門簡稱}" title="去掉部門名尾端「部/組/課/室/廠/中心」等後綴，例：生管組→生管、設計開發課→設計開發">部門簡稱</button>
            <button class="btn btn-default btn-xs tok" data-t="{職稱}">職稱</button>
            <button class="btn btn-default btn-xs tok" data-t="{姓名}">姓名</button>
            <button class="btn btn-default btn-xs tok" data-t="{日期}">日期</button>
            <button class="btn btn-default btn-xs tok" data-t="{編號}">編號</button>
          </span>
        </div>
        <table class="list" id="tplRowsTbl"><thead><tr>
          <th style="width:64px;">高度比</th><th>內容（固定字樣＋變數）</th>
          <th style="width:60px;" title="字的大小（相對單位，章寬=100）；留空=依列高自動放大填滿">字級</th>
          <th style="width:66px;" title="文字超過章寬時的處理：縮小=壓縮字距擠在一行；換列=分成多行">超寬時</th>
          <th style="width:56px;" title="換列模式專用：第一列固定放前N個字，其餘自動放第二列；留空=改依可用寬度自動折行">首列字數</th>
          <th style="width:60px;" title="讓這一列的字撐滿框內寬度。留空=不撐滿（維持原樣，只有超寬才壓縮）；100=貼到框內安全邊界；110~120=再往外擠、幾乎壓到框線上。字級留空的列會直接把字放大填滿，有指定字級的列則維持字級、把字距撐開。">撐滿%</th>
          <th style="width:28px;"></th></tr></thead>
          <tbody id="tplRows"></tbody></table>
        <button class="btn btn-default btn-xs" id="btnTplRowAdd" style="margin-top:4px;"><i class="fa fa-plus"></i> 加一列</button>
        <div style="margin-top:10px;padding:8px;background:#fdf6ea;border:1px solid #e8d9b8;border-radius:4px;">
          <strong style="color:#7a4e17;font-size:13px;">編號跳號規則</strong>（內容有 {編號} 才會用到）<br>
          前綴 <input type="text" id="serPrefix" class="form-control input-sm" style="width:150px;display:inline-block;" placeholder="如 B-{民國年}{月}{日}">
          <span id="serTokenBtns">
            <button class="btn btn-default btn-xs ser-tok" data-t="{民國年}" title="民國年3碼，如2026→115">民國年</button>
            <button class="btn btn-default btn-xs ser-tok" data-t="{西元年}" title="西元年4碼，如2026">西元年</button>
            <button class="btn btn-default btn-xs ser-tok" data-t="{月}" title="月份2碼補零">月</button>
            <button class="btn btn-default btn-xs ser-tok" data-t="{日}" title="日期2碼補零">日</button>
          </span><br>
          位數 <input type="number" id="serDigits" class="form-control input-sm" style="width:56px;display:inline-block;" value="3" min="1" max="10">
          起始 <input type="number" id="serStart" class="form-control input-sm" style="width:64px;display:inline-block;" value="1" min="0">
          間隔 <input type="number" id="serStep" class="form-control input-sm" style="width:56px;display:inline-block;" value="1" min="1">
          歸零 <select id="serReset" class="form-control input-sm" style="width:90px;display:inline-block;">
            <option value="none">不歸零</option><option value="day">每日</option><option value="month">每月</option><option value="year">每年</option></select>
          <div id="serExplain" style="font-size:12.5px;color:#7a4e17;margin-top:6px;"></div>
          <div class="text-muted" style="font-size:11.5px;margin-top:3px;line-height:1.6;">
            前綴可插入日期變數，取號當下即時展開成實際日期，常見於 BOM 單號／訂單編號格式：<br>
            例：<code>B-{民國年}{月}{日}</code>＋位數3＋歸零<strong>每日</strong> → 今天(115年7月28日)蓋出 <code>B-1150728001、B-1150728002…</code>，明天自動變 <code>B-1150729001…</code>；<br>
            <code>{西元年}{月}{日}</code>＋歸零每日 → <code>20260728001、20260728002…</code>。<br>
            範例（無日期變數）：前綴「QA-」＋位數 3＋起始 1＋間隔 1 → <code>QA-001、QA-002、QA-003…</code>；間隔 2 → <code>QA-001、QA-003、QA-005…</code>（跳號）。
            「歸零」＝編號重新起算的週期：<strong>每日</strong>／每月／每年 到期第一顆章重新從起始值開始；<strong>不歸零</strong>則一直累加。含{月}{日}的前綴通常要搭配「每日」歸零，否則每日開頭日期變了但流水號不會跟著歸零。
          </div>
        </div>
      </div>
      <div style="width:280px;text-align:center;">
        <p style="font-size:12px;color:#7a4e17;margin-bottom:4px;">即時預覽（示意資料）</p>
        <div id="tplPreview" style="padding:10px;border:1px dashed #d8c19a;border-radius:4px;min-height:140px;background:#fff;"></div>
        <p class="text-muted" style="font-size:11.5px;margin-top:4px;">示意：品保課／課長／王小明／今日／編號依規則</p>
        <button class="btn btn-primary btn-sm" id="btnTplSave" style="margin-top:8px;"><i class="fa fa-check"></i> 儲存模板</button>
      </div>
    </div>
  </div>
</div></div></div>

<!-- 停用/繳回 Modal -->
<div class="modal fade" id="revModal" tabindex="-1"><div class="modal-dialog" style="width:380px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title">停用/繳回：<span id="revUserName"></span></h4></div>
  <div class="modal-body">
    <div class="form-group"><label style="font-size:12.5px;">停用/繳回日期</label>
      <input type="date" id="revDate" class="form-control input-sm" max="9999-12-31"></div>
    <div style="text-align:right;"><button class="btn btn-warning btn-sm" id="btnRevSave"><i class="fa fa-ban"></i> 確認停用</button></div>
  </div>
</div></div></div>

<!-- 核發日期健檢 Modal -->
<div class="modal fade" id="issueCheckModal" tabindex="-1"><div class="modal-dialog" style="width:760px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title"><i class="fa fa-stethoscope"></i> 核發日期健檢</h4></div>
  <div class="modal-body">
    <p class="text-muted" style="font-size:12px;">自動核對兩種不合理的核發日期：<strong>①個人章核發日期早於這個人的到職日期</strong>（人還沒入職就核發了章）；<strong>②核發日期晚於持有人在全站共用簽核紀錄（approval_record）第一次實際核准的日期</strong>（人還沒領到章就先簽核了）。
      ②<strong>只查得到走共用簽核紀錄留痕的操作</strong>，較舊、各自另存一套簽核表的模組可能查不到；「課室章／職稱章」沒有固定對應到單一個人，兩種檢查都不涵蓋。</p>
    <p id="issueCheckSum" class="text-muted" style="font-size:12px;font-weight:bold;color:#7a4e17;"></p>
    <div style="max-height:360px;overflow-y:auto;border:1px solid #e8d9b8;">
      <table class="list"><thead><tr>
        <th style="width:36px;"><input type="checkbox" id="icChkAll" checked title="全選/全不選"></th>
        <th>持有人</th><th style="width:80px;">種類</th><th>不合理原因</th><th style="width:95px;">目前核發日期</th><th style="width:140px;">要改成（可手動調整）</th><th style="width:100px;"></th>
      </tr></thead><tbody id="issueCheckBody"></tbody></table>
    </div>
    <div style="text-align:right;margin-top:10px;">
      <button class="btn btn-default btn-sm" id="btnIssueCheckRefresh" onclick="openIssueCheck()"><i class="fa fa-refresh"></i> 重新檢查</button>
      <button class="btn btn-warning btn-sm" id="btnIssueCheckApplyAll" style="display:none;"><i class="fa fa-check"></i> 套用勾選項目的日期</button>
    </div>
  </div>
</div></div></div>

<!-- 使用說明 Modal（鐵律7）-->
<div class="modal fade" id="helpUseMask" tabindex="-1"><div class="modal-dialog" style="width:720px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title"><i class="fa fa-book"></i> 圖章管理 使用說明</h4></div>
  <div class="modal-body help-doc" style="font-size:13px;max-height:70vh;overflow:auto;">
    <h5>這一頁是什麼</h5>
    <p>公司所有圖章的<strong>納管清冊</strong>，列印出來就是 AS 四階表單<strong>「2-DC-05-02 圖章管理記錄表」</strong>。
       每一顆章登記「核發給誰、哪個部門保管、什麼種類、用哪個模板、什麼時候核發／停用」，
       清冊上的「印章樣」直接顯示該章的實際樣式（掃描實體章或線上模板），不必另外貼印模。</p>

    <h5>操作步驟</h5>
    <ol>
      <li><b>核發一顆章</b>：上方「新增登記」選模板（種類自動帶入）→ 選對象別與對象 → 填核發日期 → 新增。</li>
      <li><b>停用／繳回</b>：該列按「停用」，填停用日期。章不會被刪掉，清冊上會保留並標示為已停用。</li>
      <li><b>報廢</b>：報廢就是停用 — 填上繳回日期後，列印的記錄表該列會自動打在「作廢」欄。</li>
      <li><b>批次改核發日期</b>：清冊表格最左欄勾選要改的登記（可跨多筆，僅限目前這一頁），上方「批次改核發日期」列選好新日期後按「套用到勾選的登記」，會一次把勾選的登記全部改成同一個日期，只動核發日期、不影響種類/模板/備註。</li>
      <li><b>核發日期健檢</b>：右上按「核發日期健檢」，系統會自動核對兩種不合理登記：<b>①核發日期早於這個人的到職日期</b>（人還沒入職就核發了章）、<b>②核發日期晚於持有人在全站簽核紀錄裡第一次實際核准</b>的日期（人還沒領到章就先簽核了）。每筆會預先帶入建議日期（①用到職日期、②用最早實際使用的那天），<b>可直接在日期欄手動改成別的日期</b>（不一定要用建議值），勾選框左上角可「全選/全不選」，逐筆按「套用此列」或勾選多筆一次「套用勾選項目的日期」（套用的是每列<b>目前欄位裡實際顯示</b>的日期，不是固定的建議值）。</li>
      <li><b>列印</b>：右上「列印/PDF」印出目前篩選條件下的全部資料（不是只有這一頁）。</li>
    </ol>

    <h5>上方橘色「需留意」提示區（2026-10-16）</h5>
    <p>系統自動列出<strong>應該要有章卻還沒有</strong>的人，處理完就自動消失（沒有要處理的整區不出現）。兩種來源：</p>
    <table class="list">
      <tr><th style="width:120px;">情形</th><th>說明</th></tr>
      <tr><td>在職沒有圖章</td>
          <td>在職人員目前<b>完全沒有任何使用中的圖章登記</b>。到職 90 天內會標「<b>新進</b>」並排在最前面
              ——使用者要求「有新進人員時自動提示建立圖章」；原本只有在員工管理存檔後跳一次詢問，按掉就沒有第二次提醒。</td></tr>
      <tr><td>復職待建立</td>
          <td>此人<b>已復職</b>，但離職時被系統自動作廢的章<b>沒有自動恢復</b>（多半是因為部門與原本不同）。</td></tr>
    </table>
    <p>按該列「<b>建立登記</b>」會把人員直接帶進上方的新增登記列（不是另開一套介面），選好模板與日期即可核發。
       確定不需要章的人（例如不會在單據上簽章的現場人員）請按「<b>不需要</b>」，之後就不再出現在這裡
       ——<b>不給這個出口的話，這個提示會變成每天看到卻沒人處理的雜訊</b>。要取消標記，按提示區的
       「已標記為不需要圖章」那顆按鈕。</p>

    <h5>離職與復職時圖章會自動怎麼變</h5>
    <table class="list">
      <tr><th style="width:120px;">事件</th><th>系統做什麼</th></tr>
      <tr><td>離職</td>
          <td>此人名下<b>所有使用中</b>的圖章登記自動改為作廢，作廢日＝離職日，並記下「因離職作廢」。
              課室章／職稱章沒有掛在特定人身上，不受影響。</td></tr>
      <tr><td>復職<br>（部門相同）</td>
          <td><b>自動產生新的核發登記</b>，核發日＝復職日；原作廢那一列保留不動，備註會寫出是從哪一筆重新核發來的。
              <b>不是把原本那列改回使用中</b>——離職那段期間章確實是作廢的，保留原列才追溯得出來。</td></tr>
      <tr><td>復職<br>（部門不同）</td>
          <td><b>只提示、不自動建立。</b>模板「人員簽章(長方)」的章面是「部門 姓名」，部門換了章面就是錯的；
              個人章比「離職當時的主職部門」與「現在的主職部門」，部門人員章則看此人是否仍屬於原本綁定的那個部門（含兼任）。</td></tr>
      <tr><td>其他只提示的情形</td>
          <td>原模板或原種類<b>已停用</b>（會建出畫不出來的章）、復職後<b>還沒設定部門職稱</b>（判斷不了部門是否相同）。</td></tr>
    </table>
    <p><b>人工作廢的圖章永遠不會因為復職被復活</b>——那是人判斷過要停用的，不該被系統偷偷接回來。
       「離職當時的部門」是依離職日回推異動紀錄（員工管理→異動紀錄）；沒補登過異動紀錄的人會回現況，等於視同沒變。</p>

    <h5>列印版的「新增／作廢」是怎麼判定的</h5>
    <p>兩個欄位<strong>不是另外填的，由資料自動推導</strong>（所以不會有「打勾跟實際狀態對不起來」的情形）：</p>
    <table class="list">
      <tr><th style="width:80px;">欄位</th><th>什麼情況會打勾</th></tr>
      <tr><td>作廢</td><td>已停用（有填停用／繳回日）</td></tr>
      <tr><td>新增</td><td>使用中</td></tr>
    </table>

    <h5>列印版要印出正式的表單名稱與編號，必須先綁定 AS 文件</h5>
    <p>到「<b>設定 → 列印文件（AS 編號）</b>」選 <b>2-DC-05-02 圖章管理記錄表</b>（四階表單）。
       綁定後，列印版的<strong>表頭</strong>會顯示該文件的表單名稱、<strong>右下角</strong>顯示文件編號；
       沒有綁定時表頭會退回「圖章清冊」、右下角不印編號。<br>
       <span style="color:#a5642a;">注意：要綁<b>四階表單</b> 2-DC-05-02，不要綁二階的 2-DC-05 圖章管理程序 — 那是程序書不是這張表。</span></p>

    <h5>重要行為</h5>
    <ul>
      <li>列印版是 <b>A4 橫式</b>，每頁固定 8 筆；<b>每一頁</b>都會重複印公司名稱、表單名稱與表頭，左下角是頁次（超過一頁才印）、右下角是 AS 文件編號。</li>
      <li>頁碼與編號是<b>印在內容裡</b>的，不靠瀏覽器的頁首頁尾，所以列印視窗的「邊界」不論選預設、無還是最小，都印得出來，也不會有內容貼齊紙緣被裁掉的情形。</li>
      <li>備註欄若是系統自動寫入的「批次建立」，列印時不印（清冊是給外部稽核看的正式文件，不放內部作業痕跡）。</li>
      <li>按下「列印/PDF」會留下一筆<b>列印紀錄</b>（列印時間、列印人、登入電腦），可在「列印與簽核紀錄」頁查到。</li>
      <li>課室章／職稱章沒有特定個人，保管人欄會印職稱或「（部門保管）」。</li>
      <li>個人章沒有綁定部門（登記時只選人員、未選部門）時，保管部門欄印「NA」、備註欄加註「個人保管」——不會退回這個人目前的主要部門，因為這筆登記本來就跟部門無關。</li>
      <li>與「員工資料管理」連動（2026-09-24）：①此人離職成立（實際或預定離職日到期）當下，名下所有使用中的圖章會<b>自動作廢</b>，作廢日＝離職日 ②此人部門／職位異動導致原掛的部門人員章不再合時宜時，員工資料管理頁存檔後會提示並提供連結過來（<b>不會自動改動或停用</b>，要人判斷後手動處理）③新增員工存檔後會提示順手來這裡登記圖章。</li>
      <li><b>在職狀態為「特殊帳號」或「最高權限帳號」者，不可為其登記圖章</b>（這兩種帳號不代表一個實際簽章的人），新增登記與批次建立的人員候選都會排除，直打 API 也會被擋下。</li>
    </ul>

    <h5>設定入口</h5>
    <ul>
      <li><b>設定 → 印章種類</b>：種類主檔（可設定該種類允許的持有對象）。</li>
      <li><b>設定 → 儲存路徑</b>：掃描實體章的存放資料夾（僅管理者）。</li>
      <li><b>設定 → 列印文件（AS 編號）</b>：綁定 2-DC-05-02。</li>
      <li><b>線上圖章設計（模板）</b>分頁：建立／維護章的樣式模板。</li>
    </ul>

    <h5>權限</h5>
    <p>檢閱與列印需要「圖章檢閱」或「圖章管理員」角色（未指派角色者看不到清冊內容，避免圖章被瀏覽轉存）；
       登記／編輯／停用／刪除／上傳掃描章需要「圖章管理員」或管理者。指派入口：人員權限設定 → 圖章管理。</p>
  </div>
</div></div></div>

<!-- 權限說明 Modal -->
<div class="modal fade" id="permModal" tabindex="-1"><div class="modal-dialog" style="width:460px;"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
    <h4 class="modal-title"><i class="fa fa-question-circle"></i> 圖章管理權限說明</h4></div>
  <div class="modal-body" style="font-size:13px;">
    <table class="list">
      <tr><th style="width:110px;">角色</th><th>可做的事</th></tr>
      <tr><td>未指派角色者</td><td><strong>看不到清冊內容</strong>（避免圖章被瀏覽轉存惡意複製）</td></tr>
      <tr><td>圖章檢閱</td><td>唯讀：檢閱清冊、匯出 CSV / 列印</td></tr>
      <tr><td>圖章管理員</td><td>檢閱＋登記核發（個人章/部門章）、編輯、停用/繳回、刪除；種類管理；上傳/刪除掃描實體章、調整日期帶</td></tr>
      <tr><td>管理者</td><td>以上全部＋設定掃描章儲存路徑</td></tr>
    </table>
    <p class="text-muted" style="font-size:12px;margin-top:8px;">「圖章檢閱」「圖章管理員」角色請至 <strong>人員權限設定（user_permissions）→ 圖章管理</strong> 區塊指派。簽核單據上的印章顯示不受此限（看得到單據就看得到章）。</p>
  </div>
</div></div></div>

</div><!-- /right_col -->
</div><!-- /main_container -->
</div><!-- /container body -->
<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script>window.__ownCompany = <?= json_encode($ownCompany, JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="../../resource/js/eg_input_rules.js?v=<?php echo @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js'); ?>"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?php echo @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js'); ?>"></script>
<script src="../../resource/js/eg_stamp.js?v=<?php echo @filemtime(__DIR__.'/../../resource/js/eg_stamp.js'); ?>"></script>
<script src="../../resource/js/eg_stamp_tpl.js?v=<?php echo @filemtime(__DIR__.'/../../resource/js/eg_stamp_tpl.js'); ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?php echo @filemtime(__DIR__.'/../../resource/js/eg_asdoc_picker.js'); ?>"></script>
<script src="../../resource/js/eg_print_log.js?v=<?php echo @filemtime(__DIR__.'/../../resource/js/eg_print_log.js'); ?>"></script>
<script>
const API='../../src/store/store_Stamp_API.php';
let canManage=false, isAdmin=false, USERS=[], page=1, per=10, total=0, curScanUid=0, curScanName='', curAsset=null, curEditId=0, ISSUE_FLAGS=[];
let AS_DOCS=[], AS_DOC=null;                 // 列印文件綁定（ai-rules/16）
const SYS_NOTE_BATCH='批次建立';             // 系統自動寫入的備註，列印版一律不印（清冊是要給外部稽核看的正式文件，不該出現內部作業痕跡）
function esc(s){return $('<div>').text(s==null?'':s).html();}
function dot(d){return (d||'').substring(0,10).replace(/-/g,'.');}
function today(){const t=new Date();return t.getFullYear()+'-'+String(t.getMonth()+1).padStart(2,'0')+'-'+String(t.getDate()).padStart(2,'0');}
const KIND_LABEL={user:'個人持有',dept:'課室持有',position:'職稱持有',user_dept:'部門所屬人員'};

// API 以 HTTP 400 回錯誤時 jQuery 不會呼叫 success，原本畫面完全沒反應；統一把後端的錯誤原因顯示出來
$(document).ajaxError(function(e,xhr,settings){
  if(settings && settings.type==='GET' && /action=meta|action=list/.test(settings.url||'')) return;
  let msg='';
  try{ msg=(xhr.responseJSON&&xhr.responseJSON.error)||JSON.parse(xhr.responseText).error; }catch(x){}
  alert(msg||('操作失敗（HTTP '+xhr.status+'），請重新整理後再試'));
});
// ── 通用輸入互動（雙擊清空/聚焦全選/Enter 逐欄）──
$(document).on('dblclick','input[type=text],input[type=date]',function(){ $(this).val(''); if(this.id==='fltName'){loadList(1);} });
$(document).on('focus','input[type=text]',function(){ this.select(); });
$('#addTpl,#addKind,#addUser,#addDept,#addDeptUser,#addPosition,#addDate,#addNote').on('keydown',function(e){
  if(e.key!=='Enter') return; e.preventDefault();
  const order=['addTpl','addKind','addUser','addDept','addDeptUser','addPosition','addDate','addNote'];
  const visible=order.filter(id=>$('#'+id).is(':visible'));
  const i=visible.indexOf(this.id);
  if(i>-1&&i<visible.length-1) $('#'+visible[i+1]).focus(); else $('#btnAdd').click();
});

let TYPES=[], DEPTS=[], POSITIONS=[], DEPT_POSITIONS={};
// 依印章種類的 bind_targets 決定新增登記可選的持有對象別；未選種類或無限制＝三種都可選（沿用舊行為）
// 種類同時綁定「個人」＋「課室」時，合併成一種組合模式：先選部門、再選該部門所屬人員（而非各自獨立可選）
function allowedKinds(){
  const tid=$('#addType').val();
  const t=TYPES.find(x=>String(x.id)===String(tid));
  const bt=t&&t.bind_targets?t.bind_targets.split(',').filter(Boolean):[];
  if(!bt.length) return ['user','dept','position'];
  const hasU=bt.includes('user'), hasD=bt.includes('dept'), hasP=bt.includes('position');
  const kinds=[];
  if(hasU&&hasD) kinds.push('user_dept'); else { if(hasU) kinds.push('user'); if(hasD) kinds.push('dept'); }
  if(hasP) kinds.push('position');
  return kinds.length?kinds:['user','dept','position'];
}
function updateAddKindUI(){
  const kinds=allowedKinds();
  const cur=$('#addKind').val();
  $('#addKind').html(kinds.map(k=>`<option value="${k}">${KIND_LABEL[k]}</option>`).join(''));
  $('#addKind').val(kinds.includes(cur)?cur:kinds[0]);
  $('#addKindWrap').toggle(kinds.length>1);
  updateAddTargetSelects();
}
function updateAddTargetSelects(){
  const k=$('#addKind').val();
  $('#wrapAddUser').toggle(k==='user');
  $('#wrapAddDept').toggle(k==='dept'||k==='position'||k==='user_dept');
  $('#wrapAddDeptUser').toggle(k==='user_dept');
  $('#addPosition').toggle(k==='position');
  if(k==='user_dept'){ $('#addDept').val(''); populateDeptUserOptions(); }
  if(k==='position'){ $('#addDept').val(''); populatePositionOptions(); }
}
// 部門→篩選人員：只列出主要部門＝所選部門的在職人員（部門所屬人員組合登記用）
function populateDeptUserOptions(){
  const did=$('#addDept').val();
  if(!did){ $('#addDeptUser').html('<option value="">（請先選部門）</option>'); return; }
  const list=USERS.filter(u=>String(u.dept_id||'')===String(did));
  $('#addDeptUser').html(list.length
    ? '<option value="">— 選擇人員 —</option>'+list.map(u=>`<option value="${u.id}">${esc(u.user_cname)}</option>`).join('')
    : '<option value="">（此部門查無在職人員）</option>');
}
// 部門→篩選職稱：只列出該部門在「部門/職稱設定」實際有設定的職稱（department_position 主檔，非人員實際指派）
function populatePositionOptions(){
  const did=$('#addDept').val();
  if(!did){ $('#addPosition').html('<option value="">（請先選部門）</option>'); return; }
  const allowed=(DEPT_POSITIONS[did]||[]).map(String);
  const list=POSITIONS.filter(p=>allowed.includes(String(p.id)));
  $('#addPosition').html(list.length
    ? '<option value="">— 選擇職稱 —</option>'+list.map(p=>`<option value="${p.id}">${esc(p.name)}</option>`).join('')
    : '<option value="">（此部門未設定職稱）</option>');
}
$('#addType').on('change',updateAddKindUI);
$('#addKind').on('change',updateAddTargetSelects);
$('#addDept').on('change',function(){
  const k=$('#addKind').val();
  if(k==='user_dept') populateDeptUserOptions();
  else if(k==='position') populatePositionOptions();
});
// 新增登記先選「模板」，種類由模板自動帶入（唯讀顯示，不再讓使用者另外選種類）
$('#addTpl').on('change',function(){
  const t=(TPLS||[]).find(x=>String(x.id)===String($(this).val()));
  $('#addTypeShow').text(t?(t.type_name||'（未分類）'):'（請先選模板）');
  $('#addType').val(t?(t.type_id||''):'').trigger('change');
});
function populateAddTpl(){
  const act=(TPLS||[]).filter(t=>+t.is_active===1);
  $('#addTpl').html(act.length
    ? act.map(t=>`<option value="${t.id}">${t.type_name?esc(t.type_name)+'｜':''}${esc(t.tpl_name)}</option>`).join('')
    : '<option value="">（尚無啟用模板，請先到下方「線上圖章設計」頁籤建立）</option>');
  $('#addTpl').trigger('change');
}
function typeOpts(sel,withAll){
  const act=TYPES.filter(t=>+t.is_active===1);
  return (withAll?'<option value="">全部種類</option>':'<option value="">（未分類）</option>')
    +act.map(t=>`<option value="${t.id}" ${String(sel)===String(t.id)?'selected':''}>${esc(t.type_name)}</option>`).join('');
}
function loadMeta(){
  $.getJSON(API+'?action=meta',m=>{
    if(!m.ok){alert(m.error||'載入失敗');return;}
    canManage=m.canManage; isAdmin=m.isAdmin; USERS=m.users||[]; TYPES=m.types||[];
    $('#myRole').text(isAdmin?'管理者':(canManage?'圖章管理員':(m.canView?'圖章檢閱（唯讀）':'無權限')));
    if(m.canView===false){ $('#mainArea').hide(); $('#noPermMsg').show(); return; }
    $('#fltType').html(typeOpts('',true));
    if(canManage){
      $('#addBar').show();
      DEPTS=m.depts||[]; POSITIONS=m.positions||[]; DEPT_POSITIONS=m.dept_positions||{};
      $('#addUser').html('<option value="">— 選擇人員 —</option>'+USERS.map(u=>`<option value="${u.id}">${esc(u.user_cname)}</option>`).join(''));
      $('#addDept').html('<option value="">— 選擇部門 —</option>'+DEPTS.map(d=>`<option value="${d.id}">${esc(d.name)}</option>`).join(''));
      $('#addPosition').html('<option value="">（請先選部門）</option>');
      $('#addType').html(typeOpts('',false));
      $('#addDate').val(today());
      updateAddKindUI();
      renderTypeMng();
    }
    if(canManage){ $('#stabAuto').show(); }
    if(isAdmin){ $('#stabBase').show(); $('#baseDir').val(m.base||''); baseState(m.base,m.base_ok); }
    AS_DOCS=m.as_docs||[]; AS_DOC=m.as_doc||null; renderAsDoc();
    if(canManage){ $('#btnSettings').show(); $('#btnTplNew').show(); $('.reg-chk-col').show(); $('#batchDateBar').show(); $('#btnCheckIssueDate').show(); }
    if(m.canBatch){ $('#btnBatchAdd').show(); }
    if(canManage) loadAttention();
    loadTpls(()=>loadList(1));   // 清冊印模預覽要用模板資料(TPLS)渲染，等模板載完再載清冊，避免競速下第一次顯示退回舊版簡易章
  });
}

// ── 新進人員自動建章設定 ──
function renderAutoRules(rows){
  $('#autoBody').html(rows.length?rows.map(r=>`<tr><td>${esc(r.dept_name||'（部門已刪除）')}</td>
    <td>${esc(r.tpl_name||'（模板已刪除）')}<span class="text-muted">（${esc(r.type_name||'')}）</span>${+r.tpl_active===1?'':' <span class="label label-default">已停用</span>'}</td>
    <td>${r.holder_kind==='user_dept'?'部門人員章':'個人章'}</td>
    <td><button class="btn btn-danger btn-xs auto-del" data-id="${r.id}"><i class="fa fa-trash"></i></button></td></tr>`).join('')
    :'<tr><td colspan="4" class="text-muted">尚未設定：新增員工後不會自動建章。</td></tr>');
}
function loadAutoRules(){
  $('#autoDept').html('<option value="0">所有部門</option>'+DEPTS.map(d=>`<option value="${d.id}">${esc(d.name)}</option>`).join(''));
  $('#autoTpl').html(TPLS.map(t=>`<option value="${t.id}">${esc(t.tpl_name)}</option>`).join(''));
  $.getJSON(API+'?action=auto_rule_list',r=>{ if(!r.ok){alert(r.error||'載入失敗');return;} renderAutoRules(r.rows||[]); });
}
$('#btnAutoAdd').on('click',function(){
  const kind=$('#autoKind').val(), dept=$('#autoDept').val();
  if(kind==='user_dept' && dept==='0'){alert('「部門人員章」請選擇指定部門');return;}
  if(!$('#autoTpl').val()){alert('請選擇模板');return;}
  $.post(API+'?action=auto_rule_save',{dept_id:dept,template_id:$('#autoTpl').val(),holder_kind:kind},r=>{
    if(!r.ok){alert(r.error||'儲存失敗');return;} renderAutoRules(r.rows||[]);
  },'json').fail(x=>alert((x.responseJSON&&x.responseJSON.error)||'儲存失敗'));
});
$(document).on('click','.auto-del',function(){
  if(!confirm('刪除這條規則？（不影響已建立的圖章，只是之後新進人員不再自動建）'))return;
  $.post(API+'?action=auto_rule_delete',{id:$(this).data('id')},r=>{ if(r.ok) renderAutoRules(r.rows||[]); },'json');
});

// ── 需留意的人員（新進沒圖章／復職待人工建立）──
// 判定一律在後端 eg_stamp_attention_rows()，這裡只負責畫與動作（禁止在前端再寫一套判定）
let ATTN=[], ATTN_NONEED=[];
function loadAttention(){
  $.getJSON(API+'?action=attention',r=>{
    if(!r.ok) return;
    ATTN=r.rows||[]; ATTN_NONEED=r.no_need||[];
    $('#attnCnt').text(new Set(ATTN.map(x=>x.user_id)).size);
    $('#attnBar').toggle(ATTN.length>0 || ATTN_NONEED.length>0);
    $('#btnAttnNoNeed').toggle(ATTN_NONEED.length>0).text('已標記為不需要圖章：'+ATTN_NONEED.length+' 人');
    renderAttention();
  });
}
function renderAttention(){
  if(!ATTN.length){
    $('#attnBody').html('<div class="text-muted">目前沒有需要處理的人員。</div>');
    return;
  }
  let h='<table class="table table-condensed" style="font-size:12.5px;margin-bottom:0;background:#fff;"><thead><tr>'
      + '<th>人員</th><th>部門／職稱</th><th>情形</th><th style="width:170px;">動作</th></tr></thead><tbody>';
  ATTN.forEach(function(x){
    h+='<tr'+(x.is_new?' style="background:#FFF9EC;"':'')+'>'
      + '<td><b>'+esc(x.name)+'</b>'+(x.is_new?' <span class="label label-warning" style="line-height:14px;">新進</span>':'')
      + '<div class="text-muted">'+esc(x.user_id)+(x.hire_date?'　到職 '+egFmtDate(x.hire_date):'')+'</div></td>'
      + '<td>'+esc(x.dept_name||'')+(x.pos_name?' / '+esc(x.pos_name):'')+'</td>'
      + '<td>'+esc(x.text)+'</td>'
      + '<td><button class="btn btn-primary btn-xs attn-go" data-uid="'+x.user_id+'" data-name="'+esc(x.name)+'">建立登記</button> '
      + (x.kind==='no_stamp'
          ? '<button class="btn btn-default btn-xs attn-noneed" data-uid="'+x.user_id+'" data-name="'+esc(x.name)+'">不需要</button>'
          : '')
      + '</td></tr>';
  });
  $('#attnBody').html(h+'</tbody></table>');
}
$('#btnAttnToggle').on('click',()=>$('#attnBody').slideToggle(120));
// 「建立登記」＝把人員帶進上方新增登記列並聚焦，不自己另開一套新增 UI（鐵律4）
$(document).on('click','.attn-go',function(){
  const uid=$(this).data('uid');
  $('#addKind').val('user').trigger('change');
  setTimeout(function(){ $('#addUser').val(String(uid)).trigger('change');
    $('#addBar')[0].scrollIntoView({block:'center'}); $('#addType').focus(); },120);
});
$(document).on('click','.attn-noneed',function(){
  const uid=$(this).data('uid'), nm=$(this).data('name');
  if(!confirm('把「'+nm+'」標記為不需要圖章？\n\n之後這個人就不會再出現在上方提示區。\n'
            + '（可按「已標記為不需要圖章」那顆按鈕隨時取消）')) return;
  $.post(API,{action:'no_need_set',user_id:uid,on:1},r=>{
    if(!r.ok){alert(r.error||'操作失敗');return;}
    ATTN=r.rows||[]; ATTN_NONEED=r.no_need||[];
    $('#attnCnt').text(new Set(ATTN.map(x=>x.user_id)).size);
    $('#btnAttnNoNeed').toggle(ATTN_NONEED.length>0).text('已標記為不需要圖章：'+ATTN_NONEED.length+' 人');
    renderAttention();
  },'json');
});
$('#btnAttnNoNeed').on('click',function(){
  if(!ATTN_NONEED.length){ alert('目前沒有被標記為不需要圖章的人員。'); return; }
  let h='已標記為「不需要圖章」的人員：\n\n';
  ATTN_NONEED.forEach(function(x,i){
    h+=(i+1)+'. '+(x.dept_name||'')+(x.pos_name?' '+x.pos_name:'')+' '+x.name
      +(String(x.state)!=='1'?'（目前非在職）':'')+'\n';
  });
  h+='\n要取消哪一位的標記？請輸入上面的編號（直接按確定＝不取消）';
  const ans=prompt(h,'');
  const i=parseInt(ans,10);
  if(!i || i<1 || i>ATTN_NONEED.length) return;
  const t=ATTN_NONEED[i-1];
  $.post(API,{action:'no_need_set',user_id:t.user_id,on:0},r=>{
    if(!r.ok){alert(r.error||'操作失敗');return;}
    ATTN=r.rows||[]; ATTN_NONEED=r.no_need||[];
    $('#attnCnt').text(new Set(ATTN.map(x=>x.user_id)).size);
    $('#attnBar').toggle(ATTN.length>0 || ATTN_NONEED.length>0);
    $('#btnAttnNoNeed').toggle(ATTN_NONEED.length>0).text('已標記為不需要圖章：'+ATTN_NONEED.length+' 人');
    renderAttention();
    alert('已取消「'+t.name+'」的標記，他會重新出現在提示區。');
  },'json');
});

// ── 內頁頁籤（清冊/模板）與設定跳窗分頁 ──
$('.warm-tabs [data-tab]').on('click',function(){
  $(this).addClass('active').siblings().removeClass('active');
  const t=$(this).data('tab');
  $('#tab-reg').toggle(t==='reg'); $('#tab-tpl').toggle(t==='tpl');
});
$('#settingsModal .warm-tabs [data-stab]').on('click',function(){
  $(this).addClass('active').siblings().removeClass('active');
  const t=$(this).data('stab');
  $('#stab-type').toggle(t==='type'); $('#stab-auto').toggle(t==='auto'); if(t==='auto') loadAutoRules(); $('#stab-base').toggle(t==='base'); $('#stab-asdoc').toggle(t==='asdoc');
});
function baseState(base,ok){
  $('#baseState').html(base?('目前路徑：<code>'+esc(base)+'</code> '+(ok?'<span style="color:#26b99a;">✔ 可存取</span>':'<span style="color:#dd5138;">✘ 資料夾不存在（上傳時會嘗試自動建立）</span>')):'');
}
$('#btnBaseSave').on('click',function(){
  $.post(API+'?action=set_base',{base:$('#baseDir').val().trim()},r=>{
    if(!r.ok){alert(r.error||'儲存失敗');return;}
    $('#baseDir').val(r.base); baseState(r.base,r.base_ok); alert('已儲存');
  },'json');
});

// ── 列印文件綁定的 AS 文件編號（挑選器一律走共用 eg_asdoc_picker.js，ai-rules/16 第一之三節，禁止自刻）──
function renderAsDoc(){
  $('#asDocShow').val(AS_DOC ? (window.EGAsDoc?EGAsDoc.label(AS_DOC):(AS_DOC.doc_no+'（'+AS_DOC.doc_name+'）')) : '');
}
function saveAsDoc(id){
  $.post(API+'?action=save_asdoc',{doc_id:id||0},r=>{
    if(!r.ok){alert(r.error||'儲存失敗');return;}
    AS_DOC=r.as_doc||null; renderAsDoc();
  },'json');
}
$('#btnPickAsDoc').on('click',function(){
  EGAsDoc.open({docs:AS_DOCS, current:AS_DOC?AS_DOC.id:0, title:'圖章清冊 — AS 文件編號綁定',
    onSave:function(id){ saveAsDoc(id); }});
});
$('#btnClearAsDoc').on('click',function(){ if(AS_DOC && confirm('取消綁定後，列印版表頭退回「圖章清冊」、右下角不印文件編號。確定要取消嗎？')) saveAsDoc(0); });

// 找出這筆登記「實際該用哪顆模板」：優先用登記當時選的 template_id（後端已回傳，僅在該模板仍啟用時才有值）；
// 若未指定或已停用/刪除，才退回「同種類任一啟用模板」當備援——同種類若有多顆模板，備援結果不保證是哪一顆，
// 所以正常情況都應該有 template_id，備援只是舊資料/模板被停用時的優雅降級，不是常態。
function resolveTplFor(x){
  let tpl=null;
  if(x.template_id) tpl=(TPLS||[]).find(t=>String(t.id)===String(x.template_id)&&+t.is_active===1);
  if(!tpl) tpl=(TPLS||[]).find(t=>+t.is_active===1 && String(t.type_id||'')===String(x.type_id||''));
  return tpl||null;
}
// 清冊印模預覽：用 resolveTplFor 解析出的模板渲染，查無對應模板時（尚未設計）才退回舊版簡易章當佔位預覽。
function renderRegStamp(x){
  const tpl=resolveTplFor(x);
  if(tpl){
    let sc={}; try{sc=JSON.parse(tpl.schema_json||'{}');}catch(e){sc={};}
    const ctx={company:window.__ownCompany||'', dept:x.dept_name||x.user_main_dept_name||'', position:x.position_name||'', name:x.user_cname||'', date:dot(x.issue_date)};
    return EGStampTpl.render(Object.assign({},sc,{size:76}), ctx);
  }
  return EGStamp.stamp(x.holder_name, dot(x.issue_date), false);
}

// ── 清冊列表（後端分頁＋彙總）──
function loadList(p){
  page=p||page;
  const q=$('#fltName').val().trim(), st=$('#fltStatus').val(), tid=$('#fltType').val()||'';
  $.getJSON(API,{action:'list',q,status:st,type_id:tid,page,per},r=>{
    if(!r.ok){alert(r.error||'載入失敗');return;}
    total=r.total;
    $('#sumInfo').text(`使用中 ${r.summary.active} 顆／已停用 ${r.summary.revoked} 顆，共 ${total} 筆`);
    $('#regBody').html(r.rows.map(x=>{
      const stampHtml=renderRegStamp(x);
      const kindBadge=x.holder_kind==='position'?' <span class="status-chip" style="background:#dcd0e8;color:#3a2c4a;">職稱章</span>'
        :x.holder_kind==='user_dept'?' <span class="status-chip" style="background:#f0dfc3;color:#4a3a20;">部門人員章</span>'
        :x.holder_kind==='dept'?' <span class="status-chip" style="background:#e8dcc3;color:#4a3a20;">課室章</span>':'';
      // 持有人欄：部門人員章原本「姓名（部門）」擠在同一行會讓欄位變寬，改成部門自動換列顯示在姓名下方
      const holderHtml = x.holder_kind==='user_dept'
        ? `${esc(x.user_cname||'')}<br><span class="text-muted" style="font-size:11px;">${esc(x.dept_name||'')}</span>`
        : esc(x.holder_name);
      return `<tr>
      ${canManage?`<td style="text-align:center;"><input type="checkbox" class="reg-chk" value="${x.id}"></td>`:''}
      <td style="text-align:center;">${stampHtml}</td>
      <td>${holderHtml}${kindBadge}</td>
      <td>${x.type_name?esc(x.type_name):'<span class="text-muted">（未分類）</span>'}${x.tpl_name?'<br><span class="text-muted" style="font-size:11px;">模板：'+esc(x.tpl_name)+'</span>':''}</td>
      <td>${esc(x.issue_date||'')}</td>
      <td>${esc(x.revoke_date||'—')}</td>
      <td><span class="status-chip st-${x.status}">${x.status==='active'?'使用中':'已停用'}</span></td>
      <td>${esc(x.note||'')}</td>
      <td style="text-align:center;">${+x.has_asset?'<span style="color:#7a4e17;font-weight:bold;">已上傳</span>':'<span class="text-muted">—</span>'}</td>
      <td>${canManage?`
        ${x.user_id?`<button class="btn btn-default btn-xs scan-btn" data-uid="${x.user_id}" data-name="${esc(x.holder_name)}"><i class="fa fa-image"></i> 掃描章</button>`:''}
        <button class="btn btn-default btn-xs edit-btn" data-id="${x.id}" data-name="${esc(x.holder_name)}" data-date="${x.issue_date}" data-note="${esc(x.note||'')}" data-type="${x.type_id||''}"><i class="fa fa-pencil"></i></button>
        ${x.status==='active'?`<button class="btn btn-warning btn-xs rev-btn" data-id="${x.id}" data-name="${esc(x.holder_name)}"><i class="fa fa-ban"></i> 停用</button>`:''}
        <button class="btn btn-danger btn-xs del-btn" data-id="${x.id}" data-name="${esc(x.holder_name)}"><i class="fa fa-trash"></i></button>`:'<span class="text-muted">—</span>'}
      </td></tr>`;}).join('')||`<tr><td colspan="${canManage?10:9}" class="text-muted">尚無登記資料。</td></tr>`);
    $('#regChkAll').prop('checked',false); updateBatchDateBar();
    renderPager();
  });
}
function renderPager(){
  const pages=Math.max(1,Math.ceil(total/per)); if(page>pages)page=pages;
  let h='';
  h+=`<button class="btn btn-default btn-xs pg-btn" data-p="${page-1}" ${page<=1?'disabled':''}>‹</button> `;
  for(let i=Math.max(1,page-2);i<=Math.min(pages,page+2);i++)
    h+=`<button class="btn ${i===page?'btn-primary':'btn-default'} btn-xs pg-btn" data-p="${i}">${i}</button> `;
  h+=`<button class="btn btn-default btn-xs pg-btn" data-p="${page+1}" ${page>=pages?'disabled':''}>›</button>`;
  $('#pageBtns').html(h);
}
$('#pageBtns').on('click','.pg-btn',function(){ loadList(+$(this).data('p')); });
$('#perSel').on('change',function(){ per=+this.value; loadList(1); });
$('#fltName').on('input',function(){ clearTimeout(this._t); this._t=setTimeout(()=>loadList(1),400); });
$('#fltStatus,#fltType').on('change',()=>loadList(1));

// ── 批次改核發日期（清冊勾選，僅本頁）──
function checkedRegIds(){ return $('.reg-chk:checked').map(function(){return +this.value;}).get(); }
function updateBatchDateBar(){
  const n=checkedRegIds().length;
  $('#batchDateCnt').text(n);
  $('#btnBatchDateApply').prop('disabled', n===0 || !$('#batchDateVal').val());
}
$('#regBody').on('change','.reg-chk',updateBatchDateBar);
$('#regChkAll').on('change',function(){ $('.reg-chk').prop('checked', this.checked); updateBatchDateBar(); });
$('#batchDateVal').on('change input',updateBatchDateBar);
$('#btnBatchDateClear').on('click',function(){ $('.reg-chk,#regChkAll').prop('checked',false); updateBatchDateBar(); });
$('#btnBatchDateApply').on('click',function(){
  const ids=checkedRegIds(), d=$('#batchDateVal').val();
  if(!ids.length||!d) return;
  if(!confirm(`確定要把勾選的 ${ids.length} 筆登記，核發日期一律改成 ${d}？此動作會直接覆蓋，請先確認勾對筆數。`)) return;
  $.post(API+'?action=batch_update_date',{items:JSON.stringify(ids.map(id=>({id,issue_date:d})))},r=>{
    if(!r.ok){alert(r.error||'套用失敗');return;}
    alert(`已更新 ${r.updated} 筆${r.skipped?'，略過 '+r.skipped+' 筆':''}`);
    $('#batchDateVal').val(''); loadList();
  },'json');
});

// ── 核發日期健檢：比對持有人在 approval_record 最早一次實際核准的日期，早於核發日期＝登記資料可能有誤 ──
function openIssueCheck(){
  $('#issueCheckModal').modal('show');
  $('#issueCheckBody').html('<tr><td colspan="7" class="text-muted">檢查中…</td></tr>');
  $('#issueCheckSum,#btnIssueCheckApplyAll').hide();
  $.getJSON(API,{action:'check_issue_date'},r=>{
    if(!r.ok){$('#issueCheckBody').html(`<tr><td colspan="7" class="text-muted">${esc(r.error||'檢查失敗')}</td></tr>`);return;}
    ISSUE_FLAGS=r.rows||[];
    const nHire=ISSUE_FLAGS.filter(x=>x.reason==='before_hire').length, nUse=ISSUE_FLAGS.length-nHire;
    $('#issueCheckSum').show().text(`已核對 ${r.checked} 筆有明確持有人的登記，其中 ${ISSUE_FLAGS.length} 筆核發日期不合理（早於到職日期 ${nHire} 筆／晚於最早實際核准 ${nUse} 筆）。`);
    if(!ISSUE_FLAGS.length){ $('#issueCheckBody').html('<tr><td colspan="7" class="text-muted">沒有發現不合理的核發日期。</td></tr>'); return; }
    $('#btnIssueCheckApplyAll').show(); $('#icChkAll').prop('checked',true);
    $('#issueCheckBody').html(ISSUE_FLAGS.map(x=>`<tr>
      <td style="text-align:center;"><input type="checkbox" class="ic-chk" checked value="${x.id}"></td>
      <td>${esc(x.holder_name)}</td>
      <td>${x.type_name?esc(x.type_name):'<span class="text-muted">（未分類）</span>'}</td>
      <td style="color:${x.reason==='before_hire'?'#c0392b':'#dd5138'};font-size:12px;">${esc(x.reason_text)}</td>
      <td>${esc(x.issue_date)}</td>
      <td><input type="date" class="form-control input-sm ic-date" data-id="${x.id}" value="${esc(x.suggest_date)}" max="9999-12-31">
        <div class="text-muted" style="font-size:11px;">建議：${esc(x.suggest_date)}</div></td>
      <td><button class="btn btn-warning btn-xs ic-apply-one" data-id="${x.id}"><i class="fa fa-check"></i> 套用此列</button></td>
    </tr>`).join(''));
  });
}
$('#btnCheckIssueDate').on('click',openIssueCheck);
$('#icChkAll').on('change',function(){ $('.ic-chk').prop('checked', this.checked); });
function applyIssueDates(items){
  if(!items.length) return;
  $.post(API+'?action=batch_update_date',{items:JSON.stringify(items)},r=>{
    if(!r.ok){alert(r.error||'套用失敗');return;}
    loadList(); openIssueCheck();
  },'json');
}
$('#issueCheckBody').on('click','.ic-apply-one',function(){
  const id=+$(this).data('id'), d=$(this).closest('tr').find('.ic-date').val();
  if(!d){alert('請先選擇日期');return;}
  if(!confirm(`確定把這筆核發日期改成 ${d}？`)) return;
  applyIssueDates([{id,issue_date:d}]);
});
$('#btnIssueCheckApplyAll').on('click',function(){
  const items=$('.ic-chk:checked').map(function(){
    const id=+this.value, d=$(this).closest('tr').find('.ic-date').val();
    return d?{id,issue_date:d}:null;
  }).get().filter(Boolean);
  if(!items.length){ alert('請至少勾選一筆，且該列要有日期'); return; }
  if(!confirm(`確定把勾選的 ${items.length} 筆核發日期改成各自欄位裡目前顯示的日期？`)) return;
  applyIssueDates(items);
});

// ── 新增/編輯/停用/刪除 ──
$('#btnAdd').on('click',function(){
  const kind=$('#addKind').val();
  const p={holder_kind:kind,issue_date:$('#addDate').val(),type_id:$('#addType').val()||'',template_id:$('#addTpl').val()||'',note:$('#addNote').val().trim()};
  if(kind==='user'){
    if(!$('#addUser').val()){alert('請選擇人員');return;}
    p.user_id=$('#addUser').val();
  }else if(kind==='dept'){
    if(!$('#addDept').val()){alert('請選擇部門');return;}
    p.dept_id=$('#addDept').val();
  }else if(kind==='position'){ // 該部門的該職稱
    if(!$('#addDept').val()||!$('#addPosition').val()){alert('請選擇部門與職稱');return;}
    p.dept_id=$('#addDept').val(); p.position_id=$('#addPosition').val();
  }else{ // user_dept：部門所屬人員（先選部門篩出人員，再選人員）
    if(!$('#addDept').val()||!$('#addDeptUser').val()){alert('請選擇部門與人員');return;}
    p.dept_id=$('#addDept').val(); p.user_id=$('#addDeptUser').val();
  }
  $.post(API+'?action=add',p,r=>{
    if(!r.ok){alert(r.error||'登記失敗');return;}
    $('#addUser,#addDept,#addDeptUser,#addPosition').val(''); $('#addNote').val(''); $('#addDate').val(today());
    populateDeptUserOptions(); loadList(1);
    if(canManage) loadAttention();   // 剛登記好的人要從上方提示區消失
  },'json');
});
$('#regBody').on('click','.edit-btn',function(){
  curEditId=$(this).data('id');
  $('#editUserName').text($(this).data('name'));
  $('#editType').html(typeOpts($(this).data('type'),false));
  $('#editDate').val($(this).data('date')); $('#editNote').val($(this).data('note'));
  $('#editModal').modal('show');
});
$('#btnEditSave').on('click',function(){
  $.post(API+'?action=update',{id:curEditId,type_id:$('#editType').val()||'',issue_date:$('#editDate').val(),note:$('#editNote').val().trim()},r=>{
    if(!r.ok){alert(r.error||'儲存失敗');return;}
    $('#editModal').modal('hide'); loadList();
  },'json');
});

// ── 種類管理 ──
function bindChecks(cls,bt){
  const on=(bt||'').split(',');
  return ['user','dept','position'].map(k=>
    `<label style="font-size:12px;font-weight:normal;margin-right:6px;"><input type="checkbox" class="${cls}" value="${k}" ${on.includes(k)?'checked':''}> ${KIND_LABEL[k].replace('持有','')}</label>`
  ).join('');
}
function renderTypeMng(){
  $('#typeBody').html(TYPES.map(t=>`<tr>
    <td><input type="text" class="form-control input-sm type-name" data-id="${t.id}" value="${esc(t.type_name)}"></td>
    <td>${bindChecks('type-bt',t.bind_targets)}</td>
    <td style="text-align:center;">${+t.is_active?'<span style="color:#3c763d;">啟用</span>':'<span class="text-muted">已停用</span>'}</td>
    <td>
      <span id="type-flash-${t.id}" class="text-success" style="display:none;font-size:11.5px;margin-right:4px;"><i class="fa fa-check"></i> 已儲存</span>
      <button class="btn btn-warning btn-xs type-toggle" data-id="${t.id}">${+t.is_active?'停用':'啟用'}</button>
      <button class="btn btn-danger btn-xs type-del" data-id="${t.id}"><i class="fa fa-trash"></i></button>
    </td></tr>`).join('')||'<tr><td colspan="4" class="text-muted">尚無種類，請於下方新增。</td></tr>');
}
function reloadTypes(cb){
  $.getJSON(API+'?action=meta',m=>{
    if(!m.ok) return;
    TYPES=m.types||[];
    $('#fltType').html(typeOpts($('#fltType').val(),true));
    $('#addType').html(typeOpts($('#addType').val(),false));
    updateAddKindUI();
    renderTypeMng();
    if(cb)cb();
  });
}
$('#btnTypeAdd').on('click',function(){
  const name=$('#newTypeName').val().trim();
  if(!name){alert('請輸入種類名稱');return;}
  const bt=$('.newType-bt:checked').map((i,el)=>el.value).get().join(',');
  $.post(API+'?action=type_save',{id:0,type_name:name,bind_targets:bt},r=>{
    if(!r.ok){alert(r.error||'新增失敗');return;}
    $('#newTypeName').val(''); $('.newType-bt').prop('checked',false); reloadTypes();
  },'json');
});
// 修改即自動儲存（名稱失焦時／勾選綁定對象當下）：不需另按「存」，改後立刻生效並閃示「已儲存」
function saveTypeRow(id){
  const row=$('.type-name[data-id="'+id+'"]').closest('tr');
  const name=row.find('.type-name').val().trim();
  if(!name){alert('請輸入種類名稱');return;}
  const bt=row.find('.type-bt:checked').map((i,el)=>el.value).get().join(',');
  $.post(API+'?action=type_save',{id,type_name:name,bind_targets:bt},r=>{
    if(!r.ok){alert(r.error||'儲存失敗');return;}
    reloadTypes(()=>{
      loadList();
      $('#type-flash-'+id).stop(true,true).show().delay(1200).fadeOut(400);
    });
  },'json');
}
$('#typeBody').on('change','.type-bt',function(){ saveTypeRow($(this).closest('tr').find('.type-name').data('id')); });
$('#typeBody').on('blur','.type-name',function(){ saveTypeRow($(this).data('id')); });
$('#typeBody').on('click','.type-toggle',function(){
  $.post(API+'?action=type_toggle',{id:$(this).data('id')},r=>{
    if(!r.ok){alert(r.error||'切換失敗');return;}
    reloadTypes();
  },'json');
});
$('#typeBody').on('click','.type-del',function(){
  if(!confirm('確定刪除此種類？（已被登記使用的種類無法刪除，可改停用）')) return;
  $.post(API+'?action=type_delete',{id:$(this).data('id')},r=>{
    if(!r.ok){alert(r.error||'刪除失敗');return;}
    reloadTypes();
  },'json');
});
let curRevId=0;
$('#regBody').on('click','.rev-btn',function(){
  curRevId=$(this).data('id');
  $('#revUserName').text($(this).data('name'));
  $('#revDate').val(today());
  $('#revModal').modal('show');
});
$('#btnRevSave').on('click',function(){
  const d=$('#revDate').val();
  if(!/^\d{4}-\d{2}-\d{2}$/.test(d)){alert('請選擇停用/繳回日期');return;}
  $.post(API+'?action=revoke',{id:curRevId,revoke_date:d},r=>{
    if(!r.ok){alert(r.error||'停用失敗');return;}
    $('#revModal').modal('hide'); loadList();
    if(canManage) loadAttention();   // 停用後此人可能變成完全沒有圖章，要重新出現在提示區
  },'json');
});
$('#regBody').on('click','.del-btn',function(){
  const id=$(this).data('id'), name=$(this).data('name');
  if(!confirm(`確定刪除「${name}」這筆登記？（僅供誤登記時使用，刪除不可復原）`)) return;
  $.post(API+'?action=delete',{id},r=>{ if(!r.ok){alert(r.error||'刪除失敗');return;} loadList();
    if(canManage) loadAttention(); },'json');
});

// ── CSV / 列印 ──
$('#btnCsv').on('click',function(){
  location.href=API+'?action=csv&q='+encodeURIComponent($('#fltName').val().trim())+'&status='+encodeURIComponent($('#fltStatus').val())+'&type_id='+encodeURIComponent($('#fltType').val()||'');
});
$('#btnPageHelp').on('click',function(){ $('#helpUseMask').modal('show'); });
$('#btnPrint').on('click',function(){
  const q=$('#fltName').val().trim(), st=$('#fltStatus').val(), tid=$('#fltType').val()||'';
  // 抬頭資料（公司全名＋綁定的 AS 文件）與清冊資料一起備齊才開視窗，避免標題先出來、編號後到
  $.when(
    $.getJSON(API,{action:'print_meta'}),
    $.getJSON(API,{action:'list',q,status:st,type_id:tid,all:1})
  ).done(function(mArr,rArr){
    const m=mArr[0], r=rArr[0];
    if(!m.ok||!r.ok){alert((m&&m.error)||(r&&r.error)||'載入失敗');return;}
    // 表頭＝綁定 AS 文件的表單名稱（ai-rules/16 第一之二節：禁寫死；未綁定才退回預設）
    const title  = m.doc_name || '圖章清冊';
    const asTxt  = String(m.doc_no||'').replace(/['\\]/g,'');
    // 「新增／作廢」兩個打勾欄一律由資料推導，不另存旗標欄位（鐵律4）：作廢＝已停用（status=revoked）／其餘＝新增。
    // 2026-09-24 使用者要求取消「修訂」欄（原本 modified_at 只要被任何編輯動作動過就打勾，
    // 連「核發日期健檢」批次修正日期都會算進去，跟紙本習慣的「新增/作廢」二分不合），已移除該欄與其判定。
    const tick=v=>v?'V':'';
    function rowHtml(x,i){
      // 備註：系統自動寫入的「批次建立」屬內部作業痕跡，正式清冊（外部稽核用）一律不印；人工填寫的備註照印
      const noteRaw=(String(x.note||'').trim()===SYS_NOTE_BATCH)?'':x.note;
      const isVoid = x.status==='revoked';
      // holder_kind==='user'＝這筆登記沒有綁定任何部門（圖章本身也沒印部門），保管部門一律印 NA、備註加註「個人保管」，
      // 不要退回該人主要部門顯示——退回單一部門看起來像是「這章歸屬那個部門」，但事實上這筆登記跟部門完全無關（2026-09-24 使用者更正）。
      const isNoDept = x.holder_kind==='user';
      const keepDept = isNoDept ? 'NA' : (x.dept_name || x.user_main_dept_name || '');
      // 保管人：職稱章與課室章沒有特定個人，印職稱或「（部門保管）」，不可留白讓人以為漏填
      const keepWho  = x.holder_kind==='position' ? (x.position_name||'')
                     : x.holder_kind==='dept'     ? '（部門保管）'
                     : (x.user_cname||'');
      const note = isNoDept ? ['個人保管', noteRaw].filter(Boolean).join('／') : noteRaw;
      return `<tr>
      <td>${i+1}</td>
      <td>${esc(dot(x.issue_date))}</td>
      <td>${esc(x.revoke_date?dot(x.revoke_date):'—')}</td>
      <td class="tk">${tick(!isVoid)}</td><td class="tk">${tick(isVoid)}</td>
      <td class="tl">${x.type_name?esc(x.type_name):'（未分類）'}</td>
      <td class="tl">${x.tpl_name?esc(x.tpl_name):'—'}</td>
      <td class="pst">${renderRegStamp(x)}</td>
      <td class="tl">${esc(keepDept)}</td>
      <td class="tl">${esc(keepWho)}</td>
      <td class="tl">${esc(note)}</td></tr>`;
    }
    // 【為什麼不用 @page 的 @bottom-left／@bottom-right 印頁碼與編號】2026-09-22 使用者實測回報
    // 「多頁沒有頁次」「已綁定卻印不出 AS 編號」「第二頁貼齊紙張最上緣會被裁掉」——三件事是同一個根因：
    // 瀏覽器列印視窗的「邊界」只要被選成「無／最小」，Chrome 就直接蓋掉 @page 的 margin，
    // margin box 一沒有空間，頁碼與編號整組不會被畫出來，內容也同時貼到紙邊（ai-rules/16 第四之二之二已記載此行為）。
    // 所以改成「每頁固定筆數分段」＝ai-rules/16 第四之五節清單型多頁文件的作法：每頁自己印大標題、表頭與頁尾，
    // 留白由每頁容器的 padding 提供，不論使用者的列印邊界怎麼設定都一定看得到、也不會被裁到。
    // 這不違反 print_pagination 鐵則——鐵則禁的是「JS 量高度自算分頁」，這裡是固定筆數切頁、頁數是確定的。
    const PER_PAGE=8;                      // 每頁筆數：A4 橫式可用高度換算（印模列高 62px），已用 printToPDF 實測不溢出
    const MG=6, PAD_T=10, PAD_B=8;         // @page 邊界(mm)＋每頁容器的上/下留白(mm)；左右同 PAD_T
                                           // 留白刻意由容器 padding 撐（10mm），@page 這 6mm 只是加碼：
                                           // 列印邊界被選成「無」時 @page 會被蓋掉，那時仍有 10mm 不會被裁
    const chunks=[];
    for(let i=0;i<r.rows.length;i+=PER_PAGE) chunks.push({rows:r.rows.slice(i,i+PER_PAGE),base:i});
    if(!chunks.length) chunks.push({rows:[],base:0});
    const totalPages=chunks.length;
    const css=`
      *{box-sizing:border-box;}
      @page{size:A4 landscape;margin:${MG}mm;}
      body{margin:0;padding:0;font-family:"Microsoft JhengHei","微軟正黑體",sans-serif;color:#3a2a17;font-size:12px;
           -webkit-print-color-adjust:exact;print-color-adjust:exact;}
      /* 每頁一個容器，四邊留白由它自己的 padding 給（列印邊界被設成「無」時 @page 的 margin 會被蓋掉，
         那時就只剩這一層撐著，所以這裡不能只給 5mm） */
      .pg{padding:${PAD_T}mm ${PAD_T}mm ${PAD_B}mm;page-break-after:always;break-after:page;}
      .pg:last-child{page-break-after:auto;break-after:auto;}
      .p-comp{font-size:22px;font-weight:bold;text-align:center;margin-bottom:2px;}
      .p-title{font-size:16px;font-weight:bold;text-align:center;letter-spacing:4px;margin-bottom:4px;}
      .p-sub{font-size:11px;color:#6b5636;text-align:center;margin-bottom:6px;}
      table{width:100%;max-width:100%;table-layout:fixed;border-collapse:collapse;}
      th,td{border:1px solid #666;padding:3px 5px;text-align:center;word-wrap:break-word;overflow-wrap:break-word;}
      th{background:#f7e0bd;font-size:11.5px;}
      td.tl{text-align:left;}
      td.tk{font-weight:bold;font-size:13px;}
      tr{page-break-inside:avoid;break-inside:avoid;}
      /* 頁尾：左下＝頁次（多頁才印）、右下＝綁定的 AS 文件編號（每頁都印，ai-rules/16 第二、三節） */
      .pg-foot{display:flex;justify-content:space-between;align-items:flex-end;font-size:9pt;color:#333;margin-top:5px;}
      /* 印模欄：章一律等比例，不可用 width/height 各給一個值把長方形模板章壓成正方形（ai-rules/18 第10條：
         密集逐列表格不套 91px 固定尺寸，改以列高為準等比縮放，這樣圓章與長方章都不會變形） */
      td.pst{height:62px;padding:2px;}
      .stamp-wrap{display:inline-block;line-height:0;}
      td.pst svg,td.pst img{width:auto;height:auto;max-height:56px;max-width:100%;vertical-align:middle;
           -webkit-print-color-adjust:exact;print-color-adjust:exact;}
    `;
    const colg=`<colgroup>
        <col style="width:34px"><col style="width:74px"><col style="width:74px">
        <col style="width:38px"><col style="width:38px">
        <col style="width:9%"><col style="width:12%"><col style="width:96px">
        <col style="width:10%"><col style="width:9%"><col>
      </colgroup>`;
    const thead=`<thead><tr><th>NO</th><th>核發日期</th><th>停用／<br>繳回日</th><th>新增</th><th>作廢</th>
      <th>類別</th><th>印章名稱</th><th>印章樣</th><th>保管部門</th><th>保管人</th><th>備註</th></tr></thead>`;
    // 每頁都重複大標題與表頭（清單型多頁文件，ai-rules/16 第四之五節）；統計那一行只印在第 1 頁
    const body=chunks.map(function(ck,pi){
      return `<div class="pg">
        <div class="p-comp">${esc(window.__ownCompany||'')}</div>
        <div class="p-title">${esc(title)}</div>
        <div class="p-sub">使用中 ${r.summary.active} 顆／已停用 ${r.summary.revoked} 顆，共 ${r.total} 筆　列印日期：${dot(today())}</div>
        <table>${colg}${thead}<tbody>${ck.rows.map(function(x,i){return rowHtml(x,ck.base+i);}).join('')
          || '<tr><td colspan="11" style="padding:18px;color:#8a7455;">無符合條件的資料</td></tr>'}</tbody></table>
        <div class="pg-foot"><span>${totalPages>1?('第 '+(pi+1)+' 頁／共 '+totalPages+' 頁'):''}</span><span>${esc(asTxt)}</span></div>
      </div>`;
    }).join('');
    const w=window.open('','_blank');
    if(!w){alert('列印視窗被瀏覽器封鎖，請允許此網站開啟彈出視窗');return;}
    // <base>：新視窗是 about:blank，掃描實體章的 <image href="/EGsystem/..."> 沒有 base 就解析不出來＝整欄印不出章
    w.document.write(`<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="utf-8">
      <base href="${location.origin}/"><title>${esc(title)}</title><style>${css}</style></head><body>${body}
      <scr`+`ipt>window.onload=function(){ setTimeout(function(){window.print();},600); };</scr`+`ipt></body></html>`);
    w.document.close();
    // 列印紀錄（ai-rules/23）：記的是「按下列印」這個動作，送出即忘、失敗不影響列印
    if(window.EGPrintLog) EGPrintLog.record({source:'stamp_list', doc_name:title, doc_kind:'form',
      ref_table:'stamp_register', note:'共 '+r.total+' 筆'});
  }).fail(function(){ alert('載入失敗'); });
});

// ── 掃描章 Modal ──
$('#regBody').on('click','.scan-btn',function(){
  curScanUid=$(this).data('uid'); curScanName=$(this).data('name');
  $('#scanUserName').text(curScanName);
  $('#scanFile').val('');
  refreshScanUI();
  $('#scanModal').modal('show');
});
function refreshScanUI(){
  // 重新抓對照表確認此人是否已有掃描章
  $.getJSON(API+'?action=asset_map',r=>{
    curAsset=(r.ok&&r.map&&r.map[curScanName])?r.map[curScanName]:null;
    if(curAsset&&curAsset.uid!==curScanUid) curAsset=null;   // 同名不同人保護
    if(curAsset){
      EGStamp.setAssets(r.map);
      $('#btnAssetDel').show(); $('#bandArea').show();
      $('#bandImg').attr('src',API+'?action=asset_img&user_id='+curScanUid+'&t='+curAsset.t);
      setBand(curAsset.top,curAsset.bot);
    }else{
      $('#btnAssetDel').hide(); $('#bandArea').hide();
    }
  });
}
$('#btnUpload').on('click',function(){
  const f=$('#scanFile')[0].files[0];
  if(!f){alert('請先選擇掃描圖檔');return;}
  const fd=new FormData();
  fd.append('user_id',curScanUid); fd.append('file',f);
  $(this).prop('disabled',true).text('處理中…');
  $.ajax({url:API+'?action=asset_upload',method:'POST',data:fd,processData:false,contentType:false,dataType:'json'})
    .done(r=>{ if(!r.ok){alert(r.error||'上傳失敗');return;} refreshScanUI(); loadList(); })
    .fail(x=>alert((x.responseJSON&&x.responseJSON.error)||'上傳失敗'))
    .always(()=>$('#btnUpload').prop('disabled',false).html('<i class="fa fa-upload"></i> 上傳並去背'));
});
$('#btnAssetDel').on('click',function(){
  if(!confirm(`確定刪除「${curScanName}」的掃描章？簽核顯示將回退為電子章（純SVG）。`)) return;
  $.post(API+'?action=asset_delete',{user_id:curScanUid},r=>{
    if(!r.ok){alert(r.error||'刪除失敗');return;}
    refreshScanUI(); loadList();
  },'json');
});

// ── 日期帶拖拉框選 ──
let bandTop=32, bandBot=66, dragLine=null;
function setBand(t,b){
  bandTop=+t; bandBot=+b;
  $('#lineTop').css('top',bandTop+'%'); $('#lineBot').css('top',bandBot+'%');
  $('#bandShade').css({top:bandTop+'%',height:(bandBot-bandTop)+'%'});
  $('#pctTop').text(bandTop.toFixed(1)); $('#pctBot').text(bandBot.toFixed(1));
  $('#scanPreview').html(EGStamp.scan(curScanName, dot(today()), false, {uid:curScanUid, top:bandTop, bot:bandBot, t:(curAsset?curAsset.t:0)}));
  $('#scanPreview svg').attr({width:120,height:120});
}
$('#lineTop,#lineBot').on('mousedown',function(e){ dragLine=this.id; e.preventDefault(); });
$(document).on('mousemove',function(e){
  if(!dragLine) return;
  const box=$('#bandBox')[0].getBoundingClientRect();
  let pct=Math.max(0,Math.min(100,(e.clientY-box.top)/box.height*100));
  if(dragLine==='lineTop') setBand(Math.min(pct,bandBot-4),bandBot);
  else setBand(bandTop,Math.max(pct,bandTop+4));
}).on('mouseup',function(){ dragLine=null; });
$('#btnBandSave').on('click',function(){
  $.post(API+'?action=asset_band',{user_id:curScanUid,band_top:bandTop.toFixed(2),band_bottom:bandBot.toFixed(2)},r=>{
    if(!r.ok){alert(r.error||'儲存失敗');return;}
    alert('已儲存日期帶位置'); refreshScanUI(); loadList();
  },'json');
});

// ── 線上圖章模板（設計器）──
let TPLS=[], curTplId=0, lastTokInput=null;
// 前綴內的日期變數即時展開成「今天」的實際日期，供各處預覽/試算使用；真正蓋章時後端 next_serial 用同一套規則、當下日期重算
function resolveSerialPrefix(prefix){
  const d=new Date(), y=d.getFullYear();
  const roc=String(y-1911).padStart(3,'0'), mm=String(d.getMonth()+1).padStart(2,'0'), dd=String(d.getDate()).padStart(2,'0');
  return (prefix||'').replace(/\{民國年\}/g,roc).replace(/\{西元年\}/g,String(y)).replace(/\{月\}/g,mm).replace(/\{日\}/g,dd);
}
function sampleCtx(){
  return {company:window.__ownCompany||'公司全名',dept:'品保課',position:'課長',name:'王小明',date:dot(today()),
          serial:resolveSerialPrefix($('#serPrefix').val())+String(+$('#serStart').val()||1).padStart(+$('#serDigits').val()||3,'0')};
}
function tplRowHtml(h,text,fs,mode,wrapn,fill){
  const isWrap=mode==='wrap';
  return `<tr><td><input type="number" class="form-control input-sm tpl-h" value="${h}" min="1" max="100" step="1"></td>
    <td><input type="text" class="form-control input-sm tpl-text" value="${esc(text)}"></td>
    <td><input type="number" class="form-control input-sm tpl-fs" value="${fs>0?fs:''}" placeholder="自動" min="4" max="60" step="0.5"></td>
    <td><select class="form-control input-sm tpl-mode">
      <option value="shrink" ${!isWrap?'selected':''}>縮小</option>
      <option value="wrap" ${isWrap?'selected':''}>換列</option></select></td>
    <td><input type="number" class="form-control input-sm tpl-wrapn" value="${wrapn>0?wrapn:''}" placeholder="自動" min="1" max="20" step="1" ${isWrap?'':'disabled'}></td>
    <td><input type="number" class="form-control input-sm tpl-fill" value="${fill>0?fill:''}" placeholder="不撐滿" min="50" max="200" step="5"></td>
    <td style="text-align:center;"><button class="btn btn-danger btn-xs tpl-row-del"><i class="fa fa-times"></i></button></td></tr>`;
}
$('#tplRows').on('change','.tpl-mode',function(){
  $(this).closest('tr').find('.tpl-wrapn').prop('disabled', $(this).val()!=='wrap').val('');
});
// 大小(px) ↔ 公分外徑雙向換算（2026-08-13 使用者明確要求）：96px＝1英吋＝2.54公分，是全站列印高度換算既有公式
// （見 ai-rules/16、egPrintWindow 的 pageH 計算），這裡沿用同一套避免兩邊數字對不起來。
// schema 仍然只存 px（既有模板相容），公分只是這個輸入框幫你算，不是新的資料格式。
var PX_PER_CM = 96/2.54;
function tplSizeCmSync(fromPx){
  if (fromPx) { $('#tplSizeCm').val((((+$('#tplSize').val()||0))/PX_PER_CM).toFixed(2)); }
  else { $('#tplSize').val(Math.round((+$('#tplSizeCm').val()||0)*PX_PER_CM)); }
}
// tplPreview() 本身已經掛在 #tplModal 的 input/change 事件委派上（見下方），這裡只需同步另一個換算框即可，不用重複呼叫。
$('#tplSize').on('input', function(){ tplSizeCmSync(true); });
$('#tplSizeCm').on('input', function(){ tplSizeCmSync(false); });
function tplSchemaFromUI(){
  const rows=[];
  $('#tplRows tr').each(function(){
    rows.push({h:+$(this).find('.tpl-h').val()||1, text:$(this).find('.tpl-text').val()||'',
               fs:+$(this).find('.tpl-fs').val()||0, mode:$(this).find('.tpl-mode').val()||'shrink',
               wrapn:+$(this).find('.tpl-wrapn').val()||0,
               fill:+$(this).find('.tpl-fill').val()||0});
  });
  return {shape:$('#tplShape').val(), color:$('#tplColor').val(), size:+$('#tplSize').val()||100,
          ratio:+$('#tplRatio').val()||1, stroke:+$('#tplStroke').val()||2.6, font:$('#tplFont').val(), rows,
          fillRatio:Math.min(100,Math.max(10,+$('#tplFillRatio').val()||90))/100, noScale:$('#tplNoScale').is(':checked')};
}
function tplPreview(){
  $('#tplPreview').html(EGStampTpl.render(tplSchemaFromUI(), sampleCtx()));
  updateSerExplain();
}
// 跳號規則即時試算說明：依目前設定列出前三個號與歸零說明，設定當下就看得懂會怎麼跳
function updateSerExplain(){
  const pre=resolveSerialPrefix($('#serPrefix').val()), dg=+$('#serDigits').val()||3;
  const st=+$('#serStart').val()||1, sp=+$('#serStep').val()||1;
  const pad=n=>pre+String(n).padStart(dg,'0');
  const seq=[st,st+sp,st+sp*2].map(pad).join('　→　');
  const rs={none:'不歸零：編號一直連續累加',
            day:'每日歸零：每天第一次蓋章重新從 '+pad(st)+' 開始（跨日自動變號，各日流水獨立）',
            year:'每年歸零：每年第一次蓋章重新從 '+pad(st)+' 開始（各年度流水獨立）',
            month:'每月歸零：每月第一次蓋章重新從 '+pad(st)+' 開始'}[$('#serReset').val()]||'';
  $('#serExplain').html('目前規則試算（今天）：<strong>'+esc(seq)+'　→　…</strong>｜'+esc(rs));
}
$('#tplModal').on('input change','input,select',tplPreview);
$('#tplModal').on('focusin','.tpl-text',function(){ lastTokInput=this; });
$('#tokenBtns').on('click','.tok',function(e){
  e.preventDefault();
  if(!lastTokInput){alert('請先點選要插入的內容框');return;}
  const t=$(this).data('t'), el=lastTokInput, s=el.selectionStart||el.value.length;
  el.value=el.value.slice(0,s)+t+el.value.slice(el.selectionEnd||s);
  el.focus(); el.selectionStart=el.selectionEnd=s+t.length;
  tplPreview();
});
$('#serTokenBtns').on('click','.ser-tok',function(e){
  e.preventDefault();
  const t=$(this).data('t'), el=$('#serPrefix')[0], s=el.selectionStart!=null?el.selectionStart:el.value.length;
  const e2=el.selectionEnd!=null?el.selectionEnd:s;
  el.value=el.value.slice(0,s)+t+el.value.slice(e2);
  el.focus(); el.selectionStart=el.selectionEnd=s+t.length;
  tplPreview();
});
$('#tplModal').on('click','.tpl-row-del',function(){
  if($('#tplRows tr').length<=1){alert('至少保留一列');return;}
  $(this).closest('tr').remove(); tplPreview();
});
$('#btnTplRowAdd').on('click',function(){ $('#tplRows').append(tplRowHtml(30,'',0,'shrink',0,0)); tplPreview(); });
$('#tplModal').on('click','.tpl-color',function(e){ e.preventDefault(); $('#tplColor').val($(this).data('c')); tplPreview(); });

function openTplModal(t){
  curTplId=t?t.id:0;
  $('#tplType').html(typeOpts(t?t.type_id:'',false).replace('（未分類）','（不綁種類）'));
  $('#tplName').val(t?t.tpl_name:'');
  const sc=t?JSON.parse(t.schema_json||'{}'):{shape:'circle',color:'#cf3a2b',size:100,ratio:1,stroke:2.6,font:'kai',
    rows:[{h:30,text:'{部門}'},{h:40,text:'{日期}'},{h:30,text:'{姓名}'}]};
  $('#tplShape').val(sc.shape||'circle'); $('#tplColor').val(sc.color||'#cf3a2b');
  $('#tplSize').val(sc.size||100); tplSizeCmSync(true); $('#tplRatio').val(sc.ratio||1);
  $('#tplStroke').val(sc.stroke||2.6); $('#tplFont').val(sc.font||'kai');
  $('#tplFillRatio').val(Math.round((sc.fillRatio!=null?sc.fillRatio:0.9)*100)); $('#tplNoScale').prop('checked', !!sc.noScale);
  $('#tplRows').html((sc.rows&&sc.rows.length?sc.rows:[{h:100,text:''}]).map(r=>tplRowHtml(r.h,r.text,+r.fs||0,r.mode||'shrink',+r.wrapn||0,+r.fill||0)).join(''));
  $('#serPrefix').val(t?t.serial_prefix:''); $('#serDigits').val(t?t.serial_digits:3);
  $('#serStart').val(t?t.serial_start:1); $('#serStep').val(t?t.serial_step:1);
  $('#serReset').val(t?t.serial_reset:'none');
  tplPreview();
  $('#tplModal').modal('show');
}
$('#btnTplNew').on('click',()=>openTplModal(null));
$('#btnTplSave').on('click',function(){
  const name=$('#tplName').val().trim();
  if(!name){alert('請輸入模板名稱');return;}
  $.post(API+'?action=tpl_save',{id:curTplId,tpl_name:name,type_id:$('#tplType').val()||'',
    schema:JSON.stringify(tplSchemaFromUI()),
    serial_prefix:$('#serPrefix').val().trim(),serial_digits:$('#serDigits').val(),
    serial_start:$('#serStart').val(),serial_step:$('#serStep').val(),serial_reset:$('#serReset').val()},r=>{
    if(!r.ok){alert(r.error||'儲存失敗');return;}
    $('#tplModal').modal('hide'); loadTpls();
  },'json');
});
function serialRuleText(t){
  return esc(resolveSerialPrefix(t.serial_prefix))+'#'.repeat(Math.min(10,+t.serial_digits||3))
    +'　起'+t.serial_start+' 跳'+t.serial_step
    +({none:'',day:' 每日歸零',year:' 每年歸零',month:' 每月歸零'}[t.serial_reset]||'');
}
function loadTpls(cb){
  $.getJSON(API+'?action=tpl_list',r=>{
    if(!r.ok) return;
    TPLS=r.rows||[];
    $('#tplBody').html(TPLS.map(t=>{
      let sc={}; try{sc=JSON.parse(t.schema_json||'{}');}catch(e){}
      const prev=EGStampTpl.render(Object.assign({},sc,{size:76}),
        {company:window.__ownCompany||'公司全名',dept:'品保課',position:'課長',name:'王小明',date:dot(today()),
         serial:resolveSerialPrefix(t.serial_prefix)+String(t.serial_start||1).padStart(+t.serial_digits||3,'0')});
      return `<tr>
        <td style="text-align:center;">${prev}</td>
        <td>${esc(t.tpl_name)}</td>
        <td>${t.type_name?esc(t.type_name):'<span class="text-muted">（不綁種類）</span>'}</td>
        <td style="font-size:12px;">${serialRuleText(t)}</td>
        <td>${+t.is_active?'<span style="color:#3c763d;">啟用</span>':'<span class="text-muted">停用</span>'}</td>
        <td>${canManage?`
          <button class="btn btn-default btn-xs tplrow-edit" data-id="${t.id}"><i class="fa fa-pencil"></i> 設計</button>
          <button class="btn btn-default btn-xs tplrow-dup" data-id="${t.id}" title="以此模板為底稿另存一份新模板，方便微調外框/顏色/種類等設定"><i class="fa fa-copy"></i> 複製</button>
          <button class="btn btn-warning btn-xs tplrow-toggle" data-id="${t.id}">${+t.is_active?'停用':'啟用'}</button>
          <button class="btn btn-danger btn-xs tplrow-del" data-id="${t.id}"><i class="fa fa-trash"></i></button>`:'<span class="text-muted">—</span>'}
        </td></tr>`;}).join('')||'<tr><td colspan="6" class="text-muted">尚無模板，請新增。</td></tr>');
    if(canManage) populateAddTpl();   // 新增登記的「模板」下拉同步更新（啟用/停用/刪除/改種類都會影響可選清單）
    if(cb) cb();
  });
}
$('#tplBody').on('click','.tplrow-edit',function(){
  const t=TPLS.find(x=>String(x.id)===String($(this).data('id')));
  if(t) openTplModal(t);
});
$('#tplBody').on('click','.tplrow-dup',function(){
  const t=TPLS.find(x=>String(x.id)===String($(this).data('id')));
  if(!t) return;
  openTplModal(t);           // 先把來源模板的設定整組帶入設計器
  curTplId=0;                // 存檔時新增一筆，不覆蓋原本
  $('#tplName').val(t.tpl_name+'（複製）');
});
$('#tplBody').on('click','.tplrow-toggle',function(){
  $.post(API+'?action=tpl_toggle',{id:$(this).data('id')},r=>{ if(!r.ok){alert(r.error||'失敗');return;} loadTpls(); },'json');
});
$('#tplBody').on('click','.tplrow-del',function(){
  if(!confirm('確定刪除此模板？（編號流水紀錄將一併刪除，不可復原）')) return;
  $.post(API+'?action=tpl_delete',{id:$(this).data('id')},r=>{ if(!r.ok){alert(r.error||'失敗');return;} loadTpls(); },'json');
});

// ── 批次建立登記（僅超級管理員 員工ID=1）──
let batchMembers=[];
$('#btnBatchAdd').on('click',function(){
  $('#batchDeptWrap').html(DEPTS.map(d=>`<label style="display:block;font-weight:normal;margin:2px 0;"><input type="checkbox" class="batch-dept" value="${d.id}"> ${esc(d.name)}</label>`).join('')||'<span class="text-muted">（無部門資料）</span>');
  $('#batchTplWrap').html((TPLS||[]).filter(t=>+t.is_active===1).map(t=>`<label style="display:block;font-weight:normal;margin:2px 0;"><input type="checkbox" class="batch-tpl" value="${t.id}"> ${t.type_name?esc(t.type_name)+'｜':''}${esc(t.tpl_name)}</label>`).join('')||'<span class="text-muted">（尚無啟用模板）</span>');
  $('#batchDate').val(today());
  $('#batchPreviewBody').html('<tr><td colspan="4" class="text-muted">請先選部門與模板後按「產生名單」。</td></tr>');
  $('#batchResult').text(''); $('#batchChkAll').prop('checked',true);
  $('#batchModal').modal('show');
});
// 模板內容有沒有用到部門變數（{部門}/{部門簡稱}）：有的話同一人主職位部門、兼任職位部門要各印一顆（部門文字不同、不能只印一顆）
function batchTplNeedsDept(tpl){
  let sc={}; try{sc=JSON.parse(tpl.schema_json||'{}');}catch(e){sc={};}
  return (sc.rows||[]).some(r=>/\{部門\}|\{部門簡稱\}/.test(r.text||''));
}
// 依印章種類 bind_targets 判斷此模板屬於批次的哪種模式：個人(不綁部門，同人只列一次)／部門所屬人員(dept_id+user_id組合，主/兼任部門各一筆)；純部門或純職稱綁定不涉及挑人，批次不適用。
// 種類綁定為「個人」或未限制時，若模板本身有部門變數，改用部門所屬人員模式（主/兼任部門各一筆），避免同一人不同部門的印文被誤判成同一顆而漏建。
function batchTplKind(tpl){
  const t=TYPES.find(x=>String(x.id)===String(tpl.type_id));
  const bt=t&&t.bind_targets?t.bind_targets.split(',').filter(Boolean):[];
  const hasU=!bt.length||bt.includes('user'), hasD=bt.includes('dept');
  if(!hasU) return null;
  if(hasD||batchTplNeedsDept(tpl)) return 'user_dept';
  return 'user';
}
function batchRowHtml(tpl,kind,uid,uname,deptId,deptLabel){
  return `<tr><td><input type="checkbox" class="batch-row-chk" checked
      data-tpl="${tpl.id}" data-type="${tpl.type_id||''}" data-kind="${kind}" data-uid="${uid}" data-dept="${deptId||''}"></td>
    <td>${tpl.type_name?esc(tpl.type_name)+'｜':''}${esc(tpl.tpl_name)}</td>
    <td>${deptLabel?esc(deptLabel):'<span class="text-muted">—</span>'}</td>
    <td>${esc(uname)}</td></tr>`;
}
$('#btnBatchGen').on('click',function(){
  const deptIds=$('.batch-dept:checked').map((i,el)=>el.value).get();
  const tplIds=$('.batch-tpl:checked').map((i,el)=>el.value).get();
  if(!deptIds.length){alert('請至少選一個部門');return;}
  if(!tplIds.length){alert('請至少選一種圖章模板');return;}
  $.getJSON(API,{action:'batch_members',dept_ids:deptIds.join(',')},r=>{
    if(!r.ok){alert(r.error||'載入名單失敗');return;}
    batchMembers=r.rows||[];
    const tpls=tplIds.map(id=>(TPLS||[]).find(t=>String(t.id)===String(id))).filter(Boolean);
    const rowsHtml=[];
    tpls.forEach(tpl=>{
      const kind=batchTplKind(tpl);
      if(!kind){ rowsHtml.push(`<tr><td colspan="4" class="text-muted">「${esc(tpl.tpl_name)}」種類非個人／部門所屬人員綁定，不適用批次建立，已略過。</td></tr>`); return; }
      if(kind==='user'){
        const seen=new Set();
        batchMembers.forEach(m=>{
          if(seen.has(m.user_id)) return; seen.add(m.user_id);
          rowsHtml.push(batchRowHtml(tpl,kind,m.user_id,m.user_cname,null,''));
        });
      }else{
        batchMembers.forEach(m=>{
          rowsHtml.push(batchRowHtml(tpl,kind,m.user_id,m.user_cname,m.department_id,m.dept_name+(+m.is_main?'':'（兼）')));
        });
      }
    });
    $('#batchPreviewBody').html(rowsHtml.join('')||'<tr><td colspan="4" class="text-muted">選定部門內查無在職成員。</td></tr>');
    $('#batchResult').text(''); $('#batchChkAll').prop('checked',true);
  });
});
$('#batchChkAll').on('change',function(){ $('.batch-row-chk').prop('checked',this.checked); });
$('#btnBatchSave').on('click',function(){
  const items=$('.batch-row-chk:checked').map((i,el)=>{
    const $e=$(el);
    return {template_id:$e.data('tpl'),type_id:$e.data('type'),kind:$e.data('kind'),user_id:$e.data('uid'),dept_id:$e.data('dept')||''};
  }).get();
  if(!items.length){alert('請至少勾選一筆');return;}
  const issue=$('#batchDate').val();
  if(!/^\d{4}-\d{2}-\d{2}$/.test(issue)){alert('請選擇核發日期');return;}
  $(this).prop('disabled',true);
  $.post(API+'?action=batch_add',{issue_date:issue,items:JSON.stringify(items)},r=>{
    $('#btnBatchSave').prop('disabled',false);
    if(!r.ok){alert(r.error||'批次建立失敗');return;}
    $('#batchResult').html(`已建立 ${r.created} 筆，略過(已存在使用中／模板已停用) ${r.skipped} 筆。`);
    loadList(1);
  },'json').fail(()=>{ $('#btnBatchSave').prop('disabled',false); alert('批次建立失敗'); });
});

// 由員工管理頁的離職／部門異動／新進提醒帶連結過來時，直接預填持有人姓名篩選（2026-09-24）
(function(){
  try{
    const q=new URLSearchParams(location.search).get('q');
    if(q) $('#fltName').val(q);
  }catch(e){}
})();
loadMeta();
</script>
</body>
</html>
