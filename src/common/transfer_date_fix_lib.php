<?php
/**
 * 製程移轉憑單「移轉日期」年份防呆（唯一實作）。
 *
 * 單號 J-1090330025 ＝ J- ＋ 民國年(3碼) ＋ MM ＋ DD ＋ 流水號(3碼)。
 * ERP 匯出／匯入偶爾會把年份弄錯（例：2020-03-30 變成 2332-03-30）。
 * 規則：移轉日期的西元年與單號推出的西元年相差超過 1 年 → 以單號的年月日為準（保留原時間）。
 * 相差 ±1 年內不動（跨年度的帳款／補登是正常的）。
 * 只處理「J-＋10 位數字」的單號；其他單號（I-、P2… 或沒有單號）一律原樣回傳。
 */
function eg_transfer_no_date(?string $transferNo): ?string
{
    if ($transferNo === null || !preg_match('/^J-(\d{3})(\d{2})(\d{2})\d{3}$/', trim($transferNo), $m)) return null;
    $y = (int)$m[1] + 1911;
    if (!checkdate((int)$m[2], (int)$m[3], $y)) return null;
    return sprintf('%04d-%02d-%02d', $y, (int)$m[2], (int)$m[3]);
}

/** @return string|null 修正後的 'Y-m-d H:i:s'（原值為 null 時回傳 null） */
function eg_transfer_fix_date(?string $transferNo, ?string $date): ?string
{
    if ($date === null || $date === '') return $date;
    $noDate = eg_transfer_no_date($transferNo);
    if ($noDate === null) return $date;
    $y = (int)substr($date, 0, 4);
    if (abs($y - (int)substr($noDate, 0, 4)) <= 1) return $date;
    return $noDate . (strlen($date) > 10 ? substr($date, 10) : ' 00:00:00');
}
