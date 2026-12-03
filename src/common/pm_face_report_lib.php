<?php
// =============================================================================
// pm_face_report_lib.php — BOM 總覽「報工狀況與備註」的加工面／機台資訊與數量（唯一實作）
//
//  一件工單有時要分兩面加工（A 面、B 面），兩面各自報工、各自 100 件，但那是「同一批 100 件」換面加工，
//  不是 200 件。所以同一道製程（同 BOM、同 bom_sn）有加工面時，數量取「各面加總後的最大值」，不是全部相加；
//  沒填加工面的報工照舊相加。
//
//  pm_face_report_map($db, $boms) 回傳  bom => [
//      'good_adjust' => 要從「報工良品總數」扣掉的重複數量（沒有分面的 BOM 為 0）,
//      'faces'       => 最近一次報工那道製程用到的加工面，例 "A+B"（沒有則空字串）,
//      'machines'    => 最近一次報工那道製程用過的機台（現場編號優先），例 "EG-035、EG-034",
//      'finished'    => 最近一次報工那道製程是否已完工（每一面都有本站完工報工）
//  ]
// =============================================================================

if (!function_exists('pm_face_report_map')) {
    function pm_face_report_map(PDO $db, array $boms): array {
        $boms = array_values(array_unique(array_filter(array_map('strval', $boms))));
        $out = [];
        if (!$boms) return $out;
        $ph = implode(',', array_fill(0, count($boms), '?'));
        try {
            // 1) 各製程（bom＋bom_sn）依加工面加總，算出要扣掉的重複數量
            $st = $db->prepare("SELECT bi.bom, bi.bom_sn, COALESCE(NULLIF(TRIM(pdr.process_face),''),'') AS face, SUM(COALESCE(pdr.produced_qty,0)) AS q
                                  FROM pm_process_daily_report pdr JOIN bom_ing bi ON bi.bom_ing_fid = pdr.bom_ing_fid
                                 WHERE bi.bom IN ($ph) GROUP BY bi.bom, bi.bom_sn, face");
            $st->execute($boms);
            $per = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $per[$r['bom']][$r['bom_sn']][$r['face']] = (float)$r['q'];
            foreach ($per as $bom => $bySn) {
                $adj = 0.0;
                foreach ($bySn as $faces) {
                    $named = array_filter($faces, function ($k) { return $k !== ''; }, ARRAY_FILTER_USE_KEY);
                    if (count($named) < 2) continue;                       // 只有一面（或沒分面）＝不需要調整
                    $adj += array_sum($named) - max($named);              // 多面：只算最大的那一面
                }
                if ($adj > 0) $out[$bom]['good_adjust'] = $adj;
            }

            // 2) 最近一次報工那道製程：用到哪些加工面、哪些機台
            $st = $db->prepare("SELECT bi.bom, bi.bom_sn FROM pm_process_daily_report pdr JOIN bom_ing bi ON bi.bom_ing_fid = pdr.bom_ing_fid
                                  JOIN (SELECT bi2.bom, MAX(p2.report_id) AS mr FROM pm_process_daily_report p2 JOIN bom_ing bi2 ON bi2.bom_ing_fid = p2.bom_ing_fid
                                         WHERE bi2.bom IN ($ph) GROUP BY bi2.bom) x ON x.mr = pdr.report_id");
            $st->execute($boms);
            $latestSn = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $latestSn[$r['bom']] = $r['bom_sn'];
            if ($latestSn) {
                $st = $db->prepare("SELECT bi.bom, bi.bom_sn, NULLIF(TRIM(pdr.process_face),'') AS face,
                                           COALESCE(NULLIF(TRIM(m.field_no),''), m.machine) AS mname
                                      FROM pm_process_daily_report pdr
                                      JOIN bom_ing bi ON bi.bom_ing_fid = pdr.bom_ing_fid
                                      LEFT JOIN machine_list m ON m.machine_id = pdr.machine_id
                                     WHERE bi.bom IN ($ph) ORDER BY pdr.report_id");
                $st->execute($boms);
                // 這道製程是否已完工：有報工的每一張（兩面加工＝每一面）都有「本站完工」的報工
                $stF = $db->prepare("SELECT bi.bom, bi.bom_sn, bi.bom_ing_fid, MAX(CASE WHEN pdr.is_finished = 1 THEN 1 ELSE 0 END) AS fin
                                       FROM pm_process_daily_report pdr JOIN bom_ing bi ON bi.bom_ing_fid = pdr.bom_ing_fid
                                      WHERE bi.bom IN ($ph) GROUP BY bi.bom, bi.bom_sn, bi.bom_ing_fid");
                $stF->execute($boms);
                $finAll = [];
                foreach ($stF->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if (!isset($latestSn[$r['bom']]) || (string)$latestSn[$r['bom']] !== (string)$r['bom_sn']) continue;
                    $finAll[$r['bom']] = ($finAll[$r['bom']] ?? true) && (int)$r['fin'] === 1;
                }
                $faces = []; $macs = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if (!isset($latestSn[$r['bom']]) || (string)$latestSn[$r['bom']] !== (string)$r['bom_sn']) continue;
                    if ($r['face'] !== null) $faces[$r['bom']][$r['face']] = 1;
                    if ($r['mname'] !== null && $r['mname'] !== '') $macs[$r['bom']][$r['mname']] = 1;
                }
                foreach ($latestSn as $bom => $_) {
                    $f = array_keys($faces[$bom] ?? []); sort($f);
                    $out[$bom]['faces'] = implode('+', $f);
                    $out[$bom]['machines'] = implode('、', array_keys($macs[$bom] ?? []));
                    $out[$bom]['finished'] = !empty($finAll[$bom]);
                }
            }
        } catch (Throwable $e) {
            error_log('[pm_face_report_map] ' . $e->getMessage());
        }
        return $out;
    }
}
