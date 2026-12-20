<?php
/* run-stack-test.php - two example servers as collected by flux-collect 2026.12.04b (tests/hosts/run/, anonymised) and
 * the same facts with the fields 2026.12.05a reads from the same files (<host>.overlay.json). One check per fix of
 * 2026.12.05a. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Engine.php";
$rules = FluxEngine::loadRules("$root/rules");
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ""): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fails++; }
// example-a's HBA has 7 drives behind it and the capture predates the drive vendor: no SATA card can be suggested for it
// (F12). For the payback text, a variant: every drive reads vendor "ATA" (as SATA drives do) and the 7th HBA drive is gone,
// so 6 SATA drives fit an ASM1166-class card
function sataHba(array $f): array {
    unset($f['block']['sdg']);
    foreach ($f['block'] as $dv => $b) if (!str_starts_with((string)$dv, 'nvme')) $f['block'][$dv]['vendor'] = 'ATA';
    return $f;
}
function load(string $h, bool $overlay): array {
    $f = json_decode((string)file_get_contents(__DIR__ . "/hosts/run/$h.facts.json"), true);
    if ($overlay) {
        $o = json_decode((string)file_get_contents(__DIR__ . "/hosts/run/$h.overlay.json"), true);
        unset($o['_note']);
        $f = array_replace_recursive($f, $o);
    }
    return $f;
}
$ids = fn(array $st, string $part) => array_column($st[$part], 'rule');
$hidden = fn(array $st) => array_column(array_filter($st['blockers'], fn($b) => $b['status'] === 'hidden'), 'rule');

// fix 2: the firmware keeps ASPM control, read from the kernel's own line (the raw run has no FADT line: dmesg had wrapped; it
// kept r8125's "can't disable ASPM; OS doesn't have ASPM control"). Since 2026.12.20a root ports that report "ASPM not
// supported" are a fact of their own and no longer name this blocker (tests/aspm-port-test.php)
$k0 = load('example-b', false);
$e = new FluxEngine($k0, $rules); $st = $e->stack(); $d = $e->derived();
check('example-b raw: firmware_aspm empty in the run (control: the FADT line is really missing)', empty($k0['firmware_aspm']['fadt_unsupported']));
check(sprintf('example-b raw: all %d root ports report "ASPM not supported" (kept as a fact)', $d['root_ports']), $d['bios_hides_aspm'] === true && $d['root_ports'] >= 2);
check('example-b raw: the kept boot lines carry the kernel\'s "OS doesn\'t have ASPM control" (control: the line is really there)',
    (bool)preg_grep("/OS doesn't have ASPM control/", $k0['firmware_aspm']['lines'] ?? []) && $d['aspm_control'] === 'withheld');
check('example-b raw: firmware-keeps-ASPM blocker named from that kernel line', in_array('bios-owns-aspm', $hidden($st), true));
$noLine = $k0; $noLine['firmware_aspm']['lines'] = []; unset($noLine['syslog_counts']['os_no_aspm_control']);
$sn = (new FluxEngine($noLine, $rules))->stack();
check('example-b raw without that line: the blocker is not named from the root ports alone', !in_array('bios-owns-aspm', array_column($sn['blockers'], 'rule'), true)
    && !in_array('realtek-behind-fadt', array_column($sn['blockers'], 'rule'), true));
check('example-b raw: RTL8125 shown as behind the firmware, not as a plain driver issue', in_array('realtek-behind-fadt', $hidden($st), true) && !in_array('realtek-l1-off', $hidden($st), true));
// control for fix 2: example-a's root ports support ASPM, so nothing is inferred there
$t0 = load('example-a', false);
$et = new FluxEngine($t0, $rules); $dt = $et->derived();
check('example-a raw: root ports support ASPM, no kernel line -> not named (control)', $dt['bios_hides_aspm'] === false && !in_array('bios-owns-aspm', $hidden($et->stack()), true));

// fix 3: SATA hot-plug ports: only ports with a drive count
check('example-b raw: the 80 flagged ports of an older collector are not reported as a blocker (populated unknown)', !in_array('sata-lpm-hotplug', $hidden($st), true) && $d['sata_ext_populated'] === null);
check('example-b raw: the text says how many ports have a drive (10)', str_contains((string)$d['sata_ext_text'], '10 SATA ports have a drive'));
$k1 = $k0; $k1['sata_lpm_ext'] = ['ports' => 80, 'populated' => 0, 'populated_ports' => [], 'sata_ports_with_a_drive' => 11];
check('example-b: 80 flagged, none with a drive -> silent', !in_array('sata-lpm-hotplug', $hidden((new FluxEngine($k1, $rules))->stack()), true));
$k1['sata_lpm_ext'] = ['ports' => 80, 'populated' => 2, 'populated_ports' => [9, 10], 'sata_ports_with_a_drive' => 11];
$b = array_values(array_filter((new FluxEngine($k1, $rules))->stack()['blockers'], fn($x) => $x['rule'] === 'sata-lpm-hotplug'));
check('example-b: 2 populated flagged ports -> named with the populated count', $b && str_starts_with($b[0]['title'], '2 SATA ports with a drive'));

// stale devs.ini entries (pulled drives) are not counted as spinning disks
check('example-b raw: stale devs.ini entries sdf sdg sdm sdo dropped; 7 HDDs remain', $d['hdd_count'] === 7 && count($d['stale_devs']) === 4);

// fix 1: spin-down Never + quiet/unused drives priced per datasheet, with wear
foreach (['example-a', 'example-b'] as $h) {
    $raw = new FluxEngine(load($h, false), $rules);
    check("$h raw: spin-down default null in the 2026.12.04b run (control: the old reader missed it)", ($raw->derived()['hdd_count'] > 0) && !in_array('spindown-never', $ids($raw->stack(), 'disk'), true));
    $st = (new FluxEngine(load($h, true), $rules))->stack();
    check("$h: spin-down Never named once the default is read", in_array('spindown-never', $ids($st, 'disk'), true));
    check("$h: wear, not surge, is stated as spin-down's cost", str_contains((string)($st['economics']['wear'] ?? ''), "real cost is wear, not the spin-up surge"));
}
$st = (new FluxEngine(load('example-b', true), $rules))->stack();
$q = $st['economics']['quiet'] ?? [];
check('example-b 3.2: the 6 idle HDDs (5 enclosure + sdc) are quiet and unused since boot', count($q['disks'] ?? []) === 6 && count($q['unused'] ?? []) === 6);
check(sprintf('example-b 3.2: one access a day ~ 52 EUR/year (by hand: 20.6 W idle-standby from the datasheets x 8760 h x 0.2896 EUR/kWh), got %.1f', $q['eur_year'][1] ?? -1), abs(($q['eur_year'][1] ?? 0) - 52) <= 3);
check('example-b 3.2: kWh/year and rating share reported', isset($q['kwh_year'][1], $q['rating_used_pct'][0]) && $q['rating_used_pct'][0] > 0);
$all = json_encode($st);
check('example-b no finding recommends switching the enclosure off', stripos($all, 'switching it off') === false && !isset($st['economics']['enclosure']));
check('example-b 3.2: the three unused SATA SSDs are mentioned', str_contains($q['text'] ?? '', '3 SATA SSDs'));
$st = (new FluxEngine(load('example-a', true), $rules))->stack();
$q = $st['economics']['quiet'] ?? [];
check(sprintf('example-a 3.2: quiet drives priced from datasheets (%.0f-%.0f EUR/year for 5 drives)', $q['eur_year'][0] ?? -1, $q['eur_year'][1] ?? -1), str_contains($q['text'] ?? '', "each model's datasheet") && ($q['eur_year'][1] ?? 0) > 25 && ($q['eur_year'][1] ?? 0) < 100);
// example-a layer 3/4 and ranked list: HBA payback, the PSU question, the UPS's own draw, the wakers to expect once spin-down is on
$hba = array_values(array_filter($st['blockers'], fn($x) => $x['rule'] === 'hba-no-l1'));
check('example-a as captured (7 drives on the HBA, drive type not read): no swap saving, the fix says to check first', $hba && $hba[0]['effect']['payback'] === null && $hba[0]['effect']['swap_w'] === null
    && str_contains(json_encode($hba[0]['fix_via']), 'check before replacing it') && !str_contains(json_encode($hba[0]['fix_via']), 'instead of the HBA'), json_encode($hba[0]['fix_via'] ?? null));
$stS = (new FluxEngine(sataHba(load('example-a', true)), $rules))->stack();
$hba = array_values(array_filter($stS['blockers'], fn($x) => $x['rule'] === 'hba-no-l1'));
check('example-a with 6 SATA drives on the HBA, rank 5: HBA swap payback 2.0-3.2 years on card draw alone', $hba && str_contains((string)$hba[0]['effect']['payback'], 'payback 2.0-3.2 years')
    && str_contains(json_encode($hba[0]['fix_via']), 'instead of the HBA') && !str_contains(json_encode($hba[0]['fix_via']), 'check before replacing it'));
// currency label not EUR: the rules' hardware costs are EUR estimates, so no line may compute with both (2026.12.05h)
require_once "$root/include/Page.php";
$mixed = function (string $cur) use ($rules): array {
    FluxEcon::setMoney(0.35, $cur);
    $f = sataHba(load('example-a', true));
    $st = (new FluxEngine($f, $rules))->stack();
    $html = FluxLayoutE::render($f, $st, '');
    FluxEcon::setMoney(null, null);
    $text = html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</li>', '</td>'], "\n", $html)));
    $lines = [];
    foreach (preg_split('/\n|(?<=\.)\s+(?=[A-Z])/', $text) as $l) {
        $l2 = preg_replace('/\(about \d+ EUR, estimate\)/', '', $l);   // the stated estimate, not a computation
        if (str_contains($l2, $cur) && str_contains($l2, 'EUR')) $lines[] = trim($l);
    }
    $pb = array_values(array_filter($st['blockers'], fn($x) => $x['rule'] === 'hba-no-l1'))[0]['effect']['payback'] ?? '';
    return [$lines, $pb, $html];
};
[$lines, $pb, $html] = $mixed('CHF');
check('label CHF: no line uses CHF and EUR in one computation' . ($lines ? ': ' . $lines[0] : ''), !$lines && str_contains($html, ' CHF'));
check('label CHF: no payback in years; the saving in kWh and CHF, the card cost as a EUR estimate', !str_contains($pb, 'years') && str_contains($pb, 'kWh a year, which is') && str_contains($pb, 'CHF at your price')
    && str_contains($pb, '(about 40 EUR, estimate)') && str_contains($pb, 'Compare the card price in your currency'), $pb);
[$l2, $pbE] = $mixed('EUR');
check('control: label EUR keeps the payback in years', str_contains($pbE, 'payback ') && str_contains($pbE, ' years.'), $pbE);
check('control: the line scan finds a mixed line when one is planted', (function () { $l = preg_replace('/\(about \d+ EUR, estimate\)/', '', 'saves 15 CHF: payback on 40 EUR'); return str_contains($l, 'CHF') && str_contains($l, 'EUR'); })());
check('example-a 4.1: PSU model unknown is asked', in_array('psu-unknown', $ids($st, 'box'), true));
check('example-a 4.2: the UPS own draw is a finding', in_array('ups-own-draw', $ids($st, 'box'), true));
check('example-a 3.3: likely wakers once spin-down is on (scrutiny, qbittorrent, plex, *arr)', in_array('wakers-once-on', $ids($st, 'disk'), true));
$k = (new FluxEngine(load('example-b', true), $rules))->stack();
check('example-b 4.4/4.3: PSU and UPS own draw are findings', in_array('psu-unknown', $ids($k, 'box'), true) && in_array('ups-own-draw', $ids($k, 'box'), true));
// UPS load = this server by default; manual inputs only refine
check('UPS load is taken as this server, a switch/KVM is a sourced low-weight note', str_contains((string)$st['remainder']['source'], 'taken as this server') && str_contains((string)$st['remainder']['note'], '13.6 W max'));
$psu = array_values(array_filter($st['box'], fn($x) => $x['rule'] === 'psu-unknown'));
check('PSU loss is estimated automatically; the model is only a refinement', $psu && preg_match('/about \d+-\d+ W/', $psu[0]['title']) && $psu[0]['fix_via'][0]['tool'] === 'optional refinement');
// per-disk test of "spin-down would only spin them up again" (example-a's deliberate Never)
$pd = (new FluxEngine(load('example-a', true), $rules))->stack()['economics']['per_disk'];
$v = array_column($pd['rows'], 'verdict', 'disk');
check('example-a per disk, one window: disk2/3/6/7 read in the window -> holds for now', $v['disk2'] === 'holds-now' && $v['disk3'] === 'holds-now' && $v['disk6'] === 'holds-now' && $v['disk7'] === 'holds-now');
check('example-a per disk, one window: disk1/4/5 and both parity untested, with a per-disk saving', $v['disk1'] === 'quiet' && $v['parity'] === 'quiet' && $v['parity2'] === 'quiet' && isset(array_column($pd['rows'], 'eur_year', 'disk')['disk1']));
check('example-b per disk: the enclosure drives are unused (assumption does not hold)', array_column((new FluxEngine(load('example-b', true), $rules))->stack()['economics']['per_disk']['rows'], 'verdict', 'disk')['dev3'] === 'unused');
// with measured gaps (the resident sampler's output, facts.disk_access): disk2 accessed every 2 min, disk1 every 10 h
$f = load('example-a', true);
$f['disk_access'] = ['sdc' => ['span_h' => 24, 'gaps_min' => array_fill(0, 720, 2.0)], 'sdd' => ['span_h' => 40, 'gaps_min' => [600, 600, 600, 600]],
                     'sde' => ['span_h' => 24, 'gaps_min' => array_fill(0, 30, 48.0)]];
$r = array_column((new FluxEngine($f, $rules))->stack()['economics']['per_disk']['rows'], null, 'disk');
check('gaps: disk2 every 2 min -> holds, never spins down', $r['disk2']['verdict'] === 'holds' && $r['disk2']['spinups_per_day'] == 0 && $r['disk2']['median_gap_min'] == 2.0);
check(sprintf('gaps: disk1 every 10 h -> spin-down pays (%.1f spin-ups/day, %.1f EUR/year)', $r['disk1']['spinups_per_day'], $r['disk1']['eur_year']), $r['disk1']['verdict'] === 'fails' && $r['disk1']['eur_year'] > 5 && abs($r['disk1']['spinups_per_day'] - 2.4) < 0.01);
check(sprintf('gaps: disk4 every 48 min with a 30 min delay -> %.0f spin-ups/day, %.0f %% of the rating: wear outweighs', $r['disk4']['spinups_per_day'], $r['disk4']['rating_used_pct']), $r['disk4']['verdict'] === 'holds' && $r['disk4']['rating_used_pct'] >= 100);
printf("%s: real-run stacks, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
