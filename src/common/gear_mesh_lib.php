<?php
// c:\MAMP\htdocs\EGsystem\src\common\gear_mesh_lib.php
// ── 兩齒輪互咬計算（唯一實作，禁止各頁自刻）──────────────────────────────────────
// 2026-12-11 新增。使用者需求：兩個互咬的齒輪（模數／壓力角／螺旋角必相同）做基本計算，
// 設定中心距後自動建議「跨齒厚」或「跨銷(珠)徑」的尺寸與公差，並有圖面＋轉動動畫。
//   API（唯一端點）：views/Sales/gear_mesh_api.php        ← 訂單追蹤／批圖編輯器都打這支
//   畫面（浮動視窗＋動畫）：views/Sales/_gear_mesh_tool_ui.php
//   權限：沿用齒輪計算（gear_tool_can_use）。本庫是純計算，不讀寫任何資料表。
//
// 公式口徑（外齒、法面模數 mn、斜齒時 β≠0）：
//   mt=mn/cosβ；αt=atan(tanαn/cosβ)；d=mt·z；db=d·cosαt；a0=(d1+d2)/2
//   βb：sinβb=sinβ·cosαn
//   無背隙時：invαwt = invαt + 2·tanαn·(x1+x2)/(z1+z2)，a = a0·cosαt/cosαwt
//   背隙：以工作節圓上的圓周背隙 jwt = pw − (sw1+sw2)，jn = jwt·cosαwt·cosβb
//        （swi＝工作節圓上的橫向齒厚＝rwi·(θbi − 2·invαwt)，θbi＝基圓上全齒厚角）
//   齒厚減薄 R（法向、兩齒輪合計）對 jn 是線性的 → 由 jn 目標反解 R（K 為每單位 R 的 jn 變化量）
//   跨齒厚 W = mn·cosαn·[π(k−0.5)+z·invαt] + 2·x·mn·sinαn；齒厚偏差 ΔSn → ΔW = ΔSn·cosαn
//   跨球 M（斜齒用球）：invαk = dp/(z·mn·cosαn) − π/(2z) + invαt + 2x·tanαn/z
//        偶數齒 M = db/cosαk + dp；奇數齒 M = db/cosαk·cos(π/2z) + dp
//   齒厚偏差一律換成等效轉位量 x' = x + ΔSn/(2·mn·tanαn) 後重算（精確，不用微分近似）。

function gm_inv(float $a): float { return tan($a) - $a; }

/** 由 invα 反解 α（弧度），牛頓法 */
function gm_inv_solve(float $v): float {
    if ($v <= 0) return 0.0;
    $a = min(1.4, pow(3 * $v, 1 / 3));
    for ($i = 0; $i < 80; $i++) {
        $t2 = pow(tan($a), 2);
        if ($t2 < 1e-14) break;
        $n = $a - (tan($a) - $a - $v) / $t2;
        if ($n <= 0) $n = $a / 2;
        if ($n > 1.5) $n = 1.5;
        if (abs($n - $a) < 1e-15) { $a = $n; break; }
        $a = $n;
    }
    return $a;
}

/** 工作中心距 a 下，兩齒輪（轉位 x1/x2，可含齒厚減薄後的等效 x）的背隙：[jwt, jn, αwt] */
function gm_backlash(array $P, float $a, float $x1, float $x2): array {
    $cw = $P['a0'] * cos($P['at']) / $a;
    if ($cw > 1) $cw = 1.0;
    $aw = acos($cw);
    $iw = gm_inv($aw);
    $t  = tan($P['an']);
    $iat = gm_inv($P['at']);
    $sw = 0.0;
    foreach ([[$P['db1'], $P['z1'], $x1], [$P['db2'], $P['z2'], $x2]] as $g) {
        [$db, $z, $x] = $g;
        $rw  = $db / (2 * $cw);
        $thb = M_PI / $z + 4 * $x * $t / $z + 2 * $iat;
        $sw += $rw * ($thb - 2 * $iw);
    }
    $pw  = M_PI * $P['db1'] / ($P['z1'] * $cw);
    $jwt = $pw - $sw;
    return [$jwt, $jwt * $cw * cos($P['bb']), $aw];
}

/** 跨齒厚（法向齒厚偏差用等效 x'） */
function gm_span_w(array $G, int $k, float $xe): float {
    return $G['mn'] * cos($G['an']) * (M_PI * ($k - 0.5) + $G['z'] * gm_inv($G['at'])) + 2 * $xe * $G['mn'] * sin($G['an']);
}

/** 跨球：回 [M, αk, 接觸點半徑 rc, 球心直徑 dm] 或 null */
function gm_ball_m(array $G, float $dp, float $xe): ?array {
    $z = $G['z'];
    $iak = $dp / ($z * $G['mn'] * cos($G['an'])) - M_PI / (2 * $z) + gm_inv($G['at']) + 2 * $xe * tan($G['an']) / $z;
    if ($iak <= 0) return null;
    $ak = gm_inv_solve($iak);
    if ($ak >= 1.5) return null;
    $dm = $G['db'] / cos($ak);
    $M  = ($z % 2 === 0) ? $dm + $dp : $dm * cos(M_PI / (2 * $z)) + $dp;
    $tc = tan($ak) - $dp / $G['db'];
    $rc = $G['db'] / 2 * sqrt(1 + $tc * $tc);
    return [$M, $ak, $rc, $dm];
}

/**
 * 主計算。$in 欄位（字串／數字皆可，空白＝未填）：
 *   mn, an(壓力角°,預設20), beta(螺旋角°,預設0；正=齒輪1右旋、齒輪2自動左旋), z1, z2,
 *   ha(齒頂高係數,預設1), cs(頂隙係數,預設0.25), b(齒寬,選填),
 *   mode: 'x'＝依轉位係數算中心距（預設）／'a'＝依中心距算轉位係數,
 *   x1, x2, a,
 *   jn_min, jn_max（法向背隙範圍,預設 0.05～0.12）, a_tol（中心距公差 ±,預設0）,
 *   share1（齒輪1 分攤齒厚減薄的百分比,預設50）, pin1, pin2（跨球徑,選填）
 */
function gm_calc(array $in): array {
    $bad = [];
    $get = function (string $k, $def, $min, $max, string $label) use ($in, &$bad) {
        $v = $in[$k] ?? null;
        if ($v === null || trim((string)$v) === '') return $def;
        if (!is_numeric($v)) { $bad[] = "{$label}不是數字"; return $def; }
        $v = (float)$v;
        if (($min !== null && $v < $min) || ($max !== null && $v > $max)) $bad[] = "{$label}超出範圍（{$min}～{$max}）";
        return $v;
    };
    $mn   = $get('mn', null, 0.05, 100, '法面模數 mn');
    $anD  = $get('an', 20.0, 5, 35, '壓力角');
    $beD  = $get('beta', 0.0, -60, 60, '螺旋角');
    $z1f  = $get('z1', null, 5, 500, '齒輪1齒數');
    $z2f  = $get('z2', null, 5, 500, '齒輪2齒數');
    $ha   = $get('ha', 1.0, 0.5, 1.5, '齒頂高係數');
    $cs   = $get('cs', 0.25, 0, 0.6, '頂隙係數');
    $b    = $get('b', 0.0, 0, 2000, '齒寬');
    $jmin = $get('jn_min', 0.05, -1, 5, '背隙下限');
    $jmax = $get('jn_max', 0.12, -1, 5, '背隙上限');
    $atol = $get('a_tol', 0.0, 0, 5, '中心距公差');
    $shr  = $get('share1', 50.0, 0, 100, '齒輪1分攤比例') / 100;
    $x1in = $get('x1', null, -3, 3, '齒輪1轉位係數');
    $x2in = $get('x2', null, -3, 3, '齒輪2轉位係數');
    $ain  = $get('a', null, 1, 5000, '中心距');
    $pin1 = $get('pin1', null, 0.05, 200, '齒輪1跨球徑');
    $pin2 = $get('pin2', null, 0.05, 200, '齒輪2跨球徑');
    $mode = (($in['mode'] ?? 'x') === 'a') ? 'a' : 'x';

    if ($mn === null) $bad[] = '請填法面模數 mn';
    if ($z1f === null) $bad[] = '請填齒輪1齒數';
    if ($z2f === null) $bad[] = '請填齒輪2齒數';
    if ($z1f !== null && $z1f != floor($z1f)) $bad[] = '齒輪1齒數必須是整數';
    if ($z2f !== null && $z2f != floor($z2f)) $bad[] = '齒輪2齒數必須是整數';
    if ($mode === 'a' && $ain === null) $bad[] = '「依中心距」模式要填中心距 a';
    if ($jmin > $jmax) $bad[] = '背隙下限不可大於上限';
    if ($bad) return ['success' => false, 'message' => implode('；', $bad)];

    $z1 = (int)$z1f; $z2 = (int)$z2f;
    $an = deg2rad($anD); $be = deg2rad($beD);
    $cb = cos($be); $t = tan($an);
    $at = atan($t / $cb);
    $bb = asin(sin($be) * cos($an));
    $mt = $mn / $cb;
    $d1 = $mt * $z1; $d2 = $mt * $z2;
    $P = [
        'mn' => $mn, 'an' => $an, 'be' => $be, 'at' => $at, 'bb' => $bb,
        'z1' => $z1, 'z2' => $z2, 'db1' => $d1 * cos($at), 'db2' => $d2 * cos($at),
        'a0' => ($d1 + $d2) / 2,
    ];
    $warn = [];
    $zs = $z1 + $z2;
    $iat = gm_inv($at);

    // ── 轉位係數與中心距 ──
    if ($mode === 'x') {
        $x1 = $x1in ?? 0.0; $x2 = $x2in ?? 0.0;
        $iw = $iat + 2 * $t * ($x1 + $x2) / $zs;
        $aw = gm_inv_solve($iw);
        $a  = $P['a0'] * cos($at) / cos($aw);
        $xsum0 = $x1 + $x2;
    } else {
        $a = $ain;
        $cwv = $P['a0'] * cos($at) / $a;
        if ($cwv > 1) return ['success' => false, 'message' => '中心距太小：小於基圓相切的最小中心距 ' . round($P['a0'] * cos($at), 4)];
        $xsum0 = $zs * (gm_inv(acos($cwv)) - $iat) / (2 * $t);
        if ($x1in === null && $x2in === null) { $x1 = $x2 = $xsum0 / 2; }
        elseif ($x2in === null)               { $x1 = $x1in; $x2 = $xsum0 - $x1in; }
        elseif ($x1in === null)               { $x2 = $x2in; $x1 = $xsum0 - $x2in; }
        else                                  { $x1 = $x1in; $x2 = $x2in; }
    }
    $y = ($a - $P['a0']) / $mn;
    [$jwt0, $jn0, $awt] = gm_backlash($P, $a, $x1, $x2);

    // ── 各齒輪幾何 ──
    $hf = $ha + $cs;
    $gears = [];
    foreach ([[1, $z1, $d1, $x1, $x2], [2, $z2, $d2, $x2, $x1]] as $gg) {
        [$no, $z, $d, $x, $xo] = $gg;
        $db = $d * cos($at);
        $da = $d + 2 * $mn * ($ha + $y - $xo);
        $df = $d - 2 * $mn * ($hf - $x);
        $sn = $mn * (M_PI / 2 + 2 * $x * $t);
        $st = $sn / $cb;
        $aat = ($da > $db) ? acos($db / $da) : 0.0;
        $sat = $da * ($st / $d + $iat - gm_inv($aat));
        $xmin = $ha - $z * pow(sin($at), 2) / (2 * $cb);
        $gears[$no] = [
            'no' => $no, 'z' => $z, 'x' => $x, 'd' => $d, 'db' => $db, 'dw' => $db / cos($awt), 'da' => $da, 'df' => $df,
            'sn' => $sn, 'sat' => $sat, 'x_min' => $xmin, 'mn' => $mn, 'an' => $an, 'at' => $at, 'bb' => $bb,
        ];
        if ($x < $xmin - 1e-9) $warn[] = "齒輪{$no} 轉位係數 x=" . round($x, 4) . " 小於不切齒下限 " . round($xmin, 4) . "（齒根可能被切過頭）";
        if ($sat < 0.2 * $mn) $warn[] = "齒輪{$no} 齒頂太尖（齒頂厚 " . round($sat, 3) . " mm＜0.2·mn）";
        elseif ($sat < 0.4 * $mn) $warn[] = "齒輪{$no} 齒頂偏薄（齒頂厚 " . round($sat, 3) . " mm＜0.4·mn）";
    }
    $ra1 = $gears[1]['da'] / 2; $ra2 = $gears[2]['da'] / 2;
    $rb1 = $gears[1]['db'] / 2; $rb2 = $gears[2]['db'] / 2;
    $pbt = M_PI * $mt * cos($at);
    $ea = (sqrt(max(0, $ra1 * $ra1 - $rb1 * $rb1)) + sqrt(max(0, $ra2 * $ra2 - $rb2 * $rb2)) - $a * sin($awt)) / $pbt;
    $eb = $b > 0 ? $b * sin(abs($be)) / (M_PI * $mn) : 0.0;
    $clr = min($a - $ra1 - $gears[2]['df'] / 2, $a - $ra2 - $gears[1]['df'] / 2);
    if ($ea < 1.0) $warn[] = '橫向接觸比 ' . round($ea, 3) . ' 小於 1，無法連續傳動';
    elseif ($ea < 1.2) $warn[] = '橫向接觸比 ' . round($ea, 3) . ' 偏低（建議 ≥ 1.2）';
    if ($clr < 0.1 * $mn) $warn[] = '齒頂與對方齒根的徑向頂隙 ' . round($clr, 3) . ' mm 過小（建議 ≥ 0.1·mn）';
    if ($ra1 >= $a || $ra2 >= $a) $warn[] = '齒頂圓大於中心距，無法組裝';

    // ── 由背隙範圍反解齒厚減薄 ──
    $k_of = function (float $aa) use ($P, $mn, $t, $x1, $x2, $shr): array {
        [, $j0] = gm_backlash($P, $aa, $x1, $x2);
        $e = 1 / (2 * $mn * $t);
        [, $j1] = gm_backlash($P, $aa, $x1 - $shr * $e, $x2 - (1 - $shr) * $e);
        return [$j0, $j1 - $j0];
    };
    $aLo = $a - $atol; $aHi = $a + $atol;
    if ($aLo <= $P['a0'] * cos($at)) return ['success' => false, 'message' => '中心距公差過大'];
    [$jLo, $kLo] = $k_of($aLo);
    [$jHi, $kHi] = $k_of($aHi);
    $Rmin = ($jmin - $jLo) / $kLo;   // 兩齒輪合計的法向齒厚最小減薄量
    $Rmax = ($jmax - $jHi) / $kHi;   // 最大減薄量
    if ($Rmax - $Rmin <= 1e-9) $warn[] = '齒厚公差帶為零或負值：背隙範圍太窄或中心距公差太大，請放寬背隙範圍或縮小中心距公差';
    if ($Rmin < 0) $warn[] = '依目前中心距，齒厚不減薄時背隙已大於下限（需要的減薄量為負值＝齒厚要加厚），請確認中心距與轉位係數';
    $shares = [1 => $shr, 2 => 1 - $shr];

    // ── 跨齒厚／跨球 ──
    foreach ($gears as $no => &$G) {
        $s = $shares[$no];
        $Es = -$s * $Rmin; $Ei = -$s * $Rmax;
        $G['Es'] = $Es; $G['Ei'] = $Ei;
        $e = 1 / (2 * $mn * $t);
        $xEs = $G['x'] + $Es * $e; $xEi = $G['x'] + $Ei * $e;
        $G['x_mid'] = $G['x'] + (($Es + $Ei) / 2) * $e;
        $z = $G['z']; $rb = $G['db'] / 2; $ra = $G['da'] / 2; $rf = $G['df'] / 2; $r0 = $G['d'] / 2 + $G['x'] * $mn;

        // 跨齒數：量測接觸點盡量落在節圓附近、且在齒根與齒頂之間
        $bestK = null; $bestDiff = 1e9; $bestAny = null; $anyDiff = 1e9;
        for ($k = 2; $k <= max(2, intdiv($z, 2)); $k++) {
            $W = gm_span_w($G, $k, $G['x']);
            $rc = sqrt($rb * $rb + pow($W / cos($bb) / 2, 2));
            $df = abs($rc - $r0);
            if ($df < $anyDiff) { $anyDiff = $df; $bestAny = $k; }
            if ($rc >= $rf + 0.05 * $mn && $rc <= $ra - 0.1 * $mn && $df < $bestDiff) { $bestDiff = $df; $bestK = $k; }
        }
        $k = $bestK ?? $bestAny ?? 2;
        if ($bestK === null) $warn[] = "齒輪{$no} 找不到接觸點落在齒面有效範圍的跨齒數，跨齒厚僅供參考";
        $W0 = gm_span_w($G, $k, $G['x']);
        $Wt = $W0 / cos($bb);
        $G['span'] = [
            'k' => $k, 'W' => $W0,
            'W_max' => gm_span_w($G, $k, $xEs), 'W_min' => gm_span_w($G, $k, $xEi),
            'rc' => sqrt($rb * $rb + $Wt * $Wt / 4),
            'b_need' => abs($be) > 1e-9 ? $W0 * sin($bb) + 2.0 : 0.0,
        ];
        if ($b > 0 && $G['span']['b_need'] > 0 && $b < $G['span']['b_need']) {
            $warn[] = "齒輪{$no} 齒寬 {$b} 小於跨齒厚量測所需約 " . round($G['span']['b_need'], 1) . " mm（斜齒量測面會超出齒寬）";
        }

        // 跨球：球徑未填 → 自動建議（接觸點盡量在節圓附近，且球不可碰齒根、接觸點不可超出齒頂）
        $dpIn = $no === 1 ? $pin1 : $pin2;
        $dp0 = $mn * cos($an) * (M_PI / 2 - 2 * $G['x'] * $t);   // 理論：接觸在基準節圓
        if ($dp0 <= 0) $dp0 = 0.8 * $mn;
        $auto = ($dpIn === null);
        $dp = $dpIn;
        if ($auto) {
            $bestD = null; $bestE = 1e9;
            for ($c = floor($dp0 * 0.7 * 10) / 10; $c <= $dp0 * 1.3 + 1e-9; $c = round($c + 0.1, 1)) {
                if ($c <= 0) continue;
                $r = gm_ball_m($G, $c, $G['x']);
                if (!$r) continue;
                [, , $rc, $dm] = $r;
                if ($rc < $rf + 0.05 * $mn || $rc > $ra - 0.2 * $mn) continue;
                if ($dm / 2 - $c / 2 < $rf) continue;
                $e2 = abs($rc - $r0);
                if ($e2 < $bestE) { $bestE = $e2; $bestD = $c; }
            }
            $dp = $bestD ?? round($dp0, 2);
        }
        $r0m = gm_ball_m($G, $dp, $G['x']);
        if (!$r0m) {
            $G['pin'] = null;
            $warn[] = "齒輪{$no} 跨球徑 {$dp} 算不出有效的接觸點（球徑過小或過大）";
        } else {
            [$M0, $ak, $rc, $dm] = $r0m;
            $rMax = gm_ball_m($G, $dp, $xEs); $rMin = gm_ball_m($G, $dp, $xEi);
            $G['pin'] = [
                'dp' => $dp, 'auto' => $auto, 'dp_theory' => $dp0, 'M' => $M0, 'ak' => rad2deg($ak), 'rc' => $rc, 'dm' => $dm,
                'M_max' => $rMax ? $rMax[0] : null, 'M_min' => $rMin ? $rMin[0] : null,
            ];
            if ($rc < $rf + 0.05 * $mn) $warn[] = "齒輪{$no} 跨球接觸點太靠近齒根，請換較小的球徑";
            if ($rc > $ra - 0.1 * $mn) $warn[] = "齒輪{$no} 跨球接觸點超出齒頂，請換較大的球徑";
            if ($dm / 2 - $dp / 2 < $rf) $warn[] = "齒輪{$no} 球底會碰到齒根圓，請換較小的球徑";
        }
        // 動畫用：減薄後平均齒厚的基圓半齒角
        $G['psi_b'] = M_PI / (2 * $z) + 2 * $G['x_mid'] * $t / $z + $iat;
        $G['ra'] = $ra; $G['rb'] = $rb; $G['rf'] = $rf;
    }
    unset($G);

    $round = function ($v) use (&$round) {
        if (is_array($v)) return array_map($round, $v);
        return is_float($v) ? round($v, 6) : $v;
    };
    return $round([
        'success' => true,
        'warn' => $warn,
        'input' => ['mode' => $mode, 'mn' => $mn, 'an' => $anD, 'beta' => $beD, 'z1' => $z1, 'z2' => $z2, 'b' => $b,
                    'jn_min' => $jmin, 'jn_max' => $jmax, 'a_tol' => $atol, 'share1' => $shr * 100],
        'pair' => [
            'ratio' => $z2 / $z1, 'mt' => $mt, 'at_deg' => rad2deg($at), 'bb_deg' => rad2deg($bb),
            'a0' => $P['a0'], 'a' => $a, 'y' => $y, 'awt_deg' => rad2deg($awt),
            'xsum' => $x1 + $x2, 'xsum0' => $xsum0,
            'jn0' => $jn0, 'jwt0' => $jwt0, 'ea' => $ea, 'eb' => $eb, 'e' => $ea + $eb, 'clr' => $clr,
            'hand1' => $beD == 0 ? '—' : ($beD > 0 ? '右旋' : '左旋'), 'hand2' => $beD == 0 ? '—' : ($beD > 0 ? '左旋' : '右旋'),
            'R_min' => $Rmin, 'R_max' => $Rmax,
        ],
        'gears' => [1 => $gears[1], 2 => $gears[2]],
    ]);
}
