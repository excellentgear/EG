<?php
/**
 * 環境設定唯一入口（資料庫連線、外部程式路徑、附件根路徑…）。
 *
 * 讀取順序（後者蓋前者）：
 *   1. 下方 $defaults —— 目前正式機的值。沒有任何外部設定檔時，行為與改版前完全相同。
 *   2. 設定檔 eg_env.local.php（回傳 array）。尋找位置：
 *        a. 環境變數 EG_ENV_FILE 指定的檔案（測試用）
 *        b. 專案資料夾的「上一層」（例：htdocs/eg_env.local.php，放在專案資料夾外面，
 *           更新程式時不會被覆蓋，也不會跟著版控走）
 *      客戶端由安裝程式產生此檔；換資料庫密碼、換安裝位置只改這一個檔。
 *
 * 用法：eg_env('db.pass')、eg_env('path.mysqldump')。鍵不存在回傳 $default。
 * 打包給客戶時，打包腳本會把 $defaults 區塊換成不含任何帳密的版本。
 */
if (!function_exists('eg_env')) {
    function eg_env(string $key, $default = null)
    {
        static $cfg = null;
        if ($cfg === null) {
            // ==== DEFAULTS-BEGIN（打包腳本以此標記為界）====
            $defaults = [
                'db.host' => '127.0.0.1',
                'db.port' => '3306',
                'db.name' => 'EGsystem',
                'db.user' => 'EG-TS2024',
                'db.pass' => 'excell30367593',
                'path.mysqldump'  => 'C:\\Program Files\\MySQL\\MySQL Server 9.4\\bin\\mysqldump.exe',
                'path.mysql'      => 'C:\\Program Files\\MySQL\\MySQL Server 9.4\\bin\\mysql.exe',
                'path.git'        => 'C:\\Program Files\\Git\\cmd\\git.exe',
                'path.php'        => 'C:\\MAMP\\bin\\php\\php8.3.1\\php.exe',
                'path.backup_repo' => 'C:\\EGsystem_dbbackup',
            ];
            // ==== DEFAULTS-END ====
            $cfg = $defaults;
            $file = getenv('EG_ENV_FILE');
            if (!$file) {
                $file = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'eg_env.local.php';
            }
            if (is_string($file) && $file !== '' && is_file($file)) {
                $over = @include $file;
                if (is_array($over)) {
                    $cfg = array_merge($cfg, $over);
                }
            }
        }
        return array_key_exists($key, $cfg) ? $cfg[$key] : $default;
    }
}
