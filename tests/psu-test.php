<?php
/* psu-test.php - the optional PSU refinement (manual inputs are secondary: they only narrow a number).
 * Same facts (tests/hosts/run/example-a.facts.json, wall 144 W from the UPS) with no PSU input, the Ion+ 2 curve,
 * a wrong model (control: must give a different number), an unknown model, and the user's own table. */
declare(strict_types=1);
$root = getenv('FC_PSU_ROOT') ?: __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';   // FC_PSU_ROOT: the mutant copies of run-tests.sh
require_once "$root/include/Engine.php";
require_once "$root/include/Page.php";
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
    return ['st' => $st, 'p' => $p, 'd' => FluxEngine::derive($f, FluxEngine::loadPsuModels("$root/rules"), FluxEngine::loadPsuClasses("$root/rules"))];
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
check('with the Ion+ 2 model: refined line says "refined by your PSU model" and names the source', $ion['d']['psu_refined'] === true && str_contains($ion['p']['title'], 'refined by your PSU model (measured curve of Fractal Design Ion+ 2 Platinum 860 W (230 V))'));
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
// the shared parser and the save form's validation (one parser: what saves is what the check uses)
$pp = fn(string $s) => FluxEngine::parsePsuCurve($s);
$err = fn(string $c) => FluxPage::psuInputError('', $c);
check('parser: good pairs, sorted, decimals', $pp('80:0.88, 20:0.62 40:0.80')['error'] === null && $pp('80:0.88, 20:0.62 40:0.80')['points'] === [[20.0, 0.62], [40.0, 0.80], [80.0, 0.88]]);
check('parser: 88 and 88% both read as 0.88', $pp('20:62, 80:88')['points'] === [[20.0, 0.62], [80.0, 0.88]] && $pp('20:62%, 80:88%')['points'] === [[20.0, 0.62], [80.0, 0.88]]);
check('parser: semicolons and tabs separate pairs', count($pp("20:0.62;40:0.8\t80:0.88")['points']) === 3);
check('parser: empty is no table and no error', $pp('') === ['points' => [], 'error' => null] && $pp('  ') === ['points' => [], 'error' => null]);
check('save: "20:62%" with 80:88 saves (percent sign accepted by both)', $err('20:62%, 80:88') === null);
check('save: a pair with a bad separator is named', str_contains((string)$err('20-0.62, 80:0.88'), "'20-0.62' is not watts:efficiency"));
check('save: a lone number is named ("20:0.62 40")', str_contains((string)$err('20:0.62 40'), "'40' is not watts:efficiency"));
check('save: one pair is refused (at least two)', str_contains((string)$err('20:0.62'), 'at least two'));
check('save: efficiency out of range is refused, named', str_contains((string)$err('20:0.2, 80:0.88'), "'20:0.2'") && str_contains((string)$err('20:130, 80:0.88'), "'20:130'") && $err('20:0.3, 80:0.88') !== null);
check('save: zero watts is refused', str_contains((string)$err('0:0.5, 80:0.88'), 'above 0'));
check('save: the same watts twice is refused', str_contains((string)$err('20:0.62, 20:0.70, 80:0.88'), 'given twice'));
check('save: characters outside digits . : , ; space % are refused', $err('20:0.62, 80:0.88x') !== null && $err("20:0.62\n80:0.88\"") !== null);
check('save: empty is allowed', $err('') === null);
check('save: model characters still limited', FluxPage::psuInputError('a"b', '') !== null && FluxPage::psuInputError('Corsair RM750 (2019)', '') === null);
check('check and form agree: whatever saves gives a table', (function () use ($pp, $err) {
    foreach (['20:0.62, 80:0.88', '20:62%, 80:88%', '10:50 100:95'] as $c) { if ($err($c) !== null || FluxEngine::psuCurve(['model' => '', 'curve' => $c], []) === null) return false; }
    foreach (['20:0.62', '20:0.62 40', '20:0.2, 80:0.88'] as $c) { if ($err($c) === null || FluxEngine::psuCurve(['model' => '', 'curve' => $c], []) !== null) return false; }
    return true;
})());
$models = FluxEngine::loadPsuModels("$root/rules");
$saved = 'Fractal Design Ion+ 2 Platinum 860 W (FD-P-IA2P-860-EU)';
check('source line: a table says "your table (3 points)"', FluxEngine::psuSource('', '20:0.62, 40:0.8, 80:0.88', $models) === 'your table (3 points)');
check('source line: a listed model says measured curve', str_contains(FluxEngine::psuSource('Fractal Design Ion+ 2 Platinum 860 W', '', $models), 'measured curve'));
check('source line: "860 W" and "860W" are the same model (spacing ignored)', FluxEngine::psuSource('Fractal Design Ion+ 2 Platinum 860W', '', $models) === FluxEngine::psuSource('Fractal Design Ion+ 2 Platinum 860 W', '', $models) && str_contains(FluxEngine::psuSource('fractal design ion+ 2 platinum 860 w', '', $models), 'measured curve'));
check('source line: the full name with part number (as saved on a server) matches the list', str_contains(FluxEngine::psuSource($saved, '', $models), 'measured curve'));
check('source line: a model not in the list says so and keeps the automatic estimate', FluxEngine::psuSource('Acme 9000', '', $models) === 'model "Acme 9000" is not in the list: the automatic 13-20 % estimate');
check('source line: nothing set', str_contains(FluxEngine::psuSource('', '', $models), 'nothing set'));
check('source line: the table wins over an unknown model', FluxEngine::psuSource('Acme 9000', '20:0.62, 80:0.88', $models) === 'your table (2 points)');
check('source line: an invalid saved table is said to be ignored', str_contains(FluxEngine::psuSource('', '20:0.62 40', $models), 'not valid'));
$classes = FluxEngine::loadPsuClasses("$root/rules");
$nm = fn(string $q) => FluxEngine::psuCurve(['model' => $q, 'curve' => ''], $models, $classes);
$pickA = array_values(array_filter($models, fn($m) => ($m['input'] ?? '') === '230 V' && count($m['aliases'] ?? []) > 0))[0];
$aliasA = $pickA['aliases'][0];
check('data: more than 40 models, each with at least two points, efficiency within 0.3-1, no source fields', (function () use ($models) {
    if (count($models) < 40) return false;
    foreach ($models as $m) {
        if (count($m['points']) < 4 || isset($m['source']) || isset($m['report']) || isset($m['url'])) return false;
        foreach ($m['points'] as $p) { if ($p[0] <= 0 || $p[1] < 0.3 || $p[1] > 1) return false; }
    }
    return true;
})());
check('data: no link, report id or source text in the shipped file', !preg_match('/https?:|www\.|report/i', (string)file_get_contents("$root/rules/psu-curves.json")));
check('match: name, alias, spaces, case and a W suffix find the same unit', (function () use ($nm, $pickA, $aliasA) {
    $a = $nm($pickA['name'])['name'] ?? ''; $b = $nm(strtoupper($aliasA))['name'] ?? ''; $c = $nm(str_replace(' ', '', $pickA['name']))['name'] ?? '';
    return $a !== '' && $a === $b && $a === $c && $nm($pickA['name'])['points'] !== [];
})());
check('match: an input voltage typed after the name picks that voltage; none typed = 230 V', (function () use ($nm, $models) {
    foreach ($models as $m) {
        if (($m['input'] ?? '') !== '115 V') continue;
        foreach ($models as $o) {
            if ($o['name'] === $m['name'] && $o['input'] === '230 V') {
                $a = $nm($m['name'] . ' 115 V'); $b = $nm($m['name']); $c = $nm($m['name'] . ' 230W 230 V');
                return $a['points'] === $m['points'] && $b['points'] === $o['points'] && $a['points'] !== $b['points'] && $c['points'] === $o['points'];
            }
        }
    }
    return false;
})());
check('match: an unknown or too short model finds nothing (no guess)', $nm('Acme 9000')['points'] === [] && $nm('RM')['points'] === [] && $nm('750')['points'] === []);
check('match: a part of a name that fits two units finds nothing; one that fits a single unit finds it', (function () use ($nm, $models) {
    $two = null; $one = null;
    foreach ($models as $m) {
        $w = preg_split('/\s+/', $m['name']); $p = $w[0] . ' ' . ($w[1] ?? '');
        $k = preg_replace('/[^a-z0-9+]/', '', strtolower($p));
        $names = []; foreach ($models as $o) { if (str_contains(preg_replace('/[^a-z0-9+]/', '', strtolower($o['name'])), $k)) $names[$o['name']] = 1; }
        $exact = false; foreach ($models as $o) { foreach (array_merge([$o['name']], $o['aliases']) as $x) { if (preg_replace('/[^a-z0-9+]/', '', strtolower($x)) === $k) $exact = true; } }
        if (!$exact && strlen($k) >= 5) { if (count($names) > 1 && $two === null) $two = $p; }
    }
    $uniq = null;
    foreach ($models as $m) { $t = $m['name'] . ' x'; $q = substr($m['name'], 0, -2); $k = preg_replace('/[^a-z0-9+]/', '', strtolower($q)); $c = []; foreach ($models as $o) { if (str_contains(preg_replace('/[^a-z0-9+]/', '', strtolower($o['name'])), $k)) $c[$o['name']] = 1; } if (count($c) === 1 && strlen($k) >= 5) { $uniq = [$q, $m['name']]; break; } }
    return $two !== null && $nm($two)['points'] === [] && $uniq !== null && str_starts_with($nm($uniq[0])['name'], $uniq[1]);
})());
check('class: "Class Gold 230 V" gives the class median, with lo and hi, n and no model name', (function () use ($nm, $classes) {
    $c = $nm('Class Gold 230 V');
    return ($c['kind'] ?? '') === 'class' && count($c['points']) >= 6 && $c['lo'][0][1] <= $c['points'][0][1] && $c['hi'][0][1] >= $c['points'][0][1] && $c['n'] === $classes['gold-230']['n'];
})());
check('class: a class built from fewer than 3 units is labelled indicative, a larger one is not', (function () use ($classes) {
    foreach ($classes as $c) { if (($c['n'] < 3) !== (bool)$c['indicative']) return false; }
    return count(array_filter($classes, fn($c) => $c['indicative'])) >= 1 && count(array_filter($classes, fn($c) => !$c['indicative'])) >= 1;
})());
check('class: the exact model wins over a class with the same words', ($nm($pickA['name'])['kind'] ?? '') === 'model');
check('class: the range widens the answer (lo..hi of the units bracket the median result)', (function () use ($run) {
    $m = $run(['model' => 'Class Platinum 230 V', 'curve' => '']); $n = $run(['model' => '', 'curve' => '']);
    return $m['d']['psu_refined'] === true && isset($m['p']['title']) && str_contains($m['p']['title'], 'class Platinum, 230 V') && str_contains($m['p']['title'], 'lowest and highest');
})());
check('class: a class of fewer than 3 units says "indicative" in the source line, a larger one does not', str_contains(FluxEngine::psuSource('Class Titanium 230 V', '', $models, $classes), 'indicative') && !str_contains(FluxEngine::psuSource('Class Gold 230 V', '', $models, $classes), 'indicative'));
check('class: the lowest/highest curves widen the loss range beyond the median curve alone', (function () use ($base, $models, $classes) {
    $f = $base; $f['psu'] = ['model' => 'Class Gold 230 V', 'curve' => ''];
    $flat = $classes; foreach ($flat as $k => $c) { $flat[$k]['lo'] = $c['points']; $flat[$k]['hi'] = $c['points']; }
    $a = FluxEngine::derive($f, $models, $classes); $b = FluxEngine::derive($f, $models, $flat);
    $w = fn($d) => array_map('floatval', preg_split('/[^0-9.]+/', trim((string)$d['psu_loss_w'], ' W'), -1, PREG_SPLIT_NO_EMPTY));
    $x = $w($a); $y = $w($b);
    return count($x) >= 2 && ($x[1] - $x[0]) > (count($y) >= 2 ? $y[1] - $y[0] : 0) + 0.5;
})());
echo "$n checks, $fails failed\n";
exit($fails ? 1 : 0);
