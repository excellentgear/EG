<?php
session_start();
if (!isset($_SESSION['userName'])) { header("Location:../../index.php"); exit; }

include_once '../../src/common/_config.php';
include ("../../src/common/DBConnection.php");
$db_connection = new DBConnection();
$conn = $db_connection->getPDO();

$stmt = $conn->prepare("SELECT id FROM user WHERE user_uname = ?");
$stmt->execute([$_SESSION['userName']]);
$currentUser = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$currentUser) { header("Location:../../index.php"); exit; }

// --- 系統頁面權限判斷（同 department_job_title_settings.php 慣例）---
$id = $currentUser['id'];
$current_script_path = $_SERVER['PHP_SELF'];
$deptPerm = null;
$page_url_editable = '';
$page_url_readonly = '';
try {
    $sql_page_info = "SELECT smp.page_id, smp.page_url, smp.page_url_readonly, smp.group_id
        FROM system_module_pages smp
        WHERE (:script LIKE CONCAT('%', smp.page_url) AND smp.page_url IS NOT NULL AND smp.page_url != '')
           OR (:script LIKE CONCAT('%', smp.page_url_readonly) AND smp.page_url_readonly IS NOT NULL AND smp.page_url_readonly != '')
        LIMIT 1";
    $stmt_page_info = $conn->prepare($sql_page_info);
    $stmt_page_info->execute([':script' => $current_script_path]);
    $page_info = $stmt_page_info->fetch(PDO::FETCH_ASSOC);
    if ($page_info) {
        $page_url_editable = $page_info['page_url'];
        $page_url_readonly = $page_info['page_url_readonly'];
        $page_id  = $page_info['page_id'];
        $group_id = $page_info['group_id'];
        $sql_page_perm = "SELECT permission FROM user_module_permissions WHERE user_id = ? AND scope = 'page' AND module_code = ?";
        $stmt_page_perm = $conn->prepare($sql_page_perm);
        $stmt_page_perm->execute([$id, $page_id]);
        $perms_found = $stmt_page_perm->fetchAll(PDO::FETCH_COLUMN);
        if (empty($perms_found) && !empty($group_id)) {
            $sql_group_module = "SELECT module_code FROM system_modules WHERE group_id = ? LIMIT 1";
            $stmt_group_module = $conn->prepare($sql_group_module);
            $stmt_group_module->execute([$group_id]);
            $group_module_code = $stmt_group_module->fetchColumn();
            if ($group_module_code) {
                $sql_group_perm = "SELECT permission FROM user_module_permissions WHERE user_id = ? AND scope = 'group' AND module_code = ?";
                $stmt_group_perm = $conn->prepare($sql_group_perm);
                $stmt_group_perm->execute([$id, $group_module_code]);
                $perms_found = $stmt_group_perm->fetchAll(PDO::FETCH_COLUMN);
            }
        }
        $all_chars = [];
        foreach ($perms_found as $pStr) { $all_chars = array_merge($all_chars, str_split($pStr)); }
        $unique_chars = array_unique($all_chars);
        if (in_array('A', $unique_chars)) { $deptPerm = 'A'; }
        else { sort($unique_chars); $deptPerm = implode('', $unique_chars); }
    }
} catch (Exception $e) { error_log("Permission check error: " . $e->getMessage()); }

// ── as_doc 模組角色（職稱為主自動套用、個人指派優先覆蓋）與頁面 ACRUD 合併 ──
include_once '../../src/common/role_features_helper.php';
include_once '../../src/common/asdoc_lib.php';   // 管理員判定的唯一實作（eg_asdoc_is_admin_with）
$asFeatures    = rf_load_user_features_override($conn, $id, 'as_doc');
$asIsRoleAdmin = in_array('all', $asFeatures, true);
$pp = $deptPerm ?: '';
$asCaps = [
    'view'     => $asIsRoleAdmin || strpos($pp,'A')!==false || strpos($pp,'R')!==false || in_array('asdoc_view', $asFeatures, true),
    'create'   => $asIsRoleAdmin || strpos($pp,'A')!==false || strpos($pp,'C')!==false || in_array('asdoc_create', $asFeatures, true),
    'update'   => $asIsRoleAdmin || strpos($pp,'A')!==false || strpos($pp,'U')!==false || in_array('asdoc_update', $asFeatures, true),
    'delete'   => $asIsRoleAdmin || strpos($pp,'A')!==false || strpos($pp,'D')!==false || in_array('asdoc_delete', $asFeatures, true),
    'settings' => $asIsRoleAdmin || strpos($pp,'A')!==false || in_array('asdoc_settings', $asFeatures, true),
    'edit_online' => $asIsRoleAdmin || strpos($pp,'A')!==false || in_array('asdoc_edit_online', $asFeatures, true),
    // 新增電子文件（2026-09-24 新增）：完全沒有任何紙本/檔案紀錄的一階/二階文件，
    // 一顆按鈕直接建立＋打開線上版編輯器。刻意不吃頁面 ACRUD 的 'C'（那是給一般「新增文件」
    // 用的既有權限），要另外勾選功能碼，管理員才配置得出「這顆按鈕只給哪些角色用」。
    'create_online' => $asIsRoleAdmin || strpos($pp,'A')!==false || in_array('asdoc_create_online', $asFeatures, true),
    // 編輯線上內容（程序書電子版）：與「線上開檔」是兩件事——那個是用本機 Word 開檔案，
    // 這個是在網頁上直接編輯整份文件的內容（views/ADM/as_doc_editor.php）
    'edit_content' => $asIsRoleAdmin || strpos($pp,'A')!==false || in_array('asdoc_edit_content', $asFeatures, true),
    'download' => $asIsRoleAdmin || strpos($pp,'A')!==false || in_array('asdoc_download', $asFeatures, true),
    // 免附件補登：只認明確功能碼，管理員不自動豁免（維持改版必附申請單的管控）
    'no_attach' => in_array('asdoc_no_attach', $asFeatures, true),
    // 上傳紀錄（表單填寫紀錄/留存附件）：與「新增文件」分開設定，但仍相容既有已勾選新增文件者
    'upload_record' => $asIsRoleAdmin || strpos($pp,'A')!==false || strpos($pp,'C')!==false
        || in_array('asdoc_upload_record', $asFeatures, true) || in_array('asdoc_create', $asFeatures, true),
    /* 管理員：系統角色／頁面A權／**本頁管理員（asdoc_admin）**。
       判定走 asdoc_lib.php 的唯一實作，不要在這裡自己拼——前端自己拼一套的話
       會出現「畫面顯示按鈕、後端擋下」（鐵律8），本頁管理員就是這樣漏掉的。 */
    'admin' => eg_asdoc_is_admin_with($asIsRoleAdmin, $pp, $asFeatures),
    // 永久刪除（含改版紀錄，不可復原）：僅超級管理員 id=1 本人且具管理者權限，用於傳錯文件
    'super_delete' => ($id == 1 && $asIsRoleAdmin),
    // 補舊版次（往前補比目前版本舊的歷史紀錄，會動到已發行的版本歷史）：僅超級管理員 id=1 本人且具管理者權限
    'backfill_old' => ($id == 1 && $asIsRoleAdmin),
];

if (!$asCaps['view']) {
    header("Location:../../src/store/Login.php?msg=" . urlencode("無權限檢視頁面")); exit;
}
if ($deptPerm === 'R') {
    if (!empty($page_url_editable) && substr($current_script_path, -strlen($page_url_editable)) === $page_url_editable) {
        if (!empty($page_url_readonly)) { header("Location: " . $page_url_readonly); exit; }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>AS9100 文件管理 | Excellentgear</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        .tag-chip{display:inline-block;padding:0 8px;border-radius:9px;color:#fff;font-size:11px;line-height:17px;margin:1px 2px;white-space:nowrap;}
        .tag-filter{cursor:pointer;border:1px solid transparent;opacity:.55;}
        .tag-filter.active{opacity:1;border-color:#333;box-shadow:0 0 0 2px rgba(0,0,0,.15);}
        .perm-row td{vertical-align:middle;}
        .doc-table td{vertical-align:middle;}
        /* 使用者指定：文件編號／類別／階級／部門／版本／修訂日期一律不換行（換行很難讀），
           寬度由 <th> 釘住；空間讓給文件名稱以外的欄位，文件名稱本身縮小可換行。 */
        .doc-table th.col-nw, .doc-table td.col-nw{ white-space:nowrap; }
        .doc-table td.col-name{ word-break:break-word; }
        /* 操作欄：按鈕排成兩列（原本擠在一列要 245px，太吃寬度） */
        .op-wrap{ display:flex; flex-wrap:wrap; gap:2px 3px; justify-content:flex-start; }
        .op-wrap > *{ flex:0 0 auto; }
        /* ⚙ 下拉會讓整頁長出橫向捲軸的根因：custom.css 的 .dropdown-menu{left:0} 與
           .dropdown-menu-right 的 right:0 同時成立＝左右都被釘死，寬度被算成按鈕那 34px、
           再被 min-width 撐回 160px，於是「永久刪除（含改版紀錄，不可復原）」這種長選項
           （nowrap）整段畫到選單框外面（實測溢出 56~115px）＝頁面底部出現左右捲軸。
           放開 left 改由內容決定寬度，並維持靠右對齊往左展開，永遠不會超出視窗右緣。 */
        .doc-table .dropdown-menu-right{ left:auto; right:0; width:max-content; min-width:160px; max-width:320px; }
        .doc-table .dropdown-menu-right > li > a{ white-space:normal; }
        .req-note{color:#a94442;font-size:12px;}
        .scroll-to-top{position:fixed;bottom:20px;right:20px;width:50px;height:50px;background:rgba(255,255,255,.6);color:#000;border:none;border-radius:50%;text-align:center;line-height:50px;cursor:pointer;font-size:12px;font-weight:bold;box-shadow:0 4px 8px rgba(0,0,0,.2);z-index:1000;}
        .apply-alert{background:#fcf8e3;border:1px solid #faebcc;color:#8a6d3b;padding:10px;border-radius:4px;margin-bottom:12px;}
        /* 變更文件編號區（暖色系，ai-rules/10）；只有管理員看得到 */
        .renum-box{border:1px solid #E6CFA6;background:#FDF8F0;border-radius:4px;padding:8px 10px;margin-top:6px;}
        .renum-head{font-weight:normal;margin:0;cursor:pointer;}
        .renum-head input{margin-right:6px;}
        .renum-cur{font-size:12px;color:#7a5a2e;background:#F6EBD9;border-radius:3px;padding:4px 8px;margin:8px 0;}
        .renum-note{font-size:12px;color:#8a6d3b;line-height:1.7;background:#FCEFD9;border:1px solid #F0D3A2;
                    border-radius:3px;padding:6px 9px;}
        .renum-err{color:#DD5138;font-size:12px;line-height:1.5;margin-top:3px;min-height:1px;}
    </style>
</head>
<body class="nav-sm">
<div class="container body">
  <div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
      <div class="page-title">
        <div class="title_left">
          <h3>AS9100 文件管理
            <small>(權限：<?php
                $capLabels = ['view'=>'檢閱','create'=>'新增','update'=>'修改','delete'=>'刪除','settings'=>'設定'];
                $capShow = [];
                foreach ($capLabels as $k=>$v) { if ($asCaps[$k]) $capShow[] = $v; }
                echo htmlspecialchars(implode('/', $capShow));
            ?>)</small>
            <a href="#" id="rbacHelp" title="權限說明"><i class="fa fa-question-circle"></i></a>
          </h3>
        </div>
        <button id="btnPageHelp" class="page-help-btn" style="float:right;margin:14px 0 0 8px;"><i class="fa fa-question-circle"></i> 使用說明</button>
      </div>
      <div class="clearfix"></div>

      <!-- 內文引用的 AS 文件編號／名稱已變更、還沒確認的文件（資料來自 ref_pending_docs，沒有就整條不顯示） -->
      <div id="refPendBar" style="display:none;margin:0 0 10px;padding:8px 12px;background:#FDF4E6;border:1px solid #E8C08A;border-radius:4px;color:#6B471A;">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <i class="fa fa-exclamation-triangle" style="color:#E8890C"></i>
          <b id="refPendTitle"></b>
          <a href="#" id="refPendToggle" style="margin-left:auto;">展開清單</a>
        </div>
        <div id="refPendList" style="display:none;margin-top:8px;max-height:260px;overflow:auto;"></div>
      </div>

      <div class="row">
        <div class="col-md-12">
          <div class="x_panel">
            <div class="x_title">
              <h2>文件清單</h2>
              <ul class="nav navbar-right panel_toolbox">
                <li><a class="collapse-link"><i class="fa fa-chevron-up"></i></a></li>
              </ul>
              <div class="clearfix"></div>
            </div>
            <div class="x_content">

              <!-- 工具列 -->
              <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-bottom:10px;">
                  <?php if ($asCaps['create']): ?>
                  <button class="btn btn-primary btn-sm" id="btnAddDoc"><i class="fa fa-plus"></i> 新增文件</button>
                  <button class="btn btn-info btn-sm" id="btnBatchAdd"><i class="fa fa-files-o"></i> 批次上傳</button>
                  <?php endif; ?>
                  <?php if ($asCaps['create_online']): ?>
                  <button class="btn btn-warning btn-sm" id="btnAddDocOnline"
                          title="完全沒有任何舊紀錄的一階/二階文件：不必先準備 Word/PDF，建立完直接進線上版編輯器打字">
                    <i class="fa fa-file-text-o"></i> 新增電子文件</button>
                  <?php endif; ?>
                  <?php if ($asCaps['admin']): ?>
                  <button class="btn btn-success btn-sm" id="btnFullCreate" title="一次建立程序書＋全部歷史版本＋底下表單（前期補件用，免申請單）"><i class="fa fa-magic"></i> 程序書快速建檔</button>
                  <?php endif; ?>
                  <?php if ($asCaps['update']): ?>
                  <button class="btn btn-default btn-sm" id="btnBulkTag" title="勾選多份文件一次加上標籤"><i class="fa fa-tags"></i> 批次加標籤</button>
                  <?php endif; ?>
                  <?php if ($asCaps['admin']): ?>
                  <button class="btn btn-default btn-sm" id="btnBulkFreq" title="勾選多份文件，一次設定／修改更新頻率與負責課室（管理員限定）"><i class="fa fa-clock-o"></i> 批次設定頻率·課室</button>
                  <?php endif; ?>
                  <?php if ($asCaps['admin']): ?>
                  <button class="btn btn-default btn-sm" id="btnShowTasks" aria-pressed="false"
                          title="把每份文件設定好的作業項目（這份文件實務上在做哪幾件事）直接顯示在「標籤」欄位內，不必逐份點開 ⚙ 才看得到；點一下項目即可開啟該文件的作業項目設定"><i class="fa fa-tasks"></i> 顯示作業項目</button>
                  <?php endif; ?>
                  <button class="btn btn-default btn-sm" id="btnTree" title="一眼檢視全部文件的階層結構"><i class="fa fa-sitemap"></i> 結構總覽</button>
                  <button class="btn btn-default btn-sm" id="btnDeptOwner"
                          title="每個負責課室／文件負責部門的 AS 文件部門負責人與代理人（只有管理員能改，其他人看得到是誰負責）"><i class="fa fa-user-circle-o"></i> 部門負責人</button>
                  <?php if ($asCaps['settings']): ?>
                  <button class="btn btn-default btn-sm" id="btnTags"><i class="fa fa-tags"></i> 標籤 / 分類管理</button>
                  <button class="btn btn-warning btn-sm" id="btnSettings"><i class="fa fa-cog"></i> 系統設定</button>
                  <button class="btn btn-danger btn-sm" id="btnRoles"><i class="fa fa-users"></i> 角色設定</button>
                  <?php endif; ?>
                  <label style="font-weight:normal;margin:0 0 0 auto;white-space:nowrap;"><input type="checkbox" id="incDeleted"> 顯示已刪除</label>
              </div>

              <!-- AS 文件部門負責人的提醒橫幅（使用者要求「進入該頁時跳出提示直到設定都正確設定」）。
                   刻意**不給關**：關掉等於沒做，而這件事沒設好就沒有人能簽核。 -->
              <div id="ownerBanner" style="display:none;"></div>

              <!-- 搜尋 / 篩選 -->
              <div class="row" style="margin-bottom:8px;">
                <div class="col-md-4">
                  <div class="input-group">
                    <input type="text" class="form-control" id="searchKw" placeholder="即時搜尋 編號 / 名稱 / 附件標題 / 備註#標籤…">
                    <span class="input-group-btn"><button type="button" class="btn btn-default" id="btnHashtags" title="附件 #標籤 總覽（點選即篩選）"><strong>#</strong></button></span>
                  </div>
                </div>
                <div class="col-md-3">
                  <select class="form-control" id="filterLevel">
                    <option value="">全部階級</option>
                    <option value="一階">一階（品質手冊）</option>
                    <option value="二階">二階（程序書）</option>
                    <option value="三階">三階（指導書/圖面/規範）</option>
                    <option value="四階">四階（表單/紀錄）</option>
                  </select>
                </div>
                <div class="col-md-3">
                  <select class="form-control" id="filterDept"><option value="">全部部門</option></select>
                </div>
                <div class="col-md-2">
                  <button class="btn btn-eg-clear btn-block" id="btnClearFilter"><i class="fa fa-eraser"></i> 清除</button>
                </div>
              </div>
              <div class="row" style="margin-bottom:8px;">
                <div class="col-md-12">
                  <button class="btn btn-default btn-sm" id="btnFreqFilterToggle" aria-expanded="false"
                          title="展開後可依負責課室篩選、依更新頻率排序，並列印篩選結果">
                    <i class="fa fa-filter"></i> 篩選更新頻率 <span class="caret"></span>
                  </button>
                  <span class="text-muted" style="font-size:11px;margin-left:6px;" id="freqFilterHint"></span>
                </div>
              </div>
              <!-- 負責課室 / 更新頻率：篩選＋排序＋列印。預設收合，按上面那顆「篩選更新頻率」才展開；
                   收合時一律把這兩個條件歸零並重載，否則會出現「看不到的篩選還在生效」。 -->
              <div class="row" style="margin-bottom:8px;display:none;" id="freqFilterRow">
                <div class="col-md-4">
                  <!-- 本頁不在 eg_input_rules.js 覆蓋範圍（列於 input_rules_baseline.txt），
                       故不掛 data-eg-filter（掛了會是死屬性）；部門只有十幾筆，下拉可直接看完。 -->
                  <select class="form-control" id="filterOwnerDept"
                          title="列出這個單位要負責的文件；選上層部門會連同其底下的課室一起列出（如「資材部」含生管／採購／倉管組）">
                    <option value="">全部負責課室</option>
                  </select>
                </div>
                <div class="col-md-4">
                  <select class="form-control" id="sortBy" title="依更新頻率排序時，有週期的排在最前面，其次「不定時」，最後才是尚未設定頻率的">
                    <option value="">排序：文件編號</option>
                    <option value="freq_asc">排序：更新頻率（密 → 疏）</option>
                    <option value="freq_desc">排序：更新頻率（疏 → 密）</option>
                  </select>
                </div>
                <div class="col-md-4">
                  <button class="btn btn-eg-print btn-block" id="btnPrintFreq"
                          title="把目前篩選出來的全部文件（不只這一頁）連同更新頻率、負責課室、備註一起列印；已廢止的文件不會印出來">
                    <i class="fa fa-print"></i> 列印頻率 / 負責課室清單
                  </button>
                </div>
              </div>
              <div class="row" style="margin-bottom:12px;">
                <div class="col-md-12">
                  <span class="text-muted" style="font-size:12px;">標籤篩選：</span>
                  <span id="tagFilterBar"></span>
                </div>
              </div>

              <div class="table-responsive">
                <table class="table table-striped table-hover doc-table">
                  <thead>
                    <tr>
                      <?php if ($asCaps['update']): ?><th style="width:24px;"><input type="checkbox" id="chkAllDocs" title="全選本頁（批次加標籤用）"></th><?php endif; ?>
                      <th class="fq-col" style="width:150px;" title="更新頻率＋負責課室＋備註（於「編輯資料」內設定；備註或課室過長者點一下展開）">更新頻率 / 負責課室</th>
                      <th class="col-nw" style="width:112px;">文件編號</th><th style="width:170px;">文件名稱</th>
                      <th class="col-nw" style="width:52px;">類別</th><th class="col-nw" style="width:52px;">階級</th>
                      <th class="col-nw" style="width:86px;">部門</th>
                      <th class="col-nw">母文件 / 表單</th>
                      <th class="col-nw" style="width:70px;">目前版本</th><th class="col-nw" style="width:96px;">修訂日期</th><th>標籤</th>
                      <th style="width:150px;">操作</th>
                    </tr>
                  </thead>
                  <tbody id="docTableBody"></tbody>
                </table>
              </div>

              <!-- 分頁 -->
              <div class="row">
                <div class="col-md-6">
                  每頁
                  <select id="pageSize" style="width:auto;display:inline-block;" class="form-control input-sm">
                    <option>5</option><option selected>10</option><option>20</option><option>50</option>
                  </select> 筆
                  <span class="text-muted" id="totalInfo" style="margin-left:10px;"></span>
                </div>
                <div class="col-md-6 text-right">
                  <ul class="pagination" id="pager" style="margin:0;"></ul>
                </div>
              </div>

            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<button class="scroll-to-top" onclick="window.scrollTo({top:0,behavior:'smooth'})">回頂端</button>

<!-- ═════════ 新增 / 編輯 文件 Modal ═════════ -->
<div class="modal fade" id="docModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <form id="docForm" enctype="multipart/form-data">
        <input type="hidden" name="id" id="doc_id">
        <div class="modal-header">
          <button type="button" class="close" data-dismiss="modal">&times;</button>
          <h4 class="modal-title" id="docModalTitle">新增文件</h4>
        </div>
        <div class="modal-body">
          <div class="row">
            <div class="form-group col-md-6"><label>文件編號 *</label>
              <div class="input-group">
                <input type="text" class="form-control" name="doc_no" id="doc_no" required placeholder="可手動輸入，或選好階級/部門/母文件後按自動">
                <span class="input-group-btn"><button type="button" class="btn btn-default" id="btnAutoNo" title="依 階級+部門代碼（或母文件）自動產生下一個編號"><i class="fa fa-magic"></i> 自動</button></span>
              </div>
              <select class="form-control input-sm" id="doc_code_sel" style="display:none;margin-top:4px;" title="此部門有多組代碼，請選擇"></select>
            </div>
            <div class="form-group col-md-6"><label>文件名稱 *</label><input type="text" class="form-control" name="doc_name" id="doc_name" required></div>
            <div class="form-group col-md-6"><label>文件英文名稱</label><input type="text" class="form-control" name="doc_name_en" id="doc_name_en" maxlength="200" placeholder="（選填）供「插入 AS 文件」帶入名稱＋英文名稱"></div>
          </div>
          <div class="row">
            <div class="form-group col-md-3"><label>文件類別</label>
              <select class="form-control" name="doc_type" id="doc_type">
                <option value="">--</option><option>手冊</option><option>程序</option><option>標準書</option><option>表單</option>
              </select>
            </div>
            <div class="form-group col-md-3"><label>文件階級</label>
              <select class="form-control" name="doc_level" id="doc_level">
                <option value="">--</option><option value="一階">一階（品質手冊）</option><option value="二階">二階（程序書）</option><option value="三階">三階（指導書/圖面/規範）</option><option value="四階">四階（表單/紀錄）</option>
              </select>
            </div>
            <div class="form-group col-md-3"><label>所屬部門</label>
              <select class="form-control" name="department_id" id="doc_department_id"><option value="">跨部門 / 未指定</option></select>
            </div>
            <div class="form-group col-md-3"><label>母文件（表單隸屬的程序書）</label>
              <select class="form-control" name="parent_doc_id" id="doc_parent_id"><option value="">— 無 —</option></select>
            </div>
          </div>
          <p class="text-muted" style="font-size:11px;margin-top:-8px;">表單/紀錄一律屬<strong>四階</strong>；編號首碼是「母文件」的階級（如 2-TD-01-01 為隸屬二階程序書 2-TD-01 的四階表單）。選了母文件，列表可從程序書一鍵展開其所有表單。</p>
          <div class="form-group">
            <label>標籤 / 分類</label>
            <div id="docTagPicker" style="border:1px solid #ddd;border-radius:4px;padding:8px;min-height:40px;"></div>
            <input type="hidden" name="tag_ids" id="doc_tag_ids">
          </div>

          <!-- 更新頻率 / 負責課室刻意不放在這裡：使用者明確要求「只有管理員可以設定，且與編輯文件分開，
               避免誤更改到其他資料」。入口＝清單該欄雙擊（管理員）或 ⚙ →「更新頻率 / 負責課室」。 -->

          <hr>
          <div id="firstVersionBlock">
            <h4 style="margin-top:0;" id="firstVersionTitle">首版資訊</h4>
            <div class="row">
              <div class="form-group col-md-3"><label>版本號 *</label><input type="text" class="form-control" name="version" id="doc_version" placeholder="如 1.0" required></div>
              <div class="form-group col-md-3"><label>文件狀況</label>
                <select class="form-control" name="change_status" id="doc_change_status">
                  <option>制訂</option><option>修正</option><option>廢止</option><option>增發</option><option>補發</option>
                </select>
              </div>
              <div class="form-group col-md-3"><label>修訂日期 *</label><input type="date" class="form-control" name="revised_date" id="doc_revised_date" max="9999-12-31" required></div>
              <div class="form-group col-md-3"><label>制修訂頁次</label><input type="text" class="form-control" name="revised_pages" id="doc_revised_pages" placeholder="如 全冊 / 1-2">
                <div class="phrase-bar" data-field="pages" data-t="#doc_revised_pages" style="margin-top:3px;"></div></div>
            </div>
            <div class="form-group"><label>制修訂摘要</label><textarea class="form-control" name="revised_summary" id="doc_revised_summary" rows="2"></textarea>
              <div class="phrase-bar" data-field="summary" data-t="#doc_revised_summary" style="margin-top:3px;"></div></div>
            <div class="row" id="firstVersionFiles">
              <div class="form-group col-md-6"><label>文件檔 *</label><input type="file" name="file" id="doc_file"></div>
              <div class="form-group col-md-6"><label>文件制修申請單（附件一，首版可選）</label><input type="file" name="apply_form" id="doc_apply_form"></div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
          <button type="submit" class="btn btn-primary">儲存</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ═════════ 附件 #標籤 總覽 Modal ═════════ -->
<div class="modal fade" id="hashtagModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><strong>#</strong> 附件標籤總覽</h4>
      </div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px;">來源＝所有紀錄/附件備註中的 #文字。點選＝以該標籤篩選（清單會直接展開命中的附件）。</p>
        <div id="hashtagCloud" style="line-height:2.2;"></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">關閉</button></div>
    </div>
  </div>
</div>

<!-- ═════════ 更新頻率 / 負責課室 設定 Modal（管理員限定；單筆與批次共用同一張） ═════════
     與「編輯文件」完全分開＝使用者明確要求，避免設定頻率時誤改到文件編號等其他資料。
     入口：清單該欄雙擊（管理員）／⚙ 選單／工具列「批次設定頻率·課室」。 -->
<div class="modal fade" id="freqModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" style="width:96%;max-width:720px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><i class="fa fa-clock-o"></i> 更新頻率 / 負責課室　<small id="freqModalWho" class="text-muted"></small></h4>
      </div>
      <div class="modal-body">
        <div id="freqTargetBox" style="background:#faf6f0;border-left:3px solid #E8C07A;border-radius:0 3px 3px 0;padding:6px 9px;margin-bottom:10px;font-size:12px;max-height:110px;overflow:auto;"></div>

        <div class="form-group">
          <label>更新頻率</label>
          <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <select class="form-control" id="fqType" style="flex:0 0 160px;width:160px;">
              <option value="">— 未設定 —</option>
              <option value="irregular">不定時</option>
              <option value="day">每 ? 天</option>
              <option value="week">每 ? 週</option>
              <option value="month">每 ? 月</option>
              <option value="quarter">每 ? 季</option>
              <option value="year">每 ? 年</option>
            </select>
            <input type="number" min="1" max="255" step="1" class="form-control" id="fqN"
                   placeholder="數量" style="flex:0 0 86px;width:86px;" title="每幾天／週／月／季／年更新一次；留白＝1">
            <span class="text-muted" id="fqNHint" style="font-size:11px;"></span>
          </div>
          <div class="req-note" id="fqTypeErr" style="display:none;"></div>
        </div>

        <!-- 指定月份（使用者交辦 2026-09-08）：只有「一年會固定落在某幾個月」的頻率才出現。
             每 6 個月＝一年 2 次 → 可指定 1、7 月（彼此一定間隔 6 個月）；
             每 3 個月＝一年 4 次 → 點其中一個月份，其餘三個自動補齊；不點＝不指定月份。
             每天／每週／每 1 個月都是「每個週期都要做」，沒有月份好指定，故整區不出現。 -->
        <div class="form-group" id="fqMonthWrap" style="display:none;">
          <label>指定月份 <span class="text-muted" style="font-weight:normal;font-size:11px;">（可不指定）</span></label>
          <div id="fqMonthBox" style="border:1px solid #ddd;border-radius:4px;padding:8px;"></div>
        </div>

        <div class="form-group" id="fqNoteWrap">
          <label>更新頻率備註 <span class="req-note" id="fqNoteReq" style="display:none;">＊選「不定時」時必填</span></label>
          <div style="margin-bottom:4px;" id="fqNotePhrases"></div>
          <input type="text" class="form-control" id="fqNote" maxlength="500"
                 placeholder="例：接單時需填寫（選「不定時」一定要說明什麼情況下會更新）">
          <div class="req-note" id="fqNoteErr" style="display:none;"></div>
        </div>

        <div class="form-group">
          <label>負責課室（可複選）</label>
          <!-- 已選的另外列一區，跟下方的部門選單分開，方便一眼確認選了哪些（使用者指定） -->
          <div id="fqDeptSel" style="background:#faf6f0;border:1px solid #E8C07A;border-radius:4px;padding:6px 8px;min-height:34px;margin-bottom:6px;"></div>
          <div id="fqDeptPicker" style="border:1px solid #ddd;border-radius:4px;padding:8px;min-height:40px;"></div>
          <input type="hidden" id="fqDeptIds">
          <p class="text-muted" style="font-size:11px;margin:4px 0 0;">
            下方點一下＝選取／取消，已選的會列在上面那一區（點已選的也可以取消）。
            清單可依此篩選出「這個單位要負責的表單」；篩選時選上層部門會連同其底下的課室一起列出。
          </p>
        </div>
      </div>
      <div class="modal-footer">
        <span class="text-muted pull-left" style="font-size:11px;line-height:32px;">此設定與「編輯資料」分開，存檔不會動到文件編號等其他欄位。</span>
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="fqSave"><i class="fa fa-save"></i> 儲存</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ AS 文件部門負責人與代理人（2026-10-15 使用者交辦）═════════
     掛在「部門」而不是逐份文件：文件 164 份、負責課室只有 12 個，逐份指派等於要維護 164 筆
     而且每新增一份文件都要補一次；現場的實際情形本來就是「這個課室的 AS 文件由課室裡的某一位負責」。
     文件要找負責人時由「文件 → 它的負責課室／負責部門 → 這張表」推導（ado_doc_owner）。 -->
<div class="modal fade" id="ownerModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document" style="width:1000px;max-width:96vw;">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><i class="fa fa-user-circle-o"></i> AS 文件部門負責人與代理人</h4>
      </div>
      <div class="modal-body">
        <div class="alert alert-info" style="font-size:12px;padding:8px 12px;">
          每一個「負責課室／文件負責部門」指派一位<b>部門負責人</b>與一位<b>代理人</b>，
          預設從<b>該部門內的在職人員</b>挑選（兼任或主要職位都可以）；
          管理員可在「<b>人員來源</b>」欄<b>另外勾選其他部門</b>（例如總經理室的文件不由總經理處理，改從別的部門挑人）。<br>
          品管課與品管組等<b>已在內部稽核設為同一受稽單位</b>的部門，這裡自動看成同一個部門（文件與人員合併計算）。<br>
          負責人<b>離職或調離該部門</b>時，系統會自動改用代理人，並通知全站管理員與 AS負責人
          提醒重新指派；代理人也不可用時就沒有人可以簽核，所以兩個都要設。<br>
          簽核設定裡選「這份文件的 AS 文件部門負責人」當簽核人時，解析的就是這張表。
        </div>
        <div id="ownerProblems"></div>
        <table class="table table-bordered table-condensed" style="font-size:13px;">
          <thead>
            <tr style="background:#faf6f0;">
              <th style="width:130px;">部門</th>
              <th style="width:70px;">AS文件</th>
              <th style="width:250px;">部門負責人</th>
              <th style="width:250px;">代理人</th>
              <th style="width:130px;">人員來源</th>
              <th>備註</th>
              <th style="width:90px;"></th>
            </tr>
          </thead>
          <tbody id="ownerRows"><tr><td colspan="7" class="text-center text-muted">載入中…</td></tr></tbody>
        </table>
      </div>
      <div class="modal-footer">
        <span class="text-muted pull-left" style="font-size:11px;line-height:32px;">
          每一列各自存檔（改完按那一列的「儲存」）。
        </span>
        <button type="button" class="btn btn-default" data-dismiss="modal">關閉</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 結構總覽 Modal（全部文件樹狀圖） ═════════ -->
<div class="modal fade" id="treeModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" style="width:92%;max-width:1000px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><i class="fa fa-sitemap"></i> AS 文件結構總覽 <small id="treeInfo"></small></h4>
      </div>
      <div class="modal-body" style="max-height:70vh;overflow-y:auto;">
        <p class="text-muted" style="font-size:12px;margin-bottom:8px;">
          📕手冊　📘程序書　📗標準書　📄表單｜點文件名稱＝跳至該文件；▸/▾ 可收合展開。
          <label style="font-weight:normal;margin-left:10px;" title="勾選＝連已廢止的文件一起列出，備註欄顯示廢止日期（已刪除的文件一律不列）"><input type="checkbox" id="treeShowObsolete"> 含已廢止</label>
          <span style="margin-left:10px;">AS 文件編號：<b id="treeAsDocNo">尚未綁定</b></span>
          <span style="margin-left:10px;">｜<b>網頁</b>欄＝這份文件已經做成系統頁面，點<b>「網頁」</b>另開新分頁（依各模組已綁定的 AS 文件編號自動判定；沒有該頁權限者顯示灰字「無權限」；<b>列印版不會出現這一欄</b>）。</span>
          <span id="treeExclHint" style="display:none;color:#8A5A2B;">｜每列左側的勾選框＝<b>列印排除</b>：勾了這份文件，它<b>底下所有表單也一起不印</b>（之後新增到它底下的表單同樣不印）。變更會立即儲存，並使已核准的總覽表失效需重新送審。</span>
        </p>
        <div id="treeBody" style="font-size:13px;line-height:1.9;"></div>
      </div>
      <div class="modal-footer">
        <!-- 左下：簽章人員選擇＋送審（未開自動核可時） -->
        <div style="float:left;text-align:left;font-size:12px;line-height:1.8;">
          <span id="treeSignerLbl">修改簽章人員：</span>
          <select id="treeSigner" class="form-control input-sm" style="display:inline-block;width:auto;min-width:130px;"></select>
          <span id="treeApproverTxt" class="text-muted" style="margin-left:6px;"></span>
          <!-- 各階簽章日期不同、當時的 AS 負責人也可能不同（交接），逐階列出實際會蓋誰的章 -->
          <div id="treeSignPreview" style="margin-top:2px;color:#666;"></div>
          <div id="treeApprovalBar" style="margin-top:4px;display:none;">
            <button type="button" class="btn btn-danger btn-sm" id="btnTreeSubmitApproval"><i class="fa fa-paper-plane"></i> 變更送出審核</button>
            <span id="treeApprovalStatus" class="text-muted" style="margin-left:6px;"></span>
          </div>
        </div>
        <button type="button" class="btn btn-warning btn-sm" id="btnTreeAsDoc" style="display:none;"><i class="fa fa-link"></i> AS 文件編號綁定</button>
        <button type="button" class="btn btn-success btn-sm" id="btnQrOpen"><i class="fa fa-list-alt"></i> 品質記錄一覽表</button>
        <button type="button" class="btn btn-primary btn-sm" id="btnTreePrint"><i class="fa fa-print"></i> 列印文件管制總覽表</button>
        <button type="button" class="btn btn-default" data-dismiss="modal">關閉</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 結構總覽列印：AS 文件編號綁定 Modal ═════════ -->
<div class="modal fade" id="treeAsDocModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">結構總覽列印－AS 文件編號綁定</h4>
      </div>
      <div class="modal-body">
        <label>搜尋文件編號 / 名稱</label>
        <input type="text" class="form-control" id="treeAsKw" placeholder="輸入關鍵字過濾" data-eg-skip>
        <label style="margin-top:8px;">選擇 AS 文件</label>
        <select class="form-control" id="treeAsSel" size="10" style="height:auto;"></select>
        <div style="font-size:12px;color:#8a6d45;margin-top:6px;">綁定後：列印的<b>表頭（大標題下方）＝該文件的表單名稱</b>、頁尾右下角＝該文件編號。選「（不綁定）」＝清除綁定。</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" id="treeAsSave">儲存</button>
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 批次加標籤 Modal ═════════ -->
<div class="modal fade" id="bulkTagModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">批次加標籤（已勾選 <span id="bulkTagCount">0</span> 份文件）</h4>
      </div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px;">點選要「加上」的標籤（只新增、不會移除文件既有標籤）。</p>
        <div id="bulkTagPicker"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="bulkTagSubmit"><i class="fa fa-tags"></i> 加上標籤</button>
      </div>
    </div>
  </div>
</div>

<!-- 常用文字 datalist（頁次/摘要 欄位原生下拉建議，來源同 as_doc_phrase） -->
<datalist id="dlPages"></datalist>
<datalist id="dlSummary"></datalist>

<!-- ═════════ 品質記錄一覽表（2-DC-01-03）設定＋列印 Modal ═════════ -->
<div class="modal fade" id="qrModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" style="width:96%;max-width:1150px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><i class="fa fa-list-alt"></i> 品質記錄一覽表 <small id="qrInfo" class="text-muted"></small></h4>
      </div>
      <div class="modal-body" style="max-height:72vh;overflow-y:auto;">
        <div class="row" style="margin-bottom:6px;">
          <div class="col-md-5">
            <label style="font-size:12px;">綁定 AS 文件編號</label>
            <div>
              <b id="qrAsDocNo" style="font-size:13px;">尚未綁定</b>
              <button type="button" class="btn btn-xs btn-warning qr-edit" id="qrAsDocBtn" style="margin-left:6px;"><i class="fa fa-link"></i> 變更</button>
            </div>
            <span class="text-muted" style="font-size:11px;">列印表頭＝該文件的表單名稱；頁尾右下＝文件編號（版次依製表日期回推）。</span>
          </div>
          <div class="col-md-3">
            <label style="font-size:12px;">預設保存年限（年）</label>
            <input type="number" class="form-control input-sm" id="qrDefYears" min="3" max="99" style="max-width:110px;">
            <span class="text-muted" style="font-size:11px;">最短 3 年；沒有個別指定的表單一律套用這個值。</span>
          </div>
          <div class="col-md-4">
            <label style="font-size:12px;">製表日期（簽章與版次回推用）</label>
            <input type="date" class="form-control input-sm" id="qrMakeDate" max="9999-12-31" style="max-width:170px;">
            <div class="text-muted" style="font-size:11px;" id="qrSignInfo"></div>
          </div>
        </div>
        <div style="border-top:1px solid #eee;padding-top:8px;">
          <button type="button" class="btn btn-sm btn-success qr-edit" id="qrAddBtn"><i class="fa fa-plus"></i> 加入表單（可多選）</button>
          <span class="text-muted" style="font-size:11px;margin-left:8px;">保存年限可選：套用預設／指定年限（最短 3 年）／永久保存／依客戶指定；保管單位留空＝用該表單所屬部門。用 ↑↓ 調整列印順序。</span>
        </div>
        <div class="table-responsive" style="margin-top:6px;">
          <table class="table table-condensed table-bordered" style="font-size:12px;">
            <thead><tr>
              <th style="width:44px;">項次</th><th style="width:130px;">表單號碼</th><th>表單名稱</th>
              <th style="width:150px;">保存年限</th><th style="width:150px;">保管單位</th><th style="width:170px;">備註</th>
              <th style="width:76px;">操作</th>
            </tr></thead>
            <tbody id="qrRows"></tbody>
          </table>
        </div>
        <div id="qrResult"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary qr-edit pull-left" id="qrSave"><i class="fa fa-save"></i> 儲存設定</button>
        <button type="button" class="btn btn-info" id="qrPrint"><i class="fa fa-print"></i> 列印品質記錄一覽表</button>
        <button type="button" class="btn btn-default" data-dismiss="modal">關閉</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 品質記錄一覽表：加入表單（多選） Modal ═════════ -->
<div class="modal fade" id="qrPickModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" style="width:94%;max-width:760px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">加入表單到品質記錄一覽表（可多選）</h4>
      </div>
      <div class="modal-body">
        <input type="text" class="form-control" id="qrPickKw" placeholder="輸入文件編號或名稱過濾…" data-eg-skip>
        <div style="margin:6px 0;">
          <button type="button" class="btn btn-xs btn-default" id="qrPickAll">勾選目前篩選結果</button>
          <button type="button" class="btn btn-xs btn-default" id="qrPickNone">全部取消</button>
          <span class="text-muted" style="font-size:11px;margin-left:6px;">已在一覽表中的表單不會出現在這裡。</span>
        </div>
        <div id="qrPickList" style="max-height:52vh;overflow-y:auto;border:1px solid #ddd;padding:6px;font-size:13px;"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="qrPickAdd"><i class="fa fa-plus"></i> 加入已勾選（<span id="qrPickN">0</span>）</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 廢止文件 Modal（管理員；不需上傳任何檔案） ═════════ -->
<div class="modal fade" id="obsoleteModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" style="width:94%;max-width:560px;" role="document">
    <div class="modal-content">
      <div class="modal-header" style="background:#FBE4E8;">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><i class="fa fa-ban" style="color:#DD5138;"></i> 廢止文件 － <span id="ob_doc_name"></span></h4>
      </div>
      <div class="modal-body">
        <input type="hidden" id="ob_doc_id">
        <p class="text-muted" style="font-size:12px;">
          廢止＝這份文件正式停用（不需要上傳任何檔案）。廢止後：清單以<b>粉紅底</b>標示、
          <b>管理員以外的人不能開啟或預覽檔案</b>、結構總覽與其列印資料<b>不會列出</b>，
          除非在結構總覽勾「含已廢止」——勾了才列出，備註欄顯示廢止日期。
          文件本身與所有版本紀錄都保留，之後可「取消廢止」還原。
        </p>
        <div class="form-group">
          <label>廢止日期 *</label>
          <input type="date" class="form-control" id="ob_date" max="9999-12-31" style="max-width:200px;">
          <span class="text-muted" style="font-size:11px;">列印文件管制總覽表時，備註欄會印這個日期。</span>
        </div>
        <div class="form-group">
          <label>廢止原因（選填）</label>
          <input type="text" class="form-control" id="ob_reason" maxlength="255" placeholder="例：改由 2-PH-01-08 取代">
        </div>
        <div class="checkbox" id="ob_kids_box" style="display:none;">
          <label><input type="checkbox" id="ob_with_kids"> 一併廢止底下的 <b id="ob_kids_n">0</b> 份子文件（表單）</label>
        </div>
        <div id="obResult"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-danger" id="obSubmit"><i class="fa fa-ban"></i> 確定廢止</button>
      </div>
    </div>
  </div>
</div>

<style>
/* 已廢止文件：粉紅底（ai-rules/10 暖色系；顏色不是唯一資訊，旁邊另有「已廢止」文字標籤） */
tr.doc-obsolete > td { background:#FBE4E8 !important; }
.tree-row.tree-obsolete { background:#FBE4E8; }
/* 「網頁」欄（文件清單與結構總覽共用同一套樣式與資料）：已做成系統頁面者可點開新分頁
   （暖色系；文字本身就是資訊，顏色只是輔助）。
   使用者明確要求：**這一欄只在畫面上看，列印一律不出現**——列印版（文件管制總覽表／品質記錄一覽表）
   都是另外組出來的表格本來就不含這欄；這裡的 @media print 是第二道保險（避免有人直接列印畫面）。 */
.doc-web { font-size:10px; text-decoration:none !important; }
.doc-web-on { color:#8A5A2B; background:#F7E0BD; border:1px solid #E8C07A; border-radius:3px; padding:0 4px; display:inline-block; }
.doc-web-on:hover { background:#F0A24B; color:#fff; }
.doc-web-no { color:#aaa; }
@media print { .doc-web, .doc-web-col { display:none !important; } }
/* 「網頁版」小籤：已網頁化的表單沒有上傳檔案是正常的，取代原本會誤導人的「無檔」灰籤。
   line-height 一定要自己指定——Gentelella 全站 `td span{line-height:28px}` 會把 10px 的字
   撐成 28px 高，整列跟著變高（本專案已踩過多次）。列印不出現（畫面資訊，不是表單內容）。 */
.doc-webver { font-size:10px; line-height:14px; padding:1px 4px; background:#F7E0BD; color:#8A5A2B;
              border:1px solid #E8C07A; border-radius:3px; display:inline-block; vertical-align:middle; }
.doc-name-web { text-decoration:none; }
@media print { .doc-webver { display:none !important; } }
.ob-tag { background:#DD5138; color:#fff; }
/* 文件備註（管理員維護，接在文件名稱下方）：暖色系淡底＋左側粗邊，跟文件名稱明顯分層。
   內容是使用者自訂格式，所以底色/文字色一律讓內文的 inline style 自己決定，
   這裡只給容器樣式，不要下 color 蓋掉使用者選的字色。 */
.doc-remark{
  margin-top:4px; padding:4px 7px; font-size:12px; line-height:1.65;
  background:#faf6f0; border-left:3px solid #E8C07A; border-radius:0 3px 3px 0;
  white-space:normal; word-break:break-word; max-width:420px;
}
.doc-remark ul,.doc-remark ol{ margin:0; padding-left:17px; }
.doc-remark p{ margin:0; }
/* 備註最多顯示 2 行，超過才出現「⋯更多內容」，點一下展開、再點收合（使用者指定）。
   跟頻率欄同一套做法：只有實際被截斷的才變成可點，靠 scrollHeight 量出來，不用猜字數。 */
.doc-remark .rmk-body{ display:-webkit-box; -webkit-line-clamp:2; line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.doc-remark.rmk-open .rmk-body{ -webkit-line-clamp:unset; line-clamp:unset; display:block; }
.doc-remark .rmk-more{ display:none; margin-top:2px; color:#C67B2E; font-size:11px; cursor:pointer; }
.doc-remark .rmk-more:hover{ text-decoration:underline; }
.doc-remark.rmk-can .rmk-more{ display:inline-block; }
/* 使用者拍板：備註只在畫面上看，列印版（文件管制總覽表等）一律不帶 */
@media print { .doc-remark{ display:none !important; } }

/* ── 作業項目區塊（標籤欄內；工具列「顯示作業項目」按下才出現，管理員限定）──
   ai-rules/10 暖色系：砂底深棕字，與上方標籤色球明顯分層，並用一條左邊界框起來成為一個區塊。
   **一律可換行（word-break）且限寬**：作業項目最長 30 字，若比照 .tag-chip 用 nowrap，
   表格的 min-content 會被一個項目撐開，整頁就會多出橫向捲軸（本頁剛修掉的那個問題）。 */
.task-box{ margin-top:4px; padding:3px 0 1px 6px; border-left:3px solid #E8C07A; background:#FDF8F1; border-radius:0 3px 3px 0; }
.task-box .task-hd{ display:block; font-size:10px; color:#8a7a66; line-height:14px; }
.task-chip{ display:inline-block; max-width:150px; margin:2px 3px 2px 0; padding:1px 7px; border-radius:3px;
            background:#F7E0BD; color:#6B4E2E; border:1px solid #E8C07A; font-size:11px; line-height:16px;
            word-break:break-word; cursor:pointer; text-decoration:none; }
.task-chip:hover,.task-chip:focus{ background:#F0A24B; color:#3E2408; text-decoration:none; }
.task-chip.task-none{ background:#F3EDE4; color:#7A6A55; border-color:#DCCEB8; }
@media print { .task-box{ display:none !important; } }

/* ── 更新頻率 / 負責課室（清單最左欄；ai-rules/10 暖色系，文字本身就是資訊、顏色只是輔助）──
   三層由上到下：頻率徽章 → 負責課室 → 備註。後兩層內容可能很長，
   一律先夾成 2 行，**只有真的被截斷的才變成可點**（用 scrollHeight 量出來的，
   沒截斷就長出「可點」樣式會讓使用者一直去點沒有下文的東西）。 */
.fq-cell{ font-size:11.5px; line-height:1.5; max-width:150px; }
.fq-badge{ display:inline-block; padding:0 6px; border-radius:3px; font-size:11px; line-height:18px;
           background:#F7E0BD; color:#8A5A2B; border:1px solid #E8C07A; white-space:nowrap; }
.fq-badge.fq-irregular{ background:#F3EDE4; color:#7A6A55; border-color:#DCCEB8; }
.fq-none{ color:#bbb; font-size:11px; }
.fq-depts{ margin-top:3px; color:#6B4E2E; word-break:break-word; }
.fq-note{ margin-top:2px; color:#8a7a66; word-break:break-word; }
.fq-clamp{ display:-webkit-box; -webkit-line-clamp:2; line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.fq-clamp.fq-on{ cursor:pointer; }
.fq-clamp.fq-on::after{ content:'⋯更多內容'; display:block; color:#C67B2E; font-size:10.5px; }
.fq-clamp.fq-open{ -webkit-line-clamp:unset; line-clamp:unset; display:block; }
.fq-clamp.fq-open::after{ content:'收合'; }
/* 管理員才看得到「可雙擊設定」的提示；一般使用者這欄純顯示 */
.fq-editable{ cursor:pointer; }
.fq-editable:hover{ background:#FDF3E3; }
.fq-hint{ display:block; color:#C67B2E; font-size:10px; margin-top:2px; opacity:0; transition:opacity .12s; }
.fq-editable:hover .fq-hint{ opacity:1; }
/* 直接列印畫面時不帶這一欄（正式列印走「頻率/負責清單」另組的表格） */
@media print { .fq-cell, .fq-col{ display:none !important; } }

/* 使用者指定的按鈕配色（ai-rules/10 暖色系；深底配白字確保對比可讀）
   清除＝暖紅（珊瑚紅系）、列印＝暖綠（偏黃的橄欖綠，不用冷調的藍綠） */
.btn-eg-clear{ background:#DD5138; border-color:#C4432C; color:#fff; }
.btn-eg-clear:hover,.btn-eg-clear:focus{ background:#BE3C25; border-color:#A63320; color:#fff; }
.btn-eg-print{ background:#7A8B3C; border-color:#68792F; color:#fff; }
.btn-eg-print:hover,.btn-eg-print:focus{ background:#68792F; border-color:#586627; color:#fff; }
</style>
<!-- ═════════ 批次補建版本 Modal（管理員；既有文件一次補多版） ═════════ -->
<div class="modal fade" id="verBatchModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" style="width:94%;max-width:1150px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><span id="vb_mode_title">批次補建版本</span> － <span id="vb_doc_name"></span></h4>
      </div>
      <div class="modal-body">
        <input type="hidden" id="vb_doc_id">
        <p class="text-muted" style="font-size:12px;" id="vb_mode_hint">由上到下＝由舊到新依序建立（版本號必須遞增），最後一列會成為目前版本。前期補件用：免制修申請單；檔案可附可不附（之後可在歷史版本「補檔」）。</p>
        <div class="table-responsive">
          <table class="table table-condensed table-bordered" style="font-size:12px;">
            <thead><tr><th style="width:10%;">版本 *</th><th style="width:9%;">狀況</th><th style="width:13%;">修訂日期 *</th><th style="width:12%;">頁次</th><th>摘要</th><th style="width:20%;">文件檔（可不附）</th><th style="width:36px;"></th></tr></thead>
            <tbody id="vbRows"></tbody>
          </table>
        </div>
        <button class="btn btn-sm btn-success" id="vbAddRow"><i class="fa fa-plus"></i> 加一版</button>
        <div id="vbResult"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="vbSubmit"><i class="fa fa-upload"></i> 依序建立</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 程序書快速建檔 Modal（管理員；文件＋全部版本＋底下表單一次建） ═════════ -->
<div class="modal fade" id="fullModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" style="width:96%;max-width:1250px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><i class="fa fa-magic"></i> 程序書快速建檔（前期補件用，免申請單）</h4>
      </div>
      <div class="modal-body">
        <h4 style="margin-top:0;">1️⃣ 文件基本資料</h4>
        <div class="row">
          <div class="form-group col-md-3"><label>文件編號 *</label>
            <div class="input-group">
              <input type="text" class="form-control" id="fc_doc_no">
              <span class="input-group-btn"><button type="button" class="btn btn-default" id="fcAutoNo" title="依類別+部門自動產生"><i class="fa fa-magic"></i></button></span>
            </div>
          </div>
          <div class="form-group col-md-4"><label>文件名稱 *</label><input type="text" class="form-control" id="fc_doc_name"></div>
          <div class="form-group col-md-2"><label>文件類別</label>
            <select class="form-control" id="fc_doc_type"><option>手冊</option><option selected>程序</option><option>標準書</option></select>
          </div>
          <div class="form-group col-md-3"><label>所屬部門</label><select class="form-control" id="fc_dept"><option value="">跨部門</option></select></div>
        </div>
        <select class="form-control input-sm" id="fc_code_sel" style="display:none;max-width:420px;margin-bottom:8px;"></select>
        <div class="form-group"><label style="font-weight:normal;">程序書標籤：</label> <span id="fcTagPicker"></span></div>

        <h4>2️⃣ 全部版本（由舊到新）<small class="text-muted">（版本號自動檢查：不可重複/不可倒退/數字字母不可混用，任一列錯整批不寫入）</small></h4>
        <div class="table-responsive">
          <table class="table table-condensed table-bordered" style="font-size:12px;">
            <thead><tr><th style="width:10%;">版本 *</th><th style="width:9%;">狀況</th><th style="width:13%;">修訂日期 *</th><th style="width:12%;">頁次</th><th>摘要</th><th style="width:20%;">文件檔（可不附）</th><th style="width:36px;"></th></tr></thead>
            <tbody id="fcVerRows"></tbody>
          </table>
        </div>
        <button class="btn btn-sm btn-success" id="fcVerAddRow"><i class="fa fa-plus"></i> 加一版</button>

        <h4 style="margin-top:15px;">3️⃣ 底下表單（每張表單一個版本；檔名如「2-GM-02-01-名稱」會自動拆解）</h4>
        <div class="form-inline" style="margin-bottom:6px;">
          <input type="file" id="fc_form_files" multiple>
          <label style="font-weight:normal;margin-left:10px;">共同日期：</label>
          <input type="date" class="form-control input-sm" id="fc_form_date" max="9999-12-31">
        </div>
        <div class="form-group"><label style="font-weight:normal;">表單標籤（套用到全部表單）：</label> <span id="fcFormTagPicker"></span></div>
        <div class="table-responsive">
          <table class="table table-condensed table-bordered" style="font-size:12px;">
            <thead><tr><th style="width:14%;">檔名</th><th style="width:13%;">編號 *</th><th style="width:20%;">名稱 *</th><th style="width:8%;">版本</th><th style="width:13%;">日期 *</th><th>摘要</th><th style="width:36px;"></th></tr></thead>
            <tbody id="fcFormRows"></tbody>
          </table>
        </div>
        <div id="fcResult"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="fcSubmit"><i class="fa fa-magic"></i> 一次建立</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 表單填寫紀錄 Modal（品質紀錄：紙本上傳＋電子化模組結果） ═════════ -->
<div class="modal fade" id="recordModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" style="width:94%;max-width:1150px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">填寫紀錄 － <span id="rec_doc_name"></span></h4>
      </div>
      <div class="modal-body">
        <input type="hidden" id="rec_doc_id">
        <div id="recLinkedWrap" class="form-inline" style="margin-bottom:10px;display:none;">
          <label style="font-weight:normal;">電子化模組連結：</label>
          <?php
            /* 選項一律由唯一登記表產生（鐵律4）。以前這裡是寫死的兩個 <option>，
               新增電子化模組時要同時改這裡、API 白名單、asdoc_page_lib 三處，漏一處就對不起來。 */
            include_once '../../src/common/asdoc_page_lib.php';
          ?>
          <select class="form-control input-sm" id="rec_linked_module" data-eg-filter="輸入模組名稱篩選…">
            <option value="">— 無（純紙本紀錄）—</option>
            <?php foreach (eg_asdoc_linked_modules() as $lmCode => $lmInfo): ?>
            <option value="<?= htmlspecialchars($lmCode, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($lmInfo['name'], ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-xs btn-info" id="recLinkedSave">儲存連結</button>
          <span class="text-muted" style="font-size:11px;margin-left:6px;">連結後此表單的電子化開單結果會顯示在下方</span>
        </div>

        <div id="recModuleLink" class="alert alert-info" style="padding:6px 10px;font-size:12px;display:none;">
          <i class="fa fa-bolt" style="color:#f39c12;"></i> 本文件已連結電子化模組
          <b id="recModuleName"></b>，開單結果已一併列在下方清單。
          <a href="#" id="recModuleUrl" target="_blank" class="btn btn-xs btn-primary" style="margin-left:6px;">前往模組頁</a>
        </div>

        <h4><i class="fa fa-file-text-o" style="color:#3498db;"></i> <span id="recPaperTitle">填寫紀錄</span> <small id="recPaperInfo"></small></h4>
        <p class="text-muted" style="font-size:11.5px;margin:-4px 0 6px;">
          紙本／檔案上傳、表單簽核設計器（含補案件）、審核表單與已連結的電子化模組合併顯示，依日期新→舊排序；
          線上簽核的表單只收<b>已完成</b>的。已完成者按「預覽」會<b>在本頁開跳窗</b>顯示蓋好簽章後的樣貌，
          跳窗內可縮放（預設 100%，窗口放不下時自動縮到適合寬度）並直接列印，<b>列印出來永遠是原尺寸、不受畫面縮放影響</b>。
        </p>
        <div class="table-responsive">
          <table class="table table-condensed table-striped" style="font-size:12px;">
            <thead><tr><th style="width:120px;">來源</th><th>標題</th><th style="width:100px;">日期</th>
              <th style="width:110px;">填表／上傳者</th><th>備註</th><th style="width:150px;">操作</th></tr></thead>
            <tbody id="recPaperBody"></tbody>
          </table>
        </div>
        <div class="text-right"><ul class="pagination pagination-sm" id="recPager" style="margin:0 0 10px;"></ul></div>

        <div id="recUploadBlock" style="border-top:1px solid #eee;padding-top:10px;">
          <h5><i class="fa fa-upload"></i> 批次上傳紀錄（Excel / Word / PDF，可多選）</h5>
          <div class="form-inline" style="margin-bottom:6px;">
            <input type="file" id="rec_files" multiple>
            <label style="font-weight:normal;margin-left:10px;">共同紀錄日期：</label>
            <input type="date" class="form-control input-sm" id="rec_common_date" max="9999-12-31">
          </div>
          <table class="table table-condensed" style="font-size:12px;">
            <tbody id="recUploadRows"></tbody>
          </table>
          <button class="btn btn-sm btn-primary" id="recUploadSubmit" style="display:none;"><i class="fa fa-upload"></i> 開始上傳</button>
          <div id="recUploadResult"></div>
        </div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">關閉</button></div>
    </div>
  </div>
</div>

<!-- ═════════ 填寫紀錄「預覽」跳窗（2026-09-11 使用者要求：不要跳到別的頁面，就在本頁開跳窗看，
     要能縮放、預設 100% 看得到完整內容、並且可以直接列印） ═════════ -->
<div class="modal fade" id="recPvModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" style="width:96%;max-width:1400px;margin:16px auto;" role="document">
    <div class="modal-content">
      <div class="modal-header" style="padding:8px 14px;">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title" style="font-size:15px;">
          <i class="fa fa-search-plus" style="color:#3498db;"></i> 預覽 － <span id="pvTitle"></span>
        </h4>
      </div>
      <div class="modal-body" style="padding:8px 10px;">
        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:6px;">
          <span id="pvZoomWrap" style="display:none;">
            <button class="btn btn-xs btn-default" id="pvZoomOut" title="縮小"><i class="fa fa-minus"></i></button>
            <span id="pvZoomTxt" style="display:inline-block;min-width:48px;text-align:center;font-size:12px;color:#5b3a1e;">100%</span>
            <button class="btn btn-xs btn-default" id="pvZoomIn" title="放大"><i class="fa fa-plus"></i></button>
            <button class="btn btn-xs btn-default" id="pvZoom100" style="margin-left:4px;">100%</button>
            <button class="btn btn-xs btn-default" id="pvZoomFit">適合寬度</button>
          </span>
          <span id="pvNativeHint" style="display:none;font-size:11.5px;color:#8a6d45;">
            <i class="fa fa-info-circle"></i> 這是 PDF／圖檔，縮放與列印請用檢視器自己的工具列（或按右邊的列印）。
          </span>
          <span style="margin-left:auto;"></span>
          <button class="btn btn-xs btn-primary" id="pvPrint"><i class="fa fa-print"></i> 列印</button>
          <a class="btn btn-xs btn-default" id="pvOpenNew" href="#" target="_blank"><i class="fa fa-external-link"></i> 新分頁開啟</a>
          <a class="btn btn-xs btn-info" id="pvDownload" href="#" style="display:none;"><i class="fa fa-download"></i> 下載</a>
        </div>
        <div id="pvStage" style="overflow:auto;background:#ece5da;border:1px solid #E8D5B5;border-radius:4px;height:calc(100vh - 210px);min-height:320px;">
          <div id="pvSizer" style="position:relative;width:100%;height:100%;">
            <iframe id="pvFrame" style="position:absolute;left:0;top:0;width:100%;height:100%;border:0;background:#fff;"></iframe>
          </div>
        </div>
      </div>
      <div class="modal-footer" style="padding:6px 14px;"><button type="button" class="btn btn-default btn-sm" data-dismiss="modal">關閉</button></div>
    </div>
  </div>
</div>

<!-- ═════════ 角色設定 Modal（roles module='as_doc'，寫入需管理員） ═════════ -->
<div class="modal fade" id="rolesModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" style="width:92%;max-width:1100px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">AS 文件管理 — 角色設定</h4>
      </div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px;">
          權限規則：<strong>職稱為主自動套用</strong>（職稱指派請至「權限設定」頁的 AS 職稱權限區），
          <strong>個人另有指派時以個人為準（覆蓋職稱）</strong>；管理員恆有全部權限。此處管理「角色定義」與「個人指派」。
        </p>
        <h4><i class="fa fa-id-badge"></i> 角色與功能</h4>
        <p class="text-muted" style="font-size:12px;">
          <i class="fa fa-info-circle"></i> 「上傳紀錄」＝表單填寫紀錄／留存附件的上傳（紀錄按鈕內），與「新增文件」（開新的 AS 文件編號）已分開設定；
          唯一相容例外：<strong>勾了「新增文件」會自動一併具備「上傳紀錄」</strong>（沿用舊版行為），但反過來只勾「上傳紀錄」<strong>不會</strong>取得「新增文件」的權限，兩者非對等互授。
        </p>
        <table class="table table-bordered table-condensed" style="font-size:13px;">
          <thead><tr><th style="width:160px;">角色</th><th>功能</th><th style="width:120px;">操作</th></tr></thead>
          <tbody id="roleDefBody"></tbody>
        </table>
        <div class="input-group input-group-sm" style="width:300px;margin-bottom:15px;">
          <input type="text" class="form-control" id="newRoleName" placeholder="新角色名稱">
          <span class="input-group-btn"><button class="btn btn-success" id="btnAddRole"><i class="fa fa-plus"></i> 新增角色</button></span>
        </div>
        <p class="text-muted" style="font-size:12px;">
          <i class="fa fa-info-circle"></i> 角色「指派」（職稱與個人）請至
          <a href="../user/user_permissions.php" target="_blank">權限設定頁</a> 的「AS9100 文件管理」區塊操作。
        </p>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">關閉</button></div>
    </div>
  </div>
</div>

<!-- ═════════ 批次上傳 Modal ═════════ -->
<div class="modal fade" id="batchModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" style="width:96%;max-width:1200px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">批次上傳文件</h4>
      </div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px;">選好共同設定與多個檔案後，每列可個別修改編號/名稱/摘要，並可逐檔附上申請單。編號未填時依「母文件或 階級+部門代碼」自動遞增。</p>
        <div class="row">
          <div class="form-group col-md-3"><label>母文件（共同）</label><select class="form-control" id="batch_parent"><option value="">— 無 —</option></select></div>
          <div class="form-group col-md-2"><label>文件類別</label>
            <select class="form-control" id="batch_type"><option value="">--</option><option>手冊</option><option>程序</option><option>標準書</option><option selected>表單</option></select>
          </div>
          <div class="form-group col-md-2"><label>文件階級</label>
            <select class="form-control" id="batch_level"><option value="">--</option><option value="一階">一階</option><option value="二階">二階</option><option value="三階">三階</option><option value="四階" selected>四階</option></select>
          </div>
          <div class="form-group col-md-2"><label>所屬部門</label><select class="form-control" id="batch_dept"><option value="">跨部門</option></select></div>
          <div class="form-group col-md-1"><label>版本(預設)</label><input type="text" class="form-control" id="batch_version" value="" placeholder="表單可不填"></div>
          <div class="form-group col-md-2"><label>修訂日期(預設)</label><input type="date" class="form-control" id="batch_date" max="9999-12-31"></div>
        </div>
        <div class="form-group" id="batchCodeWrap" style="display:none;max-width:420px;">
          <label>此部門有多組代碼，請選擇</label>
          <select class="form-control input-sm" id="batch_code_sel"></select>
        </div>
        <div class="form-group"><label style="font-weight:normal;">標籤（套用到全部文件）：</label> <span id="batchTagPicker"></span></div>
        <div class="form-group">
          <label>選擇多個文件檔</label>
          <input type="file" id="batch_files" multiple>
        </div>
        <div class="table-responsive">
          <table class="table table-bordered table-condensed" style="font-size:12px;">
            <thead><tr>
              <th style="width:14%;">檔名</th><th style="width:13%;">文件編號</th><th style="width:17%;">文件名稱</th>
              <th style="width:7%;">版本</th><th style="width:11%;">修訂日期</th>
              <th style="width:16%;">制修訂摘要</th><th>申請單（逐檔對應，可不附）</th><th style="width:36px;"></th>
            </tr></thead>
            <tbody id="batchRows"></tbody>
          </table>
        </div>
        <div id="batchResult"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">關閉</button>
        <button type="button" class="btn btn-primary" id="batchSubmit"><i class="fa fa-upload"></i> 開始上傳</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 改版 Modal ═════════ -->
<div class="modal fade" id="versionModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <form id="versionForm" enctype="multipart/form-data">
        <input type="hidden" name="doc_id" id="ver_doc_id">
        <div class="modal-header">
          <button type="button" class="close" data-dismiss="modal">&times;</button>
          <h4 class="modal-title">文件改版 － <span id="ver_doc_name"></span></h4>
        </div>
        <div class="modal-body">
          <p style="margin-bottom:10px;"><strong>目前版本：</strong><span class="label label-info" id="ver_cur_ver" style="font-size:13px;"></span>
             <span class="text-muted" style="margin-left:8px;">修訂日期：<span id="ver_cur_date"></span></span></p>
          <div class="apply-alert">
            <i class="fa fa-exclamation-triangle"></i>
            文件改版依規定須檢附「<strong>文件制修申請單（附件一）</strong>」。
            <a href="#" id="dlTplBtn" class="btn btn-xs btn-default"><i class="fa fa-download"></i> 下載申請單範本</a>
            填妥後於下方一併上傳。
          </div>
          <div class="row">
            <div class="form-group col-md-3"><label>新版本號 *</label><input type="text" class="form-control" name="version" id="ver_version" required></div>
            <div class="form-group col-md-3"><label>文件狀況</label>
              <select class="form-control" name="change_status" id="ver_change_status">
                <option>修正</option><option>制訂</option><option>廢止</option><option>增發</option><option>補發</option>
              </select>
            </div>
            <div class="form-group col-md-3"><label>修訂日期 *</label><input type="date" class="form-control" name="revised_date" id="ver_revised_date" max="9999-12-31" required></div>
            <div class="form-group col-md-3"><label>制修訂頁次</label><input type="text" class="form-control" name="revised_pages" id="ver_revised_pages">
              <div class="phrase-bar" data-field="pages" data-t="#ver_revised_pages" style="margin-top:3px;"></div></div>
          </div>
          <div class="form-group"><label>制修訂摘要</label><textarea class="form-control" name="revised_summary" id="ver_revised_summary" rows="2"></textarea>
            <div class="phrase-bar" data-field="summary" data-t="#ver_revised_summary" style="margin-top:3px;"></div></div>
          <div class="row">
            <div class="form-group col-md-4"><label>新版文件檔（下載版）*</label><input type="file" name="file" id="ver_file" required>
              <span class="text-muted" style="font-size:11px;">具下載權限者下載的就是這一份（可修改的原檔），一律自行上傳。</span></div>
            <div class="form-group col-md-4"><label>檢視版（選填）</label><input type="file" name="view_file" id="ver_view_file">
              <span class="text-muted" style="font-size:11px;">線上預覽會顯示這一份；不傳＝預覽直接用下載版，之後也可在歷史版本補傳。</span>
              <div id="ver_fsd_wrap" style="display:none;margin-top:4px;">
                <label style="font-weight:normal;font-size:12px;margin-bottom:2px;">或由「表單簽核案件」導入（同一份文件不用上傳兩次）</label>
                <select class="form-control input-sm" name="fsd_case_id" id="ver_fsd_case"></select>
                <span class="text-muted" style="font-size:11px;">只列出已簽核完成、已產生 PDF、且連結到本文件編號的案件；導入的就是簽好章的合成 PDF，線上預覽會顯示它。<b>導入之後會自動保持同步</b>：之後在表單簽核設計器更換那件案件的附件或事後編修圖章，這裡的檢視版會在案件重新產生 PDF 時自動換成最新那一份（只換「目前版本」，歷史版本是發行紀錄不會被動到；若之後在這裡人工替換過檢視版，就改以人工那份為準、不再自動覆蓋）。</span>
              </div></div>
            <div class="form-group col-md-4"><label>文件制修申請單（附件一）* <span class="req-note">改版必附</span></label><input type="file" name="apply_form" id="ver_apply_form" required></div>
          </div>
<?php if ($asCaps['admin']): ?>
          <!-- ═══ 變更文件編號／名稱與所屬部門（僅管理員，2026-09-22 使用者交辦） ═══
               綁在改版裡是刻意的：改編號／改名在文件管制上就是一次文件異動，要留版次紀錄、要開制修申請單。
               階層欄位唯讀＝使用者明確要求「階層自動帶入原有階層，不可修改」。
               2026-10-01 加入「文件名稱」：原本改名只能走「編輯資料」就地改，不產生版本也不留歷程，
               現場只好刪掉文件重建（2-PH-01-02 就因此留下兩筆同編號文件）。 -->
          <div class="renum-box">
            <label class="renum-head">
              <input type="checkbox" id="ver_renum_on" name="renumber" value="1">
              <b>同時變更文件編號／名稱與所屬部門</b>
              <span class="text-muted" style="font-weight:normal;">（僅管理員，需輸入管理員操作確認密碼；編號與名稱可只改其中一項）</span>
            </label>
            <div id="ver_renum_body" style="display:none;">
              <div class="renum-cur">
                目前：<b id="rn_cur_no"></b>　<b id="rn_cur_name"></b>　<span id="rn_cur_dept"></span>　<span id="rn_cur_level"></span>
                <span id="rn_cur_parent" class="text-muted"></span>
              </div>
              <div class="row">
                <div class="form-group col-md-8"><label>新文件名稱</label>
                  <input type="text" class="form-control" name="new_doc_name" id="rn_name" maxlength="100">
                  <span class="text-muted" style="font-size:11px;">不改名稱就維持原樣即可；改了名稱會一併記進變更歷程，列印的表單名稱隨之改變。</span></div>
                <div class="form-group col-md-4"><label>只改名稱？</label>
                  <div class="checkbox" style="margin-top:4px;">
                    <label style="font-weight:normal;"><input type="checkbox" id="rn_name_only">
                      只改名稱，<b>編號與部門維持不變</b></label>
                  </div>
                  <span class="text-muted" style="font-size:11px;">勾起來就不必重選部門與編號。</span></div>
              </div>
              <div class="row" id="rn_no_rows">
                <div class="form-group col-md-3"><label>新所屬部門 *</label>
                  <select class="form-control" name="new_department_id" id="rn_dept"></select></div>
                <div class="form-group col-md-2"><label>文件代碼 *</label>
                  <select class="form-control" name="new_dept_code" id="rn_code"></select>
                  <span class="text-muted" style="font-size:11px;">編號第二段</span></div>
                <div class="form-group col-md-2"><label>文件階層</label>
                  <input type="text" class="form-control" id="rn_level" readonly disabled
                         style="background:#eee;color:#666;cursor:not-allowed;">
                  <span class="text-muted" style="font-size:11px;">沿用原階層，不可修改</span></div>
                <div class="form-group col-md-5" id="rn_parent_wrap"><label>掛在哪一份母文件底下 *</label>
                  <select class="form-control" name="new_parent_doc_id" id="rn_parent"></select>
                  <span class="text-muted" style="font-size:11px;">新編號的前段就是它（例：掛在 2-SM-01 底下 → 2-SM-01-○○）</span></div>
              </div>
              <div class="row">
                <div class="form-group col-md-4" id="rn_no_wrap"><label>新文件編號 *</label>
                  <div style="display:flex;gap:6px;">
                    <input type="text" class="form-control" name="new_doc_no" id="rn_no" placeholder="例：2-SM-01-06">
                    <button type="button" class="btn btn-default" id="rn_resuggest" title="重新取一次建議編號">建議</button>
                  </div>
                  <span class="text-muted" style="font-size:11px;">自動帶「該範圍最後一號＋1」，最後一段可自行修改</span></div>
                <div class="form-group col-md-4" id="rn_cascade_wrap" style="display:none;">
                  <label>子文件連動</label>
                  <div class="checkbox" style="margin-top:4px;">
                    <label style="font-weight:normal;"><input type="checkbox" name="cascade_children" value="1" id="rn_cascade">
                      一併改掉底下 <b id="rn_child_cnt">0</b> 份子文件的編號</label>
                  </div>
                  <span class="text-muted" style="font-size:11px;">不勾＝子文件維持原編號，要自己逐份處理</span></div>
                <div class="form-group col-md-4"><label>管理員操作確認密碼 *</label>
                  <input type="password" class="form-control" name="confirm_password" id="rn_pwd" autocomplete="new-password">
                  <span class="text-muted" style="font-size:11px;" id="rn_pwd_hint">與「資料急救台／永久刪除」用的是同一組操作確認密碼。</span></div>
              </div>
              <div id="rn_no_err" class="renum-err"></div>
              <div class="renum-note">
                <i class="fa fa-info-circle"></i> 送出後：文件編號／名稱與所屬部門立即變更並記錄一筆變更歷程；
                <b>已印出去的紙本是舊編號／舊名稱</b>，重新列印一律印新的。
                這一次改版會出現在「文件制修申請單 → 建議建立」清單裡並標示變更內容，記得補開一張申請單。
              </div>
            </div>
          </div>
<?php endif; ?>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
          <button type="submit" class="btn btn-primary">送出改版</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ═════════ 歷史版本 Modal ═════════ -->
<div class="modal fade" id="historyModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">歷史版本 － <span id="his_doc_name"></span></h4>
      </div>
      <div class="modal-body">
        <div class="table-responsive">
          <table class="table table-bordered table-condensed">
            <thead><tr>
              <th>版本</th><th>狀況</th><th>階級</th><th>部門</th><th>修訂日期</th><th>制修訂頁次</th><th>制修訂摘要</th><th>上傳者</th><th>文件檔（下載版）</th><th>檢視版</th><th>線上版</th><th>申請單</th><?= $asCaps['super_delete'] ? '<th>永久刪除</th>' : '' ?>
            </tr></thead>
            <tbody id="historyBody"></tbody>
          </table>
        </div>
        <div id="historyScans" style="margin-top:12px;"></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">關閉</button></div>
    </div>
  </div>
</div>

<!-- ═════════ 超級管理員密碼確認 Modal（永久刪除用，密碼一律遮罩顯示） ═════════ -->
<div class="modal fade" id="superPwdModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-sm" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">超級管理員密碼確認</h4>
      </div>
      <div class="modal-body">
        <p id="superPwdMsg" style="white-space:pre-line;"></p>
        <input type="password" class="form-control" id="superPwdInput" autocomplete="new-password" placeholder="請輸入超級管理員密碼">
        <div id="superPwdErr" class="text-danger" style="margin-top:6px;"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-danger" id="superPwdOk">確定刪除</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 文件備註 Modal（管理員；存好後顯示在清單文件名稱下方） ═════════ -->
<div class="modal fade" id="remarkModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" style="width:94%;max-width:720px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">文件備註 － <span id="rmk_doc_title"></span></h4>
      </div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px;margin-bottom:6px;">
          可像 Word 一樣選取部份文字後套<b>粗體</b>／<i>斜體</i>／<u>底線</u>／刪除線，或換文字顏色與底色、做條列。
          存檔後直接顯示在清單的<strong>文件名稱下方</strong>；<strong>列印版（文件管制總覽表等）不會帶這段備註</strong>。
        </p>
        <input type="hidden" id="rmk_doc_id">
        <div id="docRemarkEditor"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-link" id="btnRemarkClear" style="color:#DD5138;float:left;">清空備註</button>
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="btnRemarkSave">儲存備註</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 作業項目 Modal（管理員；供內部稽核的 AS 條文題庫挑選） ═════════ -->
<div class="modal fade" id="taskModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" style="width:94%;max-width:620px;" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title"><i class="fa fa-tasks"></i> 作業項目 － <span id="task_doc_title"></span></h4>
      </div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px;margin-bottom:6px;">
          用<b>白話</b>寫出這份文件實務上<b>在做哪幾件事</b>（例：<code>品管檢測</code>、<code>外包加工</code>、<code>供應商評鑑</code>）。
          <b>一份文件可以有好幾個</b>——同一份文件常常不只做一件事。<br>
          用途：<b>內部稽核</b>的 AS 條文題庫可以逐條挑「這一條對應到哪幾個作業項目」，
          之後<b>建立查檢表</b>與<b>填寫查檢表</b>時就看得懂這一條實際上在查什麼。一個項目最多 30 字，一份文件最多 30 個。
        </p>
        <input type="hidden" id="task_doc_id">
        <div id="taskRows"></div>
        <button type="button" class="btn btn-default btn-sm" id="btnTaskAdd" style="margin-top:6px;"><i class="fa fa-plus"></i> 新增一個</button>
        <div id="taskErr" style="color:#DD5138;font-size:12px;margin-top:6px;"></div>
        <div id="taskUsed" style="color:#8a6d45;font-size:12px;margin-top:6px;"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="btnTaskSave">儲存</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 權限設定 Modal ═════════ -->
<div class="modal fade" id="permModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">開啟權限設定 － <span id="perm_doc_name"></span></h4>
      </div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:13px;">
          每一列為一組條件（多列＝多部門多職稱）。類型可選「指定職稱」或「職稱層級以上」（如：品保課 二階主管以上）。
        </p>
        <input type="hidden" id="perm_doc_id">
        <div class="table-responsive">
          <table class="table table-bordered table-condensed">
            <thead><tr>
              <th style="width:110px;">類型</th><th>部門</th><th>職稱 / 層級</th>
              <th style="width:60px;">讀取</th><th style="width:60px;">下載</th><th style="width:60px;">更新</th><th style="width:60px;">刪除</th><th style="width:50px;"></th>
            </tr></thead>
            <tbody id="permBody"></tbody>
          </table>
        </div>
        <button class="btn btn-sm btn-success" id="permAddRow"><i class="fa fa-plus"></i> 新增條件</button>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
        <button type="button" class="btn btn-primary" id="permSave">儲存權限</button>
      </div>
    </div>
  </div>
</div>

<!-- ═════════ 標籤管理 Modal ═════════ -->
<div class="modal fade" id="tagModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">標籤 / 分類管理</h4>
      </div>
      <div class="modal-body">
        <div class="row" style="margin-bottom:10px;">
          <div class="col-md-5"><input type="text" class="form-control input-sm" id="tag_name" placeholder="標籤名稱"></div>
          <div class="col-md-3"><input type="color" class="form-control input-sm" id="tag_color" value="#1ABB9C"></div>
          <div class="col-md-2"><input type="number" class="form-control input-sm" id="tag_sort" value="0" title="排序"></div>
          <div class="col-md-2"><button class="btn btn-sm btn-success btn-block" id="tagAdd">新增</button></div>
        </div>
        <table class="table table-condensed"><tbody id="tagList"></tbody></table>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">關閉</button></div>
    </div>
  </div>
</div>

<!-- ═════════ 系統設定 Modal ═════════ -->
<div class="modal fade" id="settingsModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document" style="width:860px;max-width:96vw;">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal">&times;</button>
        <h4 class="modal-title">系統設定</h4>
      </div>
      <div class="modal-body">
        <!-- 分頁式：設定項目多，分頁避免擠在一起 -->
        <ul class="nav nav-tabs" id="setTabs" style="margin-bottom:12px;">
          <li class="active"><a href="#setTabStore" data-toggle="tab"><i class="fa fa-hdd-o"></i> 儲存與負責人</a></li>
          <li><a href="#setTabCode" data-toggle="tab"><i class="fa fa-hashtag"></i> 部門文件代碼</a></li>
          <li><a href="#setTabTpl" data-toggle="tab"><i class="fa fa-file-text-o"></i> 範本</a></li>
          <li><a href="#setTabPrint" data-toggle="tab"><i class="fa fa-print"></i> 結構總覽列印</a></li>
        </ul>
        <div class="tab-content">
        <div class="tab-pane active" id="setTabStore">
        <div class="form-group">
          <label>NAS 儲存根路徑</label>
          <input type="text" class="form-control" id="set_nas_dir">
          <span class="text-muted" style="font-size:12px;">可含中文/空格。僅存根路徑，實際檔案路徑於讀取時現場組出（不寫死於資料庫）。</span>
        </div>
        <div class="form-group">
          <label>AS 負責人（指定人員）</label>
          <div class="form-control" id="set_owner_txt" style="background:#f5f5f5;height:auto;min-height:34px;">—</div>
        </div>
        <div class="form-group">
          <label>代理人（可不設定）</label>
          <div class="form-control" id="set_deputy_txt" style="background:#f5f5f5;height:auto;min-height:34px;">—</div>
          <span class="text-muted" style="font-size:12px;">負責人與代理人由下方「任期」決定（今天有效的任期），不在此直接修改。</span>
        </div>
          <div class="form-group">
            <label>修改（製表）簽章人員任期</label>
            <p class="text-muted" style="font-size:12px;margin:0 0 4px;">
              各階的簽章日期＝<b>該階文件的最新修改日期</b>（可能是好幾年前），簽章要蓋<b>當時</b>的 AS 負責人，不是一律蓋現任。
              設定每位負責人的任期後，列印時各階會自動帶出當時的人；<b>起日空白＝最早、迄日空白＝至今</b>，任期不可重疊。
              已離職者也可以設（任期內就算數，不再檢查在職／請假）；日期沒被任何任期涵蓋時，才用「結構總覽」跳窗左下手選的人員。
            </p>
            <input type="text" class="form-control input-sm" id="termKw" placeholder="人員太多時可在此打字篩選下拉選項（姓名／部門／職稱）" style="margin-bottom:6px;">
            <div style="max-height:220px;overflow-y:auto;border:1px solid #ddd;border-radius:4px;padding:6px;">
              <table class="table table-condensed" style="margin-bottom:0;">
                <thead><tr><th style="width:13%;">身分</th><th style="width:37%;">簽章人員</th><th style="width:19%;">起日</th><th style="width:19%;">迄日</th><th>備註</th><th style="width:36px;"></th></tr></thead>
                <tbody id="termList"></tbody>
              </table>
            </div>
            <button type="button" class="btn btn-sm btn-success" id="termAddRow" style="margin-top:6px;"><i class="fa fa-plus"></i> 加一段任期</button>
            <button type="button" class="btn btn-sm btn-info" id="termSave" style="margin-top:6px;">儲存任期設定</button>
            <span id="termMsg" class="text-muted" style="margin-left:8px;font-size:12px;"></span>
          </div>
        </div><!-- /儲存與負責人 -->
        <div class="tab-pane" id="setTabCode">
        <div class="form-group">
          <label>部門文件代碼（自動編號用；同部門可多組，如 資材課=PD 廠內／PH 委外）</label>
          <p class="text-muted" style="font-size:11px;margin:0 0 4px;">同一代碼掛多個部門時（如 SM＝業務部/倉管組），<strong>清單中排較前者＝由編號反查部門時的預設</strong>（該情況下部門欄不鎖定、可下拉更改）。</p>
          <div style="max-height:240px;overflow-y:auto;border:1px solid #ddd;border-radius:4px;padding:6px;">
            <table class="table table-condensed" style="margin-bottom:0;">
              <thead><tr><th style="width:38%;">部門</th><th style="width:22%;">代碼</th><th>用途註記（選填）</th><th style="width:36px;"></th></tr></thead>
              <tbody id="deptCodeList"></tbody>
            </table>
          </div>
          <button type="button" class="btn btn-sm btn-success" id="deptCodeAddRow" style="margin-top:6px;"><i class="fa fa-plus"></i> 加一組</button>
          <button type="button" class="btn btn-sm btn-info" id="deptCodeSave" style="margin-top:6px;">儲存部門代碼</button>
        </div>
        </div><!-- /部門文件代碼 -->
        <div class="tab-pane" id="setTabTpl">
        <div class="form-group">
          <label>文件制修申請單（附件一）範本</label>
          <div>目前範本：<span id="tplStatus" class="text-muted">未上傳</span>
            <a href="#" id="tplDownload" class="btn btn-xs btn-default" style="display:none;"><i class="fa fa-download"></i> 下載</a>
          </div>
          <input type="file" id="tplFile" style="margin-top:6px;">
          <button class="btn btn-sm btn-info" id="tplUpload" style="margin-top:6px;">上傳範本</button>
        </div>
        </div><!-- /範本 -->
        <div class="tab-pane" id="setTabPrint">
          <div class="form-group">
            <label>AS 文件結構總覽－簽章核可方式</label>
            <div class="checkbox" style="margin-top:0;">
              <label><input type="checkbox" id="set_tree_auto"> <b>自動核可</b>（勾選＝列印時直接帶出核准／修改簽章，日期＝該階文件最新修改日期）</label>
            </div>
            <p class="text-muted" style="font-size:12px;margin:0;">
              不勾選＝需送審：於「結構總覽」跳窗左下按「變更送出審核」，由<b>最高核准人員</b>（組織角色設定頁綁定）於通知上核准／退回，
              <b>核准後列印才會顯示簽章</b>；文件內容有異動（各階最新修改日期改變）需重新送審。
            </p>
          </div>
          <div class="form-group">
            <label>列印綁定的 AS 文件編號</label>
            <p class="text-muted" style="font-size:12px;margin:0;">於「結構總覽」跳窗底部的「AS 文件編號綁定」設定；綁定後大標題下方表頭＝該文件名稱、頁尾右下＝該文件編號。</p>
          </div>
        </div><!-- /結構總覽列印 -->
        </div><!-- /tab-content -->
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" data-dismiss="modal">關閉</button>
        <button type="button" class="btn btn-primary" id="settingsSave">儲存設定</button>
      </div>
    </div>
  </div>
</div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_stamp.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_stamp.js') ?>"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_asdoc_picker.js') ?>"></script>
<script src="../../resource/js/eg_richtext.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_richtext.js') ?>"></script>
<!-- 列印紀錄（ai-rules/23 鐵則一：會列印的頁面一律留紀錄） -->
<script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_print_log.js') ?>"></script>
<script>
window.asPerm = <?php echo json_encode($asCaps); ?>;
$(function(){
  const API = '../../src/store/AS_Document_API.php';
  const canC = !!window.asPerm.create;
  const canU = !!window.asPerm.update;
  const canD = !!window.asPerm.delete;
  const canS = !!window.asPerm.settings;
  const canEO = !!window.asPerm.edit_online;
  const canDL = !!window.asPerm.download;
  const canNA = !!window.asPerm.no_attach; // 免附件補登
  const canRecUp = !!window.asPerm.upload_record; // 上傳紀錄（與新增文件分開設定）
  // 顯示用日期一律 YYYY.MM.DD（ai-rules/20；唯一實作 eg_date_fmt.js 的 egFmtDate）
  const dispDate = d => (typeof egFmtDate==='function' ? egFmtDate(d) : (d||''));

  // 操作欄 ⚙ 下拉在 .table-responsive（overflow-x:auto）內會被裁切。
  // 原本是展開時把整個容器改成 overflow:visible——但表格在窄視窗下本來就比容器寬，
  // 一放開連表格那一截也跟著溢出去，整頁底部就多一條左右捲軸（實測 1024px 寬、每頁 50 筆＝29px）。
  // 改成把選單本身提成 position:fixed 貼在按鈕下方靠右：容器維持原本的裁切，選單照樣看得到，
  // 頁面永遠不會因為它長出橫向捲軸。
  $(document).on('shown.bs.dropdown', '#docTableBody .btn-group', function(){
    const $g = $(this), $m = $g.children('.dropdown-menu');
    if(!$m.length) return;
    // fixed 的選單不會跟著捲動，所以捲動／改變視窗大小時要重新貼回按鈕下方。
    // **刻意不是「一捲動就關掉」**——點下方那幾列時瀏覽器會自動把按鈕捲進畫面，
    // 那一下捲動會把才剛打開的選單立刻關掉（按了像沒反應）。
    const place = function(){
      const r = $g[0].getBoundingClientRect();
      if(r.bottom < 0 || r.top > (window.innerHeight || 0)){ $('body').trigger('click'); return; } // 按鈕整個捲出畫面才收起
      $m.css({position:'fixed', top:Math.round(r.bottom)+'px', right:'auto', margin:0, zIndex:10050,
              left:Math.max(4, Math.round(r.right - $m.outerWidth()))+'px'}); // 靠右對齊按鈕往左展開
    };
    $m.css({position:'fixed', left:'auto', right:'auto'}); // 先量得到真實寬度再定位
    place();
    $(window).on('scroll.egdd resize.egdd', place);
    $g.closest('.table-responsive').on('scroll.egdd', place);
  });
  $(document).on('hide.bs.dropdown', '#docTableBody .btn-group', function(){
    $(this).children('.dropdown-menu').css({position:'',top:'',left:'',right:'',margin:'',zIndex:''});
    $(window).off('scroll.egdd');
    $(this).closest('.table-responsive').off('scroll.egdd');
  });

  // 線上開檔：仿 BOM 總表模式——建立工作副本後以 ms-office 協定 + HTTP URL 直接開啟 Excel/Word
  $(document).on('click','.op-online', function(e){
    e.preventDefault();
    const $b=$(this);
    $.post(API+'?action=open_online',{version_id:$b.data('ver')}, r=>{
      if(r.status!=='success'){ alert(r.message||'開啟失敗'); return; }
      window.location.href = r.uri; // ms-excel:ofe|u|http://...（同 BOM 總表）
    },'json');
  });
  let META = {departments:[],positions:[],tags:[],users:[]};
  let DOCS = [], FILTERED = [], activeTagId = 0, curPage = 1, activeParentId = 0, activeParentNo = '';
  let editOrigNo = '', editOrigDept = '', editChildCount = 0; // 編輯時的原編號/原部門/子文件數（換編號連動用）
  let creatingOnline = false; // 「新增電子文件」模式：送出成功後直接開 as_doc_editor.php，不是一般新增文件

  function esc(t){ if(t===null||t===undefined) return ''; return String(t).replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m])); }

  // 頂部浮動提示（自動淡出）
  function showToast(msg, ok=true){
    const $t = $('<div></div>').text(msg).css({
      position:'fixed', top:'20px', left:'50%', transform:'translateX(-50%)',
      padding:'10px 25px', borderRadius:'5px', color:'#fff', zIndex:99999,
      background: ok ? '#26B99A' : '#E74C3C', display:'none', fontSize:'14px'
    });
    $('body').append($t);
    $t.fadeIn(300).delay(2500).fadeOut(400, function(){ $(this).remove(); });
  }

  // ══ 輸入欄位通用互動（ai-rules/08 三規則）══
  // 1. Enter 逐欄前進、最後一欄送出（textarea 維持換行）
  $(document).on('keydown', 'input:not([type=file]):not([type=checkbox]):not([type=radio]), select', function(e){
    if(e.key !== 'Enter') return;
    e.preventDefault();
    if(this.id === 'searchKw'){ loadDocs(); return; } // 搜尋欄 Enter＝執行搜尋
    const $scope = $(this).closest('form, .modal-content, .x_content');
    const fields = $scope.find('input:visible:enabled:not([type=file]):not([type=checkbox]):not([type=radio]), select:visible:enabled, textarea:visible:enabled').toArray();
    const idx = fields.indexOf(this);
    if(idx >= 0 && idx < fields.length - 1){
      fields[idx+1].focus();
    } else {
      // 最後一欄：送出表單（存檔）
      const $form = $(this).closest('form');
      if($form.length){ $form.trigger('submit'); }
      else { $scope.find('button.btn-primary:visible').last().trigger('click'); }
    }
  });
  // 2. 雙擊清空（有值才動作；篩選欄雙擊已各自綁定連動重載）
  $(document).on('dblclick', 'input[type=text], input[type=date], input[type=number], textarea', function(){
    if($(this).val() !== ''){ $(this).val('').trigger('input').trigger('change'); }
  });
  // 3. 聚焦自動全選（方便直接覆寫）
  $(document).on('focus', 'input[type=text], input[type=number], input[type=date]', function(){
    const el = this;
    if($(el).val() !== '') setTimeout(()=>{ try{ el.select(); }catch(_e){} }, 0);
  });

  function loadMeta(cb){
    $.getJSON(API+'?action=meta', r=>{
      if(r.status!=='success'){ alert('載入基礎資料失敗'); return; }
      META = r;
      // 部門下拉（列表篩選只列「有文件」的部門；保留目前選取值）
      const withDocs = META.depts_with_docs||[];
      const fVal = $('#filterDept').val();
      const dOpts = '<option value="">全部部門</option>' + META.departments.filter(d=>withDocs.includes(parseInt(d.id))).map(d=>`<option value="${d.id}">${esc(d.name)}</option>`).join('');
      $('#filterDept').html(dOpts);
      if(fVal) $('#filterDept').val(fVal);
      // 負責課室篩選：全部部門都列（挑上層部門＝連同底下課室一起篩），只有「有掛文件」的加★好認
      const ownerHas = META.owner_dept_ids||[];
      const oVal = $('#filterOwnerDept').val();
      $('#filterOwnerDept').html('<option value="">全部負責課室</option>' + META.departments.map(d=>
        `<option value="${d.id}">${esc(d.name)}${ownerHas.includes(parseInt(d.id))?' ★':''}</option>`).join(''));
      if(oVal) $('#filterOwnerDept').val(oVal);
      $('#doc_department_id').html('<option value="">跨部門 / 未指定</option>' + META.departments.map(d=>`<option value="${d.id}">${esc(d.name)}</option>`).join(''));
      // 使用者下拉（負責人/代理人）——重建時保留目前選取值，避免設定跳掉
      renderTagFilter();
      renderPhraseBars();
      if(cb) cb();
    });
  }

  function renderTagFilter(){
    const bar = $('#tagFilterBar').empty();
    bar.append(`<span class="tag-chip tag-filter ${activeTagId===0?'active':''}" data-id="0" style="background:#777;">全部</span>`);
    META.tags.forEach(t=>{
      bar.append(`<span class="tag-chip tag-filter ${activeTagId==t.id?'active':''}" data-id="${t.id}" style="background:${esc(t.color)};">${esc(t.name)}</span>`);
    });
  }

  function loadDocs(keepPage){
    const p = {
      keyword: $('#searchKw').val().trim(),
      level: $('#filterLevel').val(),
      department_id: $('#filterDept').val(),
      tag_id: activeTagId,
      parent_id: activeParentId,
      owner_dept_id: $('#filterOwnerDept').val()||'',
      sort: $('#sortBy').val()||'',
      include_deleted: $('#incDeleted').is(':checked') ? '1':'0'
    };
    $.getJSON(API+'?action=list_documents', p, r=>{
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      DOCS = r.data;
      if(!keepPage) curPage = 1; // 編輯/改版等操作後傳 true＝留在原頁；篩選/搜尋則回第一頁
      renderDocs(); renderParentIndicator();
      qrCheck();
    });
  }
  /** 品質記錄一覽表有新增／移除表單 → 文件清單上方顯示「需重新列印」提示（列印後才消失） */
  function qrReprintHtml(list){
    const add=list.filter(x=>x.t==='add'), rm=list.filter(x=>x.t!=='add');
    const f=a=>a.slice(0,8).map(x=>esc(x.no)).join('、')+(a.length>8?` 等 ${a.length} 份`:'');
    return (add.length?`新增表單：${f(add)}　`:'')+(rm.length?`移除（已廢止）：${f(rm)}`:'');
  }
  function qrCheck(){
    $.getJSON(API+'?action=qr_status', r=>{
      $('#qrReprintBar').remove();
      if(r.status!=='success' || !(r.reprint||[]).length) return;
      $('<div id="qrReprintBar" class="alert alert-warning" style="margin:8px 0;"><i class="fa fa-print"></i> '
        + '<b>品質記錄一覽表內容已變動，需要重新列印。</b> '+qrReprintHtml(r.reprint)
        + ' <button type="button" class="btn btn-warning btn-xs" id="qrReprintOpen" style="margin-left:8px;">開啟一覽表</button></div>')
        .insertAfter($('#docTableBody').closest('.x_panel').find('.x_title').first());
    });
  }
  $(document).on('click','#qrReprintOpen',function(){ $('#btnQrOpen').trigger('click'); });

  // 「檢視某文件底下表單」狀態指示
  function renderParentIndicator(){
    $('#parentFilterBar').remove();
    if(activeParentId>0){
      $('<div id="parentFilterBar" class="alert alert-success" style="padding:5px 10px;margin-bottom:8px;">'
        + '<i class="fa fa-filter"></i> 檢視 <strong>'+activeParentNo+'</strong> 底下的表單　'
        + '<a href="#" id="clearParentFilter" style="text-decoration:underline;">回全部文件</a></div>')
        .insertBefore($('#docTableBody').closest('.table-responsive'));
    }
  }
  $(document).on('click','#clearParentFilter',function(e){ e.preventDefault(); activeParentId=0; activeParentNo=''; loadDocs(); });
  $('#docTableBody').on('click','.rel-children',function(e){
    e.preventDefault();
    // 展開母文件底下的表單＝檢視全部子表單：先清掉其他篩選（階級/部門/關鍵字/標籤），
    // 否則例如「二階」篩選會把四階子表單全部擋掉，變成點進去卻無資料
    $('#searchKw').val(''); $('#filterLevel').val(''); $('#filterDept').val('');
    activeTagId = 0; renderTagFilter();
    activeParentId = parseInt($(this).data('id'))||0;
    activeParentNo = $(this).data('no')||'';
    loadDocs();
  });
  $('#docTableBody').on('click','.rel-parent',function(e){
    e.preventDefault();
    // 跳去看母文件：同樣清掉會擋住母文件的篩選
    $('#filterLevel').val(''); $('#filterDept').val('');
    activeTagId = 0; renderTagFilter();
    activeParentId = 0; activeParentNo = '';
    $('#searchKw').val($(this).data('kw'));
    loadDocs();
  });

  // ── 作業項目區塊（工具列「顯示作業項目」按下才畫；管理員限定）──
  // 清單本來就會帶回每份文件的 tasks（AS_Document_API 的 list），不必另外再打一支 API。
  // 每個項目直接沿用 ⚙ 選單那顆「作業項目」的 class 與 data-*，點下去就是同一張設定跳窗
  // （鐵律4：不要為了長得像按鈕再寫第二套開窗邏輯）。
  const SHOW_TASK_KEY = 'asdoc_show_tasks';
  let showTasks = false;
  try { showTasks = !!window.asPerm.admin && localStorage.getItem(SHOW_TASK_KEY) === '1'; } catch(e){}
  function taskCell(d){
    if(!showTasks || !window.asPerm.admin) return '';
    const list = d.tasks || [];
    const data = `data-id="${d.id}" data-name="${esc(d.doc_name)}" data-no="${esc(d.doc_no)}"`;
    // 沒設定的也要看得見（這個開關多半就是用來找「還沒設定的有哪幾份」），點一下同樣能直接設定
    const body = list.length
      ? list.map(t=>`<a href="javascript:void(0)" class="task-chip op-task" ${data} title="${esc(t)}｜點一下設定這份文件的作業項目">${esc(t)}</a>`).join('')
      : `<a href="javascript:void(0)" class="task-chip task-none op-task" ${data} title="尚未設定，點一下開始設定"><i class="fa fa-plus"></i> 未設定</a>`;
    return `<div class="task-box"><span class="task-hd">作業項目${list.length ? ('　'+list.length+' 項') : ''}</span>${body}</div>`;
  }

  // 清單上的文件備註：接在文件名稱下方一整塊。內容是管理員存的 HTML，
  // 後端存檔時已清洗過，這裡再過一次 EGRichText.render() 當第二道防線（鐵律8）。
  function docRemarkCell(d){
    const raw = d.remark_html || '';
    if(!raw) return '';
    const html = (window.EGRichText ? EGRichText.render(raw) : '');
    if(!html) return '';
    // 最多 2 行，超過才長出「⋯更多內容」（實際有沒有超過等畫完再量，見 markClamps）
    return `<div class="doc-remark egrt-view"><div class="rmk-body">${html}</div>`
         + `<a class="rmk-more" href="javascript:void(0)">⋯更多內容</a></div>`;
  }
  $('#docTableBody').on('click','.rmk-more', function(){
    const box = $(this).closest('.doc-remark').toggleClass('rmk-open');
    $(this).text(box.hasClass('rmk-open') ? '收合' : '⋯更多內容');
  });

  /** 文件備註（富文字）轉純文字，給列印用（HTML 直接印會跑出一堆標籤） */
  function remarkText(d){
    const raw = d.remark_html || '';
    if(!raw) return '';
    return (window.EGRichText && EGRichText.toText) ? EGRichText.toText(raw).replace(/\n+/g, '　') : '';
  }

  // 清單最左欄：更新頻率 → 負責課室 → 備註（由上到下三層，使用者指定的版面）。
  // 課室與備註都先夾成 2 行，實際有沒有被截斷等 renderDocs() 畫完再量（markClamps）。
  function freqCell(d){
    const ft = asFreqText(d);
    const dp = ownerDeptNames(d);
    const nt = (d.freq_note||'').trim();
    const hint = window.asPerm.admin ? '<span class="fq-hint">雙擊設定</span>' : '';
    if(!ft && !dp && !nt) return '<span class="fq-none">未設定</span>'+hint;
    let h = '<div class="fq-cell">';
    h += ft ? `<div><span class="fq-badge ${d.freq_type==='irregular'?'fq-irregular':''}">${esc(ft)}</span></div>`
            : '<div><span class="fq-none">頻率未設定</span></div>';
    if(dp) h += `<div class="fq-depts fq-clamp" title="${esc(dp)}">${esc(dp)}</div>`;
    if(nt) h += `<div class="fq-note fq-clamp" title="${esc(nt)}">${esc(nt)}</div>`;
    return h + hint + '</div>';
  }
  /** 只有真的被夾掉才變成可點（沒被截斷卻長出「展開」＝使用者點了沒有下文）。
   *  頻率欄與文件備註都是 2 行，共用同一套量測。 */
  function markClamps(){
    $('#docTableBody .fq-clamp').each(function(){
      if(this.scrollHeight > this.clientHeight + 1) $(this).addClass('fq-on');
    });
    $('#docTableBody .doc-remark').each(function(){
      const b = this.querySelector('.rmk-body');
      if(b && b.scrollHeight > b.clientHeight + 1) $(this).addClass('rmk-can');
    });
  }
  $('#docTableBody').on('click','.fq-clamp.fq-on', function(){ $(this).toggleClass('fq-open'); });

  function renderDocs(){
    const size = parseInt($('#pageSize').val())||10;
    const total = DOCS.length;
    const pages = Math.max(1, Math.ceil(total/size));
    if(curPage > pages) curPage = pages; // 留在原頁但該頁已不存在時退到最後一頁
    if(curPage>pages) curPage=pages;
    const start = (curPage-1)*size;
    const rows = DOCS.slice(start, start+size);
    const tb = $('#docTableBody').empty();
    if(rows.length===0){ tb.append(`<tr><td colspan="${canU?12:11}" class="text-center text-muted">無資料</td></tr>`); }
    rows.forEach(d=>{
      const tags = (d.tags||[]).map(t=>`<span class="tag-chip" style="background:${esc(t.color)};">${esc(t.name)}</span>`).join(' ');
      let ops = '';
      const curVer = d.current_version_id;
      // 檔案類型（必須在 nameCell 之前宣告，nameCell 會用到）
      const fext = (d.current_file_name||'').split('.').pop().toLowerCase();
      const isOffice = ['xls','xlsx','doc','docx','ppt','pptx'].includes(fext);
      // 母文件 / 子表單欄
      let rel = '';
      if(d.parent_doc_id) rel += `<a href="#" class="rel-parent" data-kw="${esc(d.parent_doc_no)}" title="${esc(d.parent_doc_name)}"><i class="fa fa-level-up"></i> ${esc(d.parent_doc_no)}</a>`;
      if(parseInt(d.children_count)>0) rel += ` <a href="#" class="rel-children label label-success" data-id="${d.id}" data-no="${esc(d.doc_no)}" title="展開此文件底下的表單">表單 ×${d.children_count}</a>`;
      // 文件名稱點擊：有線上開檔權限且為 Office 檔 → 下載工作副本進 Excel/Word 直接打字；
      // 否則 → PDF 線上預覽（後端 download 均另驗權限）
      // 已廢止：管理員以外不給開啟／預覽／下載檔案（後端 download / open_online 同樣擋一次）
      const isOb = d.is_obsolete==1;
      const fileOk = !isOb || window.asPerm.admin;
      /* 已網頁化（這份文件已經做成系統頁面）：名稱與「檢視」一律以線上版為主（2026-10-01 使用者交辦）。
         判定來自後端 tree_web_pages（WEB_PAGES），沒權限開那一頁的人連網址都拿不到，
         此時一律退回原本的檔案行為——看得到清單卻開不了東西才是最難解釋的狀況。
         廢止文件比照既有檔案規則：管理員以外不給開正本，所以名稱不轉成線上版連結。 */
      const wp = WEB_PAGES[String(d.id)];
      const webOk = !!(wp && wp.can && wp.url && fileOk);
      // 已網頁化者不可以標「無檔」——那等於一直要求上傳一份系統根本不需要的空白表單檔
      /* 線上版（程序書電子版）為正本：名稱後標「線上」，不標「無檔」（正本在系統裡，不需要上傳檔）；
         點名稱與「檢視」都開唯讀線上版（?view=1）。要編輯的人在唯讀頁再按「進入編輯」，
         可不可以進入編輯一律由後端 adc_perms 決定（online_can_edit），前端只顯示結果。 */
      const onl = (d.online_primary==1 && curVer);
      const onlUrl = `as_doc_editor.php?version_id=${curVer}&view=1`;
      const noFileMark = onl
        ? ' <span class="label label-success" title="此文件以線上版為正本，點名稱或「檢視」開啟唯讀線上版">線上</span>'
        : (!d.current_file_name && curVer)
        ? (wp ?` <span class="label doc-webver" title="已網頁化：${esc(wp.name)}｜這份表單的正本是系統頁面，不需要上傳空白表單檔">網頁版</span>`
              : ' <span class="label label-default" title="補登資料，尚未上傳文件檔">無檔</span>')
        : '';
      let nameCell = esc(d.doc_name);
      if(onl && fileOk){
        nameCell = `<a href="${onlUrl}" target="_blank" rel="noopener" title="開啟唯讀線上版（另開新分頁）">${esc(d.doc_name)}</a>`;
      } else if(webOk){
        nameCell = `<a href="${esc(wp.url)}" target="_blank" rel="noopener" class="doc-name-web"`
                 + ` title="已網頁化：${esc(wp.name)}｜點擊開啟線上版頁面（另開新分頁）">${esc(d.doc_name)}`
                 + ` <i class="fa fa-external-link text-muted" style="font-size:10px;"></i></a>`;
      } else if(curVer && d.current_file_name && fileOk){
        if(canEO && isOffice){
          nameCell = `<a href="#" class="op-online" data-ver="${curVer}" title="下載工作副本，開啟後按「啟用編輯」即可打字/列印（不動正式版本檔）">${esc(d.doc_name)} <i class="fa fa-pencil text-muted" style="font-size:11px;"></i></a>`;
        } else {
          nameCell = `<a href="${API}?action=download&which=file&version_id=${curVer}&inline=1" target="_blank" title="線上預覽最新版（Office 檔自動轉 PDF，第一次需數秒轉檔）">${esc(d.doc_name)}</a>`;
        }
      }
      // 操作欄：固定欄位（每列同寬對齊）＋常用圖示鈕＋管理動作收進 ⚙ 下拉
      const hasFile = !!d.current_file_name;
      const slot = (html, w)=>`<span style="display:inline-block;min-width:${w}px;text-align:center;">${html||''}</span>`;
      /* 「檢視」(眼睛)：已網頁化的表單一律改看線上版（2026-10-01 使用者交辦）。
         ・該模組做過「列印空白表單」→ 直接開空白表單的列印畫面（深連結，見 asdoc_page_lib 的
           eg_asdoc_blank_print_map()；目前只有供應商評鑑表／兩種簽到表／審核表單 4 份共 7 份有）
         ・沒做過 → 退回開該模組頁面，並在提示裡講明原因（系統沒有通用的空白表單產生器，
           連到一個印不出東西的網址比不連更難解釋）
         原本上傳的那份檔案入口刻意保留在「下載」鈕與「歷史版本」跳窗（使用者拍板），這裡不再重複。 */
      let sPrev;
      if(onl && fileOk){
        sPrev = `<a class="btn btn-xs btn-default" href="${onlUrl}" target="_blank" rel="noopener" title="檢視線上版（唯讀）"><i class="fa fa-eye"></i></a>`;
      } else if(webOk && wp.blank_url){
        sPrev = `<a class="btn btn-xs btn-default" href="${esc(wp.blank_url)}" target="_blank" rel="noopener"`
              + ` title="開啟「${esc(wp.name)}」線上版的空白表單列印畫面"><i class="fa fa-eye"></i></a>`;
      } else if(webOk){
        sPrev = `<a class="btn btn-xs btn-default" href="${esc(wp.url)}" target="_blank" rel="noopener"`
              + ` title="已網頁化：${esc(wp.name)}｜此模組尚無「空白表單列印」，改為開啟線上版頁面（原檔仍可由下載鈕或歷史版本取得）"><i class="fa fa-eye"></i></a>`;
      } else if(curVer && hasFile && fileOk){
        sPrev = `<a class="btn btn-xs btn-default" href="${API}?action=download&which=file&version_id=${curVer}&inline=1" target="_blank" title="線上預覽（PDF）"><i class="fa fa-eye"></i></a>`;
      } else {
        sPrev = (curVer && hasFile) ? '<span class="text-muted" title="此文件已廢止，僅管理員可開啟檔案"><i class="fa fa-ban"></i></span>' : '';
      }
      const sDl = (curVer && hasFile && canDL && fileOk)
        ? `<a class="btn btn-xs btn-info" href="${API}?action=download&which=file&version_id=${curVer}" title="下載原檔"><i class="fa fa-download"></i></a>` : '';
      // 表單=「紀錄」（填寫後的表單）；其他文件=「附件」（無編號、僅留存的相關檔案）
      const rc = parseInt(d.record_count)||0;
      const recLabel = d.doc_type==='表單' ? '紀錄' : '附件';
      const recTitle = d.doc_type==='表單' ? '填寫後的表單紀錄（紙本上傳/電子化結果）' : '無編號的留存檔案（僅保存，掛在此文件底下）';
      const sRec = `<button class="btn btn-xs ${rc>0||d.linked_module?'btn-warning':'btn-default'} op-record" data-id="${d.id}" data-name="${esc(d.doc_name)}" title="${recTitle}">${recLabel}${rc>0?'×'+rc:''}</button>`;
      const sHist = `<button class="btn btn-xs btn-default op-hist" data-id="${d.id}" data-name="${esc(d.doc_name)}" title="歷史版本"><i class="fa fa-history"></i></button>`;
      const sVer = canU ? `<button class="btn btn-xs btn-warning op-ver" data-id="${d.id}" data-name="${esc(d.doc_name)}" title="上傳新版本（附制修申請單）">改版</button>` : '';
      // 反查此文件是否被「審核表單」模板綁定（2026-08-14 使用者明確要求串接）：有綁定才出現，開新分頁進
      // review_form.php 的試填預覽並列印（不建立任何表單資料，日期用今天、年度/簽章皆空白，僅供檢視版面樣式）。
      const sRvf = d.rvf_tpl_id
        ? `<a class="btn btn-xs btn-default" href="review_form.php?preview=1&tpl_id=${d.rvf_tpl_id}" target="_blank" title="檢視「${esc(d.rvf_tpl_name)}」審核表單樣式（試填預覽，可直接列印）"><i class="fa fa-file-text-o"></i></a>` : '';
      let mgmt = '';
      if(canU) mgmt += `<li><a href="javascript:void(0)" class="op-edit" data-id="${d.id}"><i class="fa fa-pencil-square-o"></i> 編輯資料 / 修正版本資訊</a></li>`;
      if(canS) mgmt += `<li><a href="javascript:void(0)" class="op-perm" data-id="${d.id}" data-name="${esc(d.doc_name)}"><i class="fa fa-lock"></i> 文件開啟權限</a></li>`;
      // 文件備註（管理員）：存好後直接顯示在清單的文件名稱下方
      // 更新頻率／負責課室（管理員限定，與編輯資料分開；清單該欄雙擊也是同一張跳窗）
      if(window.asPerm.admin) mgmt += `<li><a href="javascript:void(0)" class="op-freq" data-id="${d.id}"><i class="fa fa-clock-o"></i> 更新頻率 / 負責課室${(d.freq_type||(d.owner_depts||[]).length)?'（已設定）':''}</a></li>`;
      if(window.asPerm.admin) mgmt += `<li><a href="javascript:void(0)" class="op-remark" data-id="${d.id}" data-name="${esc(d.doc_name)}" data-no="${esc(d.doc_no)}"><i class="fa fa-sticky-note-o"></i> 文件備註${(d.remark_html||'')?'（已填）':''}</a></li>`;
      // 作業項目（管理員）：這份文件實務上在做哪幾件事，供內部稽核的 AS 條文題庫逐條挑選
      if(window.asPerm.admin) mgmt += `<li><a href="javascript:void(0)" class="op-task" data-id="${d.id}" data-name="${esc(d.doc_name)}" data-no="${esc(d.doc_no)}"><i class="fa fa-tasks"></i> 作業項目${(d.tasks||[]).length?('（已設 '+d.tasks.length+'）'):''}</a></li>`;
      if(canD){
        if(mgmt) mgmt += '<li class="divider"></li>';
        mgmt += d.is_deleted==1
          ? `<li><a href="javascript:void(0)" class="op-restore" data-id="${d.id}"><i class="fa fa-undo"></i> 還原文件</a></li>`
          : `<li><a href="javascript:void(0)" class="op-del" data-id="${d.id}" style="color:#d9534f;"><i class="fa fa-trash"></i> 刪除文件</a></li>`;
      }
      if(window.asPerm.admin){
        if(mgmt) mgmt += '<li class="divider"></li>';
        mgmt += isOb
          ? `<li><a href="javascript:void(0)" class="op-unobsolete" data-id="${d.id}" data-name="${esc(d.doc_name)}"><i class="fa fa-undo"></i> 取消廢止</a></li>`
          : `<li><a href="javascript:void(0)" class="op-obsolete" data-id="${d.id}" data-name="${esc(d.doc_name)}" data-kids="${parseInt(d.children_count)||0}" style="color:#DD5138;"><i class="fa fa-ban"></i> 廢止文件</a></li>`;
      }
      if(window.asPerm.super_delete) mgmt += `<li><a href="javascript:void(0)" class="op-del-permanent" data-id="${d.id}" data-name="${esc(d.doc_name)}" style="color:#a94442;"><i class="fa fa-trash-o"></i> 永久刪除（含改版紀錄，不可復原）</a></li>`;
      const sGear = mgmt
        ? `<div class="btn-group"><button class="btn btn-xs btn-default dropdown-toggle" data-toggle="dropdown" title="管理（編輯/權限/刪除）"><i class="fa fa-cog"></i> <span class="caret"></span></button><ul class="dropdown-menu dropdown-menu-right">${mgmt}</ul></div>` : '';
      // 使用者指定：按鈕改成可折成兩列（省寬度給文件編號/部門/修訂日期），
      // 並把原本獨立「網頁」欄的按鈕一起收進操作欄。
      const sWeb = docWebBtn(d);
      ops = `<div class="op-wrap">${sPrev}${sDl}${sRvf}${sHist}${sVer}${sRec}${sWeb}${sGear}</div>`;
      const delMark = (d.is_deleted==1 ? ' <span class="label label-default">已刪除</span>' : '')
        + (isOb ? ` <span class="label ob-tag" title="廢止日期 ${esc(dispDate(d.obsolete_date||''))}${d.obsolete_reason?'｜'+esc(d.obsolete_reason):''}">已廢止 ${esc(dispDate(d.obsolete_date||''))}</span>` : '');
      tb.append(`<tr class="${isOb?'doc-obsolete':''}" data-doc-id="${d.id}">
        ${canU?`<td><input type="checkbox" class="doc-chk" value="${d.id}"></td>`:''}
        <td class="fq-col${window.asPerm.admin?' fq-editable':''}"${window.asPerm.admin?' title="雙擊設定更新頻率 / 負責課室"':''}>${freqCell(d)}</td>
        <td class="col-nw">${esc(d.doc_no)}${delMark}</td>
        <td class="col-name">${nameCell}${noFileMark}${d.doc_name_en?`<div class="doc-name-en" style="font-size:12px;color:#8a7a68;line-height:1.3;">${esc(d.doc_name_en)}</div>`:''}${docRemarkCell(d)}</td>
        <td class="col-nw">${esc(d.doc_type)||'-'}</td>
        <td class="col-nw">${esc(d.doc_level)||'-'}</td>
        <td class="col-nw">${esc(d.dept_name)||'<span class="text-muted">跨部門</span>'}</td>
        <td class="col-nw">${rel||'-'}</td>
        <td class="col-nw"><span class="label label-info">${esc(d.current_version)||'-'}</span></td>
        <td class="col-nw">${dispDate(d.revised_date)||'-'}</td>
        <td>${tags || (showTasks ? '' : '-')}${taskCell(d)}</td>
        <td>${ops}</td>
      </tr>`);
      // 搜尋命中此文件的附件/紀錄 → 直接掛在文件列下方顯示（免點開跳窗）
      (d.matched_records||[]).forEach(mr=>{
        let mop = `<a class="btn btn-xs btn-default" href="${API}?action=form_record_download&id=${mr.id}&inline=1" target="_blank">預覽</a> `;
        if(canDL) mop += `<a class="btn btn-xs btn-info" href="${API}?action=form_record_download&id=${mr.id}">下載</a>`;
        const mnote = esc(mr.note||'').replace(/#([^\s#<]+)/g,'<span class="label label-primary" style="font-weight:normal;font-size:10px;">#$1</span>');
        tb.append(`<tr style="background:#fffbe6;">
          ${canU?'<td></td>':''}
          <td class="fq-col"></td>
          <td></td>
          <td colspan="8" style="padding-left:30px;">
            <i class="fa fa-paperclip text-warning"></i> <strong>${esc(mr.title)}</strong>
            <span class="text-muted" style="font-size:11px;">${esc(mr.record_date)||''}</span>
            ${mnote?'<span style="font-size:11px;margin-left:6px;">'+mnote+'</span>':''}
            <span class="text-muted" style="font-size:11px;margin-left:6px;">（${esc(d.doc_type)==='表單'?'紀錄':'附件'}命中搜尋）</span>
          </td>
          <td class="text-nowrap">${mop}</td>
        </tr>`);
      });
    });
    $('#totalInfo').text(`共 ${total} 筆`);
    markClamps();      // 一定要等列都畫進 DOM 才量得到 scrollHeight
    // 分頁列
    const pg = $('#pager').empty();
    function pi(label,page,dis,act){ return `<li class="${dis?'disabled':''} ${act?'active':''}"><a href="#" data-page="${page}">${label}</a></li>`; }
    pg.append(pi('«', curPage-1, curPage===1, false));
    for(let i=1;i<=pages;i++){ if(i===1||i===pages||Math.abs(i-curPage)<=2){ pg.append(pi(i,i,false,i===curPage)); } else if(Math.abs(i-curPage)===3){ pg.append('<li class="disabled"><a>…</a></li>'); } }
    pg.append(pi('»', curPage+1, curPage===pages, false));
  }

  $('#pager').on('click','a',function(e){ e.preventDefault(); const p=parseInt($(this).data('page')); if(!isNaN(p)&&p>=1){ curPage=p; renderDocs(); }});
  $('#pageSize').on('change', renderDocs);
  // 即時搜尋（350ms 防抖動）；Enter＝立即搜尋
  let kwTimer = null;
  $('#searchKw').on('input', function(){
    clearTimeout(kwTimer);
    kwTimer = setTimeout(loadDocs, 350);
  });
  $('#searchKw').on('keyup', function(e){ if(e.key==='Enter'){ clearTimeout(kwTimer); loadDocs(); } });

  // ── 附件 #標籤 總覽 ──
  $('#btnHashtags').on('click', function(){
    $.getJSON(API+'?action=hashtag_list', r=>{
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      const box=$('#hashtagCloud').empty();
      if(!(r.data||[]).length){ box.html('<span class="text-muted">尚無 #標籤——在附件/紀錄的備註中打「#文字」即可建立</span>'); }
      (r.data||[]).forEach(t=>{
        box.append(`<a href="javascript:void(0)" class="hashtag-go label label-primary" data-tag="${esc(t.tag)}" style="font-size:${Math.min(15, 11+t.cnt)}px;font-weight:normal;margin:0 6px 4px 0;display:inline-block;">${esc(t.tag)} <span style="opacity:.7;">×${t.cnt}</span></a>`);
      });
      $('#hashtagModal').modal('show');
    });
  });
  $('#hashtagCloud').on('click','.hashtag-go', function(){
    $('#hashtagModal').modal('hide');
    $('#filterLevel').val(''); $('#filterDept').val('');
    activeTagId=0; activeParentId=0; activeParentNo=''; renderTagFilter();
    $('#searchKw').val($(this).data('tag'));
    loadDocs();
  });
  $('#filterLevel,#filterDept,#incDeleted,#filterOwnerDept,#sortBy').on('change', loadDocs);

  // 「篩選更新頻率」開關：按下才出現負責課室篩選／頻率排序／列印。
  // 收起來時一定要把這兩個條件歸零並重載——留著就變成「看不到的篩選還在生效」，
  // 使用者只會看到筆數莫名其妙變少卻找不到原因。
  $('#btnFreqFilterToggle').on('click', function(){
    const open = $('#freqFilterRow').is(':visible');
    if(open){
      const wasFiltering = ($('#filterOwnerDept').val()||'') !== '' || ($('#sortBy').val()||'') !== '';
      $('#freqFilterRow').hide();
      $(this).removeClass('btn-warning').addClass('btn-default').attr('aria-expanded','false');
      $('#freqFilterHint').text('');
      if(wasFiltering){ $('#filterOwnerDept').val(''); $('#sortBy').val(''); loadDocs(); }
    } else {
      $('#freqFilterRow').show();
      $(this).removeClass('btn-default').addClass('btn-warning').attr('aria-expanded','true');
      $('#freqFilterHint').text('（收起這一列時，負責課室篩選與頻率排序會一併解除）');
    }
  });
  // 「顯示作業項目」開關（管理員限定）：只是換一種顯示方式，不重新向後端要資料
  // （tasks 清單載入時就帶回來了），所以按下去只要重畫目前這一頁。選擇記在瀏覽器，
  // 下次進來維持上次的狀態。
  function syncShowTaskBtn(){
    $('#btnShowTasks').toggleClass('btn-warning', showTasks).toggleClass('btn-default', !showTasks)
      .attr('aria-pressed', showTasks ? 'true' : 'false');
  }
  $('#btnShowTasks').on('click', function(){
    showTasks = !showTasks;
    try { localStorage.setItem(SHOW_TASK_KEY, showTasks ? '1' : '0'); } catch(e){}
    syncShowTaskBtn();
    renderDocs();
  });
  syncShowTaskBtn();

  $('#btnClearFilter').on('click', ()=>{ $('#searchKw').val(''); $('#filterLevel').val(''); $('#filterDept').val('');
    $('#filterOwnerDept').val(''); $('#sortBy').val('');
    activeTagId=0; activeParentId=0; activeParentNo=''; renderTagFilter(); loadDocs(); });

  // ══ 列印「更新頻率 / 負責課室清單」════════════════════════════════════════
  // 印的是**目前篩選出來的全部文件**（DOCS 就是後端回來的完整結果，不是只有這一頁），
  // 版面依 ai-rules/16：大標題＝本公司全名（動態取，禁寫死）、頁碼左下 counter(pages)、製表走 eg_stamp。
  function freqFilterDesc(){
    const p = [];
    const kw = $('#searchKw').val().trim();
    const od = $('#filterOwnerDept option:selected').text();
    if(kw) p.push('關鍵字：'+kw);
    if($('#filterLevel').val()) p.push('階級：'+$('#filterLevel option:selected').text());
    if($('#filterDept').val())  p.push('所屬部門：'+$('#filterDept option:selected').text());
    if($('#filterOwnerDept').val()) p.push('負責課室：'+od.replace(' ★','')+'（含其下課室）');
    if(activeTagId) p.push('標籤：'+(((META.tags||[]).find(t=>t.id==activeTagId)||{}).name||''));
    if(activeParentId) p.push('母文件：'+activeParentNo);
    if($('#sortBy').val()) p.push($('#sortBy option:selected').text());
    if($('#incDeleted').is(':checked')) p.push('含已刪除');
    return p.length ? p.join('　｜　') : '（未設篩選條件＝全部文件）';
  }
  $('#btnPrintFreq').on('click', function(){
    // 使用者指定：已廢止的文件不印在這張清單上（畫面清單仍照常顯示，只有列印排除）
    const PRINT_DOCS = DOCS.filter(d => d.is_obsolete != 1);
    if(!PRINT_DOCS.length){
      alert(DOCS.length ? '符合篩選條件的文件全部都是已廢止的，本清單不列印已廢止文件' : '目前沒有符合篩選條件的文件可列印');
      return;
    }
    const rows = PRINT_DOCS.map((d,i)=>{
      const dp = ownerDeptNames(d);
      const wp = WEB_PAGES[String(d.id)];
      return `<tr>
        <td>${i+1}</td>
        <td>${esc(asFreqText(d))||'－'}</td>
        <td class="tl">${esc(dp)||'－'}</td>
        <td>${esc(d.doc_no)||''}</td>
        <td class="tl">${esc(d.doc_name)||''}</td>
        <td>${esc(d.current_version)||'－'}</td>
        <td>${wp ? '●' : ''}</td>
        <td class="tl">${esc((d.freq_note||'').trim())}</td>
        <td class="tl">${esc(remarkText(d))}</td>
      </tr>`;
    }).join('');
    // 使用者指定：列印日期印在標題下方；不要製表欄與簽章
    const today = (typeof egFmtDate==='function') ? egFmtDate(new Date().toISOString().slice(0,10)) : '';
    const body = `<div class="p-comp">${esc(META.company_name||'')}</div>
      <div class="p-title">文件更新頻率與負責課室清單</div>
      <div class="p-cond"><span>篩選條件：${esc(freqFilterDesc())}　｜　不含已廢止　｜　共 ${PRINT_DOCS.length} 筆</span><span>列印日期：${esc(today)}</span></div>
      <table class="p-tb">
      <colgroup><col style="width:4%"><col style="width:8%"><col style="width:14%"><col style="width:11%"><col style="width:18%"><col style="width:5%"><col style="width:5%"><col style="width:17%"><col style="width:18%"></colgroup>
      <thead><tr><th>項次</th><th>更新頻率</th><th>負責課室</th><th>文件編號</th><th>文件名稱</th><th>版次</th><th>網頁</th><th>頻率備註</th><th>文件備註</th></tr></thead>
      <tbody>${rows}</tbody></table>`;
    // 橫式：欄位多（9 欄），直式塞不下會擠成一團（使用者指定改橫向）
    const css = 'body{font-family:"Microsoft JhengHei",sans-serif;margin:0 auto;width:273mm;max-width:100%;color:#222;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
      + '.p-comp{font-size:20px;font-weight:bold;text-align:center;margin-bottom:2px;}'
      + '.p-title{font-size:16px;font-weight:bold;text-align:center;letter-spacing:4px;margin-bottom:4px;}'
      + '.p-cond{font-size:11px;color:#555;margin:0 0 6px 2px;display:flex;justify-content:space-between;}'
      + 'table.p-tb{width:100%;table-layout:fixed;border-collapse:collapse;font-size:11px;}'
      + 'table.p-tb thead{display:table-header-group;}'
      + 'table.p-tb th,table.p-tb td{border:1px solid #666;padding:3px 5px;text-align:center;overflow-wrap:anywhere;word-break:break-all;vertical-align:top;}'
      + 'table.p-tb thead th{background:#f3ead6;}'
      + 'table.p-tb td.tl{text-align:left;}'
      + 'table.p-tb tr{break-inside:avoid;}'
      + '@page{size:A4 landscape;margin:10mm 10mm 16mm;}';
    EGPrintLog.record({source:'as_doc', doc_kind:'form',
      doc_name:'文件更新頻率與負責課室清單（'+PRINT_DOCS.length+' 筆）', note:('不含已廢止｜'+freqFilterDesc()).substring(0,255)});
    const w = window.open('', '_blank');
    // 標題留空：瀏覽器列印頁首會印出網頁標題＋日期，本站列印一律不要頁首
    w.document.write('<html><head><meta charset="utf-8"><title></title><style>'+css+'</style></head><body>'+body
      +'<scr'+'ipt>window.onload=function(){'
      +'var onePageA4=(297-30)*96/25.4;'
      +'if(document.body.scrollHeight>onePageA4*0.92){'
      +'var st=document.createElement(\'style\');'
      +'st.textContent="@page{ @bottom-left{ content:\'第 \' counter(page) \' 頁／共 \' counter(pages) \' 頁\'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; } }";'
      +'document.head.appendChild(st);}'
      +'setTimeout(function(){window.print();},200);};</scr'+'ipt></body></html>');
    w.document.close();
  });

  // 母文件下拉（excludeId=編輯中的自己不可選）
  function fillParentSelect(excludeId, selected){
    const opts = ['<option value="">— 無 —</option>'].concat(
      (META.parents||[]).filter(p=>p.id!=excludeId).map(p=>`<option value="${p.id}" ${selected==p.id?'selected':''}>${esc(p.doc_no)}｜${esc(p.doc_name)}</option>`));
    $('#doc_parent_id').html(opts.join(''));
  }
  $('#tagFilterBar').on('click','.tag-filter', function(){ activeTagId=parseInt($(this).data('id'))||0; renderTagFilter(); loadDocs(); });
  // 雙擊清空搜尋欄
  $('#searchKw').on('dblclick', function(){ $(this).val(''); loadDocs(); });

  // 文件類別 → 自動設定階級並鎖定（一階手冊/二階程序書/三階標準書·指導書/四階表單）；
  // 未選類別時階級開放手動選（歷史資料相容）。disabled 欄位送出時由 JS 手動補值。
  const TYPE_LEVEL_MAP = {'手冊':'一階','程序':'二階','標準書':'三階','表單':'四階'};
  function syncLevelFromType($type, $level){
    const lv = TYPE_LEVEL_MAP[$type.val()];
    if(lv){ $level.val(lv).prop('disabled', true).attr('title','階級由文件類別自動決定'); }
    else { $level.prop('disabled', false).attr('title',''); }
  }
  $('#doc_type').on('change', function(){
    syncLevelFromType($('#doc_type'), $('#doc_level'));
    syncParentByType($('#doc_type'), $('#doc_parent_id'), $('#doc_department_id'));
    // 表單首建可無版本號（改版才給號）；其他類別維持必填
    if($('#doc_id').val()==='') $('#doc_version').prop('required', $(this).val()!=='表單');
    // 新增模式且編號空白時，類別選定（＝階級確定）就自動帶編號
    if($('#doc_id').val()==='' && $('#doc_no').val().trim()===''){
      const hasParent = $('#doc_parent_id').val()!=='';
      if(hasParent || ($('#doc_level').val()!=='' && $('#doc_department_id').val()!=='')) suggestDocNo(true);
    }
  });

  // 自動編號：有母文件→{母編號}-{次號}；無→{階}-{部門代碼}-{次號}（可再手動修改）
  // 一部門多組代碼（如 資材課 PD廠內/PH委外）→ 顯示代碼選擇器
  function suggestDocNo(fill){
    const p = { level: $('#doc_level').val(), department_id: $('#doc_department_id').val(), parent_doc_id: $('#doc_parent_id').val() };
    const selCode = $('#doc_code_sel').is(':visible') ? $('#doc_code_sel').val() : '';
    if(selCode) p.code = selCode;
    $.getJSON(API+'?action=suggest_doc_no', p, r=>{
      if(r.status==='success'){
        if(!selCode) $('#doc_code_sel').hide().empty();
        if(fill) $('#doc_no').val(r.doc_no);
      } else if(r.status==='choose'){
        const sel=$('#doc_code_sel').empty().show();
        (r.options||[]).forEach(o=>sel.append(`<option value="${esc(o.code)}" data-no="${esc(o.doc_no)}">${esc(o.code)}${o.label?'（'+esc(o.label)+'）':''} → ${esc(o.doc_no)}</option>`));
        if(fill) $('#doc_no').val(sel.find('option:first').data('no')||'');
      } else if(fill) alert(r.message||'無法產生編號');
    });
  }
  $('#btnAutoNo').on('click', ()=>suggestDocNo(true));
  $('#doc_code_sel').on('change', function(){ $('#doc_no').val($(this).find('option:selected').data('no')||''); });

  // ══ 制修訂頁次/摘要 常用文字（存 DB） ══
  // 檔案的「修改日期」→ yyyy-MM-dd（附件選檔自動帶入日期欄用）
  function fileDate(f){
    if(!f || !f.lastModified) return '';
    const d = new Date(f.lastModified), p = n=>String(n).padStart(2,'0');
    return d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate());
  }

  function renderPhraseBars(){
    // 同步填 datalist（頁次/摘要欄位的原生下拉建議）
    $('#dlPages').html((META.phrases||[]).filter(p=>p.field==='pages').map(p=>`<option value="${esc(p.phrase)}">`).join(''));
    $('#dlSummary').html((META.phrases||[]).filter(p=>p.field==='summary').map(p=>`<option value="${esc(p.phrase)}">`).join(''));
    $('.phrase-bar').each(function(){
      const f=$(this).data('field'), t=$(this).data('t');
      const list=(META.phrases||[]).filter(p=>p.field===f);
      let html = list.map(p=>
        `<span class="label label-default phrase-chip" data-t="${t}" data-text="${esc(p.phrase)}" title="點選帶入欄位" style="cursor:pointer;margin:0 4px 2px 0;display:inline-block;font-weight:normal;font-size:11px;line-height:16px;">${esc(p.phrase.length>24?p.phrase.substring(0,24)+'…':p.phrase)}${canU?` <a href="javascript:void(0)" class="phrase-del" data-id="${p.id}" title="刪除此常用文字" style="color:#fff;opacity:.7;">×</a>`:''}</span>`
      ).join('');
      if(canU) html += `<a href="javascript:void(0)" class="phrase-add" data-field="${f}" data-t="${t}" style="font-size:11px;white-space:nowrap;" title="把目前欄位的內容存成常用文字"><i class="fa fa-plus-circle"></i> 存常用</a>`;
      $(this).html(html);
    });
  }
  $(document).on('click','.phrase-chip', function(e){
    if($(e.target).hasClass('phrase-del')) return;
    $($(this).data('t')).val($(this).data('text')).trigger('change');
  });
  $(document).on('click','.phrase-del', function(e){
    e.stopPropagation();
    if(!confirm('刪除此常用文字？')) return;
    $.post(API+'?action=phrase_delete',{id:$(this).data('id')}, r=>{
      if(r.status==='success'){ loadMeta(renderPhraseBars); } else alert(r.message);
    },'json');
  });
  $(document).on('click','.phrase-add', function(){
    const v=$($(this).data('t')).val().trim();
    if(!v){ alert('欄位目前是空的，先輸入內容再按「存常用」'); return; }
    $.post(API+'?action=phrase_add',{field:$(this).data('field'), phrase:v}, r=>{
      if(r.status==='success'){ showToast('已存為常用文字'); loadMeta(renderPhraseBars); } else alert(r.message);
    },'json');
  });

  // 類別=手冊/程序書 → 頂層文件，母文件清空並鎖定
  function syncParentByType($type, $parent, $dept){
    if(['手冊','程序'].includes($type.val())){
      $parent.val('').prop('disabled', true).attr('title','手冊/程序書為頂層文件，無母文件');
    } else {
      $parent.prop('disabled', false).attr('title','');
    }
    syncDeptFromParent($parent, $dept); // 母文件被清掉時同步解鎖部門
  }

  // 選母文件 → 自動帶入母文件的所屬部門並鎖定（未選母文件時開放）
  function syncDeptFromParent($parent, $dept){
    const p = (META.parents||[]).find(x=>x.id==$parent.val());
    if(p && p.department_id){ $dept.val(p.department_id).prop('disabled', true).attr('title','部門由母文件自動決定'); }
    else { $dept.prop('disabled', false).attr('title',''); }
  }
  $('#doc_parent_id').on('change', function(){
    syncDeptFromParent($('#doc_parent_id'), $('#doc_department_id'));
  });
  // 部門下拉重建：deptIds=null 顯示全部；給陣列＝只顯示這些部門（保留第一個「跨部門」選項與目前選取值）
  function setDeptOptions($dept, deptIds){
    const first = $dept.find('option:first').prop('outerHTML') || '<option value="">跨部門</option>';
    const cur = $dept.val();
    const list = (META.departments||[]).filter(d=>!deptIds || deptIds.includes(parseInt(d.id)));
    $dept.html(first + list.map(d=>`<option value="${d.id}">${esc(d.name)}</option>`).join(''));
    if(cur && $dept.find('option[value="'+cur+'"]').length) $dept.val(cur);
  }
  // 編號含部門代碼 → 自動判定部門：代碼對應「唯一」部門＝帶入並反灰；
  // 對應「多個」部門（如 SM＝業務部/倉管組）＝下拉「只列出這幾個部門」二選一，帶入預設（排最前者）。
  function syncDeptFromDocNo(noVal, $dept, $parent){
    const m = String(noVal||'').trim().match(/^([1-4])-([A-Za-z]+)-/);
    const matches = m ? (META.dept_codes||[]).filter(c=>c.code.toUpperCase()===m[2].toUpperCase()) : [];
    if(matches.length === 1){
      setDeptOptions($dept, null);
      $dept.val(matches[0].department_id).prop('disabled', true).attr('title','部門由文件編號的部門代碼自動決定');
      return true;
    }
    if(matches.length > 1){
      const ids = matches.map(c=>parseInt(c.department_id));
      setDeptOptions($dept, ids); // 只列出此代碼對應的部門
      const curOk = ids.includes(parseInt($dept.val()));
      if(!curOk) $dept.val(matches[0].department_id); // 預設＝部門代碼設定中排最前者
      $dept.prop('disabled', false).attr('title','代碼 '+m[2].toUpperCase()+' 對應多個部門，下拉僅列出這些選項，請確認');
      return true;
    }
    setDeptOptions($dept, null); // 無代碼 → 恢復完整部門清單
    if(!$parent || $parent.val()===''){ $dept.prop('disabled', false).attr('title',''); }
    return false;
  }
  // 手動輸入文件編號 → 依「階數-部門代碼」自動判定階級與所屬部門（如 2-TD-01-01 → 二階/技術部）並反灰
  $('#doc_no').on('blur', function(){
    const m = $(this).val().trim().match(/^([1-4])-([A-Za-z]+)-/);
    if(m){
      const levelMap = {'1':'一階','2':'二階','3':'三階','4':'四階'};
      // 階級只在空白時帶入（表單編號首碼=母文件階級，表單本身應為四階，不硬蓋）
      if($('#doc_level').val()==='' && !$('#doc_level').prop('disabled')) $('#doc_level').val(levelMap[m[1]]||'');
    }
    syncDeptFromDocNo($(this).val(), $('#doc_department_id'), $('#doc_parent_id'));
  });
  // 新增模式下，選擇變動且編號仍空白時自動帶入
  $('#doc_level,#doc_department_id,#doc_parent_id').on('change', function(){
    if($('#doc_id').val()==='' && $('#doc_no').val().trim()===''){
      const hasParent = $('#doc_parent_id').val()!=='';
      if(hasParent || ($('#doc_level').val()!=='' && $('#doc_department_id').val()!=='')) suggestDocNo(true);
    }
  });

  // 標籤選擇器（新增/編輯文件用）
  function renderDocTagPicker(selected){
    selected = selected||[];
    const box = $('#docTagPicker').empty();
    if(META.tags.length===0){ box.append('<span class="text-muted">尚無標籤，請先於「標籤/分類管理」建立</span>'); }
    META.tags.forEach(t=>{
      const on = selected.includes(String(t.id))||selected.includes(t.id);
      box.append(`<span class="tag-chip tag-filter ${on?'active':''}" data-id="${t.id}" style="background:${esc(t.color)};">${esc(t.name)}</span>`);
    });
    syncDocTagIds();
  }
  $('#docTagPicker').on('click','.tag-filter', function(){ $(this).toggleClass('active'); syncDocTagIds(); });
  function syncDocTagIds(){ const ids=[]; $('#docTagPicker .tag-filter.active').each(function(){ ids.push($(this).data('id')); }); $('#doc_tag_ids').val(ids.join(',')); }

  // ══ 更新頻率 / 負責課室 ═════════════════════════════════════════════════
  // 單位文字與後端 asFreqUnits() 是同一組定義；改動時兩邊要一起改。
  const FREQ_UNIT = {day:'天', week:'週', month:'月', quarter:'季', year:'年'};
  /** 這個頻率可不可以指定月份？一年要指定幾個月、彼此間隔幾個月。
   *  ★後端 asFreqMonthPlan() 是同一套規則（鐵律8），改這裡要一起改。
   *  回傳 null＝沒有固定月份可談（每天／每週／每 1 個月都是每個週期都要做）。
   *  exact=false＝週期不是整年的因數（如每 5 個月），指定的只是「起算月份」。 */
  function fqMonthPlan(t, n){
    n = parseInt(n)||1; if(n<1) n=1;
    let m;
    if(t==='year')          return {slots:1, interval:12*n, exact:true};
    else if(t==='quarter')  m = n*3;
    else if(t==='month')    m = n;
    else                    return null;
    if(m<=1)  return null;
    if(m>=12) return {slots:1, interval:m, exact:(m%12===0)};
    if(12%m===0) return {slots:12/m, interval:m, exact:true};
    return {slots:1, interval:m, exact:false};
  }
  /** 指定月份解析：只收 1~12、去重、由小到大（空＝不指定） */
  function fqMonthsOf(d){
    const seen={}, out=[];
    String(d.freq_months||'').split(',').forEach(v=>{ const i=parseInt(v); if(i>=1&&i<=12&&!seen[i]){seen[i]=1;out.push(i);} });
    return out.sort((a,b)=>a-b);
  }
  /** 頻率顯示文字：不定時／每天／每 3 月（n=1 時省略數字，「每1月」讀起來很怪）
   *  有指定月份時附在後面：每 6 月（1、7 月）；週期不整年的只標起算月份 */
  function asFreqText(d){
    const t = d.freq_type||'';
    if(t==='') return '';
    if(t==='irregular') return '不定時';
    const u = FREQ_UNIT[t]; if(!u) return '';
    const n = parseInt(d.freq_n)||0;
    let s = n>1 ? ('每 '+n+' '+u) : ('每'+u);
    const ms = fqMonthsOf(d);
    if(ms.length){
      const plan = fqMonthPlan(t, n||1);
      s += (plan && !plan.exact) ? '（起算 '+ms[0]+' 月）' : '（'+ms.join('、')+' 月）';
    }
    return s;
  }
  function ownerDeptNames(d){ return (d.owner_depts||[]).map(x=>x.name).join('、'); }

  // ── 設定跳窗（管理員限定，與「編輯文件」完全分開）─────────────────────────
  //   入口三個：清單該欄雙擊／⚙ 選單／工具列「批次設定頻率·課室」，全部走同一張跳窗。
  //   使用者明確要求：**就是直接填寫、直接點選**，不要「設定為／清除／不變」
  //   「取代／加入／移除」那些處理方式選單；存檔＝把畫面上這一份原樣寫進去。
  let FQ_IDS = [];        // 這次要設定哪幾份文件（單筆＝1 個，批次＝勾選的那些）

  // 備註快速字句（點一下帶入）。之後要加就往這個陣列加，不必動 UI。
  const FQ_PHRASES = ['有需要時'];

  // 負責課室選取器：下方是全部部門，上方另外列「已選」方便確認（使用者指定要分開）
  function renderFqDeptPicker(selected){
    selected = (selected||[]).map(v=>String(v));
    const box = $('#fqDeptPicker').empty();
    const list = META.departments||[];
    if(!list.length){ box.append('<span class="text-muted">尚無部門資料</span>'); return; }
    list.forEach(dp=>{
      const on = selected.includes(String(dp.id));
      box.append(`<span class="tag-chip tag-filter ${on?'active':''}" data-id="${dp.id}" style="background:#C67B2E;">${esc(dp.name)}</span>`);
    });
    syncFqDeptIds();
  }
  /** 已選區：跟著下方選單同步；點已選的 chip 也可以取消（右上角有 ×） */
  function renderFqDeptSel(){
    const box = $('#fqDeptSel').empty();
    const on = $('#fqDeptPicker .tag-filter.active');
    if(!on.length){ box.append('<span class="text-muted" style="font-size:12px;">尚未選擇負責課室（存檔＝這份文件沒有負責課室）</span>'); return; }
    box.append(`<span class="text-muted" style="font-size:11px;margin-right:4px;">已選 ${on.length} 個：</span>`);
    on.each(function(){
      box.append(`<span class="tag-chip fq-sel-chip" data-id="${$(this).data('id')}" style="background:#8A5A2B;cursor:pointer;" title="點一下取消選取">${esc($(this).text())} ×</span>`);
    });
  }
  $('#fqDeptPicker').on('click','.tag-filter', function(){ $(this).toggleClass('active'); syncFqDeptIds(); });
  $('#fqDeptSel').on('click','.fq-sel-chip', function(){
    $('#fqDeptPicker .tag-filter[data-id="'+$(this).data('id')+'"]').removeClass('active');
    syncFqDeptIds();
  });
  function syncFqDeptIds(){
    const ids=[]; $('#fqDeptPicker .tag-filter.active').each(function(){ ids.push($(this).data('id')); });
    $('#fqDeptIds').val(ids.join(','));
    renderFqDeptSel();
  }

  // ── 指定月份選取器 ───────────────────────────────────────────────────────
  //   使用者交辦：點一個月份就自動補齊其餘（每 3 個月＝4 個、每 6 個月＝2 個），
  //   點已經選起來的月份＝取消指定。間隔由頻率決定，不給手動排出「1 月、2 月」這種
  //   間隔不對的組合（後端 asFreqValidate() 也會再擋一次）。
  let FQ_MONTHS = [];    // 目前選取的月份（1~12，由小到大；空＝不指定）

  function fqPlanNow(){
    const t = $('#fqType').val()||'';
    let n = parseInt(($('#fqN').val()||'').trim()); if(isNaN(n)||n<1) n=1;
    return fqMonthPlan(t, n);
  }
  /** 這組月份合不合目前的頻率（頻率改掉後用來判斷舊的選取還能不能留） */
  function fqMonthsFit(ms, plan){
    if(!plan || !ms.length || ms.length!==plan.slots) return false;
    if(plan.slots===1) return true;
    for(let i=1;i<ms.length;i++) if(ms[i]-ms[i-1]!==plan.interval) return false;
    return (12-ms[ms.length-1]+ms[0])===plan.interval;
  }
  function renderFqMonths(plan){
    const box = $('#fqMonthBox').empty();
    let chips = '';
    for(let m=1;m<=12;m++){
      const on = FQ_MONTHS.includes(m);
      chips += `<span class="tag-chip tag-filter fq-mon${on?' active':''}" data-m="${m}" style="background:#C67B2E;">${m} 月</span>`;
    }
    box.append('<div>'+chips+'</div>');
    const sel = FQ_MONTHS.length
      ? '已指定：<b>'+FQ_MONTHS.join('、')+' 月</b>　<a href="javascript:void(0)" class="fq-mon-clear">清除（改為不指定）</a>'
      : '<span class="text-muted">尚未指定月份（存檔＝不指定月份，只記錄週期）</span>';
    let hint;
    if(!plan.exact){
      hint = '這個週期不是整年的倍數，每年不會固定落在同一個月，所以這裡指定的是<b>起算月份</b>（點一下選擇，再點一次取消）。';
    } else if(plan.slots>1){
      hint = '一年 '+plan.slots+' 次、彼此間隔 '+plan.interval+' 個月：<b>點其中一個月份，其餘 '+(plan.slots-1)+' 個會自動補齊</b>（例：點 1 月＝'
           + [1,1+plan.interval].filter(v=>v<=12).join('、') + (plan.slots>2?'…':'') + ' 月）。點已選的月份＝取消指定。';
    } else {
      hint = '一個週期只更新一次，可指定固定在哪一個月（點一下選擇，再點一次取消）。';
    }
    box.append('<div style="margin-top:6px;font-size:11px;">'+sel+'</div>');
    box.append('<div class="text-muted" style="margin-top:2px;font-size:11px;">'+hint+'</div>');
  }
  /** 頻率一改就重算，算不出來（新頻率沒有月份可談、或舊選取間隔不對）就清空
   *  ＝CLAUDE.md「推導欄位鐵則」 */
  function syncFqMonthUi(){
    const plan = fqPlanNow();
    $('#fqMonthWrap').toggle(!!plan);
    if(!plan){ FQ_MONTHS=[]; $('#fqMonthBox').empty(); return; }
    if(FQ_MONTHS.length && !fqMonthsFit(FQ_MONTHS, plan)) FQ_MONTHS = [];
    renderFqMonths(plan);
  }
  $('#fqMonthBox').on('click','.fq-mon', function(){
    const plan = fqPlanNow(); if(!plan) return;
    const m = parseInt($(this).data('m'));
    if(FQ_MONTHS.includes(m)){ FQ_MONTHS = []; }          // 點已選的＝取消指定
    else {
      FQ_MONTHS = [];
      for(let i=0;i<plan.slots;i++) FQ_MONTHS.push(((m-1+i*plan.interval)%12)+1);
      FQ_MONTHS.sort((a,b)=>a-b);
    }
    renderFqMonths(plan);
  });
  $('#fqMonthBox').on('click','.fq-mon-clear', function(){ FQ_MONTHS=[]; renderFqMonths(fqPlanNow()); });

  /** 前端即時驗證（後端 save_doc_freq 有同一套規則再擋一次＝鐵律8）。回傳 true＝可送出 */
  function validateFq(showErr){
    const t=$('#fqType').val()||'', n=($('#fqN').val()||'').trim(), note=($('#fqNote').val()||'').trim();
    let eType='', eNote='';
    // 數量留白＝1（使用者要求），所以只有「填了但填錯」才擋
    if(t!=='' && t!=='irregular' && n!==''){
      const iv=parseInt(n);
      if(isNaN(iv)||iv<1||iv>255) eType='數量請填 1~255 的整數（留白＝1）';
    }
    if(t==='irregular' && note==='') eNote='選「不定時」時，備註說明為必填（請說明什麼情況下會更新）';
    if(showErr){
      $('#fqTypeErr').text(eType).toggle(!!eType);
      $('#fqNoteErr').text(eNote).toggle(!!eNote);
      $('#fqN').css('border-color', eType?'#a94442':'');
      $('#fqNote').css('border-color', eNote?'#a94442':'');
    }
    return !eType && !eNote;
  }
  /** 不定時沒有數量；未設定時整組不必填 */
  function syncFqUi(){
    const t=$('#fqType').val()||'';
    const needN = (t!=='' && t!=='irregular');
    $('#fqN').prop('disabled', !needN);
    if(!needN) $('#fqN').val('');
    $('#fqNHint').text(needN ? '（留白＝1）' : '');
    $('#fqNoteWrap').toggle(t!=='');
    $('#fqNoteReq').toggle(t==='irregular');
    syncFqMonthUi();          // 頻率一改，指定月份要跟著重算（算不出來就清空）
    validateFq(true);
  }
  $('#fqType').on('change', syncFqUi);
  $('#fqNote').on('input', ()=>validateFq(true));
  // 數量也是「指定月份」的來源欄位（每 6 月與每 3 月要指定的月份數不同），改了要一起重算
  $('#fqN').on('input', ()=>{ syncFqMonthUi(); validateFq(true); });
  // 離開數量欄時留白就補 1，讓使用者看得到實際會存進去的值（不是存檔當下才偷偷變）
  $('#fqN').on('blur', function(){
    const t=$('#fqType').val()||'';
    if(t!=='' && t!=='irregular' && ($(this).val()||'').trim()===''){ $(this).val(1); syncFqMonthUi(); validateFq(true); }
  });
  // 備註快速字句
  $('#fqNotePhrases').on('click','.fq-phrase', function(){
    $('#fqNote').val($(this).data('t')).trigger('input');
    $('#fqNote').focus();
  });

  /** 開窗（ai-rules/08 第六節「點開即刷新」：當下才向後端要最新值，不吃畫面上的舊快取） */
  function openFreqModal(ids){
    ids = (ids||[]).map(v=>parseInt(v)).filter(v=>v>0);
    if(!ids.length){ alert('請先勾選要設定的文件'); return; }
    NProgress.start();
    $.getJSON(API+'?action=doc_freq_get', {ids:ids.join(',')}, r=>{
      NProgress.done();
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      const rows = r.data||[];
      if(!rows.length){ alert('查無這些文件，請重新整理清單'); loadDocs(true); return; }
      FQ_IDS = rows.map(x=>parseInt(x.id));
      const many = rows.length>1;
      $('#freqModalWho').text(many ? ('批次設定 '+rows.length+' 份文件（存檔會把這些文件都設成以下內容）') : '');
      $('#freqTargetBox').html(rows.map(x=>
        '<div><strong>'+esc(x.doc_no)+'</strong> '+esc(x.doc_name)
        + '<span class="text-muted" style="margin-left:6px;">目前：'+esc(asFreqText(x)||'未設定')
        + ((x.owner_depts||[]).length ? '／'+esc(ownerDeptNames(x)) : '') + '</span></div>').join(''));
      $('#fqNotePhrases').html(FQ_PHRASES.map(p=>
        `<a href="javascript:void(0)" class="tag-chip fq-phrase" data-t="${esc(p)}" style="background:#E8C07A;color:#4E2C0B;text-decoration:none;" title="點一下帶入備註">${esc(p)}</a>`).join(''));
      // 單筆＝把現況帶進來直接改；批次＝一律從空白開始，不預先帶任何一份的值進來
      // （帶了會讓人誤以為那是全部文件的共同現況）
      if(many){
        $('#fqType').val(''); $('#fqN').val(''); $('#fqNote').val('');
        FQ_MONTHS = [];
        renderFqDeptPicker([]);
      } else {
        const d = rows[0];
        $('#fqType').val(d.freq_type||'');
        $('#fqN').val(d.freq_n==null?'':d.freq_n);
        $('#fqNote').val(d.freq_note||'');
        FQ_MONTHS = fqMonthsOf(d);
        renderFqDeptPicker((d.owner_depts||[]).map(x=>x.id));
      }
      syncFqUi();
      $('#freqModal').modal('show');
    }).fail(()=>{ NProgress.done(); alert('讀取失敗'); });
  }

  $('#fqSave').on('click', function(){
    if(!validateFq(true)) return;
    const t=$('#fqType').val()||'';
    if(t!=='' && t!=='irregular' && ($('#fqN').val()||'').trim()==='') $('#fqN').val(1);   // 留白＝1
    const fqMonthsStr = FQ_MONTHS.join(',');
    if(FQ_IDS.length>1){
      const nSel = ($('#fqDeptIds').val()||'').split(',').filter(Boolean).length;
      const msg = '將把勾選的 '+FQ_IDS.length+' 份文件都設成：\n'
                + '・更新頻率：'+(t==='' ? '未設定（清除）' : asFreqText({freq_type:t, freq_n:$('#fqN').val(), freq_months:fqMonthsStr}))+'\n'
                + '・負責課室：'+(nSel ? ('目前選取的 '+nSel+' 個') : '不指定（清空）')+'\n\n'
                + '原本的內容會被取代。確定要執行嗎？';
      if(!confirm(msg)) return;
    }
    NProgress.start();
    $.post(API+'?action=save_doc_freq', {
      ids: FQ_IDS.join(','),
      freq_type: t, freq_n: $('#fqN').val()||'', freq_months: fqMonthsStr,
      freq_note: $('#fqNote').val()||'', owner_dept_ids: $('#fqDeptIds').val()||''
    }, null, 'json')
    .done(r=>{
      if(r.status!=='success'){ alert(r.message||'儲存失敗'); return; }
      // 就地更新那幾列，不整份重載（篩選／分頁／勾選都留在原狀）
      (r.data||[]).forEach(u=>{
        const row = DOCS.find(x=>String(x.id)===String(u.id));
        if(row){ row.freq_type=u.freq_type; row.freq_n=u.freq_n; row.freq_note=u.freq_note; row.freq_months=u.freq_months; row.owner_depts=u.owner_depts; }
      });
      $('#freqModal').modal('hide');
      renderDocs();
      showToast('已更新 '+r.updated+' 份文件的更新頻率 / 負責課室');
    })
    .fail(()=>alert('請求失敗')).always(()=>NProgress.done());
  });

  // 入口一：清單該欄雙擊（管理員限定；一般使用者這欄純顯示）
  $('#docTableBody').on('dblclick','td.fq-col', function(){
    if(!window.asPerm.admin) return;
    const id = $(this).closest('tr').attr('data-doc-id');
    if(id) openFreqModal([id]);
  });
  // 入口二：⚙ 選單（雙擊不好發現，管理動作照本頁既有慣例也收一份在這裡）
  $('#docTableBody').on('click','.op-freq', function(){ openFreqModal([$(this).data('id')]); });
  // 入口三：工具列批次（勾選多份）
  $('#btnBulkFreq').on('click', function(){
    const ids = $('#docTableBody .doc-chk:checked').map(function(){ return this.value; }).get();
    if(!ids.length){ alert('請先勾選要設定的文件（每列最前面的勾選框）'); return; }
    openFreqModal(ids);
  });

  // 通用標籤選取器（快速建檔/批次上傳）：未選=灰色，點選=亮起原色
  function renderTagPickBox(sel){
    const box=$(sel).empty();
    if(!(META.tags||[]).length){ box.append('<span class="text-muted" style="font-size:12px;">尚無標籤（可於「標籤/分類管理」建立）</span>'); return; }
    META.tags.forEach(t=>box.append(`<span class="tag-chip tag-pick" data-id="${t.id}" style="background:#bbb;cursor:pointer;">${esc(t.name)}</span>`));
  }
  $(document).on('click','.tag-pick', function(){
    const t=(META.tags||[]).find(x=>x.id==$(this).data('id'));
    $(this).toggleClass('active');
    $(this).css('background', $(this).hasClass('active') ? (t?t.color:'#1ABB9C') : '#bbb');
  });
  function tagPickIds(sel){ const ids=[]; $(sel+' .tag-pick.active').each(function(){ ids.push($(this).data('id')); }); return ids; }

  // ══ 結構總覽（樹狀圖：依部門代碼分組＋表格式欄位對齊） ══
  const TYPE_ICON = {'手冊':'📕','程序':'📘','標準書':'📗','表單':'📄'};
  /* 「網頁」欄（文件清單與結構總覽共用）：這份文件有沒有已經做成系統頁面。
     判定在後端 tree_web_pages，來源＝各模組已綁定的 AS 文件編號（共用 src/common/asdoc_page_lib.php），
     不在這裡另猜一份；沒權限開那一頁的人只拿得到 can=0（後端連網址都不回），畫面顯示灰字「無權限」。 */
  let WEB_PAGES = {};
  function docWebHtml(d){
    const w = WEB_PAGES[String(d.id)];
    if(!w) return '';
    if(!w.can) return `<span class="doc-web doc-web-no" title="${esc(w.name)}｜您沒有開啟這個頁面的權限，請洽管理員">無權限</span>`;
    return `<a class="doc-web doc-web-on" href="${esc(w.url)}" target="_blank" rel="noopener"`
         + ` title="已網頁化：${esc(w.name)}｜點擊另開新分頁">網頁 <i class="fa fa-external-link"></i></a>`;
  }
  /** 清單「操作」欄裡的網頁鈕（使用者指定：取消原本獨立的「網頁」欄，改收進操作欄） */
  function docWebBtn(d){
    const w = WEB_PAGES[String(d.id)];
    if(!w) return '';
    if(!w.can) return `<span class="btn btn-xs btn-default disabled" style="color:#aaa;" title="${esc(w.name)}｜您沒有開啟這個頁面的權限，請洽管理員"><i class="fa fa-ban"></i></span>`;
    return `<a class="btn btn-xs btn-warning" href="${esc(w.url)}" target="_blank" rel="noopener"`
         + ` title="已網頁化：${esc(w.name)}｜點擊另開新分頁">網頁 <i class="fa fa-external-link"></i></a>`;
  }
  /** 一份資料兩處用：頁面載入就抓（清單要用），結構總覽打開時不必再抓一次 */
  function loadWebPages(){
    $.getJSON(API+'?action=tree_web_pages', r=>{
      if(r.status!=='success') return;
      WEB_PAGES = r.pages||{};
      if(typeof DOCS!=='undefined' && DOCS.length) renderDocs();      // 清單先畫好也要補上這一欄
      if(TREE_DOCS.length) renderTree(TREE_DOCS);
    });
  }
  function treeNodeHtml(d, depth, hasKids, exSelf, exByParent){
    const icon = TYPE_ICON[d.doc_type] || '📄';
    // 列印排除：勾了這一份，底下所有子文件（表單）自動跟著不印；子文件顯示為唯讀勾選
    const exBox = canS
      ? `<input type="checkbox" class="tree-excl" data-id="${d.id}" ${exSelf||exByParent?'checked':''} ${exByParent?'disabled':''}
           title="${exByParent?'已隨上階文件一起排除':'勾選＝這份文件與其底下所有表單都不列印'}" style="margin:0 4px 0 0;vertical-align:middle;">`
      : (exSelf||exByParent ? '<span title="不列印" style="color:#c0392b;margin-right:4px;">✕</span>' : '');
    const caret = hasKids ? `<a href="javascript:void(0)" class="tree-toggle" style="display:inline-block;width:14px;color:#888;text-decoration:none;">▾</a>` : `<span style="display:inline-block;width:14px;"></span>`;
    const rc  = parseInt(d.record_count)||0;
    const recBadge = rc>0 ? `<a href="javascript:void(0)" class="tree-recbadge label label-warning" data-id="${d.id}" data-type="${esc(d.doc_type)}" title="點擊展開附件清單（可預覽/下載）" style="font-size:10px;cursor:pointer;">${d.doc_type==='表單'?'紀錄':'附件'}×${rc} <i class="fa fa-caret-down"></i></a>` : '';
    const isOb = d.is_obsolete==1;
    const del = isOb ? `<span class="label ob-tag" style="font-size:10px;" title="廢止日期 ${esc(dispDate(d.obsolete_date||''))}">廢</span>` : '';
    // 表格式欄位：名稱欄吃縮排，版本/紀錄/部門固定寬度＝虛擬框線對齊
    const exSty = (exSelf||exByParent) ? 'opacity:.5;text-decoration:line-through;' : '';
    return `<div class="tree-row${isOb?' tree-obsolete':''}" style="display:flex;align-items:center;border-bottom:1px dashed #eee;padding:1px 0;">
      <div style="flex:1;min-width:0;padding-left:${depth*22}px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
        ${caret}${exBox}${icon} <a href="javascript:void(0)" class="tree-doc" data-no="${esc(d.doc_no)}" style="${exSty}" title="${esc(d.doc_no)} ${esc(d.doc_name)}｜點擊跳至此文件"><strong>${esc(d.doc_no)}</strong> ${esc(d.doc_name)}</a>
      </div>
      <div style="flex:0 0 56px;text-align:center;">${d.current_version?`<span class="label label-info" style="font-size:10px;">${esc(d.current_version)}</span>`:''}</div>
      <div style="flex:0 0 72px;text-align:center;">${recBadge}</div>
      <div class="doc-web-col" style="flex:0 0 84px;text-align:center;">${docWebHtml(d)}</div>
      <div style="flex:0 0 110px;font-size:11px;color:#888;white-space:nowrap;overflow:hidden;">${esc(d.dept_name)||'-'}</div>
      <div style="flex:0 0 30px;text-align:center;">${del}</div>
    </div>`;
  }
  function renderTree(docs){
    const kids = {};
    docs.forEach(d=>{ const p=d.parent_doc_id||0; (kids[p]=kids[p]||[]).push(d); });
    Object.values(kids).forEach(a=>a.sort((x,y)=>String(x.doc_no).localeCompare(String(y.doc_no))));
    let count=0, exCount=0;
    function walk(list, depth, exByParent){
      let html='';
      (list||[]).forEach(d=>{
        count++;
        const exSelf = TREE_EXCL.has(String(d.id));
        if(exSelf || exByParent) exCount++;
        const c = kids[d.id]||[];
        html += `<div class="tree-node">` + treeNodeHtml(d, depth, c.length>0, exSelf, exByParent);
        if(c.length) html += `<div class="tree-kids">` + walk(c, depth+1, exSelf||exByParent) + `</div>`;
        html += `</div>`;
      });
      return html;
    }
    // 依「文件編號中的部門代碼」分組（如 GM/TD…）；無法解析者歸入「其他」
    const groups = {};
    (kids[0]||[]).forEach(d=>{
      const m = String(d.doc_no||'').match(/^\d-([A-Za-z]+)-/);
      const key = m ? m[1].toUpperCase() : '其他';
      (groups[key]=groups[key]||[]).push(d);
    });
    const keys = Object.keys(groups).sort((a,b)=>{ if(a==='其他') return 1; if(b==='其他') return -1; return a.localeCompare(b); });
    let html = '';
    keys.forEach(k=>{
      // 群組標題：代碼＋對應部門名稱（多部門全列）
      const deptNames = [...new Set((META.dept_codes||[]).filter(c=>c.code.toUpperCase()===k)
        .map(c=>{ const dep=(META.departments||[]).find(x=>x.id==c.department_id); return dep?dep.name:''; }).filter(Boolean))];
      const label = k==='其他' ? '其他（編號無部門代碼）' : k + (deptNames.length?'｜'+deptNames.join('、'):'');
      html += `<div class="tree-node" style="margin-top:8px;">
        <div class="tree-row" style="background:#f5f7fa;border-left:3px solid #3498db;padding:3px 6px;font-weight:bold;">
          <a href="javascript:void(0)" class="tree-toggle" style="display:inline-block;width:14px;color:#888;text-decoration:none;">▾</a>
          <i class="fa fa-folder-open" style="color:#3498db;"></i> ${esc(label)}
          <span class="text-muted" style="font-weight:normal;font-size:11px;">（${groups[k].length} 份頂層文件）</span>
        </div>
        <div class="tree-kids">${walk(groups[k], 1, false)}</div>
      </div>`;
    });
    const header = `<div style="display:flex;font-weight:bold;font-size:11px;color:#888;border-bottom:1px solid #ddd;padding-bottom:2px;">
      <div style="flex:1;">文件</div>
      <div style="flex:0 0 56px;text-align:center;">版本</div>
      <div style="flex:0 0 72px;text-align:center;">紀錄/附件</div>
      <div class="doc-web-col" style="flex:0 0 84px;text-align:center;">網頁</div>
      <div style="flex:0 0 110px;">部門</div>
      <div style="flex:0 0 30px;"></div>
    </div>`;
    $('#treeBody').html(html ? header+html : '<div class="text-muted">尚無文件</div>');
    $('#treeInfo').text(`共 ${count} 份文件` + (exCount ? `（其中 ${exCount} 份不列印）` : ''));
  }
  let TREE_DOCS = [], TREE_META = {company_name:'', as_doc:null, as_docs:[]}, TREE_SIGN = {approver:null, editors:[]};
  let TREE_EXCL = new Set();   // 列印排除項目：只放「使用者實際勾選的那幾份」的 id（字串）
  const TREE_LEVELS = ['一階','二階','三階','四階'];
  /** 排除項目展開成「含底下所有子文件」的 id 集合——勾程序書＝連它的表單一起不印，
   *  之後在該程序書底下新增的表單也會自動跟著不印（不必回頭再勾一次） */
  function treeExcludedAll(){
    const out = new Set();
    if(!TREE_EXCL.size) return out;
    const kids = {};
    TREE_DOCS.forEach(d=>{ const k=String(d.parent_doc_id||0); (kids[k]=kids[k]||[]).push(String(d.id)); });
    const stack = [];
    TREE_EXCL.forEach(id=>{ out.add(String(id)); stack.push(String(id)); });
    while(stack.length){
      const cur = stack.pop();
      (kids[cur]||[]).forEach(c=>{ if(!out.has(c)){ out.add(c); stack.push(c); } });
    }
    return out;
  }
  /** 要印的階層（沒有文件的階不印）＋各階最新修改日期；排除項目在這裡就先濾掉，
   *  所以各階的「最新修改日期」與簽章日期算的都是實際會印出來的那些文件 */
  function treePages(){
    const ex = treeExcludedAll();
    return TREE_LEVELS.map(lv=>{
      const rows = TREE_DOCS.filter(d=>String(d.doc_level||'')===lv && !ex.has(String(d.id)))
                            .sort((a,b)=>String(a.doc_no).localeCompare(String(b.doc_no)));
      const dates = rows.map(d=>(d.revised_date||'').substring(0,10)).filter(Boolean).sort();
      return {level:lv, rows:rows, date: dates.length ? dates[dates.length-1] : ''};
    }).filter(p=>p.rows.length);   // 無文件的階不印那一頁
  }
  function loadTree(){
    // 結構總覽只認「廢止」：已刪除（誤建）的文件一律不列；廢止的預設不列，勾了才列
    $.getJSON(API+'?action=list_documents', {include_deleted:'0', include_obsolete: $('#treeShowObsolete').is(':checked')?'1':'0'}, r=>{
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      TREE_DOCS = r.data||[];
      renderTree(TREE_DOCS);
      loadTreeSigners();
    });
    if($.isEmptyObject(WEB_PAGES)) loadWebPages();
  }
  /** 簽章人員：核准＝最高核准人員；修改＝依「任期」回推該階簽章日期當時的 AS 負責人，
   *  任期沒涵蓋的日期才用下拉手選（手選者仍須該日在職且未請假） */
  function loadTreeSigners(){
    const dates = [...new Set(treePages().map(p=>p.date).filter(Boolean))];
    $.getJSON(API+'?action=tree_signers', {dates: dates.join(',')}, r=>{
      if(r.status!=='success') return;
      TREE_SIGN = {approver:r.approver||null, editors:r.editors||[], by_date:r.by_date||{}, has_terms:!!r.has_terms};
      const free = dates.filter(d=>!TREE_SIGN.by_date[d]);       // 任期未涵蓋、要靠手選的日期
      const okAll = u => free.length ? free.every(d=>u.avail && u.avail[d] && u.avail[d].ok) : true;
      const $s = $('#treeSigner').empty();
      const usable = (TREE_SIGN.editors||[]).filter(okAll);
      if(!usable.length){
        $s.append('<option value="">（無可簽章人員）</option>');
      } else {
        usable.forEach(u=>$s.append(`<option value="${u.id}">${esc(u.name)}</option>`));
      }
      // 不可簽者也列出但停用，讓使用者知道為什麼沒出現
      (TREE_SIGN.editors||[]).filter(u=>!okAll(u)).forEach(u=>{
        const why = free.map(d=>(u.avail&&u.avail[d]&&!u.avail[d].ok)?u.avail[d].why:'').filter(Boolean)[0]||'當日不在';
        $s.append(`<option value="${u.id}" disabled>${esc(u.name)}（${esc(why)}）</option>`);
      });
      // 全部日期都有任期涵蓋時，下拉沒有作用，直接停用避免誤會
      const allCovered = dates.length && !free.length;
      $('#treeSigner').prop('disabled', allCovered);
      $('#treeSignerLbl').text(allCovered ? '修改簽章人員（已依任期自動帶出）：'
                                          : (TREE_SIGN.has_terms ? '修改簽章人員（未設任期的日期用）：' : '修改簽章人員：'));
      renderTreeSignPreview();
      const ap = TREE_SIGN.approver;
      const apOk = ap && okAll(ap);
      $('#treeApproverTxt').html(ap ? ('核准：'+esc(ap.name)+(apOk?'':'<span style="color:#DD5138;">（'+esc(Object.values(ap.avail||{}).filter(v=>!v.ok).map(v=>v.why)[0]||'當日不在')+'）</span>'))
                                   : '<span style="color:#DD5138;">核准人未設定（請至組織角色設定頁綁定「最高核准人員」）</span>');
      renderTreeApprovalBar();
    });
  }
  /** 某一階要蓋誰的修改章：任期優先，沒任期涵蓋才用下拉手選 */
  function treeEditorFor(p){
    const t = (TREE_SIGN.by_date||{})[p.date];
    if(t) return {id:t.id, name:t.name, from:'term'};
    const $sel = $('#treeSigner option:selected'), v = $('#treeSigner').val();
    return (v && !$sel.prop('disabled')) ? {id:+v, name:$sel.text(), from:'manual'} : {id:0, name:'', from:''};
  }
  /** 逐階列出實際會蓋的修改章，避免「明明各階日期不同卻都印同一個製表人」看不出來 */
  function renderTreeSignPreview(){
    const rows = treePages().map(p=>{
      const e = treeEditorFor(p);
      const src = e.from==='term' ? '任期' : (e.from==='manual' ? '手選' : '');
      return `${esc(p.level)}（${esc(dispDate(p.date))}）→ 修改：`
           + (e.name ? `<b>${esc(e.name)}</b><span class="text-muted">（${src}）</span>`
                     : '<span style="color:#DD5138;">未設定（列印為空白線）</span>');
    });
    $('#treeSignPreview').html(rows.length ? ('各階簽章：'+rows.join('　｜　')) : '');
  }
  $(document).on('change','#treeSigner', renderTreeSignPreview);
  /* 列印排除項目：勾了就存（文管設定權限才看得到勾選框，後端同樣以 settings 守門）。
     排除會改變各階的份數與最新修改日期＝簽章日期，所以存完要重抓簽章人並重算核准是否還有效。 */
  $(document).on('change','#treeBody .tree-excl', function(){
    const id = String($(this).data('id'));
    if($(this).is(':checked')) TREE_EXCL.add(id); else TREE_EXCL.delete(id);
    const ids = []; TREE_EXCL.forEach(v=>ids.push(v));
    $.post(API, {action:'save_tree_exclude', ids: ids.join(',')}, r=>{
      if(r.status!=='success'){ alert(r.message||'儲存失敗'); }
      else TREE_EXCL = new Set((r.exclude_ids||[]).map(String));
      renderTree(TREE_DOCS);
      loadTreeSigners();   // 內部會接著 renderTreeApprovalBar()
    }, 'json').fail(()=>alert('排除設定儲存失敗'));
  });
  function renderTreeAsDoc(){
    const d = TREE_META.as_doc;
    $('#treeAsDocNo').text(d ? (d.doc_no+'　'+d.doc_name) : '尚未綁定');
  }
  function loadTreeMeta(){
    $.getJSON(API+'?action=tree_print_meta', r=>{
      if(r.status!=='success') return;
      TREE_META = {company_name:r.company_name||'', as_doc:r.as_doc||null, as_docs:r.as_docs||[],
                   auto_approve: !!r.auto_approve, approved: r.approved||null, pending: r.pending||null};
      TREE_EXCL = new Set((r.exclude_ids||[]).map(String));
      if(TREE_DOCS.length) renderTree(TREE_DOCS);   // 排除清單比樹先/後到都要能正確標示
      window.__ownCompany = TREE_META.company_name;   // eg_stamp.js 畫章時用
      $('#set_tree_auto').prop('checked', TREE_META.auto_approve);
      renderTreeAsDoc();
      renderTreeApprovalBar();
    });
  }
  /** 左下審核區：自動核可＝不顯示；需送審＝顯示送審鈕與目前狀態 */
  function renderTreeApprovalBar(){
    if(TREE_META.auto_approve){ $('#treeApprovalBar').hide(); return; }
    $('#treeApprovalBar').show();
    const cur = treeSignKeyNow();
    const ap = TREE_META.approved, pd = TREE_META.pending;
    let txt = '';
    if(pd) txt = `<span style="color:#F0A24B;">審核中（${esc(pd.submitted_at||'')} 由 ${esc(pd.submitted_by_name||'')} 送出，待 ${esc((TREE_SIGN.approver||{}).name||'核准人')} 核准）</span>`;
    else if(ap && treeSignKeySnap(ap)===cur)
      txt = `<span style="color:#2e7d32;">已核准（${esc(ap.approved_at||'')} ${esc(ap.approver_name||'')}）－列印會顯示簽章</span>`;
    else if(ap) txt = '<span style="color:#DD5138;">文件已變更，核准內容已失效－請重新送出審核（列印不顯示簽章）</span>';
    else txt = '<span class="text-muted">尚未送審－列印不顯示簽章</span>';
    $('#treeApprovalStatus').html(txt);
    $('#btnTreeSubmitApproval').prop('disabled', !!pd);
  }
  /** 核准比對鍵：階層＋簽章日期＋該階的修改簽章人（任期改了＝簽章會變，要重新送審） */
  function treeSignKeyNow(){ return JSON.stringify(treePages().map(p=>[p.level,p.date,treeEditorFor(p).name,p.rows.length])); }
  function treeSignKeySnap(ap){ return JSON.stringify((ap.pages||[]).map(p=>[p.level,p.date,p.editor_name||ap.editor_name||'',parseInt(p.count)||0])); }
  /** 目前的核准快照是否對應現在的內容（決定列印要不要蓋章） */
  function treeApprovedNow(){
    if(TREE_META.auto_approve) return true;
    const ap = TREE_META.approved;
    if(!ap) return false;
    return treeSignKeySnap(ap) === treeSignKeyNow();
  }
  $('#btnTreeSubmitApproval').on('click', function(){
    const pages = treePages().map(p=>({level:p.level, date:p.date, count:p.rows.length}));
    if(!pages.length){ alert('尚無文件可送審'); return; }
    const miss = treePages().filter(p=>!treeEditorFor(p).name);
    if(miss.length){
      alert('下列階層沒有對應的修改簽章人員，無法送審：\n'
            + miss.map(p=>`・${p.level}（${dispDate(p.date)}）`).join('\n')
            + '\n\n請於「系統設定 → 結構總覽列印 → 修改（製表）簽章人員任期」補上該日期的任期，或於下拉選擇一位當日在職且未請假的 AS 負責人。');
      return;
    }
    const sid = $('#treeSigner').val() || 0;   // 任期沒涵蓋的日期用手選這位遞補（後端逐階再解析一次）
    if(!confirm('確定將目前的文件結構總覽送出審核？\n核准後列印才會顯示核准／修改簽章。')) return;
    $.post(API, {action:'tree_submit_approval', pages: JSON.stringify(pages), editor_id: sid}, r=>{
      if(r.status!=='success'){ alert(r.message||'送審失敗'); return; }
      TREE_META.pending = r.pending||null; renderTreeApprovalBar();
      alert('已送出審核，並已通知核准人員。');
    }, 'json');
  });
  $('#set_tree_auto').on('change', function(){
    const v = $(this).is(':checked') ? 1 : 0;
    $.post(API, {action:'save_tree_auto', auto: v}, r=>{
      if(r.status!=='success'){ alert(r.message||'儲存失敗'); $('#set_tree_auto').prop('checked', !v); return; }
      TREE_META.auto_approve = !!v; renderTreeApprovalBar();
    }, 'json');
  });
  $('#btnTree').on('click', function(){ loadTree(); loadTreeMeta(); if(canS){ $('#btnTreeAsDoc').show(); $('#treeExclHint').show(); } $('#treeModal').modal('show'); });

  // ── AS 文件編號綁定 ──────────────────────────────────────────
  function renderTreeAsSel(kw){
    kw = (kw||'').toLowerCase();
    const $s = $('#treeAsSel').html('<option value="0">（不綁定）</option>');
    (TREE_META.as_docs||[]).forEach(d=>{
      const t = (d.doc_no+' '+d.doc_name).toLowerCase();
      if(kw && t.indexOf(kw)===-1) return;
      $s.append(`<option value="${d.id}">${esc(d.doc_no)}　${esc(d.doc_name)}</option>`);
    });
    $s.val(TREE_META.as_doc ? String(TREE_META.as_doc.id) : '0');
    if($s.val()===null) $s.val('0');
  }
  $('#btnTreeAsDoc').on('click', function(){ $('#treeAsKw').val(''); renderTreeAsSel(''); $('#treeAsDocModal').modal('show'); });
  $('#treeAsKw').on('input', function(){ renderTreeAsSel($(this).val()); });
  $('#treeAsSave').on('click', function(){
    $.post(API, {action:'save_tree_as_doc', as_doc_id: $('#treeAsSel').val()||0}, r=>{
      if(r.status!=='success'){ alert(r.message||'儲存失敗'); return; }
      TREE_META.as_doc = r.as_doc||null; renderTreeAsDoc(); $('#treeAsDocModal').modal('hide');
    }, 'json');
  });

  // ── 列印「文件管制總覽表」：一階/二階/三階各自一頁，階層自動勾選 ─────
  // 大標題＝本公司全名（動態取，ai-rules/16）；表頭＝綁定 AS 文件的表單名稱；頁尾左下頁碼、右下 AS 編號
  window.treePrintBody = function(forApproval){
    const pages = treePages();
    const asDoc = TREE_META.as_doc;
    const title = asDoc ? asDoc.doc_name : 'AS 文件結構總覽';
    const showSign = forApproval ? true : treeApprovedNow();
    const ap = TREE_SIGN.approver, apName = (TREE_META.approved && !TREE_META.auto_approve && !forApproval)
                 ? (TREE_META.approved.approver_name||'') : (ap?ap.name:'');
    // 修改（製表）簽章逐階解析：已核准的印快照當時記的人（各階可能不同），否則依任期／手選即時解析
    const useSnap = !!(TREE_META.approved && !TREE_META.auto_approve && !forApproval);
    const edNameOf = (p)=>{
      if(!useSnap) return treeEditorFor(p).name;
      const sp = (TREE_META.approved.pages||[]).find(x=>x.level===p.level);
      return (sp && sp.editor_name) || TREE_META.approved.editor_name || '';   // 舊快照沒逐階欄位時退回單一欄位
    };
    let body = '';
    pages.forEach((p, pi)=>{
      const boxes = pages.map(x=>`<span class="p-box">${x.level===p.level?'☑':'□'}${x.level}文件</span>`).join('');
      body += `<div class="p-page">
        <div class="p-comp">${esc(TREE_META.company_name||'')}</div>
        <div class="p-title">${esc(title)}</div>
        <div class="p-boxes">${boxes}</div>
        <table class="p-tb">
        <colgroup><col style="width:6%"><col style="width:18%"><col style="width:30%"><col style="width:14%"><col style="width:7%"><col style="width:13%"><col style="width:12%"></colgroup>
        <thead><tr>
          <th>項次</th><th>文件編號</th><th>文件名稱</th>
          <th>制訂單位</th><th>版本</th><th>發行日期</th><th>備註</th></tr></thead><tbody>`;
      p.rows.forEach((d,i)=>{
        body += `<tr><td>${i+1}</td><td>${esc(d.doc_no)||''}</td><td class="tl">${esc(d.doc_name)||''}</td>`
              + `<td>${esc(d.dept_name)||''}</td><td>${esc(d.current_version)||''}</td>`
              + `<td>${esc(dispDate(d.revised_date))||''}</td>`
              + `<td>${d.is_obsolete==1 ? ('廢止 '+esc(dispDate(d.obsolete_date||''))) : ''}</td></tr>`;
      });
      // 簽章列：左＝核准、右＝修改；日期＝該階文件最新修改日期（未核准則不蓋章）
      const dot = (p.date||'').replace(/-/g,'.');
      const st = (nm)=> (showSign && nm && window.EGStamp)
            ? EGStamp.stamp(nm, dot, false).replace(/(href|src)="\//g, '$1="'+location.origin+'/')
            : '<span class="p-blank"></span>';
      body += `</tbody></table>
        <div class="p-sign"><div class="s-cell">核准：${st(apName)}</div><div class="s-cell">修改：${st(edNameOf(p))}</div></div>
      </div>`;
      if(pi < pages.length-1) body += '<div class="p-break"></div>';
    });
    return body;
  };
  $('#btnTreePrint').on('click', function(){
    if(!treePages().length){ alert('尚無文件可列印'); return; }
    const asDoc = TREE_META.as_doc;
    if(!TREE_META.auto_approve && !treeApprovedNow()
       && !confirm('目前的結構總覽尚未（或已失效）核准，列印將不顯示簽章。仍要列印嗎？')) return;
    const body = window.treePrintBody(false);
    const asTxt = asDoc ? String(asDoc.doc_no).replace(/['\\]/g,'') : '';
    // ai-rules/23 鐵則一：記的是「按下列印」這個動作（按取消也會留一筆，這是刻意的）
    EGPrintLog.record({source:'as_doc', doc_kind:'form',
      doc_name:(asDoc ? (asDoc.doc_no+' '+asDoc.doc_name) : 'AS 文件結構總覽')});
    // body 固定 186mm＝A4 210mm 扣掉左右各 12mm 頁邊，畫面上與列印同寬，表格不會撐出紙外
    const css = 'body{font-family:"Microsoft JhengHei",sans-serif;margin:0 auto;width:186mm;max-width:100%;color:#222;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
      + '.p-comp{font-size:22px;font-weight:bold;text-align:center;margin-bottom:2px;}'
      + '.p-title{font-size:17px;font-weight:bold;text-align:center;letter-spacing:4px;margin-bottom:6px;}'
      + '.p-boxes{font-size:13px;margin:0 0 6px 2px;}'
      + '.p-box{margin-right:18px;}'
      + '.p-break{break-after:page;page-break-after:always;}'
      + 'table.p-tb{width:100%;table-layout:fixed;border-collapse:collapse;font-size:12px;}'
      + 'table.p-tb thead{display:table-header-group;}'
      + 'table.p-tb th,table.p-tb td{border:1px solid #666;padding:3px 5px;text-align:center;overflow-wrap:anywhere;}'
      + 'table.p-tb thead th{background:#f3ead6;}'
      + 'table.p-tb td.tl{text-align:left;}'
      + 'table.p-tb tr{break-inside:avoid;}'
      + '.p-sign{display:flex;justify-content:center;gap:150px;margin-top:8px;break-inside:avoid;}'   // 核准/修改並排置中
      + '.p-sign .s-cell{font-size:13px;display:flex;align-items:center;min-height:80px;}'
      + '.p-blank{display:inline-block;width:150px;border-bottom:1px solid #999;height:1px;margin-left:6px;}'
      + 'svg.car-stamp{width:91px !important;height:91px !important;opacity:.92;vertical-align:middle;}'
      + '.stamp-wrap{display:inline-block;text-align:center;margin:0 8px;}'
      + '.stamp-wrap .stamp-title{display:none;}'
      + 'table.p-tb th,table.p-tb td{word-break:break-all;}'   // 長編號不撐寬欄位
      + '@page{margin:12mm 12mm 18mm;'
      + (asTxt ? " @bottom-right{ content:'"+asTxt+"'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; }" : '')
      + '}';
    const w = window.open('', '_blank');
    // 標題留空：瀏覽器列印頁首會印出網頁標題（＋日期），使用者要求頁首不出現文件名稱與日期
    w.document.write('<html><head><meta charset="utf-8"><title></title><style>'+css+'</style></head><body>'+body
      +'<scr'+'ipt>window.onload=function(){'
      +'var onePageA4=(297-30)*96/25.4;'
      +'if(document.body.scrollHeight>onePageA4*0.92){'
      +'var st=document.createElement(\'style\');'
      +'st.textContent="@page{ @bottom-left{ content:\'第 \' counter(page) \' 頁／共 \' counter(pages) \' 頁\'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; } }";'
      +'document.head.appendChild(st);}'
      +'setTimeout(function(){window.print();},200);};</scr'+'ipt></body></html>');
    w.document.close();
  });
  $('#treeShowObsolete').on('change', loadTree);

  // ══ 品質記錄一覽表（2-DC-01-03）：設定＋列印 ══════════════════════════════
  // 綁定 AS 文件走共用 EGAsDoc（禁自刻長下拉）；列印三固定元素見 ai-rules/16。
  let QR = {default_years:3, make_date:'', as_doc:null, as_docs:[], company_name:'',
            departments:[], items:[], candidates:[], can_edit:false};
  let QR_SIGN = {approver:null, editors:[], by_date:{}};

  function qrToday(){ return new Date(Date.now()-new Date().getTimezoneOffset()*60000).toISOString().slice(0,10); }
  function qrMakeDate(){ return $('#qrMakeDate').val() || qrToday(); }
  /** 保存年限：個別填了用個別的，留空＝套用目前的預設值（改預設值時未覆寫者一起變） */
  function qrYears(it){
    const v = String(it.retention_years==null?'':it.retention_years).trim();
    return v==='' ? (parseInt($('#qrDefYears').val())||0) : parseInt(v);
  }
  /** 保存年限顯示文字（列印與唯讀畫面共用）：永久保存／依客戶指定／N 年 */
  function qrRetText(it){
    if(it.retention_mode==='permanent') return '永久保存';
    if(it.retention_mode==='customer') return '依客戶指定';
    return qrYears(it)+' 年';
  }
  function qrKeeper(it){
    if(it.keeper_dept_id) return it.keeper_dept_name||'';
    return it.owner_dept_name||it.doc_dept_name||'';   // 負責課室（僅一個時）優先，否則所屬部門
  }
  function qrRenderRows(){
    const tb=$('#qrRows').empty();
    const ed=QR.can_edit;
    if(!QR.items.length){ tb.append('<tr><td colspan="7" class="text-center text-muted">尚未選入任何表單——點「加入表單」挑選</td></tr>'); }
    QR.items.forEach((it,i)=>{
      const deptOpts = '<option value="">（'+esc(it.owner_dept_name?'用負責課室：'+it.owner_dept_name:'用該表單所屬部門')+'）</option>'
        + QR.departments.map(d=>`<option value="${d.id}" ${String(it.keeper_dept_id||'')===String(d.id)?'selected':''}>${esc(d.name)}</option>`).join('');
      const obTag = it.is_obsolete==1 ? ` <span class="label ob-tag" style="font-size:10px;">已廢止 ${esc(dispDate(it.obsolete_date||''))}</span>` : '';
      tb.append(`<tr data-i="${i}" class="${it.is_obsolete==1?'doc-obsolete':''}">
        <td class="text-center">${i+1}</td>
        <td>${esc(it.doc_no)}${obTag}</td>
        <td>${esc(it.doc_name)}</td>
        <td>${ed?`<select class="form-control input-sm qr-rm">
              <option value="" ${!it.retention_mode?'selected':''}>套用預設（${QR.default_years} 年）</option>
              <option value="years" ${it.retention_mode==='years'?'selected':''}>指定年限</option>
              <option value="permanent" ${it.retention_mode==='permanent'?'selected':''}>永久保存</option>
              <option value="customer" ${it.retention_mode==='customer'?'selected':''}>依客戶指定</option></select>
            <input type="number" class="form-control input-sm qr-yr" min="3" max="99" value="${esc(it.retention_years==null?'':it.retention_years)}" placeholder="年（≥3）" style="margin-top:3px;${it.retention_mode==='years'?'':'display:none;'}">`
                :esc(qrRetText(it))}</td>
        <td>${ed?`<select class="form-control input-sm qr-kd" data-eg-filter="輸入部門名稱篩選…">${deptOpts}</select>`:esc(qrKeeper(it))}</td>
        <td>${ed?`<input type="text" class="form-control input-sm qr-note" maxlength="255" value="${esc(it.note||'')}">`:esc(it.note||'')}</td>
        <td class="text-nowrap">${ed?`<a href="javascript:void(0)" class="qr-up" title="上移"><i class="fa fa-arrow-up"></i></a>
            <a href="javascript:void(0)" class="qr-dn" title="下移" style="margin:0 4px;"><i class="fa fa-arrow-down"></i></a>
            <a href="javascript:void(0)" class="qr-del text-danger" title="移出一覽表"><i class="fa fa-trash"></i></a>`:''}</td>
      </tr>`);
    });
    $('#qrInfo').text(`共 ${QR.items.length} 份表單`);
  }
  /** 把畫面上的輸入值收回 QR.items（重繪／存檔／列印前都要先做，避免用到舊值） */
  function qrCollect(){
    if(!QR.can_edit) return;
    $('#qrRows tr[data-i]').each(function(){
      const it=QR.items[+$(this).data('i')]; if(!it) return;
      it.retention_mode = $(this).find('.qr-rm').val()||'';
      it.retention_years = (it.retention_mode==='years' && $(this).find('.qr-yr').val().trim()!=='') ? parseInt($(this).find('.qr-yr').val()) : null;
      const kd=$(this).find('.qr-kd').val();
      it.keeper_dept_id = kd? +kd : null;
      it.keeper_dept_name = kd? ((QR.departments.find(d=>String(d.id)===String(kd))||{}).name||'') : '';
      it.note = $(this).find('.qr-note').val();
    });
  }
  function qrLoadSigners(){
    $.getJSON(API+'?action=tree_signers', {dates: qrMakeDate()}, r=>{
      if(r.status!=='success') return;
      QR_SIGN = {approver:r.approver||null, editors:r.editors||[], by_date:r.by_date||{}};
      const mk = (QR_SIGN.by_date[qrMakeDate()]||{}).name || '';
      $('#qrSignInfo').html('列印簽章 → 製表：'
        + (mk ? '<b>'+esc(mk)+'</b>（依任期）' : '<span style="color:#DD5138;">未設定（印空白線）</span>')
        + '　審核：' + (QR_SIGN.approver ? '<b>'+esc(QR_SIGN.approver.name)+'</b>' : '<span style="color:#DD5138;">未綁定最高核准人員</span>'));
    });
  }
  function qrRenderAsDoc(){
    $('#qrAsDocNo').text(QR.as_doc ? ((QR.as_doc.doc_no_asof||QR.as_doc.doc_no)+'　'+QR.as_doc.doc_name) : '尚未綁定');
  }
  function qrLoad(cb){
    $.getJSON(API+'?action=qr_get', r=>{
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      QR = r;
      $('#qrDefYears').val(QR.default_years);
      $('#qrMakeDate').val(QR.make_date || qrToday());
      $('.qr-edit').toggle(!!QR.can_edit);
      qrRenderAsDoc(); qrRenderRows(); qrLoadSigners();
      if(cb) cb();
    });
  }
  /** 廢止的表單已自動從品質記錄一覽表移除 → 提示需要重新列印；要不要現在開一覽表由使用者決定 */
  function qrObsoleteNotice(removed){
    if(!removed || !removed.length) return;
    const list = removed.map(x=>'　‧ '+x.doc_no+' '+x.doc_name).join('\n');
    if(confirm('下列已廢止的表單已自動從「品質記錄一覽表」移除：\n'+list
        +'\n\n⚠ 一覽表內容已變動，需要重新列印「品質記錄一覽表」。\n要現在開啟一覽表嗎？')){
      qrLoad(()=>$('#qrModal').modal('show'));
    }
  }
  $('#btnQrOpen').on('click', function(){
    qrLoad(function(){
      $('#qrModal').modal('show');
      if(QR.reprint && QR.reprint.length){
        $('#qrResult').html('<div class="alert alert-warning"><b>一覽表內容已變動，需要重新列印。</b> '
          + qrReprintHtml(QR.reprint)+'</div>');
      }
    });
  });
  $('#qrDefYears').on('change input', function(){ QR.default_years = parseInt(this.value)||0; if(!QR.can_edit) qrRenderRows(); });
  $('#qrMakeDate').on('change', qrLoadSigners);
  $('#qrAsDocBtn').on('click', function(){
    EGAsDoc.open({docs:QR.as_docs, current: QR.as_doc?QR.as_doc.id:0, title:'品質記錄一覽表－AS 文件編號綁定',
      onSave:function(id){
        $.post(API+'?action=qr_save_settings', {default_years:$('#qrDefYears').val(), make_date:$('#qrMakeDate').val(), as_doc_id:id}, r=>{
          if(r.status!=='success'){ alert(r.message||'儲存失敗'); return; }
          QR.as_doc = r.as_doc||null; qrRenderAsDoc(); showToast('已更新 AS 文件綁定');
        },'json');
      }});
  });
  $('#qrRows').on('change','.qr-rm', function(){
    const $y=$(this).closest('td').find('.qr-yr');
    $y.toggle(this.value==='years'); if(this.value==='years' && !$y.val()) $y.val(QR.default_years).focus();
  });
  $('#qrRows').on('click','.qr-del', function(){
    qrCollect(); QR.items.splice(+$(this).closest('tr').data('i'),1); qrRenderRows();
  });
  $('#qrRows').on('click','.qr-up', function(){
    qrCollect(); const i=+$(this).closest('tr').data('i'); if(i<=0) return;
    QR.items.splice(i-1,0,QR.items.splice(i,1)[0]); qrRenderRows();
  });
  $('#qrRows').on('click','.qr-dn', function(){
    qrCollect(); const i=+$(this).closest('tr').data('i'); if(i>=QR.items.length-1) return;
    QR.items.splice(i+1,0,QR.items.splice(i,1)[0]); qrRenderRows();
  });
  // 加入表單（多選）
  function qrPickRender(){
    const kw = $('#qrPickKw').val().trim().toLowerCase().split(/\s+/).filter(Boolean);
    const have = new Set(QR.items.map(x=>String(x.doc_id)));
    const box=$('#qrPickList').empty();
    let n=0;
    (QR.candidates||[]).forEach(c=>{
      if(have.has(String(c.id))) return;
      const txt = (c.doc_no+' '+c.doc_name+' '+(c.dept_name||'')).toLowerCase();
      if(kw.length && !kw.every(k=>txt.includes(k))) return;
      n++;
      box.append(`<label style="display:block;font-weight:normal;padding:2px 0;border-bottom:1px dashed #f0f0f0;">
        <input type="checkbox" class="qr-pick" value="${c.id}"> <b>${esc(c.doc_no)}</b> ${esc(c.doc_name)}
        <span class="text-muted" style="font-size:11px;">${esc(c.dept_name||'跨部門')}</span>
        ${c.is_obsolete==1?'<span class="label ob-tag" style="font-size:10px;">已廢止</span>':''}</label>`);
    });
    if(!n) box.append('<span class="text-muted">沒有符合的表單</span>');
    qrPickCount();
  }
  function qrPickCount(){ $('#qrPickN').text($('#qrPickList .qr-pick:checked').length); }
  $('#qrAddBtn').on('click', function(){ qrCollect(); $('#qrPickKw').val(''); qrPickRender(); $('#qrPickModal').modal('show'); });
  $('#qrPickKw').on('input', qrPickRender);
  $('#qrPickList').on('change','.qr-pick', qrPickCount);
  $('#qrPickAll').on('click', function(){ $('#qrPickList .qr-pick').prop('checked', true); qrPickCount(); });
  $('#qrPickNone').on('click', function(){ $('#qrPickList .qr-pick').prop('checked', false); qrPickCount(); });
  $('#qrPickAdd').on('click', function(){
    const ids = $('#qrPickList .qr-pick:checked').map(function(){ return String(this.value); }).get();
    if(!ids.length){ alert('請先勾選要加入的表單'); return; }
    ids.forEach(id=>{
      const c=(QR.candidates||[]).find(x=>String(x.id)===id); if(!c) return;
      QR.items.push({doc_id:c.id, doc_no:c.doc_no, doc_name:c.doc_name, doc_dept_id:c.department_id,
                     doc_dept_name:c.dept_name, is_obsolete:c.is_obsolete,
                     retention_years:null, keeper_dept_id:null, keeper_dept_name:'', note:''});
    });
    $('#qrPickModal').modal('hide'); qrRenderRows(); showToast(`已加入 ${ids.length} 份表單（記得按「儲存設定」）`);
  });
  $('#qrSave').on('click', function(){
    qrCollect();
    const rows = QR.items.map(it=>({doc_id:it.doc_id, retention_years: it.retention_years==null?'':it.retention_years, retention_mode: it.retention_mode||'',
                                    keeper_dept_id: it.keeper_dept_id||'', note: it.note||''}));
    const $b=$(this).prop('disabled',true); NProgress.start();
    $.post(API+'?action=qr_save_settings', {default_years:$('#qrDefYears').val(), make_date:$('#qrMakeDate').val()}, r1=>{
      if(r1.status!=='success'){ $('#qrResult').html(`<div class="alert alert-danger">${esc(r1.message)}</div>`); NProgress.done(); $b.prop('disabled',false); return; }
      $.post(API+'?action=qr_save_items', {rows:JSON.stringify(rows)}, r=>{
        if(r.status==='success'){ $('#qrResult').empty(); showToast(`已儲存（${r.count} 份表單）`); qrLoad(); }
        else $('#qrResult').html(`<div class="alert alert-danger">${esc(r.message)}</div>`);
      },'json').fail(()=>alert('請求失敗')).always(()=>{ NProgress.done(); $b.prop('disabled',false); });
    },'json');
  });

  // ── 列印品質記錄一覽表（格式比照紙本 2-DC-01-03：6 欄＋頁尾製表/審核）──
  $('#qrPrint').on('click', function(){
    qrCollect();
    const bad = QR.items.find(it=>it.retention_mode==='years' && !(it.retention_years>=3));
    if(bad){ alert('「'+bad.doc_no+'」指定年限最短 3 年，請修正後再列印'); return; }
    if(!QR.items.length){ alert('尚無表單可列印，請先加入表單'); return; }
    const md = qrMakeDate(), dot = md.replace(/-/g,'.');
    const asDoc = QR.as_doc;
    const title = asDoc ? asDoc.doc_name : '品質記錄一覽表';   // 表頭＝綁定文件的表單名稱，禁寫死
    EGPrintLog.record({source:'as_doc', doc_kind:'form', doc_name:(asDoc?(asDoc.doc_no+' '):'')+title});   // ai-rules/23
    $.post(API+'?action=qr_ack', {}, ()=>{ $('#qrReprintBar').remove(); $('#qrResult').empty(); }, 'json');   // 已列印＝清掉「需重新列印」
    const mkName = (QR_SIGN.by_date[md]||{}).name || '';
    const apName = (QR_SIGN.approver||{}).name || '';
    const st = nm => (nm && window.EGStamp)
        ? EGStamp.stamp(nm, dot, false).replace(/(href|src)="\//g, '$1="'+location.origin+'/')
        : '<span class="p-blank"></span>';
    let body = `<div class="p-comp">${esc(QR.company_name||'')}</div>
      <div class="p-title">${esc(title)}</div>
      <table class="p-tb">
      <colgroup><col style="width:6.7%"><col style="width:15.2%"><col style="width:35.4%"><col style="width:13.7%"><col style="width:16.8%"><col style="width:12.2%"></colgroup>
      <thead><tr><th>項次</th><th>表 單 號 碼</th><th>表　單　名　稱</th><th>保存年限</th><th>保管單位</th><th>備　　註</th></tr></thead><tbody>`;
    QR.items.forEach((it,i)=>{
      const note = [it.note||'', (it.is_obsolete==1 ? '廢止 '+dispDate(it.obsolete_date||'') : '')].filter(Boolean).join('／');
      body += `<tr><td>${i+1}</td><td>${esc(it.doc_no)}</td><td class="tl">${esc(it.doc_name)}</td>`
            + `<td>${esc(qrRetText(it))}</td><td>${esc(qrKeeper(it))}</td><td>${esc(note)}</td></tr>`;
    });
    body += `</tbody></table>
      <div class="p-sign"><div class="s-cell">製表：${st(mkName)}</div><div class="s-cell">審核：${st(apName)}</div></div>`;
    // 頁尾右下＝AS 文件編號（版次已由後端依製表日期回推，ai-rules/16 第三之四節）
    const asTxt = asDoc ? String(asDoc.doc_no_asof||asDoc.doc_no).replace(/['\\]/g,'') : '';
    const css = 'body{font-family:"Microsoft JhengHei",sans-serif;margin:0 auto;width:186mm;max-width:100%;color:#222;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
      + '.p-comp{font-size:22px;font-weight:bold;text-align:center;margin-bottom:2px;}'
      + '.p-title{font-size:17px;font-weight:bold;text-align:center;letter-spacing:4px;margin-bottom:8px;}'
      + 'table.p-tb{width:100%;table-layout:fixed;border-collapse:collapse;font-size:12px;}'
      + 'table.p-tb thead{display:table-header-group;}'
      + 'table.p-tb th,table.p-tb td{border:1px solid #666;padding:4px 5px;text-align:center;overflow-wrap:anywhere;word-break:break-all;}'
      + 'table.p-tb thead th{background:#f3ead6;}'
      + 'table.p-tb td.tl{text-align:left;}'
      + 'table.p-tb tr{break-inside:avoid;}'
      + '.p-sign{display:flex;justify-content:center;gap:150px;margin-top:10px;break-inside:avoid;}'
      + '.p-sign .s-cell{font-size:13px;display:flex;align-items:center;min-height:80px;}'
      + '.p-blank{display:inline-block;width:150px;border-bottom:1px solid #999;height:1px;margin-left:6px;}'
      + 'svg.car-stamp{width:91px !important;height:91px !important;opacity:.92;vertical-align:middle;}'
      + '.stamp-wrap{display:inline-block;text-align:center;margin:0 8px;}'
      + '.stamp-wrap .stamp-title{display:none;}'
      + '@page{margin:12mm 12mm 18mm;'
      + (asTxt ? " @bottom-right{ content:'"+asTxt+"'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; }" : '')
      + '}';
    const w = window.open('', '_blank');
    w.document.write('<html><head><meta charset="utf-8"><title></title><style>'+css+'</style></head><body>'+body
      +'<scr'+'ipt>window.onload=function(){'
      +'var onePageA4=(210-26)*96/25.4;'   // A4 橫式：高 210mm 扣上下頁邊
      +'if(document.body.scrollHeight>onePageA4*0.92){'
      +'var st=document.createElement(\'style\');'
      +'st.textContent="@page{ @bottom-left{ content:\'第 \' counter(page) \' 頁／共 \' counter(pages) \' 頁\'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; } }";'
      +'document.head.appendChild(st);}'
      +'setTimeout(function(){window.print();},200);};</scr'+'ipt></body></html>');
    w.document.close();
  });
  $('#treeBody').on('click','.tree-toggle', function(){
    const $kids = $(this).closest('.tree-node').children('.tree-kids');
    $kids.toggle();
    $(this).text($kids.is(':visible') ? '▾' : '▸');
  });
  $('#treeBody').on('click','.tree-doc', function(){
    $('#treeModal').modal('hide');
    $('#filterLevel').val(''); $('#filterDept').val('');
    activeTagId=0; activeParentId=0; activeParentNo=''; renderTagFilter();
    $('#searchKw').val($(this).data('no'));
    loadDocs();
  });
  // 樹狀圖點附件徽章 → 就地展開/收合該文件的附件清單（含預覽/下載，權限沿用後端驗證）
  $('#treeBody').on('click','.tree-recbadge', function(){
    const $badge=$(this), id=$badge.data('id');
    const $row=$badge.closest('.tree-row');
    const $existing=$row.next('.tree-reclist');
    if($existing.length){ $existing.remove(); return; } // 再點一次＝收合
    const $panel=$(`<div class="tree-reclist" style="margin-left:40px;padding:4px 8px;background:#fffbe6;border-left:2px solid #f0ad4e;font-size:12px;"><i class="fa fa-spinner fa-spin"></i> 載入中…</div>`);
    $row.after($panel);
    $.getJSON(API+'?action=form_records_list', {doc_id:id, page:1, page_size:50}, r=>{
      if(r.status!=='success'){ $panel.html('讀取失敗'); return; }
      let html='';
      (r.records||[]).forEach(x=>{
        let op = `<a class="btn btn-xs btn-default" href="${API}?action=form_record_download&id=${x.id}&inline=1" target="_blank">預覽</a> `;
        if(canDL) op += `<a class="btn btn-xs btn-info" href="${API}?action=form_record_download&id=${x.id}">下載</a>`;
        html += `<div style="padding:2px 0;border-bottom:1px dashed #eee;">
          <i class="fa fa-paperclip text-warning"></i> <strong>${esc(x.title)}</strong>
          <span class="text-muted">${esc(x.record_date)||''}</span>
          ${x.note?'<span class="text-muted" style="margin-left:4px;">'+esc(x.note)+'</span>':''}
          <span class="pull-right">${op}</span></div>`;
      });
      if(r.electronic && (r.electronic.rows||[]).length){
        html += `<div style="margin-top:4px;color:#888;"><i class="fa fa-bolt"></i> 另有電子化紀錄 ${r.electronic.total} 筆 <a href="${r.electronic.page_url}" target="_blank">前往模組頁</a></div>`;
      }
      $panel.html(html || '<span class="text-muted">無紙本附件</span>');
    });
  });

  // ══ 批次加標籤 ══
  $('#chkAllDocs').on('change', function(){ $('.doc-chk').prop('checked', this.checked); });
  $('#btnBulkTag').on('click', function(){
    const ids = $('.doc-chk:checked').map(function(){ return this.value; }).get();
    if(!ids.length){ alert('請先在清單左側勾選要加標籤的文件'); return; }
    $('#bulkTagCount').text(ids.length);
    renderTagPickBox('#bulkTagPicker');
    $('#bulkTagModal').modal('show');
  });
  $('#bulkTagSubmit').on('click', function(){
    const ids = $('.doc-chk:checked').map(function(){ return this.value; }).get();
    const tags = tagPickIds('#bulkTagPicker');
    if(!tags.length){ alert('請點選至少一個標籤'); return; }
    $.post(API+'?action=docs_add_tags', {doc_ids:JSON.stringify(ids), tag_ids:JSON.stringify(tags)}, r=>{
      if(r.status==='success'){
        $('#bulkTagModal').modal('hide');
        showToast(`已為 ${r.docs} 份文件加上 ${r.tags} 個標籤`);
        $('#chkAllDocs').prop('checked', false);
        loadDocs(true);
      } else alert(r.message||'失敗');
    },'json');
  });

  // 版本號英文一律大寫（後端也會轉，這裡讓使用者送出前即見一致結果）
  $(document).on('blur','#doc_version,#ver_version,.vb-ver,.b-ver,.fcf-ver', function(){
    const u=$(this).val().toUpperCase(); if($(this).val()!==u) $(this).val(u);
  });
  // 版本號 0.0＝首次制訂 → 文件狀況自動帶「制訂」
  $(document).on('blur change','.vb-ver', function(){
    if($(this).val().trim()==='0.0') $(this).closest('tr').find('.vb-st').val('制訂');
  });
  $('#doc_version').on('blur', function(){ if($(this).val().trim()==='0.0') $('#doc_change_status').val('制訂'); });
  $('#ver_version').on('blur', function(){ if($(this).val().trim()==='0.0') $('#ver_change_status').val('制訂'); });

  // ── 新增文件 ──
  $('#btnAddDoc').on('click', function(){
    creatingOnline = false;
    $('#docForm')[0].reset(); $('#doc_id').val(''); $('#doc_tag_ids').val('');
    $('#docModalTitle').text('新增文件'); $('#firstVersionBlock').show();
    $('#firstVersionTitle').text('首版資訊' + (canNA ? '（你有補登免附件權限，文件檔可不附）' : ''));
    $('#firstVersionFiles').show();
    $('#doc_file').prop('required', !canNA); $('#doc_version').prop('required',true);
    renderDocTagPicker([]);
    fillParentSelect(0, '');
    $('#doc_code_sel').hide().empty();
    setDeptOptions($('#doc_department_id'), null); // 復原完整部門清單（清除上次多部門代碼的限制）
    syncLevelFromType($('#doc_type'), $('#doc_level'));
    syncParentByType($('#doc_type'), $('#doc_parent_id'), $('#doc_department_id'));
    $('#docModal').modal('show');
  });

  // ── 新增電子文件（完全沒有任何舊紀錄，2026-09-24 新增）：跟「新增文件」共用同一張
  //     表單與同一支 create_document，差別只在「不必附檔」＋送出成功後直接開線上版編輯器
  //     （鐵律4：欄位、驗證、編號建議都是同一套，不另外刻一份跳窗）。 ──
  $('#btnAddDocOnline').on('click', function(){
    creatingOnline = true;
    $('#docForm')[0].reset(); $('#doc_id').val(''); $('#doc_tag_ids').val('');
    $('#docModalTitle').text('新增電子文件（無附件，直接建立線上版）');
    $('#firstVersionBlock').show();
    $('#firstVersionTitle').text('首版資訊');
    $('#firstVersionFiles').hide();          // 這個模式的重點就是不附檔，連文件檔輸入框都不出現
    $('#doc_file').prop('required', false);
    $('#doc_version').val('0.0').prop('required', true);
    $('#doc_change_status').val('制訂');
    $('#doc_revised_date').val(new Date().toISOString().slice(0,10));
    renderDocTagPicker([]);
    fillParentSelect(0, '');
    $('#doc_code_sel').hide().empty();
    setDeptOptions($('#doc_department_id'), null);
    $('#doc_level').val('二階');
    syncLevelFromType($('#doc_type'), $('#doc_level'));
    syncParentByType($('#doc_type'), $('#doc_parent_id'), $('#doc_department_id'));
    $('#docModal').modal('show');
  });

  // ── 編輯文件 ──
  $('#docTableBody').on('click','.op-edit', function(){
    creatingOnline = false;
    const id=$(this).data('id');
    $.getJSON(API+'?action=get_document',{id:id}, r=>{
      if(r.status!=='success'){ alert(r.message); return; }
      const d=r.data;
      $('#docForm')[0].reset();
      $('#docModalTitle').text('編輯文件');
      editOrigNo = d.doc_no || '';                 // 原編號（判斷是否換編號）
      editOrigDept = d.department_id || '';         // 原部門（判斷是否換部門）
      editChildCount = (d.children||[]).length;    // 底下子文件數（換編號時提示連動）
      $('#doc_id').val(d.id); $('#doc_no').val(d.doc_no); $('#doc_name').val(d.doc_name); $('#doc_name_en').val(d.doc_name_en||'');
      setDeptOptions($('#doc_department_id'), null); // 復原完整部門清單
      $('#doc_type').val(d.doc_type||''); $('#doc_level').val(d.doc_level||''); $('#doc_department_id').val(d.department_id||'');
      syncLevelFromType($('#doc_type'), $('#doc_level'));
      // 編輯模式：顯示「目前版本資訊」修正區（可改誤植的版本號等，不換檔、不產生新版本）
      const cv = (d.versions||[]).find(v=>v.id==d.current_version_id) || {};
      $('#firstVersionBlock').show();
      $('#firstVersionTitle').text('目前版本資訊（修正誤植用；換檔請用「改版」）');
      $('#firstVersionFiles').hide();
      $('#doc_file').prop('required',false); $('#doc_version').prop('required',false);
      $('#doc_version').val(cv.version||'');
      $('#doc_change_status').val(cv.change_status||'制訂');
      $('#doc_revised_date').val(cv.revised_date||'');
      $('#doc_revised_pages').val(cv.revised_pages||'');
      $('#doc_revised_summary').val(cv.revised_summary||'');
      renderDocTagPicker((d.tags||[]).map(t=>t.id));
      fillParentSelect(d.id, d.parent_doc_id||'');
      syncParentByType($('#doc_type'), $('#doc_parent_id'), $('#doc_department_id'));
      syncDeptFromDocNo(d.doc_no, $('#doc_department_id'), $('#doc_parent_id')); // 編號部門代碼最終決定部門(多部門→限縮下拉)
      $('#doc_code_sel').hide().empty();
      $('#docModal').modal('show');
    });
  });

  $('#docForm').on('submit', function(e){
    e.preventDefault();
    const isEdit = $('#doc_id').val()!=='';
    const url = API + '?action=' + (isEdit?'update_document_meta':'create_document');
    const fd = new FormData(this);
    // 被鎖定(disabled)的欄位不會進 FormData，手動補值
    fd.set('doc_level', $('#doc_level').val()||'');
    fd.set('department_id', $('#doc_department_id').val()||'');
    fd.set('parent_doc_id', $('#doc_parent_id').val()||'');
    // 編輯時換了編號且底下有子文件 → 詢問是否同步更新子文件編號（如換負責部門）
    if(isEdit){
      const newNo = ($('#doc_no').val()||'').trim();
      const newDept = ($('#doc_department_id').val()||'');
      const deptChanged = String(newDept)!==String(editOrigDept);
      if(newNo!==editOrigNo && editChildCount>0){
        const deptNote = deptChanged ? '（部門也已變更，子文件所屬部門會一併改為新部門）' : '';
        const yes = confirm(`此文件底下有 ${editChildCount} 份子文件（表單等）。\n編號由「${editOrigNo}」改為「${newNo}」，要一併把子文件編號的前綴「${editOrigNo}-」換成「${newNo}-」嗎？${deptNote}\n\n[確定]＝連動更新　[取消]＝只改本文件`);
        if(yes){
          fd.set('cascade_children','1');
          if(deptChanged) fd.set('cascade_dept','1'); // 部門也變→子文件部門一併連動
        }
      }
    }
    const wasOnline = creatingOnline;
    NProgress.start();
    $.ajax({url:url, type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
     .done(r=>{
        if(r.status==='success'){
          $('#docModal').modal('hide');
          if(r.cascade_renumbered>0) showToast(`已連動更新 ${r.cascade_renumbered} 份子文件編號`);
          loadMeta(()=>loadDocs(true));
          // 新增電子文件：建立完直接開線上版編輯器分頁，不必再回列表找歷史版本點進去
          if(wasOnline && r.version_id){
            creatingOnline = false;
            window.open('as_doc_editor.php?version_id='+r.version_id, '_blank');
          }
        } else alert(r.message||'失敗');
     })
     .fail(()=>alert('請求失敗')).always(()=>NProgress.done());
  });

  // ── 改版 ──
  $('#docTableBody').on('click','.op-ver', function(){
    $('#versionForm')[0].reset();
    const vid = $(this).data('id');
    $('#ver_doc_id').val(vid);
    $('#ver_doc_name').text($(this).data('name'));
    // 顯示目前版本號與修訂日期（取自列表資料）
    const drow = DOCS.find(x=>x.id==vid) || {};
    $('#ver_cur_ver').text(drow.current_version||'-');
    $('#ver_cur_date').text(drow.revised_date||'-');
    // 可由表單簽核案件導入的清單（有才顯示這一區；選了案件就不必再上傳檢視版）
    $('#ver_fsd_wrap').hide(); $('#ver_fsd_case').html('');
    $.getJSON(API, {action:'fsd_import_list', doc_id:vid}, function(r){
      const cs = (r && r.status==='success') ? (r.cases||[]) : [];
      if(!cs.length) return;
      $('#ver_fsd_case').html('<option value="">（不導入，改用上方上傳檢視版）</option>' + cs.map(c =>
        `<option value="${c.id}">${$('<div>').text((c.title||'')+'　'+(c.business_date||'')+'　'+(c.filler_name||c.applicant_name||'')).html()}</option>`).join(''));
      $('#ver_fsd_wrap').show();
    });
    // 免附件補登權限：新版文件檔與申請單皆可不附（後端同樣豁免）
    $('#ver_view_file').prop('disabled', false);   // 上次選過導入來源會把它鎖起來，重開跳窗要放開
    /* 已網頁化的表單：正本就是系統頁面，不再要求上傳一份空白表單檔（2026-10-01 使用者交辦）。
       **「文件制修申請單」仍然必附**（使用者明確要求）——那是改版的依據，與有沒有網頁化無關。
       後端 add_version 同規則再豁免一次（鐵律8），不是只擋前端。 */
    const verWeb = !!WEB_PAGES[String(vid)];
    $('#ver_file').prop('required', !canNA && !verWeb);
    $('#ver_apply_form').prop('required', !canNA);
    $('#naHint,#webHint').remove();
    if(canNA) $('#versionModal .apply-alert').after('<div id="naHint" class="alert alert-info" style="padding:6px 10px;">你有「補登免附件」權限：補舊資料時，新版文件檔與申請單皆可暫不上傳。</div>');
    if(verWeb) $('#versionModal .apply-alert').after('<div id="webHint" class="alert alert-info" style="padding:6px 10px;">'
      + '這份表單<b>已網頁化</b>（' + esc(WEB_PAGES[String(vid)].name || '') + '），正本就是系統頁面，'
      + '<b>新版文件檔可以不上傳</b>；<b>「文件制修申請單」仍然必附</b>。</div>');
    rnReset();   // 上一次開跳窗可能勾過「變更文件編號」，reset() 只清 value 不會把區塊收起來
    $('#versionModal').modal('show');
  });
  /* ── 變更文件編號與所屬部門（僅管理員，2026-09-22 使用者交辦）───────────────────
     規則（使用者定的）：①部門用選的 ②階層沿用原有、唯讀 ③選完自動帶「該範圍最後一號＋1」
     ④四階要先選母文件，新編號的前段就是母文件編號（2-TD-01-02 改到業務課 → 掛 2-SM-01 底下 → 2-SM-01-○○）
     ⑤最後一段仍可自己改 ⑥送出要輸入管理員操作確認密碼
     前端即時驗證＋後端同規則再擋一次（鐵律8），這裡不是唯一防線。 */
  let RN = null;   // renumber_meta 回來的資料（目前文件狀態＋可選部門）
  function rnReset(){
    RN = null;
    $('#ver_renum_on').prop('checked', false);
    $('#ver_renum_body').hide();
    $('#rn_dept,#rn_code,#rn_parent').html('');
    $('#rn_no').val(''); $('#rn_pwd').val(''); $('#rn_no_err').text('');
    $('#rn_cascade').prop('checked', false); $('#rn_cascade_wrap').hide();
  }
  function rnCodes(){   // 目前選到的部門有哪些文件代碼
    const d = (RN && RN.depts || []).find(x => String(x.id) === String($('#rn_dept').val()));
    return d ? (d.codes || []) : [];
  }
  function rnFillCodes(){
    const cs = rnCodes();
    $('#rn_code').html(cs.map(c =>
      `<option value="${esc(c.code)}">${esc(c.code)}${c.label ? '（'+esc(c.label)+'）' : ''}</option>`).join(''));
  }
  // 向後端要「這個部門＋代碼底下可掛的母文件」與建議編號；keepParent=true 時不覆蓋使用者已選的母文件
  function rnSuggest(keepParent){
    if(!RN) return;
    const p = {action:'renumber_suggest', doc_id:$('#ver_doc_id').val(),
               department_id:$('#rn_dept').val(), code:$('#rn_code').val()};
    if(keepParent && $('#rn_parent').val()) p.parent_doc_id = $('#rn_parent').val();
    $.getJSON(API, p, function(r){
      if(!r || r.status!=='success'){ $('#rn_no_err').text(r && r.message || '無法取得建議編號'); return; }
      $('#rn_no_err').text('');
      if(r.is_child){
        $('#rn_parent_wrap').show();
        const cur = keepParent ? $('#rn_parent').val() : '';
        $('#rn_parent').html((r.parents||[]).map(x =>
          `<option value="${x.id}">${esc(x.doc_no)}　${esc(x.doc_name)}</option>`).join(''));
        if(!(r.parents||[]).length){
          $('#rn_no_err').text('這個部門底下還沒有可以掛的母文件（程序書／辦法），請先到該部門建立母文件，或改選其他部門。');
          $('#rn_no').val(''); return;
        }
        $('#rn_parent').val(cur || r.parent_doc_id || (r.parents[0]||{}).id);
      } else {
        $('#rn_parent_wrap').hide(); $('#rn_parent').html('');
      }
      $('#rn_no').val(r.doc_no || '');
      rnValidate();
    });
  }
  /** 前端即時檢查：格式、與原編號相同、母文件前綴。後端 add_version 會用同一組規則再擋一次。 */
  /** 這次到底要改什麼：編號、名稱，或兩者（只改名稱時整段編號欄位會隱藏） */
  function rnWant(){
    const nameOnly = $('#rn_name_only').is(':checked');
    const curNo   = RN ? String(RN.doc.doc_no||'').toUpperCase() : '';
    const curName = RN ? String(RN.doc.doc_name||'') : '';
    const no   = ($('#rn_no').val()||'').trim().toUpperCase();
    const name = ($('#rn_name').val()||'').trim();
    return { nameOnly:nameOnly,
             no:   !nameOnly && !!no   && no   !== curNo,
             name: !!name && name !== curName };
  }
  function rnToggleNoFields(){
    const on = !$('#rn_name_only').is(':checked');
    $('#rn_no_rows, #rn_no_wrap').toggle(on);
    $('#rn_cascade_wrap').toggle(on && !!RN && RN.child_count > 0);
  }
  function rnValidate(){
    if(!$('#ver_renum_on').is(':checked')) { $('#rn_no_err').text(''); return true; }
    const w = rnWant();
    const name = ($('#rn_name').val()||'').trim();
    if(name.length > 100){ $('#rn_no_err').text('文件名稱過長（上限 100 字）'); return false; }
    if(!w.no && !w.name){
      $('#rn_no_err').text(w.nameOnly
        ? '勾了「只改名稱」就請填一個與目前不同的文件名稱'
        : '編號與名稱都沒有變更；不需要改就請取消上方勾選');
      return false;
    }
    if(!w.no){ $('#rn_no_err').text(''); return true; }   // 只改名稱 → 以下編號檢查全部跳過
    const no = ($('#rn_no').val()||'').trim().toUpperCase();
    if(!no){ $('#rn_no_err').text('請填寫新的文件編號'); return false; }
    if(!/^\d-[A-Z]{2,4}(-\d{2,3})+$/.test(no)){
      $('#rn_no_err').text('格式應為「數字-部門代碼-序號」，例如 2-SM-01-06'); return false; }
    const code = no.split('-')[1] || '';
    if($('#rn_code').val() && code !== $('#rn_code').val()){
      $('#rn_no_err').text('編號第二段「'+code+'」與所選文件代碼「'+$('#rn_code').val()+'」不一致'); return false; }
    if($('#rn_parent_wrap').is(':visible')){
      const pNo = ($('#rn_parent option:selected').text()||'').trim().split(/\s+/)[0] || '';
      if(pNo && no.indexOf(pNo + '-') !== 0){
        $('#rn_no_err').text('新編號必須以母文件編號「'+pNo+'-」開頭'); return false; }
    }
    $('#rn_no_err').text(''); return true;
  }
  $('#ver_renum_on').on('change', function(){
    if(!this.checked){ $('#ver_renum_body').hide(); $('#rn_no_err').text(''); return; }
    $('#ver_renum_body').show();
    $.getJSON(API, {action:'renumber_meta', doc_id:$('#ver_doc_id').val()}, function(r){
      if(!r || r.status!=='success'){ alert(r && r.message || '無法載入'); $('#ver_renum_on').prop('checked',false).change(); return; }
      RN = r;
      $('#rn_cur_no').text(r.doc.doc_no);
      $('#rn_cur_name').text(r.doc.doc_name || '');
      $('#rn_name').val(r.doc.doc_name || '');     // 先帶目前名稱，使用者直接在上面改
      $('#rn_name_only').prop('checked', false);
      $('#rn_cur_dept').text(r.doc.dept_name || '（未設部門）');
      $('#rn_cur_level').text(r.doc.doc_level || '');
      $('#rn_cur_parent').text(r.doc.parent_doc_no ? ('　母文件：'+r.doc.parent_doc_no+' '+r.doc.parent_doc_name) : '');
      $('#rn_level').val(r.doc.doc_level || '');
      $('#rn_dept').html((r.depts||[]).map(d => `<option value="${d.id}">${esc(d.name)}</option>`).join(''));
      // 預設停在目前部門，使用者才看得出「現在在哪、要改去哪」
      if((r.depts||[]).some(d => String(d.id)===String(r.doc.department_id))) $('#rn_dept').val(r.doc.department_id);
      rnFillCodes();
      if(r.child_count > 0){ $('#rn_child_cnt').text(r.child_count); $('#rn_cascade').prop('checked', true); }
      else { $('#rn_cascade').prop('checked', false); }
      rnToggleNoFields();
      // 還沒設定操作確認密碼的話先講清楚，不要讓人填完整張表才在送出時被擋
      if(!r.pw_allowed) $('#rn_pwd_hint').html('<span style="color:#DD5138;">你還沒有操作確認密碼的使用權限，請先洽超級管理員開通，否則送出會被擋下。</span>');
      if(r.pw_locked) $('#rn_pwd_hint').html('<span style="color:#DD5138;">此功能的密碼已被鎖定至 '+esc(String(r.pw_locked).substr(0,16))+'，請洽超級管理員解鎖。</span>');
      rnSuggest(false);
    });
  });
  $('#rn_dept').on('change', function(){ rnFillCodes(); rnSuggest(false); });
  $('#rn_code').on('change', function(){ rnSuggest(false); });
  $('#rn_parent').on('change', function(){ rnSuggest(true); });
  $('#rn_resuggest').on('click', function(){ rnSuggest(true); });
  $('#rn_no').on('input', function(){ rnValidate(); });
  $('#rn_name').on('input', function(){ rnValidate(); });
  $('#rn_name_only').on('change', function(){ rnToggleNoFields(); rnValidate(); });

  $('#dlTplBtn').on('click', function(e){ e.preventDefault(); window.location = API+'?action=download_template'; });
  // 選了導入來源就鎖住「檢視版」上傳欄（後端同樣二擇一，不做只擋前端的半套）；下載版不受影響仍需自行上傳
  $('#ver_fsd_case').on('change', function(){
    const on = !!$(this).val();
    $('#ver_view_file').prop('disabled', on);
    if(on) $('#ver_view_file').val('');
  });
  $('#versionForm').on('submit', function(e){
    e.preventDefault();
    if($('#ver_fsd_case').val() && $('#ver_view_file')[0].files.length){
      alert('檢視版請擇一：上傳檔案，或由表單簽核案件導入。'); return;
    }
    if($('#ver_renum_on').is(':checked')){
      if(!rnValidate()){ ($('#rn_name_only').is(':checked') ? $('#rn_name') : $('#rn_no')).focus(); return; }
      if(!($('#rn_pwd').val()||'').length){ $('#rn_no_err').text('請輸入管理員操作確認密碼'); $('#rn_pwd').focus(); return; }
      const w = rnWant();
      const lines = ['【本次一併變更】'];
      if(w.no){
        const cas = $('#rn_cascade').is(':checked') && $('#rn_cascade_wrap').is(':visible')
                    ? ('\n　底下 '+$('#rn_child_cnt').text()+' 份子文件的編號會一併換成新前綴。') : '';
        lines.push('文件編號：'+(RN?RN.doc.doc_no:'')+'　→　'+($('#rn_no').val()||'').trim().toUpperCase()
                   +'\n所屬部門改為：'+$('#rn_dept option:selected').text()+cas);
      }
      if(w.name) lines.push('文件名稱：'+(RN?RN.doc.doc_name:'')+'　→　'+($('#rn_name').val()||'').trim());
      lines.push('\n舊的編號／名稱之後不會再出現在任何列印上（已印出去的紙本仍是舊的）。\n確定要一併變更嗎？');
      if(!confirm(lines.join('\n'))) return;
    }
    const build = () => {
      const fd = new FormData(document.getElementById('versionForm'));
      // 沒勾「一併變更」時，把那一區的欄位整批拿掉——不拿掉的話空的部門/母文件會被送到後端，
      // 雖然後端看 renumber 旗標不會處理，但留著只會讓之後查問題的人以為有送出改編號
      if(!$('#ver_renum_on').is(':checked')){
        ['renumber','new_doc_no','new_doc_name','new_department_id','new_dept_code','new_parent_doc_id','cascade_children','confirm_password']
          .forEach(k => fd.delete(k));
      } else if($('#rn_name_only').is(':checked')){
        // 只改名稱：編號相關欄位一律不送，後端會沿用現有部門與母文件
        ['new_doc_no','new_department_id','new_dept_code','new_parent_doc_id','cascade_children'].forEach(k => fd.delete(k));
      } else {
        fd.set('new_doc_no', ($('#rn_no').val()||'').trim().toUpperCase());
      }
      return fd;
    };
    /* 版次跳號：後端回 VER_GAP 時當場說明「少了哪一版」，確定要跳就輸入本人登入密碼重送一次。
       刻意不先在前端算一次——規則只留後端一份（鐵律4），前端算一套遲早跟後端對不起來。 */
    const send = (force, pwd) => {
      const fd = build();
      if(force){ fd.set('force_version','1'); fd.set('force_password', pwd||''); }
      NProgress.start();
      $.ajax({url:API+'?action=add_version', type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
       .done(r=>{
         if(r.status!=='success'){
           // 密碼相關的錯誤留在原地讓人重打，不要把整張表關掉（檔案都選好了，關掉要重來）
           if(r.code==='PWD'){ $('#rn_no_err').text(r.message||'操作確認密碼驗證失敗'); $('#rn_pwd').val('').focus(); return; }
           if(r.code==='VER_GAP' || r.code==='VER_GAP_PWD'){
             const p = prompt((r.code==='VER_GAP_PWD' ? ('※ '+(r.message||'密碼錯誤')+'\n\n') : '')
               + '【版次跳號】\n' + (r.gap||r.message||'')
               + '\n\n版次中間跳號之後，之前印出去的紙本與版本履歷會對不起來。\n'
               + '確定要用這個版次，請輸入您自己的登入密碼強制儲存；要改回正確版次請按取消。');
             if(p === null) return;
             send(true, p);
             return;
           }
           alert(r.message||'失敗');
           return;
         }
         $('#versionModal').modal('hide'); loadDocs(true);
         if(r.renumber){
           const rn = r.renumber, msg = ['改版完成。'];
           if(rn.changed_no)   msg.push('文件編號：'+rn.old_doc_no+'　→　'+rn.new_doc_no
                                        +(rn.cascade ? ('（連帶更新 '+rn.cascade+' 份子文件）') : ''));
           if(rn.changed_name) msg.push('文件名稱：'+rn.old_doc_name+'　→　'+rn.new_doc_name);
           msg.push('\n請到「文件制修申請單 → 建議建立」補開一張申請單（清單上會標示變更內容）。');
           alert(msg.join('\n'));
         }
       })
       .fail(()=>alert('請求失敗')).always(()=>NProgress.done());
    };
    send(false, '');
  });

  // （⚙ 下拉的定位處理只留上面那一份，這裡原本有一份一模一樣的，兩份規則遲早走鐘）

  // ── 歷史版本 ──
  // 舊版掃描檔（歷史檔案匯入 views/ADM/archive_import.php 匯入；不影響版次與列印版次）
  const AI_API = '../../src/store/ArchiveImport_API.php';
  let AI_CSRF = '';
  function loadHistScans(docId){
    $('#historyScans').empty();
    $.getJSON(AI_API,{action:'as_hist_list',doc_id:docId}, r=>{
      if(!r.ok || !(r.rows||[]).length) return;
      AI_CSRF = r.csrf || '';
      const groups = {}, order = [];
      r.rows.forEach(x=>{ const k = x.group_key || ('s'+x.id); if(!groups[k]){ groups[k]=[]; order.push(k);} groups[k].push(x); });
      let h = '<h5 style="color:#8A5A2B;font-weight:bold;margin:6px 0;"><i class="fa fa-archive"></i> 歷史掃描檔 <span class="text-muted" style="font-weight:normal;font-size:12px;">（舊版／紀錄等歷史檔案；僅供查閱，不是現行版本）</span></h5>'
        + '<table class="table table-bordered table-condensed"><thead><tr><th>用途</th><th>版次</th><th>日期</th><th>名稱</th><th>檔案</th>'+(r.can_del?'<th>刪除</th>':'')+'</tr></thead><tbody>';
      order.forEach(k=>{
        const g = groups[k], f = g[0];
        const files = g.map((x,i)=>`<a class="btn btn-xs btn-default" href="${AI_API}?action=as_hist_file&id=${x.id}" target="_blank" rel="noopener">${g.length>1?('第'+(i+1)+'頁'):'預覽'}</a>`
          + (canDL?` <a class="btn btn-xs btn-info" href="${AI_API}?action=as_hist_file&id=${x.id}&dl=1">下載</a>`:'')).join(' ');
        const del = r.can_del ? '<td>'+g.map(x=>`<a href="#" class="text-danger hist-scan-del" data-id="${x.id}" title="刪除${esc(x.original_name||'')}"><i class="fa fa-trash"></i></a>`).join(' ')+'</td>' : '';
        h += `<tr><td>${esc((r.purposes||{})[f.purpose]||'-')}</td><td>${esc(f.version_label||'-')}</td><td>${f.file_date?esc(dispDate(f.file_date)):'-'}</td><td>${esc(f.title||f.original_name||'')}</td><td>${files}</td>${del}</tr>`;
      });
      $('#historyScans').html(h+'</tbody></table>');
    });
  }
  $(document).on('click','#historyScans .hist-scan-del', function(e){
    e.preventDefault();
    if(!confirm('確定刪除這個舊版掃描檔？（檔案會一併移除，無法復原）')) return;
    $.post(AI_API,{action:'as_hist_delete',csrf:AI_CSRF,id:$(this).data('id')},r=>{
      if(r.ok) loadHistScans(curHistDocId); else alert(r.error||'刪除失敗');
    },'json').fail(x=>alert((x.responseJSON&&x.responseJSON.error)||'刪除失敗'));
  });
  let curHistDocId = 0, curHistDocName = '', curHistCurVerId = 0, curHistCurVer = '', curHistCurDate = '';
  function openHistory(id, name){
    curHistDocId = id; curHistDocName = name;
    $('#his_doc_name').text(name);
    loadHistScans(id);
    $.getJSON(API+'?action=get_document',{id:id}, r=>{
      if(r.status!=='success'){ alert(r.message); return; }
      const tb=$('#historyBody').empty();
      // 目前版本（可替換檔案的唯一一筆；舊版是已發行紀錄不可替換）
      curHistCurVerId = parseInt(r.data.current_version_id||0,10);
      curHistCurVer   = r.data.current_version||'';
      curHistCurDate  = (r.data.versions||[]).find(v=>v.id==curHistCurVerId)?.revised_date || '';
      (r.data.versions||[]).forEach(v=>{
        const isCur = (v.id==curHistCurVerId);
        // 修訂日期：管理員可就地改（打錯日期不必刪版重建）；其他人唯讀顯示
        const verDateCell = v => window.asPerm.admin
          ? `<input type="date" class="form-control input-sm ver-date" data-ver="${v.id}" data-version="${esc(v.version)}" data-old="${esc(v.revised_date||'')}" value="${esc(v.revised_date||'')}" max="9999-12-31" style="width:135px;padding:2px 4px;height:26px;" title="直接改修訂日期（版本越新、日期必須越晚）">`
          : (v.revised_date ? esc(dispDate(v.revised_date)) : '-');
        // 只有目前版本能替換檔案：傳錯檔當場換掉，不必再開一版
        const repBtn = (which,label)=> (canU && isCur)
          ? ` <label class="btn btn-xs btn-warning" style="margin:0;" title="替換此檔案（僅限目前版本 ${esc(curHistCurVer)}）">${label}<input type="file" class="ver-replace" data-ver="${v.id}" data-which="${which}" style="display:none;"></label>` : '';
        let dl = v.online_primary
          ? '<span class="text-muted" title="此版次以線上版為正本，不需要文件檔">線上版為正本</span>'
          : '<span class="text-muted">無檔（補登）</span>';
        if(v.file_name){
          dl = `<a class="btn btn-xs btn-default" href="${API}?action=download&which=file&version_id=${v.id}&inline=1" target="_blank">預覽</a> `;
          if(canDL) dl += `<a class="btn btn-xs btn-info" href="${API}?action=download&which=file&version_id=${v.id}">下載</a>`;
          dl += repBtn('file','替換');
        } else if(canU && !v.online_primary){
          // 補登缺檔 → 可補上傳（只允許補空缺，不可替換）
          dl = `<label class="btn btn-xs btn-primary" style="margin:0;" title="補上傳此版本的文件檔">補檔<input type="file" class="ver-attach" data-ver="${v.id}" data-which="file" style="display:none;"></label>`;
        }
        // 檢視版：線上預覽用的另一份檔；沒有＝預覽直接用下載版（後端 asVerFile 統一退回）
        let vw = '<span class="text-muted" title="未另外上傳檢視版，線上預覽直接用下載版">同下載版</span>';
        if(v.view_file_name){
          vw = `<a class="btn btn-xs btn-default" href="${API}?action=download&which=view&version_id=${v.id}&inline=1" target="_blank">預覽</a> `;
          if(canDL) vw += `<a class="btn btn-xs btn-info" href="${API}?action=download&which=view&version_id=${v.id}">下載</a>`;
          vw += repBtn('view','替換');
        } else if(v.online_primary){
          // 線上版為正本：檢視版就是唯讀線上版（不必另外補傳檢視版）
          vw = `<a class="btn btn-xs btn-default" href="as_doc_editor.php?version_id=${v.id}&view=1" target="_blank" rel="noopener" title="開啟唯讀線上版">預覽（線上版）</a>`;
        } else if(canU){
          vw += ` <label class="btn btn-xs btn-primary" style="margin:0 0 0 4px;" title="補傳此版本的檢視版（線上預覽會改用它）">補檢視版<input type="file" class="ver-attach" data-ver="${v.id}" data-which="view" style="display:none;"></label>`;
        }
        let af = '<span class="text-muted">無</span>';
        if(v.apply_form_file_name){
          af = `<a class="btn btn-xs btn-default" href="${API}?action=download&which=apply&version_id=${v.id}&inline=1" target="_blank">預覽</a> `;
          if(canDL) af += `<a class="btn btn-xs btn-default" href="${API}?action=download&which=apply&version_id=${v.id}">下載</a>`;
          af += repBtn('apply','替換');
        } else if(canU){
          af = `<label class="btn btn-xs btn-default" style="margin:0;" title="補上傳此版本的制修申請單">補申請單<input type="file" class="ver-attach" data-ver="${v.id}" data-which="apply" style="display:none;"></label>`;
        }
        // 線上文件制、修申請單（2-DC-01-01）自動連結：有線上單就直接給連結，沒有就給「去建立」入口
        if(v.online_apply){
          const oa = v.online_apply, oaSt = {draft:'草稿',submitted:'已送出',approved:'已核准',rejected:'已退回'}[oa.status]||oa.status;
          af += ` <a class="btn btn-xs btn-success" href="javascript:void(0)" onclick="openApplyEmbed(${parseInt(oa.apply_id)||0})"
                    title="此版本已有線上文件制、修申請單（${esc(oa.apply_no||'')}　${esc(dispDate(oa.apply_date))}　${esc(oaSt)}）；點擊直接開啟該筆明細（列印在跳窗內）">線上申請單</a>`;
        } else {
          af += ` <a class="btn btn-xs btn-warning" href="doc_apply.php" target="_blank" rel="noopener"
                    title="此版本尚無線上文件制、修申請單，可到該頁用「建議建立」一次補齊">補線上單</a>`;
        }
        /* 線上版（程序書電子版）：每個版次各有自己的線上內容，所以入口放在版次這一列。
           內容綁版次是刻意的——AS9100 的舊版必須永遠印得出當時的樣子。 */
        let onl;
        if(v.online_primary){
          // 一律先開唯讀版；有編輯權（後端 online_can_edit＝adc_perms）的人另有「編輯」入口
          onl = `<a class="btn btn-xs btn-success" href="as_doc_editor.php?version_id=${v.id}&view=1" target="_blank" rel="noopener"
                   title="這個版次以線上版為正本（唯讀檢視）">線上版</a>`
              + (r.data.online_can_edit ? ` <a class="btn btn-xs btn-warning" href="as_doc_editor.php?version_id=${v.id}" target="_blank" rel="noopener" title="進入編輯畫面">編輯</a>` : '');
        } else if(v.has_online){
          onl = (r.data.online_can_edit || window.asPerm.edit_content)
            ? `<a class="btn btn-xs btn-default" href="as_doc_editor.php?version_id=${v.id}" target="_blank" rel="noopener"
                   title="已有線上內容，但尚未設為此版次的正本（目前仍以 Word／PDF 為準）">草稿</a>`
            : '<span class="text-muted" title="線上內容尚未設為正本">草稿</span>';
        } else if(window.asPerm.edit_content || r.data.online_can_edit){
          onl = `<a class="btn btn-xs btn-primary" href="as_doc_editor.php?version_id=${v.id}" target="_blank" rel="noopener"
                   title="把這個版次做成線上版（可從 Word 匯入文字與表格，流程圖用內建編輯器重畫）">建立</a>`;
        } else {
          onl = '<span class="text-muted">無</span>';
        }

        const verDel = window.asPerm.super_delete
          ? `<td><a href="javascript:void(0)" class="btn btn-xs btn-danger op-ver-del" data-id="${v.id}" data-version="${esc(v.version)}" title="永久刪除此改版紀錄與附件（不可復原）"><i class="fa fa-trash-o"></i></a></td>` : '';
        tb.append(`<tr>
          <td><span class="label label-info">${esc(v.version)}</span></td>
          <td>${esc(v.change_status)||'-'}</td>
          <td>${esc(v.doc_level_snapshot)||'-'}</td>
          <td>${esc(v.dept_name_snapshot)||'-'}</td>
          <td>${verDateCell(v)}</td>
          <td>${esc(v.revised_pages)||'-'}</td>
          <td>${esc(v.revised_summary)||'-'}</td>
          <td>${esc(v.uploaded_by)||'-'}</td>
          <td>${dl}</td><td>${vw}</td><td>${onl}</td><td>${af}</td>${verDel}
        </tr>`);
      });
      if((r.data.versions||[]).length===0) tb.append('<tr><td colspan="12" class="text-center text-muted">無版本</td></tr>');
      // 管理員：批次補建版本入口／超級管理員：補舊版次入口
      $('#hisBatchBtn, #hisOldBtn').remove();
      if(window.asPerm.backfill_old && curHistCurVer){
        $('#historyModal .modal-footer').prepend(`<button type="button" class="btn btn-default pull-left" id="hisOldBtn" style="margin-left:6px;" title="補「比目前版本舊」的歷史版次，不會變動目前版本"><i class="fa fa-history"></i> 補舊版次（超管）</button>`);
      }
      if(window.asPerm.admin){
        $('#historyModal .modal-footer').prepend(`<button type="button" class="btn btn-warning pull-left" id="hisBatchBtn"><i class="fa fa-plus-square"></i> 批次補建版本（管理員）</button>`);
      }
      $('#historyModal').modal('show');
    });
  }
  $('#docTableBody').on('click','.op-hist', function(){
    openHistory($(this).data('id'), $(this).data('name'));
  });
  $(document).on('click','#historyBody .op-ver-del', function(){
    const verId=$(this).data('id'), verName=$(this).data('version');
    if(!confirm(`【永久刪除改版紀錄】版本 ${verName}\n將連同該版附件一併刪除，無法復原！\n若刪的是目前版本，系統會自動改指向次新版本。\n\n確定要繼續？`)) return;
    askSuperPwd('請輸入超級管理員密碼以確認永久刪除此改版紀錄：', pwd=>{
      $.post(API+'?action=delete_version_permanent',{version_id:verId, password:pwd}, r=>{
        if(r.status==='success'){ showToast('已永久刪除該版本'); openHistory(curHistDocId, curHistDocName); loadDocs(true); } else alert(r.message);
      },'json');
    });
  });

  // 版本補檔：選檔即上傳（只允許補空缺）
  $(document).on('change','.ver-attach', function(){
    const f = this.files[0]; if(!f) return;
    const fd = new FormData();
    fd.append('version_id', $(this).data('ver'));
    fd.append('which', $(this).data('which'));
    fd.append('file', f);
    NProgress.start();
    $.ajax({url:API+'?action=version_attach_file', type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
     .done(r=>{
        if(r.status==='success'){ showToast('補檔完成'); openHistory(curHistDocId, curHistDocName); loadDocs(true); }
        else alert(r.message||'失敗');
     })
     .fail(()=>alert('請求失敗')).always(()=>NProgress.done());
  });

  // 修訂日期就地修改（管理員）：版本越新、日期必須越晚，後端以前後版的版本號認定並同樣擋一次
  $(document).on('change','#historyBody .ver-date', function(){
    const $in=$(this), verId=$in.data('ver'), verName=$in.data('version');
    const oldD=$in.data('old')||'', newD=$in.val();
    if(newD===oldD) return;
    if(!newD){ alert('修訂日期不可清空'); $in.val(oldD); return; }
    if(!confirm(`【修改修訂日期】版本 ${verName}\n${oldD?dispDate(oldD):'（無）'} → ${dispDate(newD)}\n\n此日期會影響「依業務日期回推版次」的結果（列印舊單據時要印哪一版）。\n確定要修改？`)){ $in.val(oldD); return; }
    NProgress.start();
    $.post(API+'?action=version_update_date', {version_id:verId, revised_date:newD}, r=>{
      if(r.status==='success'){ showToast(`版本 ${verName} 的修訂日期已改為 ${dispDate(newD)}`); openHistory(curHistDocId, curHistDocName); loadDocs(true); }
      else { alert(r.message||'失敗'); $in.val(oldD); }
    },'json').fail(()=>{ alert('請求失敗'); $in.val(oldD); }).always(()=>NProgress.done());
  });

  // 替換目前版本的檔案：傳錯檔補救（舊版不提供此鈕，後端也只放行目前版本）
  $(document).on('change','.ver-replace', function(){
    const f = this.files[0]; const $in=$(this); if(!f) return;
    const WL = {apply:'制修申請單', view:'檢視版', file:'文件檔（下載版）'};
    const which = $in.data('which'), label = WL[which] || '文件檔';
    if(!confirm(`【替換${label}】目前版本 ${curHistCurVer}\n新檔：${f.name}\n\n舊檔會被刪除且無法復原（僅換檔案，版本號與修訂日期不變）。\n若是「內容改版」請改用「改版」建立新版本。\n\n確定要替換？`)){ $in.val(''); return; }
    const fd = new FormData();
    fd.append('version_id', $in.data('ver'));
    fd.append('which', which);
    fd.append('file', f);
    NProgress.start();
    $.ajax({url:API+'?action=version_replace_file', type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
     .done(r=>{
        if(r.status==='success'){ showToast('已替換'+label); openHistory(curHistDocId, curHistDocName); loadDocs(true); }
        else alert(r.message||'失敗');
     })
     .fail(()=>alert('請求失敗')).always(()=>{ NProgress.done(); $in.val(''); });
  });

  // ══ 廢止／取消廢止（管理員；與刪除是兩種獨立狀態）══
  $('#docTableBody').on('click','.op-obsolete', function(){
    const kids = parseInt($(this).data('kids'))||0;
    $('#ob_doc_id').val($(this).data('id'));
    $('#ob_doc_name').text($(this).data('name'));
    $('#ob_reason').val('');
    $('#obResult').empty();
    $('#ob_with_kids').prop('checked', false);
    $('#ob_kids_box').toggle(kids>0); $('#ob_kids_n').text(kids);
    // 廢止日期預設今天（業務日期；時間戳由後端取 DB 時間，見 ai-rules/21）
    $('#ob_date').val(new Date(Date.now()-new Date().getTimezoneOffset()*60000).toISOString().slice(0,10));
    $('#obsoleteModal').modal('show');
  });
  $('#obSubmit').on('click', function(){
    const id=$('#ob_doc_id').val(), dt=$('#ob_date').val();
    if(!dt){ $('#obResult').html('<div class="alert alert-danger" style="margin-top:8px;">請填寫廢止日期</div>'); return; }
    const $b=$(this).prop('disabled',true); NProgress.start();
    $.post(API+'?action=doc_obsolete', {id:id, obsolete_date:dt, reason:$('#ob_reason').val(),
                                        with_children: $('#ob_with_kids').is(':checked')?'1':'0'}, r=>{
      if(r.status==='success'){
        $('#obsoleteModal').modal('hide');
        showToast('已廢止此文件' + (r.children ? `（含 ${r.children} 份子文件）` : ''));
        loadDocs(true);
        qrObsoleteNotice(r.qr_removed);
      } else { $('#obResult').html(`<div class="alert alert-danger" style="margin-top:8px;">${esc(r.message)}</div>`); }
    },'json').fail(()=>alert('請求失敗')).always(()=>{ NProgress.done(); $b.prop('disabled',false); });
  });
  $('#docTableBody').on('click','.op-unobsolete', function(){
    const id=$(this).data('id');
    if(!confirm(`確定取消廢止「${$(this).data('name')}」？\n取消後這份文件會恢復正常：所有人可依權限開啟檔案，結構總覽也會重新列出。`)) return;
    NProgress.start();
    $.post(API+'?action=doc_unobsolete', {id:id}, r=>{
      if(r.status==='success'){ showToast('已取消廢止'); loadDocs(true); } else alert(r.message||'失敗');
    },'json').fail(()=>alert('請求失敗')).always(()=>NProgress.done());
  });

  // ══ 批次補建版本（管理員）／補舊版次（超管）══
  let vbMode = 'append'; // append=往後接新版（最後一列成為目前版本）｜old=往前補歷史舊版（不動目前版本）
  function vbRowHtml(){
    return `<tr>
      <td><input type="text" class="form-control input-sm vb-ver" placeholder="0.0 / A"></td>
      <td><select class="form-control input-sm vb-st"><option>制訂</option><option selected>修正</option><option>增發</option><option>補發</option></select></td>
      <td><input type="date" class="form-control input-sm vb-date" max="9999-12-31"></td>
      <td><input type="text" class="form-control input-sm vb-pages" list="dlPages" placeholder="點選常用"></td>
      <td><input type="text" class="form-control input-sm vb-sum" list="dlSummary" placeholder="點選常用"></td>
      <td><input type="file" class="vb-file"></td>
      <td class="text-center" style="vertical-align:middle;"><a href="javascript:void(0)" class="vb-del text-danger"><i class="fa fa-trash"></i></a></td>
    </tr>`;
  }

  // 版本表格鍵盤導航：↓＝下一列同欄（最後一列自動加一列）；↑＝上一列同欄，
  // 離開的列若未輸入任何資料且非第一列則自動移除。date 欄攔截原生↑↓改「日」的行為。
  function vbRowEmpty($tr){
    let has = false;
    $tr.find('input[type=text], input[type=date]').each(function(){ if($(this).val() !== '') has = true; });
    const fi = $tr.find('input[type=file]')[0];
    if(fi && fi.files.length) has = true;
    return !has;
  }
  // 通用：多列表格內 ↑↓＝切換上下列同欄（ai-rules/08 規範）。
  // vb 版本表格（有「加一版」按鈕）另支援：末列↓自動加列、↑離開全空列自動移除。
  $(document).on('keydown',
    '#vbRows input, #vbRows select, #fcVerRows input, #fcVerRows select, ' +
    '#fcFormRows input, #batchRows input, #recUploadRows input, #deptCodeList input, #deptCodeList select',
    function(e){
    if(e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    e.preventDefault();
    const $tr = $(this).closest('tr'), $tbody = $tr.closest('tbody');
    const isVb = $tbody.is('#vbRows, #fcVerRows'); // 可增刪列的表格
    const colIdx = $(this).closest('td').index();
    if(e.key === 'ArrowDown'){
      let $next = $tr.next();
      if(!$next.length){
        if(!isVb) return;
        $tbody.append(vbRowHtml()); $next = $tr.next();
      }
      $next.find('td').eq(colIdx).find('input,select').first().trigger('focus');
    } else {
      const $prev = $tr.prev();
      if(!$prev.length) return;
      $prev.find('td').eq(colIdx).find('input,select').first().trigger('focus');
      if(isVb && $tr.index() > 0 && vbRowEmpty($tr)) $tr.remove();
    }
  });
  // 版本列選檔 → 自動以檔案「修改日期」帶入日期欄（已填則不動）
  $(document).on('change', '.vb-file', function(){
    const $d = $(this).closest('tr').find('.vb-date');
    if(this.files[0] && !$d.val()) $d.val(fileDate(this.files[0]));
  });
  function openVerBatch(mode){
    vbMode = mode;
    $('#vb_doc_id').val(curHistDocId);
    $('#vb_doc_name').text(curHistDocName);
    $('#vb_mode_title').text(mode==='old' ? '補舊版次（超級管理員）' : '批次補建版本');
    $('#vb_mode_hint').html(mode==='old'
      ? `補「比目前版本 <b>${esc(curHistCurVer)}</b> 舊」的歷史版次紀錄：<b>目前版本不會被改動</b>，只把漏掉的舊版補回版本歷史（讓依業務日期回推版次時查得到）。<b>填寫順序不拘，系統會自動由舊到新排好</b>；每列的修訂日期必須<b>早於目前版本的修訂日期${curHistCurDate?'（'+esc(dispDate(curHistCurDate))+'）':''}</b>。免制修申請單；檔案可附可不附。`
      : '由上到下＝由舊到新依序建立（版本號必須遞增），最後一列會成為目前版本。前期補件用：免制修申請單；檔案可附可不附（之後可在歷史版本「補檔」）。');
    $('#vbSubmit').html(mode==='old' ? '<i class="fa fa-history"></i> 補入舊版次' : '<i class="fa fa-upload"></i> 依序建立');
    $('#vbRows').empty().append(vbRowHtml());
    $('#vbResult').empty();
    $('#historyModal').modal('hide');
    $('#verBatchModal').modal('show');
  }
  $(document).on('click','#hisBatchBtn', ()=>openVerBatch('append'));
  $(document).on('click','#hisOldBtn',   ()=>openVerBatch('old'));
  $('#vbAddRow').on('click', ()=>$('#vbRows').append(vbRowHtml()));
  $(document).on('click','.vb-del', function(){ $(this).closest('tr').remove(); });
  $('#vbSubmit').on('click', function(){
    const rows=[]; const files=[]; let bad=0;
    $('#vbRows tr').each(function(){
      const ver=$(this).find('.vb-ver').val().trim(), dt=$(this).find('.vb-date').val();
      if(!ver||!dt) bad++;
      rows.push({version:ver, change_status:$(this).find('.vb-st').val(),
        revised_date:dt, revised_pages:$(this).find('.vb-pages').val().trim(),
        revised_summary:$(this).find('.vb-sum').val().trim()});
      files.push($(this).find('.vb-file')[0].files[0]||null);
    });
    if(!rows.length){ alert('請至少加一版'); return; }
    if(bad){ alert(`有 ${bad} 列缺少版本號或日期`); return; }
    const fd=new FormData();
    fd.append('doc_id', $('#vb_doc_id').val());
    fd.append('rows', JSON.stringify(rows));
    files.forEach((f,i)=>{ if(f) fd.append('file_'+i, f); });
    const isOld = (vbMode==='old');
    const $b=$(this).prop('disabled',true); NProgress.start();
    $.ajax({url:API+'?action='+(isOld?'add_old_versions_batch':'add_versions_batch'), type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
     .done(r=>{
        if(r.status==='success'){
          $('#verBatchModal').modal('hide');
          showToast(isOld ? `已補入 ${r.count} 個舊版次：${(r.versions||[]).join('→')}（目前版本仍為 ${r.current_version}）`
                          : `已依序建立 ${r.count} 個版本（目前版本 ${r.current_version}）`);
          loadDocs(true);
        } else { $('#vbResult').html(`<div class="alert alert-danger" style="margin-top:8px;">${esc(r.message)}（全部未寫入，修正後重送）</div>`); }
     })
     .fail(()=>alert('請求失敗')).always(()=>{ NProgress.done(); $b.prop('disabled',false); });
  });

  // ══ 程序書快速建檔（管理員：文件＋全部版本＋底下表單一次建）══
  $('#btnFullCreate').on('click', function(){
    $('#fc_doc_no').val(''); $('#fc_doc_name').val(''); $('#fc_doc_type').val('程序');
    $('#fc_dept').html('<option value="">跨部門</option>'+META.departments.map(d=>`<option value="${d.id}">${esc(d.name)}</option>`).join(''));
    $('#fc_code_sel').hide().empty();
    $('#fcVerRows').empty().append(vbRowHtml());
    $('#fc_form_files').val(''); $('#fcFormRows').empty(); $('#fc_form_date').val('');
    $('#fcResult').empty();
    renderTagPickBox('#fcTagPicker');
    renderTagPickBox('#fcFormTagPicker');
    $('#fullModal').modal('show');
  });
  $('#fcVerAddRow').on('click', ()=>$('#fcVerRows').append(vbRowHtml()));
  // 自動編號（依類別對應階級＋部門；多組代碼顯示選擇器）
  function fcSuggest(){
    const lvMap = {'手冊':'一階','程序':'二階','標準書':'三階'};
    const p = { level: lvMap[$('#fc_doc_type').val()]||'', department_id: $('#fc_dept').val() };
    const selCode = $('#fc_code_sel').is(':visible') ? $('#fc_code_sel').val() : '';
    if(selCode) p.code = selCode;
    if(!p.level || !p.department_id){ alert('請先選類別與部門'); return; }
    $.getJSON(API+'?action=suggest_doc_no', p, r=>{
      if(r.status==='success'){ if(!selCode) $('#fc_code_sel').hide().empty(); $('#fc_doc_no').val(r.doc_no); }
      else if(r.status==='choose'){
        const sel=$('#fc_code_sel').empty().show();
        (r.options||[]).forEach(o=>sel.append(`<option value="${esc(o.code)}" data-no="${esc(o.doc_no)}">${esc(o.code)}${o.label?'（'+esc(o.label)+'）':''} → ${esc(o.doc_no)}</option>`));
        $('#fc_doc_no').val(sel.find('option:first').data('no')||'');
      } else alert(r.message||'無法產生編號');
    });
  }
  $('#fcAutoNo').on('click', fcSuggest);
  $('#fc_code_sel').on('change', function(){ $('#fc_doc_no').val($(this).find('option:selected').data('no')||''); });
  // 快速建檔：編號含部門代碼 → 自動設定部門並反灰（如 2-GM-06 → 總經理室）
  $('#fc_doc_no').on('blur', function(){ syncDeptFromDocNo($(this).val(), $('#fc_dept'), null); });
  // 快速建檔：版本首列或單筆選檔 → 檔案修改日期帶入
  $('#doc_file').on('change', function(){ if(this.files[0] && !$('#doc_revised_date').val()) $('#doc_revised_date').val(fileDate(this.files[0])); });
  $('#ver_file').on('change', function(){ if(this.files[0] && !$('#ver_revised_date').val()) $('#ver_revised_date').val(fileDate(this.files[0])); });
  // 表單檔案選取 → 逐列（檔名拆解優先；編號拆不出時 = 程序書編號-01 遞增）
  $('#fc_form_files').on('change', function(){
    const tb=$('#fcFormRows').empty();
    const d = $('#fc_form_date').val()||'';
    const baseNo = $('#fc_doc_no').val().trim();
    let seq = 1;
    for(let i=0;i<this.files.length;i++){
      const fn = this.files[i].name;
      const nameNoExt = fn.replace(/\.[^.]+$/,'');
      const parsed = parseDocFilename(nameNoExt);
      const no = parsed ? parsed.doc_no : (baseNo ? baseNo+'-'+String(seq++).padStart(2,'0') : '');
      const nm = parsed ? parsed.doc_name : nameNoExt;
      const rowDate = d || fileDate(this.files[i]); // 共同日期優先，否則用檔案修改日期
      tb.append(`<tr data-fidx="${i}">
        <td style="vertical-align:middle;">${esc(fn)}${parsed?' <i class="fa fa-magic text-success" title="已由檔名拆解"></i>':''}</td>
        <td><input type="text" class="form-control input-sm fcf-no" value="${esc(no)}"></td>
        <td><input type="text" class="form-control input-sm fcf-name" value="${esc(nm)}"></td>
        <td><input type="text" class="form-control input-sm fcf-ver" placeholder="可空"></td>
        <td><input type="date" class="form-control input-sm fcf-date" value="${rowDate}" max="9999-12-31"></td>
        <td><input type="text" class="form-control input-sm fcf-sum" list="dlSummary" placeholder="如：新訂"></td>
        <td class="text-center" style="vertical-align:middle;"><a href="javascript:void(0)" class="fcf-del text-danger" title="移除此列（選錯的附件）"><i class="fa fa-trash"></i></a></td>
      </tr>`);
    }
  });
  $('#fc_form_date').on('change', function(){ $('.fcf-date').val($(this).val()); });
  $(document).on('click','.fcf-del', function(){ $(this).closest('tr').remove(); });
  $('#fcSubmit').on('click', function(){
    const docNo=$('#fc_doc_no').val().trim(), docName=$('#fc_doc_name').val().trim();
    if(!docNo||!docName){ alert('文件編號與名稱必填'); return; }
    const vers=[]; const vfiles=[]; let badV=0;
    $('#fcVerRows tr').each(function(){
      const ver=$(this).find('.vb-ver').val().trim(), dt=$(this).find('.vb-date').val();
      if(!ver||!dt) badV++;
      vers.push({version:ver, change_status:$(this).find('.vb-st').val(),
        revised_date:dt, revised_pages:$(this).find('.vb-pages').val().trim(),
        revised_summary:$(this).find('.vb-sum').val().trim()});
      vfiles.push($(this).find('.vb-file')[0].files[0]||null);
    });
    if(!vers.length){ alert('至少要有一個版本'); return; }
    if(badV){ alert(`版本有 ${badV} 列缺少版本號或日期`); return; }
    const forms=[]; const formFidx=[]; const ffiles=$('#fc_form_files')[0].files; let badF=0;
    $('#fcFormRows tr').each(function(){
      const no=$(this).find('.fcf-no').val().trim(), nm=$(this).find('.fcf-name').val().trim(), dt=$(this).find('.fcf-date').val();
      if(!no||!nm||!dt) badF++;
      forms.push({doc_no:no, doc_name:nm, version:$(this).find('.fcf-ver').val().trim(),
        revised_date:dt, revised_summary:$(this).find('.fcf-sum').val().trim(),
        tag_ids: tagPickIds('#fcFormTagPicker')});
      formFidx.push($(this).data('fidx')); // 對應原始選檔索引（刪列後仍正確）
    });
    if(badF){ alert(`表單有 ${badF} 列缺少編號/名稱/日期`); return; }
    const fd=new FormData();
    fd.append('doc_no', docNo); fd.append('doc_name', docName);
    fd.append('doc_type', $('#fc_doc_type').val());
    fd.append('doc_level', {'手冊':'一階','程序':'二階','標準書':'三階'}[$('#fc_doc_type').val()]||'二階');
    fd.append('department_id', $('#fc_dept').val());
    fd.append('tag_ids', tagPickIds('#fcTagPicker').join(','));
    fd.append('versions', JSON.stringify(vers));
    fd.append('forms', JSON.stringify(forms));
    vfiles.forEach((f,i)=>{ if(f) fd.append('vfile_'+i, f); });
    formFidx.forEach((fi,i)=>{ const f=ffiles[fi]; if(f) fd.append('ffile_'+i, f); });
    const $b=$(this).prop('disabled',true); NProgress.start();
    $.ajax({url:API+'?action=create_document_full', type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
     .done(r=>{
        if(r.status==='success'){
          $('#fullModal').modal('hide');
          showToast(`已建立 ${r.doc_no}：${r.versions} 個版本＋${r.forms} 張表單`);
          // 直接進入該程序書的表單檢視
          $('#searchKw').val(''); $('#filterLevel').val(''); $('#filterDept').val('');
          activeTagId = 0; renderTagFilter();
          activeParentId = r.doc_id; activeParentNo = r.doc_no;
          loadMeta(loadDocs);
        } else { $('#fcResult').html(`<div class="alert alert-danger" style="margin-top:8px;">${esc(r.message)}（整批未寫入，修正後重送）</div>`); }
     })
     .fail(()=>alert('請求失敗')).always(()=>{ NProgress.done(); $b.prop('disabled',false); });
  });

  // ── 刪除 / 還原 ──
  $('#docTableBody').on('click','.op-del', function(){
    if(!confirm('刪除文件需經「全站管理員」同意。\n（全站管理員本人會直接刪除；其他人會送出申請並通知全站管理員。舊版與檔案仍會保留，可於「顯示已刪除」中還原）\n\n確定要繼續？')) return;
    $.post(API+'?action=delete_document',{id:$(this).data('id')}, r=>{
      if(r.status==='success'){ if(r.message) alert(r.message); loadDocs(true); loadDelReqs(); } else alert(r.message);
    },'json');
  });
  // 全站管理員：待同意的刪除申請
  function loadDelReqs(){
    $('#delReqBar').remove();
    $.getJSON(API+'?action=delete_req_list', r=>{
      if(!r || r.status!=='success' || !(r.rows||[]).length) return;
      let h = '<div id="delReqBar" class="alert alert-warning" style="margin:8px 0;"><strong>有 '+r.rows.length+' 份文件的刪除申請待您同意：</strong><ul style="margin:6px 0 0;padding-left:18px;">';
      r.rows.forEach(x=>{
        h += `<li>${esc(x.doc_no)} ${esc(x.doc_name)}（${esc(x.requester||'')} 於 ${esc(String(x.requested_at||'').slice(0,16))} 申請） `
          + `<a href="javascript:void(0)" class="delreq-ok" data-id="${x.id}">同意刪除</a>　<a href="javascript:void(0)" class="delreq-no" data-id="${x.id}" style="color:#d9534f;">退回</a></li>`;
      });
      $('#docTableBody').closest('table').before(h+'</ul></div>');
    });
  }
  $(document).on('click','.delreq-ok,.delreq-no', function(){
    const ok = $(this).hasClass('delreq-ok');
    if(!confirm(ok?'同意後文件會被刪除（可於「顯示已刪除」還原），確定？':'確定退回此刪除申請？')) return;
    $.post(API+'?action=delete_req_decide',{id:$(this).data('id'),decision:ok?'approved':'rejected'}, r=>{
      alert(r.message||''); loadDocs(true); loadDelReqs();
    },'json');
  });
  $(function(){ setTimeout(loadDelReqs, 600); });
  $('#docTableBody').on('click','.op-restore', function(){
    $.post(API+'?action=restore_document',{id:$(this).data('id')}, r=>{ if(r.status==='success') loadDocs(true); else alert(r.message); },'json');
  });
  // 超級管理員密碼確認（永久刪除用，密碼一律用 password 欄位遮罩顯示，不用 window.prompt 明碼）
  function askSuperPwd(msg, onConfirm){
    $('#superPwdMsg').text(msg); $('#superPwdInput').val(''); $('#superPwdErr').text('');
    $('#superPwdModal').data('onConfirm', onConfirm).modal('show');
    setTimeout(()=>$('#superPwdInput').trigger('focus'), 300);
  }
  $('#superPwdOk').on('click', function(){
    const pwd = $('#superPwdInput').val();
    if(!pwd){ $('#superPwdErr').text('請輸入密碼'); return; }
    const cb = $('#superPwdModal').data('onConfirm');
    $('#superPwdModal').modal('hide');
    if(cb) cb(pwd);
  });
  $('#superPwdInput').on('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); $('#superPwdOk').trigger('click'); } });

  $('#docTableBody').on('click','.op-del-permanent', function(){
    const id=$(this).data('id'), name=$(this).data('name');
    if(!confirm(`【永久刪除】${name}\n將連同所有改版紀錄與檔案一併刪除，無法復原！\n（僅限傳錯文件時使用，若已被其他資料引用會被系統擋下）\n\n確定要繼續？`)) return;
    askSuperPwd('請輸入超級管理員密碼以確認永久刪除文件：', pwd=>{
      $.post(API+'?action=delete_document_permanent',{id, password:pwd}, r=>{
        if(r.status==='success'){ showToast('已永久刪除'); loadDocs(true); } else alert(r.message);
      },'json');
    });
  });

  // ── 權限設定 ──
  function permRowHtml(row){
    row = row||{perm_type:'position',can_read:1};
    const depOpts = '<option value="">請選擇部門</option>'+META.departments.map(d=>`<option value="${d.id}" ${row.department_id==d.id?'selected':''}>${esc(d.name)}</option>`).join('');
    const posOpts = '<option value="">請選擇職稱</option>'+META.positions.map(p=>`<option value="${p.id}" ${row.position_id==p.id?'selected':''}>${esc(p.name)}</option>`).join('');
    const lvlOpts = '<option value="">層級以上</option>'+[1,2,3].map(l=>`<option value="${l}" ${row.min_level==l?'selected':''}>${l} 階主管以上</option>`).join('');
    const isLevel = row.perm_type==='level';
    return `<tr class="perm-row">
      <td><select class="form-control input-sm perm-type">
            <option value="position" ${!isLevel?'selected':''}>指定職稱</option>
            <option value="level" ${isLevel?'selected':''}>層級以上</option></select></td>
      <td><select class="form-control input-sm perm-dept">${depOpts}</select></td>
      <td>
        <select class="form-control input-sm perm-pos" style="${isLevel?'display:none;':''}">${posOpts}</select>
        <select class="form-control input-sm perm-lvl" style="${isLevel?'':'display:none;'}">${lvlOpts}</select>
      </td>
      <td class="text-center"><input type="checkbox" class="perm-read" ${row.can_read==1?'checked':''}></td>
      <td class="text-center"><input type="checkbox" class="perm-download" ${row.can_download==1?'checked':''}></td>
      <td class="text-center"><input type="checkbox" class="perm-update" ${row.can_update==1?'checked':''}></td>
      <td class="text-center"><input type="checkbox" class="perm-delete" ${row.can_delete==1?'checked':''}></td>
      <td class="text-center"><button class="btn btn-xs btn-danger perm-remove"><i class="fa fa-trash"></i></button></td>
    </tr>`;
  }
  // ── 文件備註（⚙ → 文件備註）：走共用富文字編輯器 eg_richtext.js ──
  // 編輯器只建立一次（attach 會重寫容器內容，重複 attach 會把工具列疊上去）
  function remarkEditor(){
    return EGRichText.of('#docRemarkEditor')
        || EGRichText.attach('#docRemarkEditor', {
             maxLen: 2000,
             placeholder: '例如：本文件自 2026-08-21 起停用，請改用 2-QC-01-05'
           });
  }
  $('#docTableBody').on('click','.op-remark', function(){
    const id = $(this).data('id');
    $('#rmk_doc_id').val(id);
    $('#rmk_doc_title').text($(this).data('no') + '　' + $(this).data('name'));
    // 點開即刷新（ai-rules/08 第六節）：不要拿清單快取的舊備註給人接著改，
    // 否則兩個管理員同時開著，後存的會把先存的整段蓋掉。
    $.getJSON(API+'?action=get_document', {id:id}, r=>{
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      remarkEditor().set(r.data.remark_html || '');
      $('#remarkModal').modal('show');
    });
  });
  $('#btnRemarkClear').on('click', function(){
    if(!confirm('確定清空這份文件的備註？')) return;
    remarkEditor().set('');
    remarkEditor().focus();
  });
  $('#btnRemarkSave').on('click', function(){
    const api = remarkEditor();
    if(api.over()){ alert('備註超過 '+api.maxLen+' 字，請精簡後再存檔。'); return; }
    NProgress.start();
    $.post(API+'?action=save_doc_remark', {id:$('#rmk_doc_id').val(), remark_html:api.get()}, null, 'json')
     .done(r=>{
        if(r.status==='success'){ $('#remarkModal').modal('hide'); showToast('備註已儲存'); loadDocs(); }
        else alert(r.message||'儲存失敗');
     })
     .fail(()=>alert('請求失敗')).always(()=>NProgress.done());
  });

  // ── 作業項目（⚙ → 作業項目）：一份文件實務上在做哪幾件事，內部稽核的條文題庫會挑用 ──
  function taskRowHtml(v){
    return `<div class="input-group" style="margin-bottom:4px;">
      <input type="text" class="form-control task-in" maxlength="30" value="${esc(v||'')}" placeholder="例：品管檢測">
      <span class="input-group-btn"><button type="button" class="btn btn-default task-del" title="移除這一個"><i class="fa fa-times"></i></button></span>
    </div>`;
  }
  $('#docTableBody').on('click','.op-task', function(){
    const id = $(this).data('id');
    $('#task_doc_id').val(id);
    $('#task_doc_title').text($(this).data('no') + '　' + $(this).data('name'));
    $('#taskErr,#taskUsed').text('');
    // 點開即刷新（ai-rules/08 第六節）：不要拿清單快取的舊資料給人接著改
    $.getJSON(API+'?action=doc_task_list', {doc_id:id}, r=>{
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      const rows = (r.data||[]).map(t=>taskRowHtml(t.task_name)).join('');
      $('#taskRows').html(rows || taskRowHtml(''));
      $('#taskModal').modal('show');
    });
  });
  $('#btnTaskAdd').on('click', function(){ $('#taskRows').append(taskRowHtml('')); $('#taskRows .task-in').last().focus(); });
  $('#taskRows').on('click','.task-del', function(){
    $(this).closest('.input-group').remove();
    if(!$('#taskRows .task-in').length) $('#taskRows').append(taskRowHtml(''));
  });
  // 即時擋重複（後端 eg_asdoc_tasks_save 也會自己去重＝鐵律8，這裡只是讓人當場看得到）
  $('#taskRows').on('input','.task-in', function(){
    const seen = {}; let dup = '';
    $('#taskRows .task-in').each(function(){
      const v = $(this).val().trim();
      if(!v) { $(this).css('border-color',''); return; }
      if(seen[v]){ dup = v; $(this).css('border-color','#DD5138'); } else { seen[v]=1; $(this).css('border-color',''); }
    });
    $('#taskErr').text(dup ? ('「'+dup+'」重複了，重複的會自動只留一個') : '');
  });
  $('#btnTaskSave').on('click', function(){
    const names = $('#taskRows .task-in').map(function(){ return $(this).val().trim(); }).get().filter(Boolean);
    if(names.length > 30){ $('#taskErr').text('一份文件最多 30 個作業項目'); return; }
    NProgress.start();
    $.post(API+'?action=save_doc_tasks', {doc_id:$('#task_doc_id').val(), tasks:JSON.stringify(names)}, null, 'json')
     .done(r=>{
        if(r.status!=='success'){ alert(r.message||'儲存失敗'); return; }
        $('#taskModal').modal('hide');
        // 刪掉的項目會連帶解除內部稽核那邊已經挑好的對應，一定要講出來（默默解除等於資料悄悄少掉）
        showToast('作業項目已儲存' + (r.unlinked ? ('；同時解除了 '+r.unlinked+' 筆內稽條文的對應') : ''));
        loadDocs();
     })
     .fail(()=>alert('請求失敗')).always(()=>NProgress.done());
  });

  $('#docTableBody').on('click','.op-perm', function(){
    const id=$(this).data('id'); $('#perm_doc_id').val(id); $('#perm_doc_name').text($(this).data('name'));
    $.getJSON(API+'?action=get_perms',{doc_id:id}, r=>{
      const tb=$('#permBody').empty();
      (r.data||[]).forEach(row=>tb.append(permRowHtml(row)));
      $('#permModal').modal('show');
    });
  });
  $('#permAddRow').on('click', ()=>$('#permBody').append(permRowHtml()));
  $('#permBody').on('click','.perm-remove', function(){ $(this).closest('tr').remove(); });
  $('#permBody').on('change','.perm-type', function(){
    const tr=$(this).closest('tr'); const lvl=$(this).val()==='level';
    tr.find('.perm-pos').toggle(!lvl); tr.find('.perm-lvl').toggle(lvl);
  });
  $('#permSave').on('click', function(){
    const rows=[];
    $('#permBody tr').each(function(){
      const tr=$(this);
      rows.push({
        perm_type: tr.find('.perm-type').val(),
        department_id: tr.find('.perm-dept').val(),
        position_id: tr.find('.perm-pos').val(),
        min_level: tr.find('.perm-lvl').val(),
        can_read: tr.find('.perm-read').is(':checked')?1:0,
        can_download: tr.find('.perm-download').is(':checked')?1:0,
        can_update: tr.find('.perm-update').is(':checked')?1:0,
        can_delete: tr.find('.perm-delete').is(':checked')?1:0
      });
    });
    $.post(API+'?action=save_perms', {doc_id:$('#perm_doc_id').val(), rows:JSON.stringify(rows)}, r=>{
      if(r.status==='success'){ $('#permModal').modal('hide'); } else alert(r.message);
    },'json');
  });

  // ── 標籤管理 ──
  function loadTagList(){
    $.getJSON(API+'?action=list_tags', r=>{
      const tb=$('#tagList').empty();
      (r.data||[]).forEach(t=>{
        tb.append(`<tr>
          <td><span class="tag-chip" style="background:${esc(t.color)};">${esc(t.name)}</span></td>
          <td class="text-muted">排序 ${esc(t.sort_order)}</td>
          <td class="text-right">
            <button class="btn btn-xs btn-info tag-edit" data-id="${t.id}" data-name="${esc(t.name)}" data-color="${esc(t.color)}" data-sort="${esc(t.sort_order)}">編輯</button>
            <button class="btn btn-xs btn-danger tag-del" data-id="${t.id}">刪除</button>
          </td></tr>`);
      });
      META.tags = r.data||[]; renderTagFilter();
    });
  }
  $('#btnTags').on('click', ()=>{ loadTagList(); $('#tag_name').val(''); $('#tagAdd').data('edit',''); $('#tagAdd').text('新增'); $('#tagModal').modal('show'); });
  $('#tagAdd').on('click', function(){
    const name=$('#tag_name').val().trim(); if(!name){ alert('請輸入標籤名稱'); return; }
    const editId=$(this).data('edit');
    const action = editId ? 'update_tag':'add_tag';
    const data={name:name,color:$('#tag_color').val(),sort_order:$('#tag_sort').val()};
    if(editId) data.id=editId;
    $.post(API+'?action='+action, data, r=>{
      if(r.status==='success'){ $('#tag_name').val(''); $('#tagAdd').data('edit','').text('新增'); loadTagList(); } else alert(r.message);
    },'json');
  });
  $('#tagList').on('click','.tag-edit', function(){
    $('#tag_name').val($(this).data('name')); $('#tag_color').val($(this).data('color')); $('#tag_sort').val($(this).data('sort'));
    $('#tagAdd').data('edit',$(this).data('id')).text('更新');
  });
  $('#tagList').on('click','.tag-del', function(){
    if(!confirm('刪除此標籤？（文件上的此標籤關聯也會移除）')) return;
    $.post(API+'?action=delete_tag',{id:$(this).data('id')}, r=>{ if(r.status==='success') loadTagList(); else alert(r.message); },'json');
  });

  // ── 批次上傳 ──
  $('#btnBatchAdd').on('click', function(){
    $('#batch_parent').html('<option value="">— 無 —</option>'+(META.parents||[]).map(p=>`<option value="${p.id}">${esc(p.doc_no)}｜${esc(p.doc_name)}</option>`).join(''));
    $('#batch_dept').html('<option value="">跨部門</option>'+META.departments.map(d=>`<option value="${d.id}">${esc(d.name)}</option>`).join(''));
    $('#batch_files').val(''); $('#batchRows').empty(); $('#batchResult').empty(); $('#batchCodeWrap').hide();
    renderTagPickBox('#batchTagPicker');
    syncLevelFromType($('#batch_type'), $('#batch_level'));
    syncParentByType($('#batch_type'), $('#batch_parent'), $('#batch_dept'));
    $('#batchModal').modal('show');
  });
  $('#batch_type').on('change', function(){
    syncLevelFromType($('#batch_type'), $('#batch_level'));
    syncParentByType($('#batch_type'), $('#batch_parent'), $('#batch_dept'));
    $('#batchCodeWrap').hide();
    if($('#batch_files')[0].files.length) batchSuggest(); // 階級變了，編號建議重算
  });

  // 檔名自動拆解：「2-GM-02-01-專案計劃需求表」→ 編號 2-GM-02-01 + 名稱 專案計劃需求表。
  // 規則：首段=階數(1碼數字)、次段=部門代碼(英文)、後續連續數字段皆屬編號；
  // 第一個非純數字段起=文件名稱。拆不出來回 null（改用順序遞增建議號、名稱=整個檔名）。
  function parseDocFilename(nameNoExt){
    const segs = nameNoExt.split('-');
    if(segs.length < 3) return null;
    if(!/^\d$/.test(segs[0]) || !/^[A-Za-z]+$/.test(segs[1])) return null;
    let i = 2;
    while(i < segs.length && /^\d+$/.test(segs[i])) i++;
    if(i === 2 || i >= segs.length) return null; // 沒有流水號、或整串都是編號沒名稱
    return { doc_no: segs.slice(0,i).join('-'), doc_name: segs.slice(i).join('-') };
  }

  // 選檔後建立逐檔設定列：優先用檔名拆解；拆不出的才用自動遞增建議號。逐列可改 版本/日期。
  function batchGenRows(startNo){
    const files = $('#batch_files')[0].files; const tb = $('#batchRows').empty();
    let base='', num=0, pad=2;
    if(startNo){
      const m = startNo.match(/^(.*-)(\d+)$/);
      if(m){ base=m[1]; num=parseInt(m[2]); pad=m[2].length; }
    }
    const defVer = $('#batch_version').val().trim();
    const defDate = $('#batch_date').val() || '';
    let seq = 0; // 只有「拆不出編號」的檔案才消耗遞增序號
    for(let i=0;i<files.length;i++){
      const fn = files[i].name;
      const nameNoExt = fn.replace(/\.[^.]+$/,'');
      const parsed = parseDocFilename(nameNoExt);
      const sugNo = parsed ? parsed.doc_no : (base ? base+String(num+seq++).padStart(pad,'0') : '');
      const sugName = parsed ? parsed.doc_name : nameNoExt;
      const rowDate = defDate || fileDate(files[i]); // 共同日期優先，否則用檔案修改日期
      tb.append(`<tr data-fidx="${i}">
        <td style="vertical-align:middle;">${esc(fn)}${parsed?' <i class="fa fa-magic text-success" title="已由檔名自動拆解編號/名稱"></i>':''}</td>
        <td><input type="text" class="form-control input-sm b-no" value="${esc(sugNo)}"></td>
        <td><input type="text" class="form-control input-sm b-name" value="${esc(sugName)}"></td>
        <td><input type="text" class="form-control input-sm b-ver" value="${esc(defVer)}" placeholder="表單可空"></td>
        <td><input type="date" class="form-control input-sm b-date" value="${rowDate}" max="9999-12-31"></td>
        <td><input type="text" class="form-control input-sm b-sum" list="dlSummary" placeholder="如：新訂"></td>
        <td><input type="file" class="b-apply"></td>
        <td class="text-center" style="vertical-align:middle;"><a href="javascript:void(0)" class="b-del text-danger" title="移除此列（選錯的附件）"><i class="fa fa-trash"></i></a></td>
      </tr>`);
    }
  }
  // 共同預設值變更 → 套用到所有列
  $('#batch_version').on('change', function(){ $('.b-ver').val($(this).val().trim()); });
  $('#batch_date').on('change', function(){ $('.b-date').val($(this).val()); });
  function batchSuggest(){
    const files = $('#batch_files')[0].files;
    if(!files.length){ $('#batchRows').empty(); return; }
    const p = { level: $('#batch_level').val(), department_id: $('#batch_dept').val(), parent_doc_id: $('#batch_parent').val() };
    const selCode = $('#batchCodeWrap').is(':visible') ? $('#batch_code_sel').val() : '';
    if(selCode) p.code = selCode;
    $.getJSON(API+'?action=suggest_doc_no', p, r=>{
      if(r.status==='success'){
        if(!selCode) $('#batchCodeWrap').hide();
        batchGenRows(r.doc_no);
      } else if(r.status==='choose'){
        const sel=$('#batch_code_sel').empty();
        (r.options||[]).forEach(o=>sel.append(`<option value="${esc(o.code)}" data-no="${esc(o.doc_no)}">${esc(o.code)}${o.label?'（'+esc(o.label)+'）':''} → ${esc(o.doc_no)} 起</option>`));
        $('#batchCodeWrap').show();
        batchGenRows(sel.find('option:first').data('no')||'');
      } else {
        batchGenRows('');
      }
    });
  }
  $('#batch_files').on('change', batchSuggest);
  $('#batch_code_sel').on('change', function(){ batchGenRows($(this).find('option:selected').data('no')||''); });
  // 批次：選母文件 → 自動帶入母文件的所屬部門並鎖定（未選時開放）
  $('#batch_parent').on('change', function(){
    syncDeptFromParent($('#batch_parent'), $('#batch_dept'));
  });
  // 共同設定變動時若已選檔，重新產生編號建議
  $('#batch_parent,#batch_level,#batch_dept').on('change', ()=>{ $('#batchCodeWrap').hide(); if($('#batch_files')[0].files.length) batchSuggest(); });

  $(document).on('click','.b-del', function(){ $(this).closest('tr').remove(); });
  $('#batchSubmit').on('click', function(){
    const files = $('#batch_files')[0].files;
    if(!$('#batchRows tr').length){ alert('請先選擇檔案'); return; }
    const isForm = $('#batch_type').val()==='表單';
    const rows=[]; const applies=[]; const fidxs=[]; let bad=0, badVer=0, badDate=0;
    $('#batchRows tr').each(function(){
      const no=$(this).find('.b-no').val().trim(), nm=$(this).find('.b-name').val().trim();
      const ver=$(this).find('.b-ver').val().trim(), dt=$(this).find('.b-date').val();
      if(!no||!nm) bad++;
      if(!ver && !isForm) badVer++;
      if(!dt) badDate++;
      rows.push({
        doc_no:no, doc_name:nm,
        doc_type:$('#batch_type').val(), doc_level:$('#batch_level').val(),
        department_id:$('#batch_dept').val(), parent_doc_id:$('#batch_parent').val(),
        version:ver, change_status:'制訂',
        revised_date:dt, revised_pages:'', revised_summary:$(this).find('.b-sum').val().trim(),
        tag_ids: tagPickIds('#batchTagPicker')
      });
      fidxs.push($(this).data('fidx'));                          // 對應原始選檔索引（刪列後仍正確）
      applies.push($(this).find('.b-apply')[0].files[0]||null);  // 逐列申請單
    });
    if(bad){ alert(`有 ${bad} 列缺少編號或名稱`); return; }
    if(badVer){ alert(`有 ${badVer} 列缺少版本號（僅表單類別可不填）`); return; }
    if(badDate){ alert(`有 ${badDate} 列缺少修訂日期`); return; }
    const fd = new FormData();
    fd.append('rows', JSON.stringify(rows));
    fidxs.forEach((fi,i)=>{
      const f=files[fi]; if(f) fd.append('file_'+i, f);
      if(applies[i]) fd.append('apply_'+i, applies[i]);
    });
    const $b=$(this).prop('disabled',true);
    NProgress.start();
    $.ajax({url:API+'?action=create_documents_batch', type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
     .done(r=>{
        if(r.status!=='success'){ alert(r.message||'失敗'); return; }
        const fails = (r.results||[]).filter(x=>!x.success);
        if(fails.length===0){
          // 全部成功：關窗 + 提示 + 自動篩選出剛上傳的文件
          $('#batchModal').modal('hide');
          showToast(`批次上傳完成：成功 ${r.ok} 筆`);
          $('#searchKw').val(''); $('#filterLevel').val(''); $('#filterDept').val('');
          activeTagId = 0; renderTagFilter();
          const pid = $('#batch_parent').val();
          if(pid){
            // 有母文件 → 直接進入該母文件的表單檢視
            activeParentId = parseInt(pid)||0;
            activeParentNo = $('#batch_parent option:selected').text().split('｜')[0]||'';
          } else {
            // 無母文件 → 用這批編號的共同前綴當搜尋條件
            activeParentId = 0; activeParentNo = '';
            const okNos = rows.filter((x,i)=>r.results[i] && r.results[i].success).map(x=>x.doc_no);
            let lcp = okNos[0]||'';
            for(const n of okNos){ while(lcp && !n.startsWith(lcp)) lcp = lcp.slice(0,-1); }
            if(lcp.length >= 4) $('#searchKw').val(lcp);
          }
          loadMeta(loadDocs);
        } else {
          // 部分失敗：留在跳窗顯示明細供補救
          let html = `<div class="alert alert-warning">完成：成功 ${r.ok} / ${r.total} 筆，失敗列請修正後重新上傳</div>`;
          html += '<ul style="color:#a94442;">'+fails.map(f=>`<li>${esc(f.doc_no||('第'+(f.index+1)+'列'))}：${esc(f.message)}</li>`).join('')+'</ul>';
          $('#batchResult').html(html);
          loadMeta(loadDocs);
        }
     })
     .fail(()=>alert('請求失敗')).always(()=>{ NProgress.done(); $b.prop('disabled',false); });
  });

  // ── 表單填寫紀錄（品質紀錄） ──
  let recPage = 1;
  function loadRecords(docId, page){
    recPage = page||1;
    $.getJSON(API+'?action=form_records_list', {doc_id:docId, page:recPage, page_size:10}, r=>{
      if(r.status!=='success'){ alert(r.message||'讀取失敗'); return; }
      $('#rec_doc_name').text(r.doc.doc_no+'｜'+r.doc.doc_name);
      const isForm = r.doc.doc_type==='表單';
      // 表單=填寫紀錄；其他文件=留存附件（無編號僅保存）。電子化連結僅表單適用。
      $('#recordModal .modal-title').contents().first()[0].textContent = (isForm?'填寫紀錄':'留存附件（無編號）')+' － ';
      $('#recPaperTitle').text(isForm ? '填寫紀錄' : '留存檔案（無編號，僅保存）');
      $('#rec_linked_module').val(r.doc.linked_module||'');
      $('#recLinkedWrap').toggle(canS && isForm);
      // 已連結的電子化模組（CAR／品質異常）：開單結果已併進下方同一份清單，這裡只留前往模組頁的入口
      if(r.module_link){
        $('#recModuleLink').show();
        $('#recModuleName').text(r.module_link.name);
        $('#recModuleUrl').attr('href', r.module_link.url);
      } else { $('#recModuleLink').hide(); }
      // 合併清單：紙本上傳／表單簽核設計器（含補案件）／審核表單／電子化模組，一律依日期新→舊
      $('#recPaperInfo').text(`共 ${r.total} 筆`);
      const docIdNow = $('#rec_doc_id').val();
      const tb=$('#recPaperBody').empty();
      (r.records||[]).forEach(x=>{
        // 預覽一律在本頁的跳窗內開（2026-09-11 使用者要求）：不跳去別的頁面、可縮放、可直接列印。
        // pvOpen(來源型態, 網址, 標題, 下載網址)；'html'＝可縮放的排版預覽，'file'＝PDF／圖檔交給瀏覽器檢視器。
        const pv = (kind,url,dl)=>`<button class="btn btn-xs btn-default rec-pv" data-kind="${kind}" data-url="${esc(url)}"`
          + (dl?` data-dl="${esc(dl)}"`:'') + ` data-title="${esc(x.src_name+'｜'+(x.title||''))}">預覽</button> `;
        let op='';
        if(x.src==='paper'){
          op  = pv('file', `${API}?action=form_record_download&id=${x.id}&inline=1`, canDL?`${API}?action=form_record_download&id=${x.id}`:'');
          if(canDL) op += `<a class="btn btn-xs btn-info" href="${API}?action=form_record_download&id=${x.id}">下載</a> `;
          if(canD)  op += `<button class="btn btn-xs btn-danger rec-del" data-id="${x.id}">刪</button>`;
        } else if(x.src==='fsd'){
          // 已完成案件的合成 PDF ＝ 蓋好章之後的樣貌。合成 PDF 必須由瀏覽器把圖章畫成圖再送後端疊圖，
          // 後端自己產不出來，所以還沒產生過的（多半是早期補登的案件）預覽改成開案件頁——那頁開啟時
          // 本來就會自動補產一份，畫面上同樣看得到蓋好章的樣子。
          if(x.can_preview){
            const u = `${API}?action=form_record_fsd_pdf&doc_id=${docIdNow}&case_id=${x.id}`;
            op  = pv('file', u, canDL ? (u+'&dl=1') : '');
            if(canDL) op += `<a class="btn btn-xs btn-info" href="${u}&dl=1">下載</a> `;
            op += `<a class="btn btn-xs btn-link" href="${esc(x.open_url)}" target="_blank">開啟案件</a>`;
          } else {
            op  = `<a class="btn btn-xs btn-default" href="${esc(x.open_url)}" target="_blank" `
                + `title="這一件還沒產生過簽章後的 PDF，開啟案件時會自動補產一份，之後這裡就會直接是 PDF 預覽">預覽（開啟案件）</a>`;
          }
        } else if(x.src==='rvf'){
          // 審核表單沒有存起來的 PDF（列印是前端即時產生的），預覽＝在跳窗內嵌一個「整頁只有列印版面」的頁面
          op  = pv('html', `${esc(x.open_url)}&print=1`);
        } else if(x.open_url){
          op  = `<a class="btn btn-xs btn-link" href="${esc(x.open_url)}" target="_blank">前往模組頁</a>`;
        }
        // 備註中的 #文字 顯示為可點擊標籤（點了＝以 #標籤 全域搜尋，找出所有含此標籤的文件）
        const noteHtml = esc(x.note||'-').replace(/#([^\s#<]+)/g,
          '<a href="javascript:void(0)" class="note-hashtag label label-primary" data-tag="#$1" style="font-weight:normal;font-size:11px;">#$1</a>');
        const badge = x.status ? ` <span class="label label-success" style="font-weight:normal;">${esc(x.status)}</span>` : '';
        tb.append(`<tr><td class="text-nowrap">${esc(x.src_name)}${badge}</td><td>${esc(x.title)}</td>`
          + `<td>${dispDate(x.rec_date)||'-'}</td><td>${esc(x.person)||'-'}</td><td>${noteHtml}</td>`
          + `<td class="text-nowrap">${op}</td></tr>`);
      });
      if(!(r.records||[]).length) tb.append('<tr><td colspan="6" class="text-muted text-center">尚無填寫紀錄</td></tr>');
      // 分頁
      const pages = Math.max(1, Math.ceil(r.total/r.page_size));
      const pg=$('#recPager').empty();
      for(let i=1;i<=pages;i++){
        if(i===1||i===pages||Math.abs(i-recPage)<=2) pg.append(`<li class="${i===recPage?'active':''}"><a href="#" data-p="${i}">${i}</a></li>`);
        else if(Math.abs(i-recPage)===3) pg.append('<li class="disabled"><a>…</a></li>');
      }
      // 上傳區依權限（上傳紀錄與新增文件分開設定）
      $('#recUploadBlock').toggle(canRecUp);
    });
  }
  /* ── 填寫紀錄的「預覽」跳窗（縮放／列印／新分頁／下載）──
     兩種來源型態：
       file＝PDF 或圖檔，交給瀏覽器內建檢視器（它自己就有縮放與列印工具列），我們不另外套縮放——
             對 PDF 檢視器做 CSS 縮放會連它的工具列一起放大，反而更難用。
       html＝審核表單那種「整頁只有列印版面」的頁面，同源所以量得到真正的紙張寬高，由我們做縮放。
     縮放是把 iframe 元素本身 transform:scale，**不動 iframe 裡的文件**，所以按「列印」印出來的
     永遠是原尺寸，不會被畫面上的縮放比例影響。transform 不佔版面，另用 pvSizer 撐出捲動範圍。 */
  const PV = {kind:'', zoom:1, natW:0, natH:0};
  function pvApplyZoom(){
    const $f=$('#pvFrame'), $sz=$('#pvSizer');
    if(PV.kind!=='html' || !PV.natW){
      $f.css({width:'100%',height:'100%',transform:'none'}); $sz.css({width:'100%',height:'100%'});
      return;
    }
    $f.css({width:PV.natW+'px', height:PV.natH+'px', transform:'scale('+PV.zoom+')', transformOrigin:'0 0'});
    $sz.css({width:Math.ceil(PV.natW*PV.zoom)+'px', height:Math.ceil(PV.natH*PV.zoom)+'px'});
    $('#pvZoomTxt').text(Math.round(PV.zoom*100)+'%');
  }
  function pvFitWidth(){
    if(PV.kind!=='html'||!PV.natW) return;
    PV.zoom = Math.max(0.2, Math.min(3, ($('#pvStage').width()-4)/PV.natW));
    pvApplyZoom();
  }
  function pvOpen(kind, url, title, dlUrl){
    PV.kind=kind; PV.zoom=1; PV.natW=0; PV.natH=0;
    $('#pvTitle').text(title||'');
    $('#pvZoomWrap').toggle(kind==='html');
    $('#pvNativeHint').toggle(kind!=='html');
    $('#pvOpenNew').attr('href', url);
    $('#pvDownload').attr('href', dlUrl||'#').toggle(!!dlUrl);
    $('#pvZoomTxt').text('100%');
    $('#pvFrame').css({width:'100%',height:'100%',transform:'none'});
    $('#pvSizer').css({width:'100%',height:'100%'});
    $('#pvFrame').attr('src', url);
    $('#recPvModal').modal('show');
  }
  /* 量紙張的實際寬高——**不能在 iframe 的 load 事件當下量**：那一支預覽頁是先跟後端要資料、
     拿到之後才用 document.write 把整頁換成列印版面的，load 事件觸發時裡面根本還沒有內容
     （實測量到的是跳窗本身的寬度 1376，於是縮放整個失效、按鈕按了也沒反應）。
     改成輪詢到「.pt-head 真的畫出來了」才量，並且繼續多量幾次——版面裡的欄位標題會自動縮字，
     高度在那之後才定案。 */
  let pvPollTimer = null;
  function pvMeasure(tries, first){
    if(PV.kind!=='html') return;
    const f=document.getElementById('pvFrame');
    let d=null; try { d = f.contentDocument; } catch(e){ d = null; }   // 同源才量得到；量不到就維持滿版
    const ready = !!(d && d.body && d.body.querySelector('.pt-head'));
    if(ready){
      // 寬高一律量 **body**：預覽頁的 body 就是「一張紙」（寬度已用 mm 釘死），
      // 而 <html> 會被 iframe 撐滿，拿 documentElement 會量到跳窗自己的寬度（實測 1361 而不是 A4 的 1123）。
      const w = d.body.scrollWidth || 0;
      const h = Math.max(d.body.scrollHeight || 0, d.body.offsetHeight || 0);
      if(w>0 && h>0 && (w!==PV.natW || h!==PV.natH)){
        PV.natW = w; PV.natH = h;
        if(first){
          // 預設 100%（使用者要求）；只有紙張寬到這個跳窗放不下時才自動縮到「適合寬度」，避免一開啟就被切掉
          const stageW = $('#pvStage').width()-4;
          PV.zoom = (w <= stageW) ? 1 : Math.max(0.2, stageW/w);
          first = false;
        }
        pvApplyZoom();
      } else if (w>0) { first = false; }
    }
    if(tries>0) pvPollTimer = setTimeout(()=>pvMeasure(tries-1, first), 200);
  }
  $('#pvFrame').on('load', function(){
    if(pvPollTimer){ clearTimeout(pvPollTimer); pvPollTimer=null; }
    if(PV.kind==='html') pvMeasure(40, true);   // 最多量 8 秒
  });
  $('#pvZoomIn').on('click', ()=>{ PV.zoom=Math.min(3, Math.round((PV.zoom+0.1)*100)/100); pvApplyZoom(); });
  $('#pvZoomOut').on('click', ()=>{ PV.zoom=Math.max(0.2, Math.round((PV.zoom-0.1)*100)/100); pvApplyZoom(); });
  $('#pvZoom100').on('click', ()=>{ PV.zoom=1; pvApplyZoom(); });
  $('#pvZoomFit').on('click', pvFitWidth);
  $('#pvPrint').on('click', function(){
    const f=document.getElementById('pvFrame');
    try { f.contentWindow.focus(); f.contentWindow.print(); }
    catch(e){ window.open($('#pvOpenNew').attr('href'), '_blank'); }   // 跨來源印不動就改開新分頁讓使用者自己印
  });
  $('#recPaperBody').on('click','.rec-pv', function(){
    const $b=$(this);
    pvOpen($b.data('kind'), $b.data('url'), $b.data('title'), $b.data('dl')||'');
  });
  // 疊在「填寫紀錄」跳窗上面：關掉上層時 Bootstrap 會把 body 的 modal-open 一起拿掉，
  // 下層跳窗就變成整頁可捲動。手動補回去，維持原本的行為。
  $('#recPvModal').on('hidden.bs.modal', function(){
    if(pvPollTimer){ clearTimeout(pvPollTimer); pvPollTimer=null; }
    $('#pvFrame').attr('src','about:blank');
    if($('#recordModal').hasClass('in')) $('body').addClass('modal-open');
  });

  $('#docTableBody').on('click','.op-record', function(){
    $('#rec_doc_id').val($(this).data('id'));
    $('#rec_files').val(''); $('#recUploadRows').empty(); $('#recUploadSubmit').hide(); $('#recUploadResult').empty();
    loadRecords($(this).data('id'), 1);
    $('#recordModal').modal('show');
  });
  $('#recPager').on('click','a',function(e){ e.preventDefault(); const p=parseInt($(this).data('p')); if(p) loadRecords($('#rec_doc_id').val(), p); });
  // 點備註中的 #標籤 → 關閉跳窗，以該標籤全域搜尋（搜尋已涵蓋紀錄標題/備註）
  $('#recPaperBody').on('click','.note-hashtag', function(){
    const tag = $(this).data('tag');
    $('#recordModal').modal('hide');
    $('#filterLevel').val(''); $('#filterDept').val('');
    activeTagId=0; activeParentId=0; activeParentNo=''; renderTagFilter();
    $('#searchKw').val(tag);
    loadDocs();
  });
  $('#recPaperBody').on('click','.rec-del', function(){
    if(!confirm('刪除此筆紀錄？')) return;
    $.post(API+'?action=form_record_delete',{id:$(this).data('id')}, r=>{
      if(r.status==='success'){ loadRecords($('#rec_doc_id').val(), recPage); loadDocs(true); } else alert(r.message);
    },'json');
  });
  $('#recLinkedSave').on('click', function(){
    $.post(API+'?action=set_linked_module',{doc_id:$('#rec_doc_id').val(), module:$('#rec_linked_module').val()}, r=>{
      if(r.status==='success'){ loadRecords($('#rec_doc_id').val(), 1); loadDocs(true); } else alert(r.message);
    },'json');
  });
  // 批次上傳紀錄：選檔後逐列填標題（預設=檔名）/日期/備註
  $('#rec_files').on('change', function(){
    const tb=$('#recUploadRows').empty();
    const d = $('#rec_common_date').val() || '';
    for(let i=0;i<this.files.length;i++){
      const nameNoExt = this.files[i].name.replace(/\.[^.]+$/,'');
      const rowDate = d || fileDate(this.files[i]); // 共同日期優先，否則用檔案修改日期
      tb.append(`<tr>
        <td style="width:22%;vertical-align:middle;">${esc(this.files[i].name)}</td>
        <td style="width:28%;"><input type="text" class="form-control input-sm ru-title" value="${esc(nameNoExt)}" placeholder="標題(必填)"></td>
        <td style="width:16%;"><input type="date" class="form-control input-sm ru-date" value="${rowDate}" max="9999-12-31"></td>
        <td><input type="text" class="form-control input-sm ru-note" placeholder="備註(選填，可打 #標籤 供搜尋)"></td>
      </tr>`);
    }
    $('#recUploadSubmit').toggle(this.files.length>0);
  });
  $('#rec_common_date').on('change', function(){ $('.ru-date').val($(this).val()); });
  $('#recUploadSubmit').on('click', function(){
    const files = $('#rec_files')[0].files;
    if(!files.length) return;
    const rows=[]; let bad=0;
    $('#recUploadRows tr').each(function(){
      const t=$(this).find('.ru-title').val().trim();
      if(!t) bad++;
      rows.push({title:t, record_date:$(this).find('.ru-date').val(), note:$(this).find('.ru-note').val().trim()});
    });
    if(bad){ alert(`有 ${bad} 列缺少標題`); return; }
    const fd=new FormData();
    fd.append('doc_id', $('#rec_doc_id').val());
    fd.append('rows', JSON.stringify(rows));
    for(let i=0;i<files.length;i++) fd.append('file_'+i, files[i]);
    const $b=$(this).prop('disabled',true); NProgress.start();
    $.ajax({url:API+'?action=form_records_upload', type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
     .done(r=>{
        if(r.status!=='success'){ alert(r.message||'失敗'); return; }
        const fails=(r.results||[]).filter(x=>!x.success);
        $('#recUploadResult').html(`<div class="alert ${r.ok===r.total?'alert-success':'alert-warning'}" style="margin-top:8px;">上傳完成：成功 ${r.ok} / ${r.total} 筆</div>`
          + (fails.length? '<ul style="color:#a94442;">'+fails.map(f=>`<li>第${f.index+1}列：${esc(f.message)}</li>`).join('')+'</ul>':''));
        $('#rec_files').val(''); $('#recUploadRows').empty(); $('#recUploadSubmit').hide();
        loadRecords($('#rec_doc_id').val(), 1); loadDocs(true);
     })
     .fail(()=>alert('請求失敗')).always(()=>{ NProgress.done(); $b.prop('disabled',false); });
  });

  // ── 角色設定（Roles_API module='as_doc'；寫入需系統管理員） ──
  const ROLES_API = '../../src/store/Roles_API.php';
  const AS_FEATURES = [
    {code:'asdoc_view',        label:'檢閱/預覽'},
    {code:'asdoc_create',      label:'新增文件'},
    {code:'asdoc_create_online', label:'新增電子文件（無附件，直接建立線上版）'},
    {code:'asdoc_update',      label:'改版/編輯'},
    {code:'asdoc_download',    label:'下載原檔'},
    {code:'asdoc_delete',      label:'刪除/還原'},
    {code:'asdoc_settings',    label:'文管設定'},
    {code:'asdoc_edit_online', label:'線上開檔'},
    {code:'asdoc_edit_content', label:'編輯線上內容（程序書電子版）'},
    {code:'asdoc_print_online', label:'列印線上版（唯讀者；能編輯者本來就可列印）'},
    {code:'asdoc_no_attach',   label:'免附件補登'},
    {code:'asdoc_upload_record', label:'上傳紀錄'},
    {code:'asdoc_online_form_beta', label:'線上表單模板(測試功能)'},
    /* 本頁管理員（2026-10-15 使用者交辦，ai-rules/26）：
       「AS負責人只能有一人，但可以有多個本頁管理員，方便除了負責人以外的人協助管理」。
       勾了這個就等於在這一頁擁有全站管理員同等的權力（含指派部門負責人、改各種設定）。 */
    {code:'asdoc_admin',       label:'本頁管理員（等同管理員，可多人）'},
    /* 只想讓某些人「指派各部門的 AS 文件負責人與代理人」，但不想給他整個本頁管理員權力時勾這個
       （使用者 2026-10-15：「角色功能要提供設定相關負責人的功能可以勾選」）。 */
    {code:'asdoc_owner_manage', label:'設定各部門的 AS 文件負責人與代理人'}
  ];
  let AS_ROLES = [];

  function loadRoleDefs(){
    $.getJSON(ROLES_API, {action:'get_roles', module:'as_doc'}, r=>{
      if(!r.success){ alert('讀取角色失敗'); return; }
      AS_ROLES = r.data||[];
      const tb=$('#roleDefBody').empty();
      AS_ROLES.forEach(role=>{
        if(parseInt(role.is_system)===1){
          tb.append(`<tr><td><span class="label label-danger">${esc(role.role_name)}</span></td><td class="text-muted">全部功能（系統角色，不可修改）</td><td></td></tr>`);
          return;
        }
        const cbs = AS_FEATURES.map(f=>`<label class="checkbox-inline" style="font-size:12px;"><input type="checkbox" class="rf-cb" value="${f.code}"> ${f.label}</label>`).join(' ');
        tb.append(`<tr data-role="${role.role_id}">
          <td><input type="text" class="form-control input-sm rf-name" value="${esc(role.role_name)}"></td>
          <td class="rf-feats">${cbs}</td>
          <td class="text-nowrap">
            <button class="btn btn-xs btn-primary rf-save">儲存</button>
            <button class="btn btn-xs btn-danger rf-del">刪除</button>
          </td></tr>`);
        // 載入該角色目前功能
        $.getJSON(ROLES_API, {action:'get_role_features', role_id:role.role_id}, fr=>{
          if(fr.success) (fr.data||[]).forEach(fc=>$(`#roleDefBody tr[data-role="${role.role_id}"] .rf-cb[value="${fc}"]`).prop('checked',true));
        });
      });
    });
  }
  $('#btnAddRole').on('click', function(){
    const name=$('#newRoleName').val().trim(); if(!name){ alert('請輸入角色名稱'); return; }
    $.post(ROLES_API, {action:'save_role', role_name:name, module:'as_doc'}, r=>{
      if(r.success){ $('#newRoleName').val(''); loadRoleDefs(); } else alert(r.message||'新增失敗');
    },'json');
  });
  $('#roleDefBody').on('click','.rf-save', function(){
    const tr=$(this).closest('tr'), rid=tr.data('role');
    const name=tr.find('.rf-name').val().trim();
    const feats=[]; tr.find('.rf-cb:checked').each(function(){ feats.push($(this).val()); });
    $.post(ROLES_API, {action:'save_role', role_id:rid, role_name:name, module:'as_doc'}, r=>{
      if(!r.success){ alert(r.message||'儲存失敗'); return; }
      $.post(ROLES_API, {action:'save_role_features', role_id:rid, features:JSON.stringify(feats)}, r2=>{
        if(r2.success){ alert('已儲存'); loadRoleDefs(); } else alert(r2.message||'功能儲存失敗');
      },'json');
    },'json');
  });
  $('#roleDefBody').on('click','.rf-del', function(){
    if(!confirm('刪除此角色？已指派此角色的使用者/職稱將同時失去對應功能。')) return;
    $.post(ROLES_API, {action:'delete_role', role_id:$(this).closest('tr').data('role')}, r=>{
      if(r.success){ loadRoleDefs(); } else alert(r.message||'刪除失敗');
    },'json');
  });

  $('#btnRoles').on('click', function(){ loadRoleDefs(); $('#rolesModal').modal('show'); });

  // ── 系統設定：部門文件代碼（多列式，一部門可多組） ──
  function deptCodeRowHtml(row){
    row = row||{};
    const dOpts = '<option value="">請選部門</option>'+META.departments.map(d=>`<option value="${d.id}" ${row.department_id==d.id?'selected':''}>${esc(d.name)}</option>`).join('');
    return `<tr class="dc-row">
      <td><select class="form-control input-sm dc-dept">${dOpts}</select></td>
      <td><input type="text" class="form-control input-sm dc-code" value="${esc(row.code||'')}" placeholder="如 TD" maxlength="10" style="text-transform:uppercase;"></td>
      <td><input type="text" class="form-control input-sm dc-label" value="${esc(row.label||'')}" placeholder="如 生管-廠內作業"></td>
      <td class="text-center" style="vertical-align:middle;"><a href="#" class="dc-del text-danger"><i class="fa fa-trash"></i></a></td>
    </tr>`;
  }
  function renderDeptCodes(){
    const tb=$('#deptCodeList').empty();
    (META.dept_codes||[]).forEach(r=>tb.append(deptCodeRowHtml(r)));
    if(!(META.dept_codes||[]).length) tb.append(deptCodeRowHtml());
  }
  $('#deptCodeAddRow').on('click', ()=>$('#deptCodeList').append(deptCodeRowHtml()));
  $('#deptCodeList').on('click','.dc-del', function(e){ e.preventDefault(); $(this).closest('tr').remove(); });
  $('#deptCodeSave').on('click', function(){
    const rows=[];
    $('#deptCodeList .dc-row').each(function(){
      rows.push({ department_id:$(this).find('.dc-dept').val(), code:$(this).find('.dc-code').val().trim(), label:$(this).find('.dc-label').val().trim() });
    });
    $.post(API+'?action=save_dept_codes',{rows:JSON.stringify(rows)}, r=>{
      if(r.status==='success'){ alert('部門代碼已儲存'); loadMeta(renderDeptCodes); } else alert(r.message);
    },'json');
  });
  // ── 系統設定：修改（製表）簽章人員任期 ──
  // 各階簽章日期常常是好幾年前，那時的 AS 負責人不一定是現任；依任期回推才不會簽章不實。
  let TERM_CAND = [];
  function termOpts(sel, kw, selDept){
    kw = (kw||'').toLowerCase();
    // 同一人有多個職務列：value 用「人:部門」，已存的部門優先；沒存部門的舊資料標第一列
    const hasExact = TERM_CAND.some(c=>String(c.id)===String(sel) && c.key===String(sel)+':'+(selDept||0));
    let used = false;
    return '<option value="">請選人員</option>' + TERM_CAND.filter(c=>{
      if(String(c.id)===String(sel)) return true;                 // 已選的人永遠保留，篩選不會把他洗掉
      return !kw || (c.label||c.name).toLowerCase().indexOf(kw)>=0;
    }).map(c=>{
      const on = !used && String(c.id)===String(sel) && (!hasExact || c.key===String(sel)+':'+(selDept||0)); if(on) used = true;
      return `<option value="${esc(c.key||c.id)}" ${on?'selected':''}>${esc(c.label||c.name)}</option>`;
    }).join('');
  }
  function termRowHtml(row){
    row = row||{};
    return `<tr class="tm-row">
      <td><select class="form-control input-sm tm-role"><option value="owner" ${row.role!=='deputy'?'selected':''}>負責人</option><option value="deputy" ${row.role==='deputy'?'selected':''}>代理人</option></select></td>
      <td><select class="form-control input-sm tm-user">${termOpts(row.user_id||'', $('#termKw').val(), row.dept_id||0)}</select></td>
      <td><input type="date" class="form-control input-sm tm-start" value="${esc(row.start_date||'')}" title="空白＝最早"></td>
      <td><input type="date" class="form-control input-sm tm-end" value="${esc(row.end_date||'')}" title="空白＝至今"></td>
      <td><input type="text" class="form-control input-sm tm-note" value="${esc(row.note||'')}" maxlength="100" placeholder="如：交接"></td>
      <td class="text-center" style="vertical-align:middle;"><a href="#" class="tm-del text-danger"><i class="fa fa-trash"></i></a></td>
    </tr>`;
  }
  function renderTerms(terms){
    const tb=$('#termList').empty();
    (terms||[]).forEach(r=>tb.append(termRowHtml(r)));
    if(!(terms||[]).length) tb.append(termRowHtml());
  }
  function loadTerms(){
    $.getJSON(API+'?action=tree_editor_terms', r=>{
      if(r.status!=='success') return;
      TERM_CAND = r.candidates||[];
      renderTerms(r.terms||[]);
    });
  }
  $('#termKw').on('input', function(){                            // 打字篩選：保留各列已選的人
    const kw=$(this).val();
    $('#termList .tm-row').each(function(){
      const $s=$(this).find('.tm-user'); const k=String($s.val()||'').split(':'); $s.html(termOpts(k[0], kw, parseInt(k[1]||0)));
    });
  });
  $('#termAddRow').on('click', ()=>$('#termList').append(termRowHtml()));
  $('#termList').on('click','.tm-del', function(e){ e.preventDefault(); $(this).closest('tr').remove(); if(!$('#termList .tm-row').length) $('#termList').append(termRowHtml()); });
  $('#termSave').on('click', function(){
    const rows=[];
    $('#termList .tm-row').each(function(){
      const key=String($(this).find('.tm-user').val()||'').split(':'); const uid=key[0];
      if(!uid) return;                                            // 空列忽略
      rows.push({user_id:uid, dept_id:key[1]||0, role:$(this).find('.tm-role').val(), start_date:$(this).find('.tm-start').val(), end_date:$(this).find('.tm-end').val(), note:$(this).find('.tm-note').val()});
    });
    $.post(API+'?action=save_tree_editor_terms', {terms:JSON.stringify(rows)}, r=>{
      if(r.status!=='success'){ $('#termMsg').css('color','#DD5138').text(r.message||'儲存失敗'); return; }
      $('#termMsg').css('color','#2e7d32').text('已儲存');
      renderTerms(r.terms||[]);
      $.getJSON(API+'?action=get_settings', g=>{ const d=g.data||{};
        $('#set_owner_txt').text(d.owner_label || '尚未設定（請在下方新增「負責人」任期）'); $('#set_deputy_txt').text(d.deputy_label || '無'); });
      if($('#treeModal').hasClass('in')) loadTreeSigners();       // 結構總覽開著就即時反映
      setTimeout(()=>$('#termMsg').text(''), 3000);
    },'json');
  });

  $('#btnSettings').on('click', function(){
    loadTerms();
    $.getJSON(API+'?action=get_settings', r=>{
      const d=r.data;
      $('#set_nas_dir').val(d.nas_dir);
      $('#set_owner_txt').text(d.owner_label || '尚未設定（請在下方新增「負責人」任期）');
      $('#set_deputy_txt').text(d.deputy_label || '無');
      if(d.apply_form_tpl){ $('#tplStatus').text('已上傳'); $('#tplDownload').show(); } else { $('#tplStatus').text('未上傳'); $('#tplDownload').hide(); }
      renderDeptCodes();
      $('#settingsModal').modal('show');
    });
  });
  $('#tplDownload').on('click', function(e){ e.preventDefault(); window.location=API+'?action=download_template'; });
  $('#settingsSave').on('click', function(){
    $.post(API+'?action=save_settings', {nas_dir:$('#set_nas_dir').val()}, r=>{
      if(r.status==='success'){ alert('已儲存'+(r.message?'\n'+r.message+'（可在「結構總覽列印」分頁調整任期）':'')); $('#settingsModal').modal('hide'); loadDocs(true); } else alert(r.message);
    },'json');
  });
  $('#tplUpload').on('click', function(){
    const f=$('#tplFile')[0].files[0]; if(!f){ alert('請選擇檔案'); return; }
    const fd=new FormData(); fd.append('file',f);
    $.ajax({url:API+'?action=upload_template',type:'POST',data:fd,processData:false,contentType:false,dataType:'json'})
     .done(r=>{ if(r.status==='success'){ $('#tplStatus').text('已上傳'); $('#tplDownload').show(); alert('範本已上傳'); } else alert(r.message); });
  });

  // ── 線上文件制、修申請單：直接開該筆的檢視跳窗 ──
  // 用 iframe 嵌入 doc_apply.php?embed=1&apply_id=n（該頁只顯示這筆的檢視窗），
  // 檢視內容、權限守門與「列印此筆」全部沿用 doc_apply.php 自己那一套，這裡不重刻。
  window.openApplyEmbed = function(applyId){
    applyId = parseInt(applyId) || 0;
    if (!applyId) { alert('查無此線上申請單'); return; }
    closeApplyEmbed();
    // 遮罩底色由 doc_apply.php 的 .da-mask 在 iframe 內畫，這層保持透明（不依賴 iframe 透明度設定）
    const box = $('<div id="applyEmbedMask" style="position:fixed;inset:0;z-index:10500;">'
      + '<iframe src="doc_apply.php?embed=1&apply_id=' + applyId + '" '
      + 'style="width:100%;height:100%;border:0;"></iframe></div>');
    $('body').append(box);
  };
  function closeApplyEmbed(){ $('#applyEmbedMask').remove(); }
  // 跳窗內按關閉/✕（或無權限讀不到）時，doc_apply.php 會 postMessage 回來
  window.addEventListener('message', function(ev){
    if (ev && ev.data && ev.data.t === 'daEmbedClose') closeApplyEmbed();
  });
  $(document).on('keydown', function(e){ if (e.key === 'Escape') closeApplyEmbed(); });

  $('#rbacHelp').on('click', function(e){ e.preventDefault(); alert('權限規則（職稱為主、個人優先）：\n1. 預設依「職稱」自動套用角色\n2. 個人另有指派角色時，以個人設定為準（覆蓋職稱）\n3. 職稱與個人的指派都在「權限設定頁 → AS9100 文件管理」區塊操作\n4. 管理員固定擁有全部權限\n\n可勾選的角色功能（本頁「角色設定」定義角色）：\n・檢閱/預覽＝線上預覽（不可下載原檔）\n・新增文件、改版/編輯、下載原檔（各自獨立）\n・刪除/還原\n・文管設定＝標籤/各文件開啟權限/NAS路徑/AS負責人/範本\n・線上開檔＝開工作副本直接打字列印'); });

/* ── AS 文件部門負責人與代理人（2026-10-15 使用者交辦）────────────────────
   使用者要求「相關提醒應通知全站管理員與 AS負責人，並在進入該頁時跳出提示直到設定都正確設定」。
   做法：①頁面載入就查一次，有 block 級問題就在工具列下方長出紅色橫幅（**不給關**，
   關掉等於沒做）②有權限改的人，同一個瀏覽器工作階段第一次進來會自動把設定跳窗打開一次
   （每次翻頁都強制彈窗會讓人沒辦法做別的事，所以只彈一次，橫幅則一直在）。 */
var OWN = { depts: [], cands: {}, allDepts: [], problems: [], canEdit: false, loaded: false };

function ownLoad(cb) {
    $.getJSON(API, { action: 'dept_owner_meta' }, function (r) {
        if (!r || r.status !== 'success') { if (cb) cb(false); return; }
        OWN.depts = r.depts || [];
        OWN.cands = r.cands || {};
        OWN.allDepts = r.all_depts || [];
        OWN.problems = r.problems || [];
        OWN.canEdit = !!r.can_edit;
        OWN.loaded = true;
        if (cb) cb(true);
    });
}

/** 工具列下方的提醒橫幅（只列一定要處理的 block 級，警告級在跳窗裡提示） */
function ownBanner() {
    var blocks = (OWN.problems || []).filter(function (p) { return p.level === 'block'; });
    var $b = $('#ownerBanner');
    if (!blocks.length) { $b.hide().empty(); return; }
    var lis = blocks.map(function (p) { return '<li>' + esc(p.msg) + '</li>'; }).join('');
    $b.html('<div class="alert alert-danger" style="margin-bottom:10px;padding:10px 12px;">'
        + '<b><i class="fa fa-exclamation-triangle"></i> AS 文件部門負責人需要設定（' + blocks.length + ' 項）</b>'
        + '<ul style="margin:6px 0 6px 18px;font-size:12px;">' + lis + '</ul>'
        + (OWN.canEdit
            ? '<button class="btn btn-danger btn-xs" id="btnOwnerFix"><i class="fa fa-user-circle-o"></i> 現在設定</button>'
            : '<span style="font-size:12px;">請通知 AS 文件管理員設定（本頁管理員或全站管理員）。</span>')
        + '</div>').show();
}

function ownRender() {
    var canEdit = OWN.canEdit;
    var probByDept = {};
    (OWN.problems || []).forEach(function (p) {
        (probByDept[p.dept_id] = probByDept[p.dept_id] || []).push(p);
    });
    var h = (OWN.depts || []).map(function (d) {
        var cs = OWN.cands[d.dept_id] || [];
        function sel(name, cur) {
            if (!canEdit) {
                var nm = '';
                cs.forEach(function (c) { if (c.id === cur) nm = c.name; });
                return '<span>' + (cur ? esc(nm || ('#' + cur)) : '<span class="text-muted">（未設）</span>') + '</span>';
            }
            var o = '<option value="">（未設）</option>';
            cs.forEach(function (c) {
                o += '<option value="' + c.id + '"' + (c.id === cur ? ' selected' : '') + '>'
                   + esc(c.dept + '　' + c.pos + '　' + c.name + (c.leave ? ('（' + c.leave + '）') : ''))
                   + '</option>';
            });
            // 已經不在這個部門（或已離職）的人不會在候選裡，但要讓使用者看得到目前掛的是誰
            var inList = cs.some(function (c) { return c.id === cur; });
            if (cur && !inList) {
                o += '<option value="' + cur + '" selected>⚠ ' + esc(
                       (name === 'owner' ? d.owner_name : d.deputy_name) || ('#' + cur))
                   + '（已離職或已調離，請改選）</option>';
            }
            return '<select class="form-control input-sm own-' + name + '" data-eg-filter="輸入姓名篩選…">' + o + '</select>';
        }
        function srcCell(d) {
            var ex = d.cand_depts || [];
            var names = (d.group_names || []).map(function (n) { return '含 ' + esc(n); });
            ex.forEach(function (id) { (OWN.allDepts || []).forEach(function (a) { if (a.id === id) names.push('＋' + esc(a.name)); }); });
            var sum = names.length ? '<div style="font-size:11px;color:#8A5A2B;">' + names.join('、') + '</div>' : '';
            if (!canEdit) return sum || '<span class="text-muted">本部門</span>';
            var cb = (OWN.allDepts || []).filter(function (a) { return a.id !== d.dept_id && (d.group_names || []).indexOf(a.name) < 0; }).map(function (a) {
                return '<label style="display:block;font-weight:normal;margin:0;white-space:nowrap;"><input type="checkbox" class="own-src" value="' + a.id + '"'
                     + (ex.indexOf(a.id) >= 0 ? ' checked' : '') + '> ' + esc(a.name) + '</label>';
            }).join('');
            return sum + '<details><summary style="cursor:pointer;font-size:12px;">選擇其他部門</summary><div style="max-height:170px;overflow:auto;padding:4px 0;">' + cb + '</div></details>';
        }
        var warn = (probByDept[d.dept_id] || []).map(function (p) {
            return '<div style="font-size:11px;color:' + (p.level === 'block' ? '#DD5138' : '#8A5A2B') + ';">'
                 + (p.level === 'block' ? '⚠ ' : '※ ') + esc(p.msg) + '</div>';
        }).join('');
        return '<tr data-dept="' + d.dept_id + '">'
             + '<td><b>' + esc(d.dept_name) + '</b>' + warn + '</td>'
             + '<td class="text-center">' + d.docs + '</td>'
             + '<td>' + sel('owner', d.owner_uid) + '</td>'
             + '<td>' + sel('deputy', d.deputy_uid) + '</td>'
             + '<td>' + srcCell(d) + '</td>'
             + '<td>' + (canEdit
                 ? '<input type="text" class="form-control input-sm own-note" maxlength="255" value="'
                   + esc(d.note || '') + '">'
                 : esc(d.note || '')) + '</td>'
             + '<td>' + (canEdit
                 ? '<button class="btn btn-primary btn-xs own-save">儲存</button>'
                 : '') + '</td>'
             + '</tr>';
    }).join('');
    $('#ownerRows').html(h || '<tr><td colspan="7" class="text-center text-muted">沒有任何部門底下有 AS 文件</td></tr>');
    var blocks = (OWN.problems || []).filter(function (p) { return p.level === 'block'; });
    var warns = (OWN.problems || []).filter(function (p) { return p.level === 'warn'; });
    $('#ownerProblems').html(
        (blocks.length
            ? '<div class="alert alert-danger" style="padding:8px 12px;font-size:12px;"><b>一定要處理（' + blocks.length + '）：</b>'
              + '沒有負責人、或負責人已離職／已調離該部門。</div>'
            : '<div class="alert alert-success" style="padding:8px 12px;font-size:12px;">'
              + '<i class="fa fa-check"></i> 每個部門都有有效的負責人。</div>')
        + (warns.length
            ? '<div class="alert alert-warning" style="padding:8px 12px;font-size:12px;"><b>建議處理（' + warns.length + '）：</b>'
              + '還沒設代理人（負責人請假或離職時沒有人可以接手）。</div>'
            : ''));
}

function ownOpen() {
    $('#ownerRows').html('<tr><td colspan="7" class="text-center text-muted">載入中…</td></tr>');
    $('#ownerModal').modal('show');
    ownLoad(function (ok) { if (ok) ownRender(); else $('#ownerRows').html('<tr><td colspan="7" class="text-danger text-center">載入失敗</td></tr>'); });
}

$(document).on('click', '#btnDeptOwner, #btnOwnerFix', function () { ownOpen(); });

$(document).on('click', '.own-save', function () {
    var $tr = $(this).closest('tr');
    var $b = $(this).prop('disabled', true).text('儲存中…');
    $.post(API, {
        action: 'dept_owner_save',
        department_id: $tr.data('dept'),
        owner_uid: $tr.find('.own-owner').val() || 0,
        deputy_uid: $tr.find('.own-deputy').val() || 0,
        note: $tr.find('.own-note').val() || '',
        cand_dept_ids: $tr.find('.own-src:checked').map(function () { return this.value; }).get().join(',')
    }, function (r) {
        $b.prop('disabled', false).text('儲存');
        if (!r || r.status !== 'success') { alert((r && r.message) || '儲存失敗'); return; }
        OWN.depts = r.depts || OWN.depts;
        OWN.cands = r.cands || OWN.cands;
        OWN.problems = r.problems || [];
        ownRender();
        ownBanner();
    }, 'json');
});

/* 頁面載入就查一次（不必等使用者點開跳窗），有問題就長出橫幅。
   這一段已經在 $(function(){…}) 裡面，不要再包一層 ready（包了也不會錯，但多一層沒意義）。 */
  (function () {
    ownLoad(function (ok) {
        if (!ok) return;
        ownBanner();
        var blocks = (OWN.problems || []).filter(function (p) { return p.level === 'block'; });
        // 有權限改的人，這個瀏覽器工作階段第一次進來自動打開一次（之後只留橫幅）
        if (blocks.length && OWN.canEdit) {
            var once = false;
            try { once = sessionStorage.getItem('as_owner_prompted') === '1'; } catch (e) {}
            if (!once) {
                try { sessionStorage.setItem('as_owner_prompted', '1'); } catch (e) {}
                setTimeout(function () { ownOpen(); }, 600);
            }
        }
        // 推播／通知點進來時直接開（as_document_management.php?dept_owner=1）
        if (/[?&]dept_owner=1/.test(location.search)) setTimeout(function () { ownOpen(); }, 300);
    });
  })();

  // init
  // 外部帶入定位：?kw=文件編號（AS流程說明手冊的「到文件管理」鈕用；也可直接複製網址分享單一文件）
  (function(){ var kw = new URLSearchParams(location.search).get('kw'); if (kw) { $('#searchKw').val(kw); } })();
  // ?tree=1＝直接開「結構總覽」（文件管制總覽表就是這個跳窗印出來的，
  //   清單/流程說明手冊的「網頁」連結會帶這個參數進來）
  if (new URLSearchParams(location.search).get('tree') === '1') { setTimeout(function(){ $('#btnTree').click(); }, 300); }
  loadMeta(loadDocs);
  /* 待確認的內文引用變更：被引用的文件改了編號／名稱／廢止，引用它的線上版文件要有人確認。
     平常人不會一份一份開編輯器去看，所以在管理頁最上面直接列出「哪幾份文件、哪裡要確認」。 */
  function loadRefPending(){
    $.getJSON(API+'?action=ref_pending_docs', r=>{
      const bar = $('#refPendBar');
      if(!r || r.status!=='success' || !(r.docs||[]).length){ bar.hide(); return; }
      const KIND = {renumber:'改編號', rename:'改名稱', obsolete:'已廢止'};
      let n = 0, h = '';
      r.docs.forEach(d=>{
        n += d.items.length;
        const items = d.items.map(it=>{
          let t;
          if(it.kind==='renumber') t = `${esc(it.old_no)} → ${esc(it.new_no)}`;
          else if(it.kind==='rename') t = `「${esc(it.old_name)}」→「${esc(it.new_name)}」`;
          else t = `${esc(it.old_no)}（已廢止）`;
          return `<span style="display:inline-block;margin:1px 6px 1px 0;padding:0 6px;background:#fff;border:1px solid #E8C08A;border-radius:3px;">`
               + `${KIND[it.kind]||esc(it.kind)}：${t}（${it.hits} 處${it.flows?`、流程圖 ${it.flows} 張`:''}）</span>`;
        }).join('');
        const go = r.can_open
          ? `<a class="btn btn-xs btn-warning" target="_blank" rel="noopener" href="as_doc_editor.php?version_id=${d.version_id}">開啟確認</a>`
          : `<span class="text-muted">（無線上版編輯權限）</span>`;
        h += `<div style="padding:4px 0;border-top:1px dashed #E8C08A;"><b>${esc(d.doc_no)} ${esc(d.doc_name)}</b> ${go}<div>${items}</div></div>`;
      });
      $('#refPendTitle').text(`有 ${r.docs.length} 份文件的內文引用了已變更的 AS 文件編號／名稱，待確認（共 ${n} 項）`);
      $('#refPendList').html(h);
      bar.show();
    });
  }
  $('#refPendToggle').on('click', function(e){
    e.preventDefault();
    const o = $('#refPendList').is(':visible');
    $('#refPendList').toggle(!o);
    $(this).text(o ? '展開清單' : '收合清單');
  });
  loadRefPending();
  loadWebPages();   // 「網頁」欄（清單與結構總覽共用一份，載入完會自己補畫）
});
</script>
<?php
/* 使用說明（鐵律7）：殼走共用的 views/_page_help.php，這裡只提供內容。 */
$PAGE_HELP_TITLE = 'AS9100 文件管理 使用說明';
$PAGE_HELP_BODY  = <<<'HTMLHELP'
<p>本頁是 <b>AS9100 文件的總帳</b>：所有手冊／程序書／標準書／表單的編號、名稱、版次、生效日與附件都在這裡，並可產生<b>文件管制總覽表</b>送審核准後列印。</p>

<h4>一、文件清單</h4>
<ul>
    <li>上方搜尋框可<b>即時搜尋</b>編號／名稱／附件標題／備註 #標籤；右側 <b>#</b> 鈕列出所有附件標籤，點一下就篩選。</li>
    <li>可依<b>階層</b>（一階手冊～四階表單）、<b>部門</b>、<b>標籤</b>篩選；勾「顯示已刪除」才看得到刪掉的。</li>
    <li><b>網頁</b>鈕：這份文件如果已經做成系統頁面，點一下就直接開那一頁（沒有權限的人看到灰色禁止圖示，
        <b>連網址都不會送到前端</b>）。這是<b>自動判定</b>的——新模組只要照規定綁了 AS 編號就會自己長出來，不必回來登記。<b>列印時不會印這些。</b></li>
    <li><b>已網頁化的表單，點「文件名稱」直接開線上版頁面</b>（另開新分頁），不再開那份上傳的空白表單檔；
        沒有開啟那一頁權限的人，名稱會退回原本的檔案預覽，不會變成按了沒反應。</li>
    <li><b>「檢視」（眼睛）鈕</b>：已網頁化的表單改看線上版——
        該模組如果做過「列印空白表單」，點一下就<b>直接跳出空白表單的列印畫面</b>（目前有：供應商評鑑表、教育訓練簽到表、
        會議簽到表、四份審核表單）；<b>其餘模組還沒有空白表單列印</b>，會改成開啟該模組頁面並在提示裡講明原因
        （系統沒有通用的空白表單產生器，每個模組的版面都在它自己頁面裡）。
        <b>原本上傳的檔案仍然找得到</b>：操作欄的「下載」鈕，以及 ⚙ →「版本紀錄」裡每一版都可預覽／下載。</li>
    <li><b>已網頁化的表單不會再被要求上傳檔案</b>：清單上標<span class="label doc-webver" style="display:inline-block;">網頁版</span>而不是「無檔」
        （正本就是系統頁面），「改版」時<b>新版文件檔可以不上傳</b>；
        但<b>「文件制修申請單」仍然必附</b>——那是改版的依據，與有沒有網頁化無關。</li>
    <li>每一列右側的 <b>⚙</b> 有：編輯資料、版本紀錄、<b>填寫紀錄</b>、作業項目、廢止、刪除等。</li>
</ul>

<h4>二、版本與歷史</h4>
<ul>
    <li>一份文件底下可以有多個版本（版次＋修訂日）。<b>列印任何單據時要印哪一版，是依「那張單據自己的日期」回推當時生效的版次</b>，不是一律印現在最新版。</li>
    <li>【<b>程序書快速建檔</b>】：前期補件用，一次把程序書＋全部歷史版本＋底下表單建好（免申請單）。</li>
    <li>正式的制訂／修訂請走<b>文件制、修申請單</b>模組；那邊核准後這裡會自動對得起來，文件的歷史版本跳窗看得到對應的申請單。</li>
    <li>【<b>線上版（程序書電子版）</b>】歷史版本跳窗的「線上版」欄可以把該版次<b>直接在網頁上編輯</b>
        （字型字級顏色縮排、表格、可縮放裁切的圖片、可再編輯的流程圖），取代「線下用 Word 編→上傳→轉 PDF」。
        按「建立」可從該版次掛的 Word <b>匯入文字與表格</b>，轉不進來的（Word 繪圖物件＝流程圖的線條箭頭）會列成清單請你重畫。
        內容<b>綁在版次上</b>，所以改版不會動到舊版印出來的樣子。編好要勾「設為此版次的正本」，檢視與列印才會走線上版。</li>
</ul>

<h4>三、填寫紀錄（品質紀錄）</h4>
<ul>
    <li>⚙ →【<b>填寫紀錄</b>】把這份表單「實際被填過的紀錄」合併成一份清單，五種來源：<b>人工上傳的紙本掃描檔</b>、
        <b>表單簽核案件</b>、<b>審核表單</b>、<b>聯絡單</b>（公告／通知印成紙本 2-DC-02-01 的那幾則，以<b>有沒有配發聯絡單號</b>認定），
        以及已電子化的模組（如異常矯正處理單、品質異常）。一律<b>只收已完成的</b>，依日期新→舊。</li>
    <li>按<b>預覽</b>可看蓋好簽章後的樣子：表單簽核案件直接開合成好的 PDF（還沒產生過的會在開啟案件時自動補產）、審核表單則直接顯示列印版。</li>
    <li>權限＝<b>AS 文件檢閱權</b>（與既有紙本紀錄一致）；後端會再驗一次「這一件真的屬於這份文件」。</li>
</ul>

<h4>四、結構總覽與文件管制總覽表</h4>
<ul>
    <li>【<b>結構總覽</b>】用樹狀圖一眼看完所有文件；每列左側勾選框＝<b>列印排除</b>（勾了它，底下所有表單也一起不印，之後新增到它底下的也不印）。</li>
    <li>【<b>列印文件管制總覽表</b>】前要先<b>送出審核</b>並核准；核准後若文件有異動（包含各階簽章人員變動），那份核准會失效、需要重新送審。</li>
    <li><b>各階的製表簽章人員是依「任期」回推的</b>：在系統設定 → 結構總覽列印裡登記每一位 AS 負責人的任期（起訖可留空），
        列印時就用「該階最新修改日」那天在任的人；任期沒涵蓋到的日期才用跳窗左下角手選的人。<b>候選人含已離職者</b>——他當時就是負責人，事後離職不該讓舊表印不出章。</li>
</ul>

<h4>五、其他常用功能</h4>
<ul>
    <li>【<b>批次加標籤</b>】【<b>批次設定頻率·課室</b>】：勾選多份文件一次處理。</li>
    <li>【<b>顯示作業項目</b>】：把每份文件設定好的「實務上在做哪幾件事」直接顯示在標籤欄，點一下就開該文件的作業項目設定（內部稽核的 AS 查檢表就是用它挑題）。</li>
    <li><b>文件備註</b>（⚙ →文件備註，管理員限定）：可以像 Word 一樣做部份粗體／底線／文字色／底色，存好後直接顯示在清單的文件名稱下方；<b>列印版不會帶備註</b>。</li>
    <li>【<b>品質記錄一覽表</b>】：把表單加進一覽表並列印。</li>
</ul>

<h4>六、AS 文件部門負責人與代理人</h4>
<p>工具列的【<b>部門負責人</b>】：每一個<b>負責課室／文件負責部門</b>指派一位<b>部門負責人</b>與一位<b>代理人</b>，只能從<b>該部門內的在職人員</b>挑（兼任或主要職位都可以）。線上版的「簽核設定」選「這份文件的 AS 文件部門負責人」當簽核人時，解析的就是這張表。</p>
<ul>
    <li>負責人<b>離職或調離該部門</b>時，系統自動改用<b>代理人</b>，並在本頁最上方跳出<b>紅色提醒</b>（刻意不給關——沒設好就沒有人能簽核），同時通知全站管理員與 AS負責人（站內通知＋Web Push＋Telegram，同一組問題 7 天內只發一次）。</li>
    <li>代理人也不可用時就<b>沒有人可以簽核</b>，所以兩個都要設。沒設代理人只是建議處理（不會發通知）。</li>
    <li>某個部門<b>一個在職人員都沒有</b>時指派不了，提醒會直接講明原因，請先到員工管理把人掛到那個部門，或把那些文件的負責課室改到別的部門。</li>
    <li>誰能改：管理員（含<b>本頁管理員</b>），或在【角色設定】勾了<b>「設定各部門的 AS 文件負責人與代理人」</b>的人。其他人<b>看得到是誰負責但不能改</b>。</li>
</ul>

<h4>七、權限角色</h4>
<ul>
    <li>權限分<b>檢閱／新增／修改／刪除／設定</b>五種，頁首標題旁會顯示您目前擁有哪幾種，點旁邊的 <b>?</b> 看各角色說明。</li>
    <li><b>AS負責人</b>是這份制度的主責人（一位）；<b>本頁管理員</b>是另一個角色、<b>可以指派多人</b>，勾了之後在這一頁擁有與管理員同等的權力（含各種設定與指派部門負責人），方便負責人以外的人協助管理。兩個角色互相獨立，在【角色設定】裡各自勾選。</li>
    <li>【<b>角色設定</b>】【<b>系統設定</b>】只有具設定權限者看得到；使用者要指派到哪個角色在<b>系統設定 → 使用者權限設定</b>。</li>
    <li><b>管制文件</b>（有存放實體檔案者）：管理員以外的人不能開啟或預覽檔案，結構總覽與其列印資料也不會列出。</li>
</ul>
HTMLHELP;
include __DIR__ . '/../_page_help.php';
?>
</body>
</html>
