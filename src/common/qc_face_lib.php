<?php
// =============================================================================
// 多面分段檢驗（首件）：同一顆工件分 A/B/C/D 面多次加工、多次送驗（2026-10-30）
//  ‧啟用條件：該製程所屬製程大類 process_type.multi_face_inspect=1，且檢驗性質為首件(FIRST)
//  ‧編號 ＝ qc_inspection_item.item_code（多面檢驗單的項目一律各自新建、不動正式標準）
//  ‧同一顆(piece_no)已驗過且合格(OK/AOD)的編號不可再驗；NG 的依處置：
//      REWORK(重工)可複驗、ABNORMAL(開異常單)不可再驗
//  ‧表結構見 views/QC/migrations/2026-10-30_qc_multi_face.php
// =============================================================================
if (!function_exists('qc_face_enabled')) {
    function qc_face_enabled($pdo, $bomIngFid) {
        try {
            $s = $pdo->prepare("SELECT COALESCE(pt.multi_face_inspect,0)
                                  FROM bom_ing bi
                                  LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                                  LEFT JOIN process_type pt ON pt.process_type_id = pn.process_type_id
                                 WHERE bi.bom_ing_fid = ?");
            $s->execute([(int)$bomIngFid]);
            return (int)$s->fetchColumn() === 1;
        } catch (Throwable $e) { return false; }
    }
}
if (!function_exists('qc_face_key')) {
    // 英文(A=1,B=2…Z=26,AA=27)與數字視為同一個編號（檢驗員可隨時切換 ABC／123 顯示），其他字串原樣比對
    function qc_face_key($code) {
        $s = strtoupper(trim((string)$code));
        if (preg_match('/^[0-9]+$/', $s)) return 'N' . (int)$s;
        if (preg_match('/^[A-Z]+$/', $s)) {
            $n = 0;
            foreach (str_split($s) as $ch) $n = $n * 26 + (ord($ch) - 64);
            return 'N' . $n;
        }
        return 'S' . $s;
    }
}
if (!function_exists('qc_face_sort_items')) {
    // 多面檢驗單一律依編號順序儲存（檢驗員臨時改成 E、C、F 也存成 C、E、F，之後列印順序才不會亂）；
    // 編號相同或無法比大小的維持原本相對順序
    function qc_face_sort_items($items) {
        $rows = []; $i = 0;
        foreach ($items as $it) {
            $k = qc_face_key($it['balloon'] ?? '');
            $n = ($k[0] === 'N') ? (int)substr($k, 1) : PHP_INT_MAX;
            $rows[] = [$n, $k, $i++, $it];
        }
        usort($rows, function ($a, $b) { return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]; });
        return array_map(function ($r) { return $r[3]; }, $rows);
    }
}
if (!function_exists('qc_face_state')) {
    // 回傳 [piece_no => ['faces'=>['A',...], 'balloons'=>[KEY => ['code','state','face','form_id','item'=>[...]]]]]
    // state：DONE(合格/特採) ／REWORK(待複驗) ／ABNORMAL(已開異常單)；同一編號以最後一張檢驗單為準。
    function qc_face_state($pdo, $fid, $excludeFormId = 0) {
        $out = [];
        try {
            $sql = "SELECT f.qc_form_id, f.piece_no, f.face_code, i.item_id, i.item_code, i.item_name, i.standard_text,
                           i.min_value, i.max_value, i.plus_tolerance, i.minus_tolerance, i.result_type, g.ng_action,
                           (SELECT m2.item_verdict FROM qc_measurement m2 WHERE m2.qc_form_id=f.qc_form_id AND m2.item_id=i.item_id LIMIT 1) AS verdict
                      FROM qc_check_form f
                      JOIN (SELECT DISTINCT qc_form_id, item_id FROM qc_measurement) mi ON mi.qc_form_id = f.qc_form_id
                      JOIN qc_inspection_item i ON i.item_id = mi.item_id
                      LEFT JOIN qc_form_item_ng g ON g.qc_form_id = f.qc_form_id AND g.item_id = i.item_id
                     WHERE f.bom_ing_fid = ? AND f.status <> 'DRAFT' AND f.face_code IS NOT NULL AND f.piece_no IS NOT NULL
                     ORDER BY f.qc_form_id ASC, i.sort_order ASC, i.item_id ASC";
            $st = $pdo->prepare($sql); $st->execute([(int)$fid]);
            $fmt = function ($v) { if ($v === null) return ''; $s = rtrim(rtrim((string)$v, '0'), '.'); return ($s === '' || $s === '-') ? '0' : $s; };
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($excludeFormId && (int)$r['qc_form_id'] === (int)$excludeFormId) continue;
                $p = (int)$r['piece_no'];
                if (!isset($out[$p])) $out[$p] = ['faces' => [], 'balloons' => []];
                if (!in_array($r['face_code'], $out[$p]['faces'], true)) $out[$p]['faces'][] = $r['face_code'];
                $v = (string)($r['verdict'] ?? 'OK');
                $state = ($v === 'NG') ? (($r['ng_action'] === 'ABNORMAL') ? 'ABNORMAL' : 'REWORK') : 'DONE';
                $hasRange = $r['min_value'] !== null && $r['max_value'] !== null;
                $out[$p]['balloons'][qc_face_key($r['item_code'])] = [
                    'code' => (string)$r['item_code'], 'state' => $state, 'face' => $r['face_code'], 'form_id' => (int)$r['qc_form_id'],
                    'item' => ['name' => $r['item_name'], 'std' => $r['standard_text'], 'mode' => $hasRange ? 'RANGE' : 'TOL',
                               'min' => $hasRange ? $fmt($r['min_value']) : '', 'max' => $hasRange ? $fmt($r['max_value']) : '',
                               'up' => $fmt($r['plus_tolerance']), 'lo' => $fmt($r['minus_tolerance']),
                               'type' => $r['result_type'] === 'OKNG' ? 'OKNG' : 'NUM'],
                ];
            }
        } catch (Throwable $e) { error_log('qc_face_state: ' . $e->getMessage()); }
        return $out;
    }
}
if (!function_exists('qc_face_validate')) {
    // 存檔前驗證（鐵律8：前端擋一次、這裡同規則再擋一次）；不合格丟 Exception
    function qc_face_validate($pdo, $fid, $face, $piece, $items, $excludeFormId = 0) {
        if (!in_array($face, ['A', 'B', 'C', 'D'], true)) throw new Exception('請選擇本次檢驗的面（A～D 面）');
        if ($piece < 1) throw new Exception('請選擇這是第幾顆（新的一顆或接續上次同一顆）');
        $state = qc_face_state($pdo, $fid, $excludeFormId);
        $used = $state[$piece]['balloons'] ?? [];
        $seen = [];
        foreach ($items as $it) {
            if (trim((string)($it['name'] ?? '')) === '') continue;
            $code = trim((string)($it['balloon'] ?? ''));
            if ($code === '') throw new Exception('「' . $it['name'] . '」未填編號（多面分段檢驗每個項目都要填圖面編號）');
            // 編號格式：單一英文字母(A～Z)，或 1～99 的純數字（不可 0 開頭、不可小數點、不可英數混合）
            if (!preg_match('/^([A-Za-z]|[1-9][0-9]?)$/', $code))
                throw new Exception('編號「' . $code . '」格式不正確：只能是單一英文字母（A～Z），或 1～99 的純數字（不可 0 開頭、不可小數點、不可英數混合）');
            $k = qc_face_key($code);
            if (isset($seen[$k])) throw new Exception('編號「' . $code . '」在這張檢驗單內重複');
            $seen[$k] = true;
            if (isset($used[$k])) {
                $u = $used[$k];
                if ($u['state'] === 'DONE') throw new Exception('編號「' . $code . '」第' . $piece . '顆已於 ' . $u['face'] . ' 面驗過（合格），不可重複檢驗');
                if ($u['state'] === 'ABNORMAL') throw new Exception('編號「' . $code . '」第' . $piece . '顆在 ' . $u['face'] . ' 面已判 NG 並開立異常單，不可再驗；如要驗請選「新的一顆」');
            }
            if (($it['verdict'] ?? '') === 'NG' && !in_array($it['ng_action'] ?? '', ['REWORK', 'ABNORMAL'], true))
                throw new Exception('編號「' . $code . '」判定 NG：請選擇處置（重工／開立異常單）');
        }
    }
}
if (!function_exists('qc_face_save')) {
    // 在 qc_persist_readings 之後呼叫（同一個 transaction 內）：寫面／顆、編號、NG 處置
    function qc_face_save($pdo, $qid, $face, $piece, $items, $itemIds) {
        $pdo->prepare("UPDATE qc_check_form SET face_code=?, piece_no=? WHERE qc_form_id=?")->execute([$face, (int)$piece, $qid]);
        $pdo->prepare("DELETE FROM qc_form_item_ng WHERE qc_form_id=?")->execute([$qid]);
        $vSt = $pdo->prepare("SELECT item_verdict FROM qc_measurement WHERE qc_form_id=? AND item_id=? LIMIT 1");
        $insNg = $pdo->prepare("INSERT INTO qc_form_item_ng (qc_form_id, item_id, ng_action, created_at) VALUES (?, ?, ?, NOW())");
        $upCode = $pdo->prepare("UPDATE qc_inspection_item SET item_code=? WHERE item_id=? AND is_active=0");
        foreach ($items as $idx => $it) {
            $iid = $itemIds[$idx] ?? null;
            if (!$iid) continue;
            $upCode->execute([mb_substr(trim((string)($it['balloon'] ?? '')), 0, 10), (int)$iid]);
            $vSt->execute([$qid, (int)$iid]);
            if ((string)$vSt->fetchColumn() === 'NG') {
                $act = ($it['ng_action'] ?? '') === 'ABNORMAL' ? 'ABNORMAL' : 'REWORK';
                $insNg->execute([$qid, (int)$iid, $act]);
            }
        }
    }
}
