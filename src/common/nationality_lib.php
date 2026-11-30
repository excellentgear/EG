<?php
/**
 * 員工國籍（唯一實作）：國籍代碼表、小國旗 SVG、可選國籍設定、使用者介面語系判定。
 * - user.nationality 存代碼（TW/VN…），預設 TW。
 * - 可選國籍存 system_parameters('HR','nationality_enabled')（JSON 陣列），未設定＝只有台灣。
 * - 介面語系：國籍為 VN 時介面顯示越南文為主、中文小字（eg_ui_lang()）。
 */

/** 全部支援的國籍：代碼 => [中文名, 越南文名, 介面語系] */
function eg_nat_master(): array {
    return [
        'TW' => ['台灣', 'Đài Loan', 'zh'],
        'VN' => ['越南', 'Việt Nam', 'vi'],
        'ID' => ['印尼', 'Indonesia', 'zh'],
        'PH' => ['菲律賓', 'Philippines', 'zh'],
        'TH' => ['泰國', 'Thái Lan', 'zh'],
        'CN' => ['中國', 'Trung Quốc', 'zh'],
        'JP' => ['日本', 'Nhật Bản', 'zh'],
    ];
}

/** 小國旗 SVG（內網連不出去，不用外部圖檔；Windows 的 Chrome 也不顯示旗幟 emoji，所以自繪） */
function eg_nat_flag_svg(string $code): string {
    $w = 'width="20" height="14" viewBox="0 0 30 20" style="vertical-align:-2px;border:1px solid #d9cbb8;border-radius:2px"';
    switch ($code) {
        case 'TW':
            return "<svg $w><rect width='30' height='20' fill='#FE0000'/><rect width='15' height='10' fill='#000095'/><circle cx='7.5' cy='5' r='3' fill='#fff'/></svg>";
        case 'VN':
            return "<svg $w><rect width='30' height='20' fill='#DA251D'/><polygon points='15,4 16.8,9.5 22.5,9.5 17.9,12.8 19.6,18 15,14.8 10.4,18 12.1,12.8 7.5,9.5 13.2,9.5' fill='#FFFF00'/></svg>";
        case 'ID':
            return "<svg $w><rect width='30' height='10' fill='#E70011'/><rect y='10' width='30' height='10' fill='#fff'/></svg>";
        case 'PH':
            return "<svg $w><rect width='30' height='10' fill='#0038A8'/><rect y='10' width='30' height='10' fill='#CE1126'/><polygon points='0,0 17,10 0,20' fill='#fff'/></svg>";
        case 'TH':
            return "<svg $w><rect width='30' height='20' fill='#A51931'/><rect y='3.3' width='30' height='13.4' fill='#F4F5F8'/><rect y='6.7' width='30' height='6.6' fill='#2D2A4A'/></svg>";
        case 'CN':
            return "<svg $w><rect width='30' height='20' fill='#EE1C25'/><polygon points='6,2 7.2,5.6 11,5.6 7.9,7.8 9.1,11.4 6,9.2 2.9,11.4 4.1,7.8 1,5.6 4.8,5.6' fill='#FF0'/></svg>";
        case 'JP':
            return "<svg $w><rect width='30' height='20' fill='#fff'/><circle cx='15' cy='10' r='6' fill='#BC002D'/></svg>";
    }
    return '';
}

function eg_nat_enabled(PDO $db): array {
    $master = eg_nat_master();
    $codes = ['TW'];
    try {
        $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group='HR' AND param_key='nationality_enabled' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        if ($v !== false) {
            $arr = json_decode((string)$v, true);
            if (is_array($arr)) {
                $codes = array_values(array_filter(array_unique($arr), function ($c) use ($master) { return isset($master[$c]); }));
            }
        }
    } catch (Throwable $e) { /* 讀不到就用預設 */ }
    if (!$codes) $codes = ['TW'];
    return $codes;
}

function eg_nat_save_enabled(PDO $db, array $codes, string $by): array {
    $master = eg_nat_master();
    $codes = array_values(array_filter(array_unique($codes), function ($c) use ($master) { return isset($master[$c]); }));
    if (!$codes) $codes = ['TW'];
    $json = json_encode($codes);
    $st = $db->prepare("SELECT id FROM system_parameters WHERE param_group='HR' AND param_key='nationality_enabled' LIMIT 1");
    $st->execute();
    $id = $st->fetchColumn();
    if ($id) {
        $db->prepare("UPDATE system_parameters SET param_value=?, updated_by=? WHERE id=?")->execute([$json, $by, $id]);
    } else {
        $db->prepare("INSERT INTO system_parameters (param_group,param_key,param_value,description,updated_by) VALUES ('HR','nationality_enabled',?,?,?)")
           ->execute([$json, '員工可選國籍', $by]);
    }
    return $codes;
}

/** 欄位補建（先查再 ALTER；此 MySQL 沒有 ADD COLUMN IF NOT EXISTS）。DDL 會隱式 commit，絕不可在交易內呼叫 */
function eg_nat_ensure(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $has = $db->query("SHOW COLUMNS FROM user LIKE 'nationality'")->fetch();
        if (!$has) {
            $db->exec("ALTER TABLE user ADD COLUMN nationality VARCHAR(8) NOT NULL DEFAULT 'TW' COMMENT '國籍代碼(TW/VN…)'");
        }
        $hf = $db->query("SHOW COLUMNS FROM user LIKE 'foreign_name'")->fetch();
        if (!$hf) {
            $db->exec("ALTER TABLE user ADD COLUMN foreign_name VARCHAR(100) NULL COMMENT '外文姓名(非台灣籍)'");
        }
    } catch (Throwable $e) { error_log('eg_nat_ensure: ' . $e->getMessage()); }
}

/** 某使用者的介面語系：'vi'（越南文為主、中文小字）或 'zh' */
function eg_ui_lang(PDO $db, $userId): string {
    $userId = (int)$userId;
    if ($userId <= 0) return 'zh';
    eg_nat_ensure($db);
    try {
        $st = $db->prepare("SELECT nationality FROM user WHERE id=?");
        $st->execute([$userId]);
        $nat = (string)$st->fetchColumn();
        $m = eg_nat_master();
        if (isset($m[$nat]) && $m[$nat][2] === 'vi') return 'vi';
    } catch (Throwable $e) {}
    return 'zh';
}

/** 從指定員工中挑出「介面語系為 vi（越南籍）」者的 id 清單（公告／通知依此決定發越南文版） */
function eg_nat_vi_user_ids(PDO $db, array $userIds): array {
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$userIds) return [];
    eg_nat_ensure($db);
    $viCodes = [];
    foreach (eg_nat_master() as $c => $m) if ($m[2] === 'vi') $viCodes[] = $c;
    if (!$viCodes) return [];
    $in = implode(',', $userIds);
    $q = "'" . implode("','", $viCodes) . "'";
    try {
        return array_map('intval', $db->query("SELECT id FROM user WHERE id IN ($in) AND nationality IN ($q)")->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
}
