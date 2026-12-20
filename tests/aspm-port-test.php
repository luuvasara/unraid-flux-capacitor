<?php
/* aspm-port-test.php - who switched ASPM off: the firmware keeping control from Linux, or one root port's own setting
 * (2026.12.20a). Three faults of 2026.12.18a, each with a check that fails on that tree and a control that passes on both:
 *   [F1] "The firmware keeps ASPM to itself" fired on root ports that report LnkCap "ASPM not supported" although the boot
 *        log showed Linux in control (the _OSC grant, no FADT line): the per-port setting of the firmware setup got the
 *        text of the FADT / 'Native ASPM' case.
 *   [F2] one finding said "nothing to do on this unit" while the others at the same cap said "fixing all 4 of these
 *        together moves the package".
 *   [F3] an NVMe drive that offers L1 behind a root port without ASPM was told "hardware: physical change; no software
 *        setting does this".
 * Example data: tests/aspm-port/ports-all-off.facts.json (every root port reports no ASPM) and ports-one-on.facts.json (the
 * same unit with one port switched to L1): a Jasper Lake NAS board with its ASM1166, two RTL8125 and two NVMe drives.
 * Older tree: FC_REPO=<tree> php tests/aspm-port-test.php (the [F*] checks fail there, the [control] checks pass). */
declare(strict_types=1);
$repo = rtrim((string)(getenv('FC_REPO') ?: __DIR__ . '/..'), '/');
$root = "$repo/src/usr/local/emhttp/plugins/unraid-flux-capacitor";
require_once "$root/include/Page.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }
$rules = FluxEngine::loadRules("$root/rules");
function facts(string $name): array { return json_decode((string)file_get_contents(__DIR__ . "/aspm-port/$name.facts.json"), true, 512, JSON_THROW_ON_ERROR); }
function stackOf(array $f): array { global $rules; return (new FluxEngine($f, $rules))->stack(); }
function derivedOf(array $f): array { global $rules; return (new FluxEngine($f, $rules))->derived(); }
function limiting(array $st): array { return array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'limiting')); }
function byBdf(array $st, string $bdf): ?array { foreach ($st['blockers'] as $b) { if (($b['bdf'] ?? '') === $bdf) return $b; } return null; }
function fixText(array $f): string { return implode(' | ', array_map(fn($x) => $x['tool'] . ': ' . $x['how'], $f['fix_via'])); }
function setDev(array $f, string $bdf, array $set): array { foreach ($f['pcie']['devices'] as &$d) { if ($d['bdf'] === $bdf) { $d = array_replace($d, $set); } } unset($d); return $f; }
$ENDPOINTS = ['01:00.0', '02:00.0', '03:00.0', '04:00.0', '05:00.0'];
$PORT_RULES = ['realtek-port-no-aspm', 'sata-onboard-port-aspm-off', 'nvme-port-aspm-off'];

$all = facts('ports-all-off');
$one = facts('ports-one-on');
$st = stackOf($all); $d = derivedOf($all);
$ids = array_column($st['blockers'], 'rule');
$texts = fn(array $st) => implode("\n", array_map(fn($b) => $b['title'] . "\n" . $b['explanation']['reason'] . "\n" . fixText($b), $st['blockers']));

// ---- the example itself (controls: these hold on the old tree too, so the [F*] checks below test the texts, not the data)
check('[control] example: 5 root ports, all report LnkCap "ASPM not supported"', ($d['root_ports'] ?? 0) === 5 && ($d['root_ports_no_aspm'] ?? 0) === 5 && $d['bios_hides_aspm'] === true);
check('[control] example: the boot log has the _OSC grant with PCIeCapability and no FADT line', ($all['firmware_aspm']['os_controls_pcie'] ?? null) === true
    && empty($all['firmware_aspm']['fadt_unsupported']) && (int)$all['syslog_counts']['os_no_aspm_control'] === 0);
check('[control] example: the package is measured at PC3', ($st['measured_deepest'] ?? '') === 'PC3');
$eps = array_filter($d['devices'], fn($x) => in_array($x['bdf'], $ENDPOINTS, true));
check('[control] example: all 5 devices offer L1 with LnkCtl Disabled, behind a port without L1', count($eps) === 5
    && !array_filter($eps, fn($x) => $x['d']['aspm_state'] !== 'l1_off' || empty($x['d']['parent_no_l1'])));

// ---- F1: the per-port case gets its own text; the firmware-keeps-control text needs a kernel line
check('[F1] Linux in control + ports without ASPM: "The firmware keeps ASPM to itself" does not fire', !in_array('bios-owns-aspm', $ids, true), implode(',', $ids));
check('[F1] no finding speaks of the FADT case or of handing ASPM to the OS', !preg_match("/keeps ASPM to itself|When the FADT says|has not handed ASPM control|hand ASPM to the OS/", $texts($st)));
check('[F1] derived: ASPM control is read as "os"', ($d['aspm_control'] ?? null) === 'os', (string)($d['aspm_control'] ?? 'unset'));
foreach ($ENDPOINTS as $bdf) {
    $b = byBdf($st, $bdf);
    $port = null;
    foreach ($all['pcie']['devices'] as $x) { if ($x['bdf'] === $bdf) { $port = $x['root_port']; } }
    check("[F1] $bdf: a per-port finding that names its root port $port, says Linux has control, and points to the port's ASPM setting",
        $b !== null && in_array($b['rule'], $PORT_RULES, true) && str_contains($b['explanation']['reason'], "The port directly above it (root port $port) reports LnkCap not supported")
        && str_contains($b['explanation']['reason'], 'Linux has ASPM control on this server') && str_contains(fixText($b), 'where the setup has an ASPM setting for each PCIe root port')
        && str_contains(fixText($b), "note its value for the port of this device ($port") && str_contains(fixText($b), 'Undo: set it back to the value it had')
        && !array_filter($b['fix_via'], fn($x) => $x['tool'] === 'hardware'),
        $b === null ? 'no blocker' : $b['rule'] . ' / ' . fixText($b));
    check("[F1] $bdf: the evidence line shows the port's LnkCap next to its LnkCtl", $b !== null && str_contains($b['evidence'][0] ?? '', 'its LnkCap: not supported, its LnkCtl: Disabled'), $b['evidence'][0] ?? '');
    check("[F1] $bdf: the title says what was read (the port offers no L1), not who set it", $b !== null && (bool)preg_match('/port above it offers no ASPM L1|behind a port that offers no ASPM L1/', $b['title'])
        && !str_contains($b['title'], 'switched off'), $b['title'] ?? '');
    check("[F1] $bdf: the kernel's both-ends rule and its control rule are the sources", $b !== null && count(array_filter($b['sources'], fn($s) => str_contains($s['url'], 'drivers/pci/pcie/aspm.c') || str_contains($s['url'], 'drivers/acpi/pci_root.c'))) === 2);
}
// control: the other case, proven by a kernel line, keeps its own text (three ways the line reaches the facts)
$fadt = $all; $fadt['firmware_aspm']['fadt_unsupported'] = true; $fadt['firmware_aspm']['lines'][] = 'acpi PNP0A08:00: FADT indicates ASPM is unsupported, using BIOS configuration';
$noctl = $all; $noctl['syslog_counts']['os_no_aspm_control'] = 2;
$line = $all; $line['firmware_aspm'] = ['source' => 'dmesg', 'fadt_unsupported' => false, 'os_controls_pcie' => null, 'lines' => ["r8125 0000:02:00.0: can't disable ASPM; OS doesn't have ASPM control"]];
unset($line['syslog_counts']['os_no_aspm_control']);
foreach (['the FADT line' => $fadt, "a count of \"OS doesn't have ASPM control\"" => $noctl, 'that kernel line kept by an older collector' => $line] as $why => $fx) {
    $s2 = stackOf($fx); $own = null;
    foreach ($s2['blockers'] as $b) { if ($b['rule'] === 'bios-owns-aspm') { $own = $b; } }
    check("[control] $why: \"The firmware keeps ASPM to itself\" fires, with the FADT / _OSC reason and the 'Native ASPM' fix", $own !== null
        && str_starts_with($own['title'], 'The firmware keeps ASPM to itself') && str_contains($own['explanation']['reason'], 'FADT') && str_contains(fixText($own), "'Native ASPM'"),
        implode(',', array_column($s2['blockers'], 'rule')));
    check("[control] $why: the Realtek NICs are shown behind it, not as a port finding", count(array_filter($s2['blockers'], fn($b) => $b['rule'] === 'realtek-behind-fadt')) === 2
        && !array_filter($s2['blockers'], fn($b) => in_array($b['rule'], ['realtek-port-no-aspm', 'nvme-port-aspm-off'], true)));
    check("[F1] $why: derived control is \"withheld\"", (derivedOf($fx)['aspm_control'] ?? null) === 'withheld');
}
// the boot lines are gone (long uptime, rotated log): neither case is claimed; the port finding says what could not be read
$unread = $all; $unread['firmware_aspm'] = ['source' => 'none', 'fadt_unsupported' => false, 'os_controls_pcie' => null, 'lines' => []];
$su = stackOf($unread);
$bu = byBdf($su, '04:00.0');
check('[F1] boot lines not in the log: control is "unread", the firmware-keeps-control finding stays silent', (derivedOf($unread)['aspm_control'] ?? null) === 'unread' && !in_array('bios-owns-aspm', array_column($su['blockers'], 'rule'), true));
check('[F1] boot lines not in the log: the port finding says so and names the two kernel lines to look for', $bu !== null && $bu['rule'] === 'nvme-port-aspm-off'
    && str_contains($bu['explanation']['reason'], 'Whether Linux has ASPM control could not be read') && str_contains($bu['explanation']['reason'], 'FADT indicates ASPM is unsupported')
    && !str_contains($bu['explanation']['reason'], 'Linux has ASPM control on this server'), $bu['explanation']['reason'] ?? 'no blocker');

// ---- F2: the worth lines of one cap agree
$lim = limiting($st);
$asm = byBdf($st, '01:00.0');
check('[control] example: the ASM1166 finding and the other device findings are limiting at the same cap (PC3)', $asm !== null && $asm['status'] === 'limiting' && count($lim) >= 4
    && !array_filter($lim, fn($b) => $b['effect']['cap'] !== 'PC3'), count($lim) . ' limiting');
check('[F2] the on-board controller behind a port without ASPM is a port finding with a fix, not "nothing to do on this unit"', $asm !== null && $asm['rule'] === 'sata-onboard-port-aspm-off'
    && empty($asm['worth']['none']) && !str_contains($asm['worth']['text'], 'nothing to do') && str_contains(fixText($asm), 'set it to L1 or Auto'), ($asm['rule'] ?? '') . ': ' . ($asm['worth']['text'] ?? ''));
// every drive bay hangs on that link: the fix keeps the array stopped until the drives are checked (Unraid: Settings > Disk
// Settings > "Enable auto start", webgui DiskSettings.page)
$af0 = $asm ? fixText($asm) : '';
check('[F2] it keeps the data-path care label; the fix starts with array auto start off and checks the drives before the array starts', $asm !== null && $asm['risk'] === 'data_path'
    && str_starts_with($af0, 'BIOS: first set Settings > Disk Settings > Enable auto start to No') && str_contains($af0, 'With the array still stopped, check that Main lists every drive')
    && str_contains($af0, 'set the port back before starting the array') && str_contains($af0, 'set Enable auto start back to what it was'), $af0);
$nic = byBdf($st, '02:00.0');
check('[control] a NIC behind such a port gets no array step (no drives hang on it)', $nic !== null && !str_contains(fixText($nic), 'auto start'));
$worths = array_values(array_unique(array_map(fn($b) => $b['worth']['text'], $lim)));
check('[F2] every limiting finding has the same worth line, and its count is the number of limiting findings', count($worths) === 1
    && str_starts_with($worths[0], 'fixing all ' . count($lim) . ' of these together moves the package from PC3 to PC6'), implode(' || ', array_map(fn($w) => substr($w, 0, 60), $worths)));
// a controller that really has nothing left (its port offers L1 and has it on, the unit runs its newest BIOS) next to fixable ones
$floor = setDev($all, '00:1c.0', ['aspm_cap' => 'L1', 'aspm_ctl' => 'L1 Enabled']);
$sf = stackOf($floor); $lf = limiting($sf); $af = byBdf($sf, '01:00.0');
check('[control] port with L1 on, controller off, newest BIOS: the nothing-left finding still fires and is limiting', $af !== null && $af['rule'] === 'sata-onboard-no-l1-current'
    && $af['status'] === 'limiting' && !empty($af['worth']['none']) && str_starts_with($af['worth']['text'], 'nothing to do on this unit'), ($af['rule'] ?? 'none') . ' ' . ($af['status'] ?? ''));
$others = array_values(array_filter($lf, fn($b) => ($b['bdf'] ?? '') !== '01:00.0'));
check('[F2] next to a finding with nothing left, the others do not promise the next cap', count($others) === 4
    && !array_filter($others, fn($b) => str_contains($b['worth']['text'], 'moves the package') || $b['worth']['w_max'] != 0), implode(' || ', array_map(fn($b) => substr($b['worth']['text'], 0, 50), $others)));
check('[F2] they say the package stays at PC3 and name the finding that holds it', count($others) === 4 && !array_filter($others, fn($b) => !str_starts_with($b['worth']['text'], 'the package stays at PC3 after this fix: ASMedia ASM1166')
    || !str_contains($b['worth']['text'], 'has nothing left to change (see its entry)')), $others[0]['worth']['text'] ?? '');
check('[F2] Saves now for them: 0 W with the reason, not "moves the package"', count($others) === 4 && FluxLayoutE::savesNow($others[0], 'floor', $sf) === [[0, 0], 'a part with nothing left to change holds the same cap']);
// control: the same unit on an older BIOS (an update is left): everything is fixable again and all five count together
$old = $floor; $old['host']['bios_version'] = 'V1.14'; $old['host']['bios_date'] = '07/12/2021';
$lo = limiting(stackOf($old));
check('[control] same unit below the newest BIOS: all 5 limiting findings say "fixing all 5 of these together"', count($lo) === 5
    && !array_filter($lo, fn($b) => !str_starts_with($b['worth']['text'], 'fixing all 5 of these together moves the package from PC3 to PC6')), implode(' || ', array_map(fn($b) => substr($b['worth']['text'], 0, 40), $lo)));

// ---- F3: "physical change" only where the readings show the drive cannot do L1
$s1 = stackOf($one);
check('[control] one port switched to L1: the ASM1166 link reads L1 Enabled and is no longer a finding', byBdf($s1, '01:00.0') === null && (derivedOf($one)['bios_hides_aspm'] ?? null) === false);
foreach (['04:00.0' => '00:1c.4', '05:00.0' => '00:1c.7'] as $bdf => $port) {
    $b = byBdf($s1, $bdf);
    check("[control] $bdf: the drive offers L1, its link is off, its port reports no ASPM", $b !== null && str_contains($b['evidence'][0], 'LnkCap: ASPM L1 | LnkCtl: ASPM Disabled') && str_contains($b['evidence'][0], "root port $port"));
    check("[F3] $bdf: the fix is the port's ASPM setting in the firmware setup, not \"physical change\"", $b !== null && $b['rule'] === 'nvme-port-aspm-off' && !str_contains(fixText($b), 'physical change')
        && !array_filter($b['fix_via'], fn($x) => $x['tool'] === 'hardware') && str_contains(fixText($b), "for the port of this device ($port"), $b === null ? 'no blocker' : $b['rule'] . ' / ' . fixText($b));
    check("[F3] $bdf: effort is a BIOS setting and the reason does not blame the drive model", $b !== null && ($b['effort'] ?? '') === 'bios_change' && !str_contains($b['explanation']['reason'], 'the model decides')
        && !str_contains($b['explanation']['reason'], 'Swapping the drive'), ($b['effort'] ?? '') . ' / ' . ($b['explanation']['reason'] ?? ''));
}
// control: a drive whose own LnkCap lists no L1 keeps the part change
foreach (['L0s' => 'L0s only', 'not supported' => 'not supported'] as $cap => $why) {
    $hw = setDev($one, '04:00.0', ['aspm_cap' => $cap, 'aspm_ctl' => 'Disabled']);
    $b = byBdf(stackOf($hw), '04:00.0');
    check("[control] a drive with LnkCap $why: the hardware finding with \"physical change\" stays", $b !== null && $b['rule'] === 'nvme-no-l1' && fixText($b) === 'hardware: physical change; no software setting does this'
        && ($b['effort'] ?? '') === 'hardware_swap', $b === null ? 'no blocker' : $b['rule'] . ' / ' . fixText($b));
    check("[F3] a drive with LnkCap $why: the reason says the drive's own LnkCap lists no L1", $b !== null && str_contains($b['explanation']['reason'], "The drive's own LnkCap lists no L1"), $b['explanation']['reason'] ?? '');
}
// the port directly above the drive is a PCIe switch port without L1 (the root port itself offers L1): no root-port setting
// reaches it, so the finding names that port and the answer is a slot wired to a root port
$sw = setDev($one, '00:1c.4', ['aspm_cap' => 'L1', 'aspm_ctl' => 'Disabled']);
$swPort = null;
foreach ($sw['pcie']['devices'] as $x) { if ($x['bdf'] === '00:1c.4') { $swPort = $x; } }
$swPort = array_replace($swPort, ['bdf' => '06:01.0', 'name' => 'Example PCIe switch downstream port', 'upstream' => ['00:1c.4'], 'aspm_cap' => 'not supported', 'aspm_ctl' => 'Disabled']);
$sw['pcie']['devices'][] = $swPort;
$sw = setDev($sw, '04:00.0', ['upstream' => ['00:1c.4', '06:01.0']]);
$b = byBdf(stackOf($sw), '04:00.0');
check('[control] switch example: the drive is a finding behind root port 00:1c.4, with LnkCap L1 and its link off', $b !== null && str_contains($b['evidence'][0], 'LnkCap: ASPM L1 | LnkCtl: ASPM Disabled')
    && str_contains($b['evidence'][0], 'root port 00:1c.4'), $b['evidence'][0] ?? 'no blocker');
check('[F3] switch example: the evidence line gives the readings of the port directly above the drive, by its address', $b !== null
    && str_contains($b['evidence'][0], 'the port directly above the device (06:01.0): LnkCap: not supported, LnkCtl: Disabled'), $b['evidence'][0] ?? 'no blocker');
check('[F3] a switch port without L1 above the drive: named as that, no root-port BIOS step', $b !== null && $b['rule'] === 'nvme-port-aspm-off'
    && str_contains($b['explanation']['reason'], 'The port directly above it (port 06:01.0 of a PCIe switch or bridge, below root port 00:1c.4) reports LnkCap not supported')
    && str_contains($b['explanation']['reason'], 'the root-port ASPM settings of the firmware setup do not reach it') && !str_contains($b['explanation']['reason'], 'On Intel chipset boards')
    && count($b['fix_via']) === 1 && $b['fix_via'][0]['tool'] === 'hardware' && str_contains(fixText($b), 'belongs to a PCIe switch or bridge that offers no L1'), $b === null ? 'no blocker' : $b['explanation']['reason'] . ' / ' . fixText($b));
// a drive whose LnkCap could not be read (LnkCtl read): nothing is claimed about what it offers
$nocap = $one;
foreach ($nocap['pcie']['devices'] as &$x) { if ($x['bdf'] === '04:00.0') { unset($x['aspm_cap']); } } unset($x);
$b = byBdf(stackOf($nocap), '04:00.0');
check('[F3] LnkCap of the drive not read, port without L1: the port finding, no "This device offers it", the reading is asked for first', $b !== null && $b['rule'] === 'nvme-port-aspm-off'
    && !str_contains($b['explanation']['reason'], 'This device offers it') && str_contains($b['explanation']['reason'], 'What this device offers could not be read (its LnkCap is unknown): read it with lspci -vv before changing anything.'),
    $b === null ? 'no blocker' : $b['rule'] . ' / ' . $b['explanation']['reason']);
$nocap2 = setDev($nocap, '00:1c.4', ['aspm_cap' => 'L1', 'aspm_ctl' => 'Disabled']);
$b = byBdf(stackOf($nocap2), '04:00.0');
check('[F3] LnkCap of the drive not read, port offers L1: both readings shown, the unknown one asked for first', $b !== null && $b['rule'] === 'nvme-l1-off'
    && str_contains($b['explanation']['reason'], 'LnkCap of the drive: unknown') && str_contains($b['explanation']['reason'], 'read it with lspci -vv before changing anything'), $b === null ? 'no blocker' : $b['rule'] . ' / ' . $b['explanation']['reason']);
// the same on the NAS board's own controller: an unread LnkCap behind a port without L1 is the port finding, not "nothing to do"
$nocapS = $all;
foreach ($nocapS['pcie']['devices'] as &$x) { if ($x['bdf'] === '01:00.0') { unset($x['aspm_cap']); } } unset($x);
$b = byBdf(stackOf($nocapS), '01:00.0');
check('[F2] on-board controller with LnkCap not read, port without L1: the port finding, not "nothing to do on this unit"', $b !== null && $b['rule'] === 'sata-onboard-port-aspm-off'
    && empty($b['worth']['none']) && str_contains($b['explanation']['reason'], 'What this device offers could not be read'), $b === null ? 'no blocker' : $b['rule']);
// both ends offer L1 and the link is off: a setting or policy, still no part change
$pol = setDev($one, '00:1c.4', ['aspm_cap' => 'L1', 'aspm_ctl' => 'Disabled']);
$b = byBdf(stackOf($pol), '04:00.0');
check('[F3] drive and port both offer L1, link off: a setting (BIOS or ASPM Helper), not "physical change"', $b !== null && $b['rule'] === 'nvme-l1-off' && !str_contains(fixText($b), 'physical change')
    && str_starts_with(fixText($b), 'BIOS: ASPM for the port or slot of this drive (00:1c.4)') && str_contains(fixText($b), 'ASPM Helper'), $b === null ? 'no blocker' : $b['rule'] . ' / ' . fixText($b));
// the kind, not the instance: in every example above no link "device offers L1, port reports none" is given only a part change
$bad = [];
foreach ([$all, $one, $unread, $floor, $old] as $i => $fx) {   // every root-port example; the switch example above is the one case with a part change
    $dev = [];
    foreach (derivedOf($fx)['devices'] as $x) { $dev[$x['bdf'] ?? ''] = $x['d']; }
    foreach (stackOf($fx)['blockers'] as $b) {
        $dd = $dev[$b['bdf'] ?? ''] ?? null;
        if ($dd !== null && $dd['aspm_state'] === 'l1_off' && !empty($dd['parent_no_l1']) && $b['fix_via'] && !array_filter($b['fix_via'], fn($x) => $x['tool'] !== 'hardware')) {
            $bad[] = "example $i {$b['bdf']} {$b['rule']}";
        }
    }
}
check('[F3] no finding for a link "device offers L1, port reports none" has only hardware fixes', $bad === [], implode(', ', $bad));

// ---- words (plugin text rules)
$T = $texts($st) . $texts($s1) . $texts($su) . $texts($sf);
check('[text] the new texts follow the plugin text rules', !preg_match('/\bhonest/i', $T));

echo $fails ? "FAILED: $fails of $n\n" : "ALL PASSED ($n checks)\n";
exit($fails ? 1 : 0);
