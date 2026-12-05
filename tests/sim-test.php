<?php
/* sim-test.php - Econ.php (the PHP port) against tests/sim/vectors.json (produced by sim.py itself).
 * Every number is compared with a relative tolerance of 1e-9; "inf"/"nan" strings stand for INF/NAN. Exit 1 on any miss. */
declare(strict_types=1);
require __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor/include/Econ.php';
$v = json_decode((string)file_get_contents(__DIR__ . '/sim/vectors.json'), true, 512, JSON_THROW_ON_ERROR);
$fails = 0; $checked = 0;
function cmp($want, $got, string $at): void {
    global $fails, $checked;
    if (is_array($want)) {
        if (!is_array($got)) { echo "FAIL $at: not an array\n"; $fails++; return; }
        foreach ($want as $k => $w) {
            if (!array_key_exists($k, $got)) { echo "FAIL $at.$k: missing in PHP\n"; $fails++; continue; }
            cmp($w, $got[$k], "$at.$k");
        }
        foreach ($got as $k => $_) if (!array_key_exists($k, $want)) { echo "FAIL $at.$k: extra in PHP\n"; $fails++; }
        return;
    }
    $checked++;
    if ($want === 'inf') { if (!(is_float($got) && is_infinite($got))) { echo "FAIL $at: want inf got " . var_export($got, true) . "\n"; $fails++; } return; }
    if ($want === 'nan') { if (!(is_float($got) && is_nan($got))) { echo "FAIL $at: want nan\n"; $fails++; } return; }
    if (is_bool($want) || is_string($want)) { if ($want !== $got) { echo "FAIL $at: want " . var_export($want, true) . ' got ' . var_export($got, true) . "\n"; $fails++; } return; }
    $w = (float)$want; $g = (float)$got;
    if (abs($w - $g) > 1e-9 * max(1.0, abs($w))) { echo "FAIL $at: want $w got $g\n"; $fails++; }
}
cmp($v['examples'], FluxEcon::examples(), 'examples');
foreach ($v['hdd_grid'] as $i => $g) cmp($g['out'], FluxEcon::hddPattern(...array_map('floatval', $g['args'])), "hdd_grid[$i]");
foreach ($v['chains'] as $i => $c) cmp($c['out'], FluxEcon::chain($c['blockers'], FluxEcon::PLATFORMS['intel_desktop_modern'], $c['cap']), "chains[$i]");
cmp($v['budget_gap_50k_5y'], FluxEcon::ssBudgetMinGap(50000, 5), 'budget');
// negative control: the comparison must be able to fail
$bad = $v['examples']; $bad['E5_min_gap_for_50k_5y_min'] += 1; $before = $fails;
ob_start(); cmp($bad['E5_min_gap_for_50k_5y_min'], FluxEcon::examples()['E5_min_gap_for_50k_5y_min'], 'control'); ob_end_clean();
if ($fails !== $before + 1) { echo "FAIL control: a changed vector was not caught\n"; $fails = $before + 1; } else { $fails = $before; }
echo ($fails ? "FAILED" : "OK") . ": sim port, $checked values compared, $fails failure(s)\n";
exit($fails ? 1 : 0);
