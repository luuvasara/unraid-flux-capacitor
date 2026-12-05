<?php
/* wear-test.php - include/Wear.php against model.py's own output (tests/wear/vectors.json from make-vectors.py): gaps
 * from access times, energy and wakes, wear per scenario, break-even wakes/day, per-wake break-even standby; the drive
 * table against drives.tsv (prices there = capacity x the default per TB). Control: a port with the IDEMA figure doubled must miss the b_idema vectors. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Wear.php";
$v = json_decode((string)file_get_contents(__DIR__ . '/wear/vectors.json'), true, 512, JSON_THROW_ON_ERROR);
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; if (!$ok) { echo "FAIL $what" . ($got !== '' ? " (got: $got)" : '') . "\n"; $fails++; } }
function same($a, $b): bool
{
    if ($b === 'inf') return is_infinite((float)$a);
    if (is_array($b)) {
        if (!is_array($a) || count($a) !== count($b)) return false;
        foreach ($b as $k => $x) if (!array_key_exists($k, $a) || !same($a[$k], $x)) return false;
        return true;
    }
    if (is_bool($b)) return $a === $b;
    $a = (float)$a; $b = (float)$b;
    return abs($a - $b) <= 1e-6 * max(1.0, abs($b));
}
$drv = fn(string $k) => FluxWear::drive($k);
// the drive table: every row with a model number equals drives.tsv as model.py reads it
foreach (FluxWear::DRIVES as $k => $r) {
    $d = $drv($k); $m = $v['drives'][$k];
    foreach (['price_eur', 'capacity_tb', 'p_idle_w', 'p_standby_w', 'spinup_extra_j', 'lu_rating'] as $f) check("drives.tsv $k $f", same($d[$f], $m[$f]), (string)$d[$f]);
    check("drives.tsv $k p_idle_epc_w", $m['p_idle_epc_w'] === null ? $d['p_idle_epc_w'] === null : same($d['p_idle_epc_w'], $m['p_idle_epc_w']));
}
foreach ($v['gaps'] as $c) {
    check('gaps ' . json_encode($c['accesses']), same(FluxWear::gapsFromAccesses($c['accesses'], $c['window_start'], $c['window_end']), $c['out']), json_encode(FluxWear::gapsFromAccesses($c['accesses'], $c['window_start'], $c['window_end'])));
}
foreach ($v['energy'] as $c) {
    $d = $drv($c['drive']);
    $o = FluxWear::energyAndWakes($c['g'], (float)$c['timer'], $d['p_idle_w'], $d['p_standby_w'], $d['spinup_extra_j']);
    check("energy {$c['drive']} timer {$c['timer']}", same($o, $c['out']), json_encode($o));
}
foreach ($v['wear'] as $c) {
    if (!isset(FluxWear::DRIVES[$c['drive']])) continue;
    $o = FluxWear::wearCostPerYear($c['scenario'], (float)$c['wakes_per_year'], $drv($c['drive']));
    check("wear {$c['scenario']} {$c['drive']} {$c['wakes_per_year']}", same($o, $c['out']), (string)$o);
}
$be = 0;
foreach ($v['break_even'] as $c) {
    if (!isset(FluxWear::DRIVES[$c['drive']])) continue;
    $o = FluxWear::breakEvenWakesPerDay($drv($c['drive']), (float)$c['timer'], (float)$c['price'], $c['scenario']);
    check("break-even {$c['drive']} {$c['timer']} min {$c['price']} {$c['scenario']}", same($o, $c['out']), (string)$o);
    $be++;
}
foreach ($v['per_wake'] as $c) {
    if (!isset(FluxWear::DRIVES[$c['drive']])) continue;
    $o = FluxWear::perWakeBreakEvenStandbyMin($drv($c['drive']), (float)$c['price'], $c['scenario']);
    check("per-wake {$c['drive']} {$c['price']} {$c['scenario']}", same($o, $c['out']), (string)$o);
}
// generic profile: capacity x the example 45.5 per TB, NAS load/unload rating, marked generic
$g = FluxWear::profile('SOME UNKNOWN HDD', 10.0);
check('an unknown model is generic, priced by capacity x 45.5 per TB', $g['generic'] && same($g['price_eur'], 455.0) && same($g['lu_rating'], 600000));
check('the default price is labelled an example to replace', str_contains($g['price_src'], 'example price') && str_contains($g['price_src'], 'set your own'));
FluxWear::setPerTb(30.0);
$g2 = FluxWear::profile('SOME UNKNOWN HDD', 10.0); $k2 = FluxWear::profile('ST24000NT002-3N1101', 24.0);
check('the user setting prices every drive by capacity (unknown and known model)', same($g2['price_eur'], 300.0) && same($k2['price_eur'], 720.0) && str_contains($g2['price_src'], 'your setting'));
FluxWear::setPerTb(null);
check('control: an empty setting returns to the default', same(FluxWear::profile('X', 10.0)['price_eur'], 455.0));
$k = FluxWear::profile('ST24000NT002-3N1101', 24.0);
check('a known model is matched by its prefix', !$k['generic'] && $k['key'] === 'ironwolfpro24');
// control: the IDEMA figure doubled must miss the b_idema break-evens
$c = array_values(array_filter($v['break_even'], fn($c) => $c['scenario'] === 'b_idema' && $c['drive'] === 'ironwolfpro24'))[0];
$d = $drv('ironwolfpro24'); $d['price_eur'] *= 2;   // same effect as doubling the adder: wear x 2
check('control: doubled wear moves the b_idema break-even', !same(FluxWear::breakEvenWakesPerDay($d, (float)$c['timer'], (float)$c['price'], 'b_idema'), $c['out']));
check('python round: half to even', FluxWear::pyRound(182.5) === 182 && FluxWear::pyRound(183.5) === 184 && FluxWear::pyRound(2.4) === 2);
printf("%s: wear model port, %d checks (%d break-evens), %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $be, $fails);
exit($fails ? 1 : 0);
