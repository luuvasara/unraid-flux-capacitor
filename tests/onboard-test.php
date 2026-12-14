<?php
/* onboard-test.php - a SATA controller on the board of a NAS (2026.12.12b; user report 2026-12-12): the ASM1166 of an
 * Asustor AS6706T carries all six bays, yet it was called an "add-on SATA controller" whose fixes were "disable the
 * third-party SATA controller once its disks moved" and "ASM1166 firmware update". Example data: tests/onboard/fixture.php
 * and the kit's AS6706T host (kit/render/as6706t-fixture.php). Every check carries [OB] so a run on an older tree shows
 * which ones fail: FC_REPO=<tree> php tests/onboard-test.php (2026.12.12a fails the on-board checks, the controls pass). */
declare(strict_types=1);
$repo = rtrim((string)(getenv('FC_REPO') ?: __DIR__ . '/..'), '/');
$root = "$repo/src/usr/local/emhttp/plugins/unraid-flux-capacitor";
$kit = __DIR__ . '/../kit';
require_once "$root/include/Page.php";
require_once __DIR__ . '/onboard/fixture.php';
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }
$rules = FluxEngine::loadRules("$root/rules");
function fired(array $facts, string $id): array { global $rules; return array_values(array_filter((new FluxEngine($facts, $rules))->findings(), fn($f) => $f['rule'] === $id)); }
function onAsm(array $facts): array { global $rules; return array_values(array_filter((new FluxEngine($facts, $rules))->findings(), fn($f) => ($f['bdf'] ?? '') === '01:00.0')); }
function fixText(array $f): string { return implode(' | ', array_map(fn($x) => $x['tool'] . ': ' . $x['how'], $f['fix_via'])); }
$tests = __DIR__;

// ---- the collector names the on-board controller (kit DriveEnclosures on the AS6706T host, in the package layout)
$T = sys_get_temp_dir() . '/fc-onboard-' . getmypid();
register_shutdown_function(function () use ($T) { if (is_dir($T)) exec('rm -rf ' . escapeshellarg($T)); });
mkdir("$T/plug/scripts", 0700, true); mkdir("$T/plug/kit/enclosures", 0700, true);
copy("$root/scripts/flux-collect", "$T/plug/scripts/flux-collect");
foreach (['DriveMap.php', 'Enclosure.php'] as $k) copy("$kit/runtime/drivemap/$k", "$T/plug/kit/$k");
foreach (glob("$kit/runtime/drivemap/enclosures/*.json") ?: [] as $p) copy($p, "$T/plug/kit/enclosures/" . basename($p));
exec('php ' . escapeshellarg("$kit/render/as6706t-fixture.php") . ' ' . escapeshellarg("$T/root") . ' 2>&1', $o1, $rc1);
exec('FLUX_TEST_ROOT=' . escapeshellarg("$T/root") . ' bash ' . escapeshellarg("$T/plug/scripts/flux-collect") . ' --window 1 2>' . escapeshellarg("$T/collect.err"), $o2, $rc2);
$J = json_decode(implode("\n", $o2), true);
check('[control] the AS6706T host was built and the collector ran on it', $rc1 === 0 && $rc2 === 0 && is_array($J), "fixture rc $rc1, collector rc $rc2, " . trim((string)@file_get_contents("$T/collect.err")));
$enc = is_array($J['enclosures'] ?? null) ? $J['enclosures'] : null;
check('[OB] collector: one unit with its bays built in, the ASM1166 at 0000:01:00.0, 6 bays', $enc !== null && count($enc) === 1
    && ($enc[0]['profile'] ?? '') === 'asustor-as6706t' && ($enc[0]['switch'] ?? '') === 'none' && ($enc[0]['controllers'] ?? []) === ['0000:01:00.0'] && ($enc[0]['bays'] ?? 0) === 6,
    json_encode($J['enclosures'] ?? 'no enclosures key'));
$fx = onboard_facts($tests);
check('[OB] the fixture\'s enclosure record is the one the collector writes', $enc !== null && $enc === $fx['enclosures'], json_encode($enc));
$keep = fn($l) => array_map(fn($d) => [$d['ata'], $d['pci'], $d['pci_path'], $d['port_no']], $l);
check('[control] the fixture\'s drives are the ones the collector reads (ata1..ata6 on the ASM1166)', $keep($J['drives'] ?? []) === $keep($fx['drives']), json_encode($keep($J['drives'] ?? [])));
check('[OB] a working read leaves no enclosure note', !preg_grep('/^enclosures:/', $J['notes'] ?? []), json_encode($J['notes'] ?? null));
// a kit that fails (a PHP error in Enclosure.php): the document stays valid JSON, the list empty, and a note says why
file_put_contents("$T/plug/kit/Enclosure.php", "<?php\nthrow new RuntimeException('example failure');\n");
exec('FLUX_TEST_ROOT=' . escapeshellarg("$T/root") . ' bash ' . escapeshellarg("$T/plug/scripts/flux-collect") . ' --window 1 2>' . escapeshellarg("$T/collect2.err"), $o3, $rc3);
$J3 = json_decode(implode("\n", $o3), true);
check('[OB] a failing enclosure read: valid document, empty list, a note naming the cause', $rc3 === 0 && is_array($J3) && ($J3['enclosures'] ?? null) === []
    && preg_grep('/^enclosures: .*could not be read \(php exit 255\)/', $J3['notes'] ?? []), "rc $rc3, " . json_encode($J3['enclosures'] ?? 'no document') . ' ' . json_encode($J3['notes'] ?? null));
check('[control] the PHP error went to stderr, not into the document', str_contains((string)@file_get_contents("$T/collect2.err"), 'example failure') && !str_contains(implode("\n", $o3), 'example failure'));

// ---- the finding: on-board, no move / switch off / replace, the maker's route
$f = onAsm($fx);
$ids = array_column($f, 'rule');
check('[OB] the ASM1166 is not called an add-on card (sata-card-no-l1 silent)', !in_array('sata-card-no-l1', $ids, true), implode(',', $ids));
$ob = fired($fx, 'sata-onboard-no-l1');
check('[OB] sata-onboard-no-l1 fires once for 01:00.0', count($ob) === 1 && ($ob[0]['bdf'] ?? '') === '01:00.0', implode(',', $ids));
$ob = $ob[0] ?? ['title' => '', 'fix_via' => [], 'evidence' => [], 'effect' => ['cap' => null], 'explanation' => ['reason' => ''], 'effort' => null, 'sources' => []];
check('[OB] title says on-board and names the unit, not add-on', str_contains($ob['title'], 'on-board SATA controller of the Asustor AS6706T') && !str_contains(strtolower($ob['title']), 'add-on'), $ob['title']);
$fixes = fixText($ob);
foreach (['disable' => 'no "disable it in the BIOS"', 'moved' => 'no "once its disks moved"', 'replac' => 'no "replace"', 'ASM1166 firmware update' => 'no bare "ASM1166 firmware update"',
          'physical change' => 'no generic hardware change'] as $bad => $why) {
    check("[OB] fixes: $why", $fixes !== '' && stripos($fixes, $bad) === false, $fixes);
}
check('[OB] fix: the maker\'s route (Asustor app, ADM only, version and date)', str_contains($fixes, 'vendor firmware: Asustor') && str_contains($fixes, '"Jasper Lake Bios Update"')
    && str_contains($fixes, '1.0.0.r7') && str_contains($fixes, '2023-02-08') && str_contains($fixes, 'only under Asustor\'s own system, ADM, not under Unraid'), $fixes);
check('[OB] fix: says it is not documented whether the app updates the ASM1166', str_contains($fixes, 'Asustor does not say whether it also updates the ASM1166\'s own firmware'), $fixes);
check('[OB] no claim that the controller\'s firmware version can be read', stripos($fixes . $ob['explanation']['reason'], 'firmware version') === false);
check('[OB] the ASPM evidence line stays (LnkCap / LnkCtl)', str_contains($ob['evidence'][0] ?? '', 'LnkCap: ASPM L0s L1 | LnkCtl: ASPM Disabled'), $ob['evidence'][0] ?? '');
check('[OB] where: part of the board, carrying its 6 drive bays', str_contains($ob['evidence'][1] ?? '', 'part of the board of the Asustor AS6706T, carrying its 6 drive bays'), $ob['evidence'][1] ?? '');
check('[OB] the finding stays: no L1 caps the package at PC3', ($ob['effect']['cap'] ?? null) === 'PC3' && str_contains($ob['explanation']['reason'], 'would take every bay away'), (string)($ob['effect']['cap'] ?? ''));
check('[OB] effort is the maker\'s firmware update (layout label)', ($ob['effort'] ?? null) === 'vendor_firmware' && FluxLayoutE::EFFORT['vendor_firmware'][0] === "Maker's firmware update", (string)($ob['effort'] ?? ''));
check('[OB] risk stays "touches the path to your disks" (a controller whose link starts using L1 carries every disk) and the question names the NAS\'s own controller',
    ($ob['risk'] ?? '') === 'data_path' && ($ob['question'] ?? '') === "Is my NAS's own SATA controller the limiter / safe for LPM?", ($ob['risk'] ?? '') . ' / ' . ($ob['question'] ?? ''));
check('[OB] the vendor page is a source', in_array('https://www.asustor.com/en/app_central/app_detail?id=1494&type=0', array_column($ob['sources'], 'url'), true));

// link state not read: the on-board variant, not the add-on one
$u = onAsm(onboard_facts($tests, null, null));
$uid = array_column($u, 'rule');
check('[OB] link state not read: sata-onboard-unknown, not the add-on rule', in_array('sata-onboard-unknown', $uid, true) && !in_array('sata-card-jmb-unknown', $uid, true), implode(',', $uid));
$uf = array_values(array_filter($u, fn($x) => $x['rule'] === 'sata-onboard-unknown'))[0] ?? ['fix_via' => [], 'title' => ''];
check('[OB] link state not read: the fix is reading LnkCap/LnkCtl, no hardware change', fixText($uf) !== '' && stripos(fixText($uf), 'hardware') === false && str_contains(fixText($uf), 'lspci -vv -s 01:00.0'), fixText($uf));

// on CPU lanes (example): no "move it to a chipset slot" for a soldered controller
$cpuFx = onboard_facts($tests, 'L0s L1', 'Disabled', 'cpu');
check('[OB] CPU lanes: the shared rule (move it to a chipset slot) is silent for a soldered controller', fired($cpuFx, 'cpu-lanes-no-l1') === []);
$c = fired($cpuFx, 'cpu-lanes-onboard');
$ct = $c ? fixText($c[0]) : '';
check('[OB] CPU lanes: the on-board rule fires; fixes are Multi-VC off and "cannot be moved", no hardware move', count($c) === 1 && str_contains($ct, 'BIOS: Multi-VC off')
    && str_contains($ct, 'cannot be moved to another slot') && !str_contains($ct, 'hardware:'), $ct);
$cr = $c[0]['explanation']['reason'] ?? '';
check('[OB] CPU lanes: the reason names the unit and does not call moving the fix; effort is a BIOS setting',
    str_contains($cr, 'part of the board of the Asustor AS6706T') && stripos($cr, 'Moving the device') === false && ($c[0]['effort'] ?? '') === 'bios_change', $cr . ' / ' . ($c[0]['effort'] ?? ''));

// the hot-plug table: a bay of the unit, not "the card"
$d = FluxEngine::derive($fx + ['sata_lpm_ext' => ['ports' => 6, 'populated' => 6, 'populated_ports' => [1, 2, 3, 4, 5, 6], 'sata_ports_with_a_drive' => 6]]);
$r1 = $d['sata_ext_rows'][0] ?? ['action' => '', 'where' => ''];
check('[OB] hot-plug row: a bay of the Asustor AS6706T, not "the card"', str_starts_with($r1['action'], 'a bay of the Asustor AS6706T') && !str_contains($r1['action'], 'the card'), $r1['action']);
check('[OB] hot-plug row: where = part of the board', str_starts_with($r1['where'], 'part of the board of the Asustor AS6706T'), $r1['where']);

// ---- the unit's own BIOS version against the maker's route (DMI bios_version and bios_date in host; 2026.12.12c). Example
// values: the version numbers are the ones the Asustor app page names, the dates are made up for the test.
function withBios(array $f, ?string $v, string $date = ''): array { if ($v === null) { unset($f['host']['bios_version'], $f['host']['bios_date']); } else { $f['host']['bios_version'] = $v; $f['host']['bios_date'] = $date; } return $f; }
function blockerOf(array $facts, string $rule): ?array { global $rules; foreach ((new FluxEngine($facts, $rules))->stack()['blockers'] as $b) { if ($b['rule'] === $rule) return $b; } return null; }
$base = onboard_facts($tests);
$collect = file_get_contents("$root/scripts/flux-collect");
check('[control] the collector already reads DMI bios_version and bios_date into host', str_contains($collect, '"bios_version":%s,"bios_date":%s')
    && str_contains($collect, 'rd /sys/class/dmi/id/bios_version') && str_contains($collect, 'rd /sys/class/dmi/id/bios_date'));

// V1.21: at the version the update gives for the 1.14/1.17 line: nothing left to do
$cur = withBios($base, 'V1.21', '12/01/2022');
$on = array_column(onAsm($cur), 'rule');
check('[FW] V1.21: the current-BIOS variant fires, not the one with the update', in_array('sata-onboard-no-l1-current', $on, true) && !in_array('sata-onboard-no-l1', $on, true), implode(',', $on));
$b = blockerOf($cur, 'sata-onboard-no-l1-current');
$bf = $b ? fixText($b) : '';
check('[FW] V1.21: the finding says the unit already runs the newest BIOS of its line',
    $b !== null && str_contains($b['explanation']['reason'], "this unit already runs BIOS V1.21 (dated 12/01/2022), the newest the maker's update gives for this line (1.14/1.17 to 1.21)"), $b['explanation']['reason'] ?? '');
check('[FW] V1.21: no update offered; the one fix left is "none: no hardware change"', $bf === 'none: no hardware change: the controller carries every drive bay of the unit', $bf);
check('[FW] V1.21: same on-board title, cap PC3 and ASPM evidence', $b !== null && str_contains($b['title'], 'on-board SATA controller of the Asustor AS6706T')
    && ($b['effect']['cap'] ?? '') === 'PC3' && str_contains($b['evidence'][0] ?? '', 'LnkCtl: ASPM Disabled'));
check('[FW] V1.21: no effort, nothing to undo (Effort: "Nothing to change")', $b !== null && ($b['effort'] ?? null) === null && ($b['risk'] ?? '') === 'none' && !isset(FluxLayoutE::EFFORT['']));
check('[FW] V1.21: worth it says there is nothing to do, 0 W', $b !== null && !empty($b['worth']['none']) && $b['worth']['w_max'] == 0 && str_starts_with($b['worth']['text'], 'nothing to do on this unit'), $b['worth']['text'] ?? '');
// the example's busy workload sits above it (hidden): "once the blockers above it are fixed"; without the workload it is the floor
check('[FW] V1.21 behind a shallower blocker: worth names the blockers above, not "the floor"', $b !== null && $b['status'] === 'hidden'
    && str_contains($b['worth']['text'], 'once the blockers above it are fixed, it is what holds the package at PC3') && !str_contains($b['worth']['text'], 'floor'), ($b['status'] ?? '') . ': ' . ($b['worth']['text'] ?? ''));
$lim = null;
foreach ((new FluxEngine($cur, $rules))->stack()['blockers'] as $x) { if ($x['status'] === 'limiting') { $lim = $x; } }
check('[control] the example has a limiting blocker above the controller (so the hidden case is the one checked)', $lim !== null && $lim['rule'] !== 'sata-onboard-no-l1-current', $lim['rule'] ?? 'none');
check('[FW] V1.21: saves now 0 W, "nothing left to change on this unit"', $b !== null && FluxLayoutE::savesNow($b, 'floor', []) === [[0, 0], 'nothing left to change on this unit']);
$st = (new FluxEngine($cur, $rules))->stack();
$html = FluxLayoutE::render($cur, $st, 'taken');
$row = preg_match('~<tbody class="fe-g"[^>]*data-rule="sata-onboard-no-l1-current"><tr>(.*?)</tr>~s', $html, $m) ? $m[1] : '';
check('[FW] V1.21: the table row reads Nothing to change / Nothing to undo / nothing left to change', $row !== '' && str_contains($row, '>Nothing to change</td>') && str_contains($row, 'Nothing to undo')
    && str_contains($row, 'nothing left to change on this unit') && !str_contains($row, "Maker's firmware update"), strip_tags($row));

// the same unit without the busy workload (interrupt rate below the workload rule's 3000/s): the controller is the limiter
$quiet = $cur; $quiet['interrupts']['total_per_s'] = 200;
$bq = blockerOf($quiet, 'sata-onboard-no-l1-current');
check('[FW] V1.21 as the limiting blocker: worth says it is the floor this board sets (PC3)', $bq !== null && $bq['status'] === 'limiting'
    && str_contains($bq['worth']['text'], 'so it is the floor this board sets (PC3)') && FluxLayoutE::savesNow($bq, 'floor', [])[1] === 'nothing left to change on this unit', ($bq['status'] ?? '') . ': ' . ($bq['worth']['text'] ?? ''));

// V1.22: the other line (1.15/1.18 to 1.22)
$b22 = blockerOf(withBios($base, 'V1.22', '12/01/2022'), 'sata-onboard-no-l1-current');
check('[FW] V1.22: current for the 1.15/1.18 line', $b22 !== null && str_contains($b22['explanation']['reason'], 'already runs BIOS V1.22 (dated 12/01/2022), the newest the maker\'s update gives for this line (1.15/1.18 to 1.22)'), $b22['explanation']['reason'] ?? '');
// newer than any version the update gives
$b30 = blockerOf(withBios($base, 'V1.30'), 'sata-onboard-no-l1-current');
check('[FW] V1.30: newer than the update gives: nothing to do', $b30 !== null && str_contains($b30['explanation']['reason'], 'already runs BIOS V1.30, newer than any version the maker\'s update gives'), $b30['explanation']['reason'] ?? '');

// V1.14: below the target: the route stays, with where this unit stands
$b14 = blockerOf(withBios($base, 'V1.14', '07/12/2021'), 'sata-onboard-no-l1');
$f14 = $b14 ? fixText($b14) : '';
check('[FW] V1.14: the update route stays and says it takes this unit to 1.21', str_contains($f14, 'vendor firmware: Asustor') && str_contains($f14, "This unit runs BIOS V1.14 (dated 07/12/2021); the maker's update takes it to 1.21 (1.14/1.17 to 1.21)."), $f14);
check('[FW] V1.14: effort stays the maker\'s firmware update', $b14 !== null && ($b14['effort'] ?? '') === 'vendor_firmware' && empty($b14['worth']['none']));
check('[FW] V1.14: no current-BIOS variant', fired(withBios($base, 'V1.14'), 'sata-onboard-no-l1-current') === []);
// a version the update does not name: the route stays with that said
$f19 = ($x = blockerOf(withBios($base, 'V1.19'), 'sata-onboard-no-l1')) ? fixText($x) : '';
check('[FW] V1.19 (not a starting version of the app): the route stays, "whether it applies is for the maker to say"', str_contains($f19, 'vendor firmware: Asustor') && str_contains($f19, 'This unit runs BIOS V1.19, which the update does not name as a starting version'), $f19);

// unreadable: the route stays, with a note that the version could not be read
foreach (['empty' => withBios($base, ''), 'missing' => withBios($base, null), 'no number' => withBios($base, 'Default String')] as $why => $fx0) {
    $bu = blockerOf($fx0, 'sata-onboard-no-l1');
    $fu = $bu ? fixText($bu) : '';
    check("[FW] BIOS version $why: the route stays, plus \"could not be read\"", str_contains($fu, 'vendor firmware: Asustor') && str_contains($fu, 'The BIOS version of this unit could not be read') && fired($fx0, 'sata-onboard-no-l1-current') === [], $fu);
}
check('[FW] the version note never claims the controller\'s firmware version', stripos($f14 . $f19 . ($b['explanation']['reason'] ?? ''), 'firmware version') === false);
check('[FW] a profile without a version table keeps the route text as it is', method_exists('FluxEngine', 'firmwareStanding') && FluxEngine::firmwareStanding('qnap-tl-d800s', 'V1.21', '') === ['state' => 'none', 'text' => '']);
check('[control] V1.21 as an add-in card (no enclosure record): the add-on finding, no current-BIOS variant', ($cc = withBios($base, 'V1.21')) && (function () use ($cc) { unset($cc['enclosures']); return count(fired($cc, 'sata-card-no-l1')) === 1 && fired($cc, 'sata-onboard-no-l1-current') === []; })());

// ---- controls: the same chip as an add-in card keeps the add-on finding and its fixes
$card = $fx; unset($card['enclosures']);
$a = fired($card, 'sata-card-no-l1');
check('[control] without an enclosure record: the add-on finding and its fixes as before', count($a) === 1 && str_contains($a[0]['title'], 'add-on SATA controller')
    && str_contains(fixText($a[0]), 'disable the third-party SATA controller once its disks moved') && fired($card, 'sata-onboard-no-l1') === []);
$jb = $fx; $jb['enclosures'][0]['switch'] = '0000:02:00.0';   // a unit behind a PCIe switch is an add-in card with its own enclosure
$cpuCard = $cpuFx; unset($cpuCard['enclosures']);
$m = fired($cpuCard, 'cpu-lanes-no-l1');
check('[control] the same chip on CPU lanes without an enclosure record: the shared rule and its move fix as before', count($m) === 1 && str_contains(fixText($m[0]), 'hardware:') && fired($cpuCard, 'cpu-lanes-onboard') === []);
check('[control] a unit behind a PCIe switch (a JBOD host card) is not on-board', count(fired($jb, 'sata-card-no-l1')) === 1 && fired($jb, 'sata-onboard-no-l1') === []);
$ok = fired($fx, 'sata-onboard-no-l1') !== [] && method_exists('FluxEngine', 'onboardControllers');
check('[OB] malformed enclosure records are skipped', $ok && FluxEngine::onboardControllers([null, 'x', ['switch' => 'none'], ['switch' => 'none', 'name' => 'U', 'controllers' => [5, '']], ['switch' => 'none', 'name' => ' ', 'controllers' => ['0000:01:00.0']]]) === []
    && FluxEngine::onboardControllers('nope') === [] && array_keys(FluxEngine::onboardControllers($fx['enclosures'])) === ['01:00.0']);
check('[OB] a profile without a route gets the general wording', $ok && str_contains(FluxEngine::firmwareRoute('qnap-x', 'Example NAS'), "the Example NAS's maker")
    && !str_contains(FluxEngine::firmwareRoute('qnap-x', 'Example NAS'), 'Asustor'));
$l1 = onboard_facts($tests, 'L1', 'L1 Enabled');
check('[control] with L1 on, no storage-controller finding on 01:00.0', array_filter(array_column(onAsm($l1), 'rule'), fn($r) => str_starts_with($r, 'sata-')) === []);

echo "\n" . ($fails === 0 ? "onboard: all $n checks passed" : "onboard: $fails of $n checks FAILED") . "\n";
exit($fails === 0 ? 0 : 1);
