# 封存 2026-12-17（預計 2027-03-17 後若無問題即可刪除）

BOM總覽（OreadyReply_ForPm_BaseOfTime.php）效能整理時確認以下舊頁面已無人使用，先封存、不直接刪除：

- views/pm/OreadyReply_ForPm_BaseOfTime2.php ＋ _ajax.php（BOM總覽測試複本，選單「(X不使用) bom_TEST」）
- src/store/_fetch_data2.php（上述測試複本專用的資料端點）
- views/pm/OreadyReply_ForPm.php（2025 年前的舊版頁面）
- src/store/_cleanOreadyReply_ForPm.php、_pmOreadyReply_list.php（舊版頁面專用轉址小檔）

查證：近 90 天 BaseOfTime2 只有 3 次瀏覽（多為管理員）；OreadyReply_ForPm.php 全期間 0 次；程式碼只在註解提到。
還原：把檔案搬回原路徑即可（保留原本的相對路徑結構）；也可用 git 歷史（backup-before-perf-20261217 標籤）取回。
