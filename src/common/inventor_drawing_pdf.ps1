# inventor_drawing_pdf.ps1 — IDW（Inventor 工程圖）→ PDF 轉檔（供 inventor_preview_lib.php 的 eg_inventor_drawing_pdf 呼叫）
#
# 用法：powershell -NoProfile -ExecutionPolicy Bypass -File inventor_drawing_pdf.ps1 -InPath <idw路徑> -OutPath <pdf輸出路徑> -InteropDll <Interop.dll>
#
# 與 inventor_preview_convert.ps1（IPT/X_T → STEP）同一套做法：Inventor 只能走 COM 自動化，
# 這裡改用 Inventor 內建的「PDF 轉換器」增益集（{0AC6FD96-2F4D-42CE-8BE0-8AEA580399E4}）。
# 工程圖要看得到內容，圖面參照的零件／組合檔（.ipt/.iam）必須與 .idw 放在同一個資料夾——
# 這件事由呼叫端 PHP 負責（把同一資料群組內的零件檔以原始檔名複製到暫存資料夾再轉）。
# $invApp.Quit() 一律在 finally 執行；呼叫端 PHP 另外用行程快照只處理這次新長出來的 Inventor.exe。

param(
    [Parameter(Mandatory=$true)][string]$InPath,
    [Parameter(Mandatory=$true)][string]$OutPath,
    [Parameter(Mandatory=$true)][string]$InteropDll
)

$ErrorActionPreference = 'Stop'
try { Add-Type -Path $InteropDll } catch { Write-Output ("ERR_LOAD_INTEROP: " + $_.Exception.Message); exit 1 }
if (Test-Path $OutPath) { Remove-Item $OutPath -Force -ErrorAction SilentlyContinue }

$invApp = $null
try {
    $invAppType = [System.Type]::GetTypeFromProgID("Inventor.Application")
    $invApp = [System.Activator]::CreateInstance($invAppType)
    $invApp.SilentOperation = $true
    $invApp.Visible = $false

    $doc = $invApp.Documents.Open($InPath, $false)

    $pdfAddIn = $invApp.ApplicationAddIns.ItemById("{0AC6FD96-2F4D-42CE-8BE0-8AEA580399E4}")
    if (-not $pdfAddIn.Activated) { $pdfAddIn.Activate() }
    $oContext    = $invApp.TransientObjects.CreateTranslationContext()
    $oOptions    = $invApp.TransientObjects.CreateNameValueMap()
    $oDataMedium = $invApp.TransientObjects.CreateDataMedium()
    $oDataMedium.FileName = $OutPath
    $oContext.Type = [Inventor.IOMechanismEnum]::kFileBrowseIOMechanism

    # 全部圖紙、向量輸出（不是點陣圖），線寬保留
    try { $oOptions.Value("All_Color_AS_Black") = 0 } catch { }
    try { $oOptions.Value("Remove_Line_Weights") = 0 } catch { }
    try { $oOptions.Value("Vector_Resolution") = 400 } catch { }
    try { $oOptions.Value("Sheet_Range") = [int][Inventor.PrintRangeEnum]::kPrintAllSheets } catch { }

    $pdfAddIn.SaveCopyAs($doc, $oContext, $oOptions, $oDataMedium)
    $doc.Close($false)

    if (Test-Path $OutPath) { Write-Output "OK" } else { Write-Output "ERR_NO_OUTPUT" }
}
catch {
    Write-Output ("ERR_CONVERT: " + $_.Exception.Message)
}
finally {
    if ($invApp -ne $null) { try { $invApp.Quit() } catch { } }
}
