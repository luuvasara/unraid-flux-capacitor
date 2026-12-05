<?php
/* psu-test.php - the optional PSU refinement (manual inputs are secondary: they only narrow a number).
 * Same facts (tests/hosts/run/example-a.facts.json, wall 144 W from the UPS) with no PSU input, the Ion+ 2 curve,
 * a wrong model (control: must give a different number), an unknown model, and the user's own table. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Engine.php";
$rules = FluxEngine::loadRules("$root/rules");
$fails = 0; $n = 0;
function check(string $what, bool $ok): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fails++; }
$src = __DIR__ . '/hosts/run/example-a.facts.json';
if (!is_file($src)) { $src = __DIR__ . '/hosts/example-a.facts.json'; }
$base = json_decode((string)file_get_contents($src), true);
$run = function (?array $psu) use ($base, $rules, $root): array {
    $f = $base;
    if ($psu !== null) { $f['psu'] = $psu; }
    $e = new FluxEngine($f, $rules);
    $st = $e->stack();
    $p = array_values(array_filter($st['box'], fn($x) => $x['rule'] === 'psu-unknown'))[0] ?? null;
    return ['st' => $st, 'p' => $p, 'd' => FluxEngine::derive($f, FluxEngine::loadPsuModels("$root/rules"))];
};
$none = $run(null);
$ion = $run(['model' => 'Fractal Design Ion+ 2 Platinum 860W', 'curve' => '']);
$part = $run(['model' => 'FD-P-IA2P-860-EU', 'curve' => '']);
$rm = $run(['model' => 'Corsair RM750', 'curve' => '']);
$unk = $run(['model' => 'Acme 9000', 'curve' => '']);
$own = $run(['model' => 'Fractal Design Ion+ 2 Platinum 860W', 'curve' => '20:0.60, 100:0.70']);
$empty = $run(['model' => '', 'curve' => '']);

check('without the input: automatic estimate 13-20 % of the wall, not refined', $none['d']['psu_refined'] === false && $none['d']['psu_loss_w'] === sprintf('%.0f-%.0f W', $none['d']['wall_w'] * 0.13, $none['d']['wall_w'] * 0.20) && str_contains($none['p']['title'], 'estimated'));
check('without the input: the PSU finding is still produced and the analysis is whole', $none['p'] !== null && count($none['st']['blockers']) > 0);
check('empty model/table = same as no input', $empty['d']['psu_loss_w'] === $none['d']['psu_loss_w'] && !$empty['d']['psu_refined']);
check('with the Ion+ 2 model: refined line says "refined by your PSU model" and names the source', $ion['d']['psu_refined'] === true && str_contains($ion['p']['title'], 'refined by your PSU model (Cybenetics report'));
check('with the model: loss differs from the automatic estimate and is narrower', $ion['d']['psu_loss_hi'] - $ion['d']['psu_loss_lo'] < $none['d']['psu_loss_hi'] - $none['d']['psu_loss_lo'] && $ion['d']['psu_loss_hi'] < $none['d']['psu_loss_lo']);
check('the iteration holds: DC / eff(DC) = wall', (function () use ($root) {
    $m = FluxEngine::loadPsuModels("$root/rules")['fractal-ion-plus-2-platinum-860']['points'];
    [$dc, $eff, $loss] = FluxEngine::psuSolve(146.0, $m);
    return abs($dc / $eff - 146.0) < 0.01 && abs($loss - (146.0 - $dc)) < 1e-9;
})());
check('a point of the curve is returned exactly (171.831 W -> 92.788 %)', abs(FluxEngine::psuEff(171.831, FluxEngine::loadPsuModels("$root/rules")['fractal-ion-plus-2-platinum-860']['points']) - 0.92788) < 1e-9);
check('the part number alias finds the same model', $part['d']['psu_loss_w'] === $ion['d']['psu_loss_w'] && $part['d']['psu_refined']);
check('CONTROL: a wrong model gives a different number', $rm['d']['psu_refined'] && $rm['d']['psu_loss_w'] !== $ion['d']['psu_loss_w'] && abs($rm['d']['psu_loss_lo'] - $ion['d']['psu_loss_lo']) > 1.0);
check('CONTROL: the remainder moves with the model', $rm['st']['remainder']['unattributed_w'] !== $ion['st']['remainder']['unattributed_w']);
check('unknown model: automatic estimate stays and the line says the model is not in the table', !$unk['d']['psu_refined'] && $unk['d']['psu_loss_w'] === $none['d']['psu_loss_w'] && str_contains($unk['d']['psu_loss_text'], 'not in the curve table'));
check('own table is used instead of the model', $own['d']['psu_refined'] && $own['d']['psu_loss_w'] !== $ion['d']['psu_loss_w'] && str_contains($own['p']['title'], 'efficiency points you entered'));
check('same findings with and without the input (it only narrows)', array_column($none['st']['box'], 'rule') === array_column($ion['st']['box'], 'rule') && array_column($none['st']['blockers'], 'rule') === array_column($ion['st']['blockers'], 'rule'));
check('remainder is smaller/larger consistently: explained + unattributed brackets the wall', $ion['st']['remainder']['explained_w'][1] + $ion['st']['remainder']['unattributed_w'][0] <= $ion['st']['remainder']['wall_w'] + 0.01);
check('bad table pairs are ignored (one pair = no table)', FluxEngine::psuCurve(['model' => '', 'curve' => '20:0.6'], [])=== null);
echo "$n checks, $fails failed\n";
exit($fails ? 1 : 0);
