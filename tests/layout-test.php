<?php
/* layout-test.php - the result layout (include/LayoutE.php, 2026.12.05e) on the example servers and the replay cases:
 * the engine's remainder.parts add up to what it explains; every cause has one table row and one hidden detail with its
 * full card; every waterfall part button filters to rows that exist; findings are placed by rule id, PCI address and item
 * kind, so a changed title moves nothing (control: the same finding with another rule id moves); the workload rule's
 * effort reads "Container or VM change"; a waiting card's "saves now" is the engine's swap saving; text is escaped. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }

$rules = FluxEngine::loadRules("$root/rules");
$hosts = [];
foreach (['example-a', 'example-b'] as $h) {
    $f = json_decode((string)file_get_contents(__DIR__ . "/hosts/run/$h.facts.json"), true);
    $o = json_decode((string)file_get_contents(__DIR__ . "/hosts/run/$h.overlay.json"), true); unset($o['_note']);
    $hosts[$h] = array_replace_recursive($f, $o);
}
foreach ($hosts as $h => $facts) {
    $st = (new FluxEngine($facts, $rules))->stack();
    $r = $st['remainder'];
    check("$h: the engine gives remainder.parts", is_array($r['parts'] ?? null) && count($r['parts']) >= 2);
    $known = array_filter($r['parts'], fn($p) => $p['key'] !== 'rest');
    $lo = array_sum(array_column($known, 'w_min')); $hi = array_sum(array_column($known, 'w_max'));
    check("$h: the parts add up to the explained watts", abs($lo - $r['explained_w'][0]) < 0.01 && abs($hi - $r['explained_w'][1]) < 0.01, "$lo-$hi vs " . implode('-', $r['explained_w']));
    check("$h: one part per reading line, plus the remainder", count($r['parts']) === count($r['lines']) + 1);
    $html = FluxLayoutE::render($facts, $st, 'taken');
    $causes = count($st['blockers']) + count($st['disk']) + count($st['box']);
    check("$h: one table row group per cause ($causes)", substr_count($html, '<tbody class="fe-g"') === $causes);
    check("$h: one hidden detail with its card per cause", substr_count($html, 'class="fe-det"') === $causes && substr_count($html, '<tr class="fe-det" id="fe-d') === $causes);
    preg_match_all('/class="fe-part" data-part="([a-z]+)"/', $html, $btn);
    preg_match_all('/<tbody class="fe-g" data-part="([a-z]+)"/', $html, $rows);
    check("$h: every part button filters to rows that exist", $btn[1] && !array_diff($btn[1], $rows[1]), implode(',', $btn[1]) . ' / ' . implode(',', array_unique($rows[1])));
    check("$h: every cause's part has a button", !array_diff(array_unique($rows[1]), $btn[1]), implode(',', array_diff(array_unique($rows[1]), $btn[1])));
    // the page as Unraid shows it: the layout passes through mark() (terms and page links) and keeps its structure
    $dir = sys_get_temp_dir() . '/fc-layout-' . getmypid(); @mkdir($dir, 0700);
    file_put_contents("$dir/facts.json", json_encode($facts));
    $page = FluxPage::stackHtml($root, $dir);
    array_map('unlink', glob("$dir/*")); rmdir($dir);
    check("$h: the page shows the waterfall and the cause table", str_contains($page, 'class="fe-wf"') && str_contains($page, 'id="fe-t"'));
    check("$h: no term button inside a waterfall or cause button", !preg_match('/<button[^>]*class="fe-(part|x)"[^>]*>(?:(?!<\/button>).)*<button/s', $page));
}

// example-a's HBA has 7 drives behind it and the capture predates the drive vendor: no SATA card can be suggested for it
// (F12). For the payback text, a variant: every drive reads vendor "ATA" (as SATA drives do) and the 7th HBA drive is gone,
// so 6 SATA drives fit an ASM1166-class card
function sataHba(array $f): array {
    unset($f['block']['sdg']);
    foreach ($f['block'] as $dv => $b) if (!str_starts_with((string)$dv, 'nvme')) $f['block'][$dv]['vendor'] = 'ATA';
    return $f;
}
// placement by rule id, PCI address and item kind
$facts = sataHba($hosts['example-a']);
$st = (new FluxEngine($facts, $rules))->stack();
$parts = FluxLayoutE::parts($st['remainder']);
$all = array_merge(array_map(fn($b) => [$b, $b['status'] === 'limiting' ? 'floor' : 'waiting'], $st['blockers']),
    array_map(fn($b) => [$b, 'disks'], $st['disk']), array_map(fn($b) => [$b, 'draw'], $st['box']));
$by = [];
foreach ($all as [$f, $g]) $by[$f['rule']] ??= [$f, $g];
if (isset($by['hba-no-l1'])) {
    [$f, $g] = $by['hba-no-l1'];
    check('the HBA finding sits on its card bar', FluxLayoutE::partOf($f, $g, $parts) === 'card');
    $t = $f; $t['title'] = 'Something else entirely';
    check('a changed title leaves it there', FluxLayoutE::partOf($t, $g, $parts) === 'card');
    $t = $f; $t['bdf'] = '7f:00.0';
    check('control: another PCI address moves it off the card bar', FluxLayoutE::partOf($t, $g, $parts) !== 'card');
    [$now] = FluxLayoutE::savesNow($f, 'waiting', $st);
    check('a waiting card saves the engine\'s swap saving', is_array($f['effect']['swap_w']) && $now == $f['effect']['swap_w'], json_encode($now));
    $t = $f; $t['effect']['swap_w'] = null;
    check('control: without a swap saving it saves 0 W', FluxLayoutE::savesNow($t, 'waiting', $st)[0] === [0, 0]);
} else {
    check('example-a has the hba-no-l1 finding', false);
}
if (isset($by['workload-holds-package'])) {
    [$f, $g] = $by['workload-holds-package'];
    check('the workload finding sits on the CPU bar', FluxLayoutE::partOf($f, $g, $parts) === 'cpu');
    check('its effort is a container or VM change', ($f['effort'] ?? '') === 'workload_change' && FluxLayoutE::EFFORT['workload_change'][0] === 'Container or VM change');
    $a = FluxLayoutE::answer($facts, $st);
    check('the answer gives the wake-up rate in words', str_contains($a, 'the workload wakes it ' . number_format((float)$facts['interrupts']['total_per_s']) . ' times a second'), $a);
    $t = $f; $t['rule'] = 'cpu-lanes-no-l1'; $t['bdf'] = null;
    check('control: the same title under a device rule id is not the CPU bar', FluxLayoutE::partOf($t, 'draw', $parts) !== 'cpu');
} else {
    check('example-a has the workload-holds-package finding', false);
}
if (isset($by['spindown-never'])) {
    [$f, $g] = $by['spindown-never'];
    check('spin-down sits on the hard disk bar', FluxLayoutE::partOf($f, $g, $parts) === 'hdd');
}
check('a card bar label is short', FluxLayoutE::cardLabel('Broadcom / LSI SAS2008 PCI-Express Fusion-MPT SAS-2 [Falcon] card') === 'Broadcom / LSI SAS2008 card');
// the layout keys on data, not on title text
$src = (string)file_get_contents("$root/include/LayoutE.php");
check('LayoutE reads no title text to decide anything', !preg_match('/(str_contains|str_starts_with|preg_match)\(\s*\$(f|lim|t)\b[^;]*title/', $src) && !preg_match('/\$t = \$f\[.title.\]/', $src));
check('control: the title check catches a title test', (bool)preg_match('/(str_contains|str_starts_with|preg_match)\(\s*\$(f|lim|t)\b[^;]*title/', "str_contains(\$f['title'], 'NVMe')"));

// escaping: a title and a label with markup
$f = $by[array_key_first($by)][0];
$f['title'] = '<img src=x onerror=alert(1)>';
$st2 = $st; $st2['box'] = [$f]; $st2['blockers'] = []; $st2['disk'] = [];
$st2['remainder']['parts'][0]['label'] = '<script>x</script>';
$h = FluxLayoutE::render($facts, $st2, '');
check('markup in a title or a part label is escaped', !str_contains($h, '<img src=x') && !str_contains($h, '<script>x') && str_contains($h, '&lt;img src=x'));

// every replay case renders (no PHP warning, a table or the no-cause line)
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException("$msg at $file:$line"); });
$bad = [];
foreach (glob(__DIR__ . '/replay/cases/*.json') as $c) {
    $facts = json_decode((string)file_get_contents($c), true);
    if (!is_array($facts)) continue;
    try {
        $st = (new FluxEngine($facts, $rules))->stack();
        $h = FluxLayoutE::render($facts, $st, '');
        if (!str_contains($h, 'id="fe-t"') && !str_contains($h, 'class="fc-ok"')) $bad[] = basename($c) . ': neither table nor no-cause line';
    } catch (Throwable $e) {
        $bad[] = basename($c) . ': ' . $e->getMessage();
    }
}
restore_error_handler();
check('every replay case renders without a warning', !$bad, implode('; ', array_slice($bad, 0, 3)));

// regression (2026.12.06a, found on the 7.4.0 VM): with a day or more of background history the page feeds
// facts.disk_access; the engine then gives a measured disk one eur_year number, which crashed the layout (round(null))
foreach (['example-a', 'example-b'] as $c) {
    $f = json_decode((string)file_get_contents(__DIR__ . "/hosts/$c.facts.json"), true);
    $f['disk_access'] = [];
    foreach ($f['disks'] ?? [] as $d) $f['disk_access'][(string)($d['name'] ?? '')] = ['span_h' => 48.0, 'gaps_min' => array_fill(0, 16, 180.0)];
    try {
        $h = FluxLayoutE::render($f, (new FluxEngine($f, $rules))->stack(), '');
        $okr = preg_match('~Is spin-down worth it, disk by disk.*?<td>\d+ ' . preg_quote(FluxEcon::cur(), '~') . '/year</td>~s', $h) === 1;
        check("$c with two days of measured gaps: renders, one saving per measured disk", $okr, $okr ? '' : 'no single-number saving row');
    } catch (Throwable $e) {
        check("$c with two days of measured gaps: renders, one saving per measured disk", false, $e->getMessage());
    }
}
check('eurYear: range, one number, nothing', FluxLayoutE::eurYear([1.2, 3.6]) === '1-4 ' . FluxEcon::cur() . '/year' && FluxLayoutE::eurYear(5.4) === '5 ' . FluxEcon::cur() . '/year' && FluxLayoutE::eurYear(null) === '-' && FluxLayoutE::eurYear([null, 1]) === '-');

printf("%s: layout, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
