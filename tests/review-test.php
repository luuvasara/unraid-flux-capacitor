<?php
/* review-test.php - one check (and a control) for each review finding fixed in 2026.12.11c. Every check line carries its
 * finding id in brackets ([F1] .. [F16], [U2] .. [U28]), so the mutant step in run-tests.sh can revert one fix in a copy
 * of the tree (FC_REPO) and require that exactly that id fails.
 * Run: php tests/review-test.php   (FC_REPO=<copy> for a mutant; php8.2 on PATH adds the F6 check on PHP 8.2) */
declare(strict_types=1);
$repo = rtrim((string)(getenv('FC_REPO') ?: __DIR__ . '/..'), '/');
$root = "$repo/src/usr/local/emhttp/plugins/unraid-flux-capacitor";
require_once "$root/include/Page.php";
require_once "$root/include/History.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }
$rules = FluxEngine::loadRules("$root/rules");
$pos = json_decode((string)file_get_contents(__DIR__ . '/rules/positive.json'), true, 512, JSON_THROW_ON_ERROR);
/** the findings of one rule on these facts */
function fired(array $facts, string $id): array { global $rules; return array_values(array_filter((new FluxEngine($facts, $rules))->findings(), fn($f) => $f['rule'] === $id)); }
function fixText(array $f): string { return implode(' | ', array_map(fn($x) => $x['tool'] . ': ' . $x['how'], $f['fix_via'])); }

$T = sys_get_temp_dir() . '/fc-review-' . getmypid();
register_shutdown_function(function () use ($T) { if (is_dir($T)) exec('rm -rf ' . escapeshellarg($T)); });
/** a fresh history root: env pointing at it, empty RAM dir */
function hroot(string $name): string
{
    global $T;
    $R = "$T/$name";
    foreach (['proc', 'var/local/emhttp', 'run', 'boot/config/plugins/unraid-flux-capacitor'] as $d) @mkdir("$R/$d", 0755, true);
    file_put_contents("$R/proc/cpuinfo", "vendor_id\t: AuthenticAMD\n");
    file_put_contents("$R/proc/stat", "cpu 1 2 3\nintr 0 0 0\n");
    putenv("FLUX_TEST_ROOT=$R"); putenv("FLUX_RUN_DIR=$R/run"); putenv("FLUX_SNAPSHOT=$R/boot/config/plugins/unraid-flux-capacitor/history.json.gz");
    putenv("FLUX_CFG=$R/boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg");
    return $R;
}
/** disks: name => [dev, id, ios, spundown] */
function hdisks(string $R, array $disks): void
{
    $ini = ''; $ds = '';
    foreach ($disks as $name => [$dev, $id, $ios, $sp]) {
        @mkdir("$R/sys/block/$dev/queue", 0755, true); @mkdir("$R/sys/block/$dev/device", 0755, true);
        file_put_contents("$R/sys/block/$dev/queue/rotational", "1\n");
        file_put_contents("$R/sys/block/$dev/device/model", "WDC WD40EFPX-68C\n");
        file_put_contents("$R/sys/block/$dev/size", "7814037168\n");
        $ini .= "[\"$name\"]\nname=\"$name\"\ndevice=\"$dev\"\nid=\"$id\"\ntype=\"Data\"\nrotational=\"1\"\nspundown=\"$sp\"\n";
        $ds .= sprintf("   8       0 %s %d 0 0 0 0 0 0 0 0 0 0\n", $dev, $ios);
    }
    file_put_contents("$R/var/local/emhttp/disks.ini", $ini);
    file_put_contents("$R/proc/diskstats", $ds);
}

$t0 = 1796000000 - 1796000000 % 86400;

// ---------------------------------------------------------------- F1: a failed snapshot is not recorded as saved
$R = hroot('f1');
hdisks($R, ['disk1' => ['sdb', 'WDC_1', 100, '0']]);
file_put_contents("$T/notadir", 'x');
putenv("FLUX_SNAPSHOT=$T/notadir/history.json.gz");   // its folder is a file: the write must fail
FluxHistory::tick($t0);   // the first tick is due for a snapshot
$st = json_decode((string)file_get_contents("$R/run/history/state.json"), true);
check('[F1] a snapshot that could not be written leaves last_snapshot unset and records the try', ($st['last_snapshot'] ?? null) === null && ($st['last_snapshot_try'] ?? null) === $t0, json_encode([$st['last_snapshot'] ?? null, $st['last_snapshot_try'] ?? null]));
check('[F1] the page is told the save failed', (FluxHistory::summary($t0 + 60)['snapshot_failed'] ?? null) === $t0);
FluxHistory::tick($t0 + 60);
$st = json_decode((string)file_get_contents("$R/run/history/state.json"), true);
check('[F1] no new try within 15 minutes (one try a minute would wear the flash and fill the log)', ($st['last_snapshot_try'] ?? null) === $t0, (string)($st['last_snapshot_try'] ?? 'null'));
putenv("FLUX_SNAPSHOT=$R/boot/config/plugins/unraid-flux-capacitor/history.json.gz");
FluxHistory::tick($t0 + 960);
$st = json_decode((string)file_get_contents("$R/run/history/state.json"), true);
check('[F1] control: after 15 minutes it tries again, and a good write is recorded and clears the failure', ($st['last_snapshot'] ?? null) === $t0 + 960 && !isset($st['last_snapshot_try'])
    && is_file("$R/boot/config/plugins/unraid-flux-capacitor/history.json.gz"), json_encode([$st['last_snapshot'] ?? null, $st['last_snapshot_try'] ?? null]));
$snap = json_decode((string)gzdecode((string)file_get_contents("$R/boot/config/plugins/unraid-flux-capacitor/history.json.gz")), true);
check('[F1] the snapshot holds its own save time (a restore does not save again at once)', (json_decode($snap['files']['state.json'], true)['last_snapshot'] ?? null) === $t0 + 960);

// ---------------------------------------------------------------- F3: the window ends at the last sample
$R = hroot('f3');
hdisks($R, ['disk1' => ['sdb', 'WDC_1', 100, '0']]);
for ($t = $t0; $t <= $t0 + 3600; $t += 60) FluxHistory::tick($t);
$w = FluxHistory::window($t0 + 3600 + 86400);
check('[F3] a sampler that stopped a day ago: the window ends one interval after its last sample, not now', $w !== null && $w[1] === $t0 + 3660, json_encode($w));
check('[F3] control: while it runs the window ends now', FluxHistory::window($t0 + 3630) === [$t0, $t0 + 3630], json_encode(FluxHistory::window($t0 + 3630)));
$s = FluxHistory::summary($t0 + 3600 + 86400);
$html = FluxHistoryView::html($s, true, false);
check('[F3] the page says no sample came for a day', str_contains($html, 'fc-hist-stale') && ($s['stale_s'] ?? 0) === 86400);
check('[F3] control: no such note while samples come', !str_contains(FluxHistoryView::html(FluxHistory::summary($t0 + 3630), true, true), 'fc-hist-stale'));

// ---------------------------------------------------------------- F4: a gap across a hole is not a wake or idle time
$R = hroot('f4');
$io = 100;
$acc = [1, 31, 200];   // accesses at these minutes; no sample from minute 60 to 179
for ($m = 0; $m <= 240; $m++) {
    if ($m >= 60 && $m < 180) continue;
    if (in_array($m, $acc, true)) $io += 10;
    hdisks($R, ['disk1' => ['sdb', 'WDC_1', $io, '0']]);
    FluxHistory::tick($t0 + 60 * $m);
}
$g = FluxHistory::gaps('disk1', $t0 + 240 * 60);
$gm = array_map(fn($p) => $p[0], $g['gap_counts']);
check('[F4] the 169 min gap across the 2 h hole is left out, the 30 min one stays', $gm === [30.0], json_encode($g['gap_counts']));
check('[F4] observed days are the window (to now, 240 min) minus the hole (last sample before it to first after, 121 min)', abs($g['window_days'] - (240 - 121) / 1440) < 1e-6, (string)$g['window_days']);
$ex = FluxHistory::export('disk1', $t0 + 240 * 60);
check('[F4] the export hands the hole to model.py', ($ex['holes'] ?? null) === [[$t0 + 59 * 60, $t0 + 180 * 60]], json_encode($ex['holes'] ?? null));

// ---------------------------------------------------------------- F7: a replaced drive starts its own series
$R = hroot('f7');
$io = 100;
for ($m = 0; $m <= 120; $m++) {
    if ($m % 30 === 1) $io += 5;
    hdisks($R, ['disk1' => ['sdb', 'WDC_OLD', $io, '0']]);
    FluxHistory::tick($t0 + 60 * $m);
}
$before = count(FluxHistory::runs('disk1'));
// the same drive under another device name (a reboot renumbered it): the series stays
hdisks($R, ['disk1' => ['sdc', 'WDC_OLD', 7, '0']]);
FluxHistory::tick($t0 + 121 * 60);
check('[F7] control: the same drive on another device keeps its series', count(FluxHistory::runs('disk1')) === $before && $before >= 4, "$before -> " . count(FluxHistory::runs('disk1')));
// another drive in the slot
hdisks($R, ['disk1' => ['sdc', 'ST_NEW', 9, '0']]);
FluxHistory::tick($t0 + 122 * 60);
check('[F7] another drive in the slot (other id): the old drive\'s runs are gone', count(FluxHistory::runs('disk1')) === 0, (string)count(FluxHistory::runs('disk1')));
$ex = FluxHistory::export('disk1', $t0 + 130 * 60);
check('[F7] its window starts when it came', ($ex['window_start'] ?? null) === $t0 + 122 * 60, json_encode($ex['window_start'] ?? null));
$da = FluxHistory::diskAccess($t0 + 130 * 60);
check('[F5] the engine input names the device and the drive id', ($da['disk1']['dev'] ?? '') === 'sdc' && ($da['disk1']['id'] ?? '') === 'ST_NEW', json_encode($da['disk1'] ?? null));

// ---------------------------------------------------------------- U9: an open run already closed into the TSV counts once
$R = hroot('u9');
@mkdir("$R/run/history", 0755, true);
file_put_contents("$R/run/history/runs-disk1.tsv", ($t0) . "\t3\n");
$state = ['disks' => ['disk1' => ['run' => [$t0, $t0 + 120]]]];
check('[U9] a run in the TSV and still open in an older state copy counts once', count(FluxHistory::runs('disk1', $state)) === 1, json_encode(FluxHistory::runs('disk1', $state)));
$state = ['disks' => ['disk1' => ['run' => [$t0 + 600, $t0 + 600]]]];
check('[U9] control: a newer open run is added', count(FluxHistory::runs('disk1', $state)) === 2);

// ---------------------------------------------------------------- U10: the cfg is replaced, never rewritten in place
$R = hroot('u10');
$cfg = "$R/boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg";
file_put_contents($cfg, "SAMPLER=\"on\"\nCURRENCY=\"EUR\"\n");
$ino = fileinode($cfg);
clearstatcache();
$ok = FluxHistory::cfgSet('SAMPLER', 'off');
clearstatcache();
check('[U10] cfgSet writes a new file and renames it over the old one (a reader never sees half a file)', $ok && fileinode($cfg) !== $ino && !is_file("$cfg.tmp"), (string)fileinode($cfg) . " vs $ino");
check('[U10] control: the other keys stay and the value is set', (string)file_get_contents($cfg) === "SAMPLER=\"off\"\nCURRENCY=\"EUR\"\n", (string)file_get_contents($cfg));

// ---------------------------------------------------------------- F13: the switch reports a sampler that did not start
$R = hroot('f13');
file_put_contents("$T/stub-bad", "#!/bin/bash\necho \"sampler did not start: see sampler.err\" >&2\nexit 1\n"); chmod("$T/stub-bad", 0755);
file_put_contents("$T/stub-ok", "#!/bin/bash\necho \"started (pid 42)\"\nexit 0\n"); chmod("$T/stub-ok", 0755);
$r = FluxHistory::samplerSwitch(true, "$T/stub-bad");
check('[F13] a start that fails: saved, but applied false with the script\'s message', $r['saved'] === true && $r['applied'] === false && str_contains($r['error'] ?? '', 'did not start'), json_encode($r));
$r = FluxHistory::samplerSwitch(true, "$T/stub-ok");
check('[F13] control: a start that works is applied', $r['applied'] === true && !isset($r['error']), json_encode($r));
$js = (string)file_get_contents("$root/assets/flux.js");
check('[F13] the page shows a failed start or a failed save instead of reloading as on', str_contains($js, 'r.applied === false || r.saved === false') && str_contains($js, 'fc-hist-msg'));
$R2 = hroot('f13b');
file_put_contents("$T/cfgfile", 'x');
putenv("FLUX_CFG=$T/cfgfile/unraid-flux-capacitor.cfg");   // its folder is a file: the save fails
$r = FluxHistory::samplerSwitch(false, "$T/stub-ok");
check('[F13] a setting that could not be saved says saved false', $r['saved'] === false && $r['applied'] === true, json_encode($r));

// ---------------------------------------------------------------- F6: MSR reads on PHP before 8.3 (fseek on a char device)
$R = hroot('f6');
file_put_contents("$R/proc/cpuinfo", "vendor_id\t: GenuineIntel\n");
@mkdir("$R/dev/cpu/0", 0755, true);
@unlink("$R/dev/cpu/0/msr");
symlink('/dev/zero', "$R/dev/cpu/0/msr");
$m = FluxHistory::msrDd("$R/dev/cpu/0/msr");
check('[F6] the dd fallback reads every register (8 bytes each)', is_array($m) && count($m) === 8 && $m['tsc'] === 0, json_encode($m));
check('[F6] control: the fallback gives null on a device that cannot be read', FluxHistory::msrDd("$R/dev/cpu/0/none") === null);
$php82 = trim((string)shell_exec('command -v php8.2'));
if ($php82 !== '') {
    $code = 'require ' . var_export("$root/include/History.php", true) . '; echo json_encode(FluxHistory::msr());';
    $out = trim((string)shell_exec('FLUX_TEST_ROOT=' . escapeshellarg($R) . ' ' . escapeshellarg($php82) . ' -n -r ' . escapeshellarg($code) . ' 2>&1'));
    check('[F6] on PHP 8.2 (fseek fails on /dev/cpu/0/msr) the residency counters are still read', str_starts_with($out, '{"tsc":0'), $out);
    $raw = trim((string)shell_exec(escapeshellarg($php82) . ' -n -r ' . escapeshellarg('$h = fopen("/dev/zero", "rb"); echo @fseek($h, 0x10);') . ' 2>&1'));
    check('[F6] control: PHP 8.2 cannot fseek the device itself (why the fallback exists)', $raw === '-1', $raw);
} else {
    echo "note [F6] php8.2 not installed here: the PHP 8.2 check is skipped\n";
}

// ---------------------------------------------------------------- F2: the observed rate only counts at the 15 min delay
$row = ['delay_min' => 15, 'be' => ['a_linear_lu' => 2.0, 'b_idema' => 5.0], 'wakes_per_day' => 8.0, 'kwh_year' => 10.0, 'net' => ['c_none' => 3.0]];
$d = ['delays' => [$row], 'spinups' => 4, 'spinups_per_day' => 0.5];
[$cls, $txt] = FluxHistoryView::verdict($d, 8.0, ['min' => 120]);
check('[F2] a disk at a 2 h delay that spun up 0.5 times a day is judged by its 8 wakes a day at 15 min: bad', $cls === 'bad' && str_contains($txt, '0.5 spin-ups a day seen at its delay of'), "$cls: $txt");
[$cls] = FluxHistoryView::verdict($d, 8.0, ['min' => 15]);
check('[F2] control: at its 15 min delay the spin-ups seen are the rate: good', $cls === 'good', $cls);

// ---------------------------------------------------------------- F5: history gaps attach only to the same device
$f = array_replace_recursive(json_decode((string)file_get_contents(__DIR__ . '/hosts/run/example-a.facts.json'), true),
    array_diff_key(json_decode((string)file_get_contents(__DIR__ . '/hosts/run/example-a.overlay.json'), true), ['_note' => 1]));
$dev1 = '';
foreach ($f['disks'] as $k) if (($k['name'] ?? '') === 'disk1') $dev1 = (string)$k['device'];
$per = fn(array $f) => array_column((new FluxEngine($f, $rules))->stack()['economics']['per_disk']['rows'], null, 'disk')['disk1']['spinups_per_day'] ?? null;
$base = $per($f);
$f['disk_access'] = ['disk1' => ['span_h' => 48.0, 'gaps_min' => array_fill(0, 20, 120.0), 'dev' => 'sdz', 'id' => '']];
check('[F5] gaps measured on another device (sdz) are not used for disk1', $per($f) === $base, json_encode([$per($f), $base]));
$f['disk_access']['disk1']['dev'] = $dev1;
check("[F5] control: the same gaps on disk1's own device ($dev1) are used", $per($f) !== $base && abs((float)$per($f) - 10.0) < 0.01, json_encode([$per($f), $base]));

// ---------------------------------------------------------------- F8: grouped equal devices keep their addresses
$igc = $pos['igc-link-up'];
$dev = $igc['pcie']['devices'][0];
$igc['pcie']['devices'] = [];
foreach (['02:00.0', '03:00.0', '04:00.0'] as $b) $igc['pcie']['devices'][] = ['bdf' => $b] + $dev;
$h = fired($igc, 'igc-link-up');
$ev = json_encode($h[0]['evidence'] ?? []);
check('[F8] one finding for 3 equal NICs gives the other two their address and place', count($h) === 1 && str_contains($ev, 'Intel I226-V (03:00.0) (not named by the firmware: behind root port 00:1c.0)')
    && str_contains($ev, 'Intel I226-V (04:00.0) (not named by the firmware'), $ev);
check('[F8] control: the address is not repeated when the subject already has it', !str_contains($ev, '(03:00.0) (03:00.0'));
$w3 = fn(string $by) => ['schema_version' => 1, 'wakers' => array_map(fn($d) => ['disk' => $d, 'by' => $by, 'kind' => 'system', 'period_min' => 1], ['disk1', 'disk2', 'disk3'])];
check('[F8] control: items without an address (wakers) get no empty brackets', !str_contains(json_encode(fired($w3('btrfs fi show'), 'waker-btrfs-monitor')[0]['evidence'] ?? []), '()'));

// ---------------------------------------------------------------- U12: a NIC without a link is not "link up"
$x = $pos['igc-link-up'];
$x['net'] = [['iface' => 'eth1', 'pci' => '02:00.0', 'operstate' => 'down']];
check('[U12] igc with the cable out (operstate down) does not fire igc-link-up', fired($x, 'igc-link-up') === []);
$x['net'][0]['operstate'] = 'up';
check('[U12] control: the same NIC with its link up fires', count(fired($x, 'igc-link-up')) === 1);

// ---------------------------------------------------------------- U8: the PCI domain stays when it is not 0000
check('[U8] 0001:03:00.0 is not 03:00.0', FluxEngine::bdfKey('0001:03:00.0') !== FluxEngine::bdfKey('03:00.0'), FluxEngine::bdfKey('0001:03:00.0'));
check('[U8] control: 0000:03:00.0 is 03:00.0', FluxEngine::bdfKey('0000:03:00.0') === '03:00.0');

// ---------------------------------------------------------------- F12: no SATA card for an HBA with SAS drives
$hba = $pos['hba-no-l1'];
$tp = 'pci0000:00/0000:00:1c.0/0000:02:00.0';
$hba['block'] = ['sdb' => ['transport_path' => $tp, 'vendor' => 'ATA'], 'sdc' => ['transport_path' => $tp, 'vendor' => 'SEAGATE'], 'sdd' => ['transport_path' => 'pci0000:00/0000:00:17.0', 'vendor' => 'ATA']];
$h = fired($hba, 'hba-no-l1')[0];
check('[F12] a SAS drive behind the HBA: no swap saving, no payback, the fix says to check first', $h['effect']['payback'] === null && $h['effect']['swap_w'] === null
    && str_contains(fixText($h), 'check before replacing it') && !str_contains(fixText($h), 'instead of the HBA') && str_contains(fixText($h), 'sdc (SEAGATE)'), fixText($h));
$hba['block']['sdc']['vendor'] = 'ATA';
$h = fired($hba, 'hba-no-l1')[0];
check('[F12] control: 2 SATA drives behind it (the onboard one not counted): the SATA card and its payback', $h['effect']['payback'] !== null && str_contains(fixText($h), 'instead of the HBA')
    && str_contains(fixText($h), '2 SATA (sdb, sdc)'), fixText($h));
unset($hba['block']['sdc']['vendor']);
$h = fired($hba, 'hba-no-l1')[0];
check('[F12] a drive whose type was not read (older collector): no payback', $h['effect']['payback'] === null);
$hba['block']['sdc']['vendor'] = 'ATA';
for ($i = 0; $i < 6; $i++) $hba['block']["sdx$i"] = ['transport_path' => $tp, 'vendor' => 'ATA'];
check('[F12] 8 SATA drives do not fit a 6-port card: no payback', fired($hba, 'hba-no-l1')[0]['effect']['payback'] === null);

// ---------------------------------------------------------------- U14: AER from another device is not the forced ASPM risk
$fa = $pos['forced-aspm-risk'];
check('[U14] control: AER lines naming the HBA fire forced-aspm-risk', count(fired($fa, 'forced-aspm-risk')) === 1);
$fa['syslog_counts']['aer_devices'] = ['00:1c.4', '05:00.0'];
check('[U14] AER lines naming only a NIC elsewhere do not blame the HBA', fired($fa, 'forced-aspm-risk') === []);
unset($fa['syslog_counts']['aer_devices']);
check('[U14] older input without the device list does not fire (it cannot tie the errors to the HBA)', fired($fa, 'forced-aspm-risk') === []);

// ---------------------------------------------------------------- U13: the r8125 plugin cannot add L1 the hardware lacks
$rt = $pos['realtek-r8125-aspm0'];
$rt['pcie']['devices'][1]['aspm_cap'] = 'L0s';
check('[U13] r8125 with the plugin but no L1 in hardware still gets realtek-l1-off', count(fired($rt, 'realtek-l1-off')) === 1);
check('[U13] control: r8125 with the plugin and L1 merely off is left to the plugin rule', fired($pos['realtek-r8125-aspm0'], 'realtek-l1-off') === []);

// ---------------------------------------------------------------- F9: the fix that fits the cause
$sa = ['schema_version' => 1, 'unraid' => ['shares' => ['system' => ['use_cache' => 'only']], 'docker_image' => '/mnt/disk1/system/docker/docker.img']];
$h = fired($sa, 'system-share-array')[0];
check('[F9] docker.img on disk1 with a pool-only share: the fix is the image path in Settings > Docker, not the share', str_contains(fixText($h), 'Settings > Docker > Docker vDisk location') && !str_contains(fixText($h), 'Shares > system'), fixText($h));
$h = fired($pos['system-share-array'], 'system-share-array')[0];
check('[F9] control: a share on the array gets the share fix only', str_contains(fixText($h), 'Shares > system') && !str_contains(fixText($h), 'Docker vDisk'), fixText($h));
check('[F9] it moves data: risk data_path', $h['risk'] === 'data_path');

// ---------------------------------------------------------------- F10: an empty pool: check first, then remove
$h = fired($pos['empty-pool'], 'empty-pool')[0];
check('[F10] the empty-pool fix asks to check shares and contents before removing, risk data_path', str_starts_with($h['fix_via'][0]['how'], 'first check that no share uses this pool') && $h['risk'] === 'data_path', fixText($h));
$np = $pos['empty-pool'];
$np['disks'][0]['fsUsed'] = 50 * 1048576;
check('[F10] control: a pool with data on it does not fire', fired($np, 'empty-pool') === []);

// ---------------------------------------------------------------- F11: btrfs show, not any "monitor"
$wk = fn(string $by) => ['schema_version' => 1, 'wakers' => [['disk' => 'disk1', 'by' => $by, 'kind' => 'system', 'period_min' => 1]]];
check('[F11] "btrfs filesystem show" fires waker-btrfs-monitor', count(fired($wk('btrfs filesystem show (dynamix monitor)'), 'waker-btrfs-monitor')) === 1);
check('[F11] a process named "uptime-monitor" does not', fired($wk('uptime-monitor'), 'waker-btrfs-monitor') === [] && fired($wk('uptime-monitor'), 'waker-btrfs-other') === []);
$o = fired($wk('btrfs'), 'waker-btrfs-other');
check('[F11] a plain "btrfs" process gets the low-confidence rule, not the stale-UUID one', count($o) === 1 && $o[0]['confidence'] === 'low' && fired($wk('btrfs'), 'waker-btrfs-monitor') === []);
check('[F11] the stale-UUID fix never says to remove a pool that holds data', str_contains(fixText(fired($wk('btrfs fi show'), 'waker-btrfs-monitor')[0]), 'never remove a pool that holds data'));

// ---------------------------------------------------------------- U20: the hot-plug fix is for drives that stay
check('[U20] sata-lpm-hotplug says it is for internal drives that stay in place', str_contains(fixText(fired($pos['sata-lpm-hotplug'], 'sata-lpm-hotplug')[0]), 'internal drives that stay in place'));

// ---------------------------------------------------------------- U4, U5: notes carry their fix and risk; the CLI prints the comparison
$fx = $pos['forced-aspm-risk'];
$st = (new FluxEngine($fx, $rules))->stack();
$notes = array_values(array_filter(array_merge($st['guards'], $st['info']), fn($g) => $g['rule'] === 'forced-aspm-risk'));
$cli = FluxRender::text($fx, $st);
check('[U4] the CLI note for forced-aspm-risk says what to do and its risk', $notes && str_contains($cli, 'What to do: the tool that forced it: undo in ASPM Helper') && str_contains($cli, 'Risk: data_path'), $notes ? '' : 'not a note');
$page = FluxPage::render($fx, $st);
check('[U4] the page note says it too', str_contains($page, 'What to do: the tool that forced it'));
check('[U4] control: a fix of tool "none" is not listed as something to do', FluxRender::noteTail(['fix_via' => [['tool' => 'none', 'how' => 'no action']], 'risk' => 'none'], fn($r) => $r) === '');
$fr = new ReflectionMethod('FluxRender', 'finding');
$fr->setAccessible(true);
$one = ['title' => 't', 'catalog' => [], 'confidence' => 'high', 'evidence' => [], 'effect' => ['cap' => null, 'text' => 'e'], 'explanation' => ['reason' => 'r', 'example' => ''],
    'fix_via' => [], 'sources' => [], 'risk' => 'none', 'verdict' => '12 wakes a day against a break-even of 5'];
check('[U5] the CLI prints a finding\'s comparison (verdict)', str_contains(implode("\n", $fr->invoke(null, 1, 'x', $one)), 'Compared: 12 wakes a day'));
$one['verdict'] = null;
check('[U5] control: no line without one', !str_contains(implode("\n", $fr->invoke(null, 1, 'x', $one)), 'Compared:'));

// ---------------------------------------------------------------- U6: one vote per Disk Talkers record
$row = fn(string $src, string $via) => ['via' => $via, 'awake' => [[$src, 'container', 80.0]]];
$pool = ['cache1' => $row('plex', 'pool-cache'), 'cache2' => $row('plex', 'pool-cache'), 'cache3' => $row('plex', 'pool-cache'), 'disk1' => $row('sab', ''), 'disk2' => $row('sab', '')];
check('[U6] three members of one pool record are one vote: no lead source', FluxHistoryView::leadSource($pool) === null, json_encode(FluxHistoryView::leadSource($pool)));
$three = ['disk1' => $row('plex', ''), 'disk2' => $row('plex', ''), 'disk3' => $row('plex', ''), 'disk4' => $row('sab', ''), 'disk5' => $row('sab', '')];
check('[U6] control: three disks of their own are three votes', (FluxHistoryView::leadSource($three)[0] ?? null) === 'plex');

// ---------------------------------------------------------------- U7: the PSU table parser
$p = FluxEngine::parsePsuCurve('20:62%, 80:88%');
check('[U7] "20:62%" is read as 62 %', $p['error'] === null && $p['points'] === [[20.0, 0.62], [80.0, 0.88]], json_encode($p));
check('[U7] "20: 0.62" (space after the colon) is an error, not dropped silently', FluxEngine::parsePsuCurve('20: 0.62, 50:0.80, 80:0.88')['error'] !== null);

// ---------------------------------------------------------------- U15: a marker left by a killed check does not lock the page
$rd = "$T/u15"; @mkdir($rd, 0755, true);
file_put_contents("$rd/running", ''); touch("$rd/running", time() - 120);
check('[U15] an empty marker 2 minutes old (flux-run never started) is not running', FluxPage::running($rd) === false);
touch("$rd/running", time() - 10);
check('[U15] control: an empty marker 10 s old is running (flux-run is starting)', FluxPage::running($rd) === true);
file_put_contents("$rd/running", "start=1\n"); file_put_contents("$rd/lock", '');
check('[U15] a marker whose flux-run is gone (lock free) is not running', FluxPage::running($rd) === false);
$lk = fopen("$rd/lock", 'r'); flock($lk, LOCK_EX);
check('[U15] control: with flux-run holding its lock it is running', FluxPage::running($rd) === true);
flock($lk, LOCK_UN); fclose($lk);
$fr = (string)file_get_contents("$root/scripts/flux-run");
check('[U15] flux-run removes its marker on every exit', str_contains($fr, "trap 'rm -f \"\$DIR/running\" \"\$DIR/facts.json.tmp\"' EXIT"));

// ---------------------------------------------------------------- U18, U19: break-even and an empty window
$drive = FluxWear::profile('WDC WD40EFPX-68C', 4.0);
$be = FluxWear::breakEvenWakesPerDay($drive, 15.0, 0.30, 'a_linear_lu');
$cut = FluxWear::breakEvenWakesPerDay($drive, 15.0, 0.30, 'a_linear_lu', $be * 1.0001);
check(sprintf('[U18] a search limit just above the break-even (%.3f) still finds it, not INF', $be), is_finite($be) && is_finite($cut) && abs($cut - $be) < 0.01, (string)$cut);
check('[U18] control: a limit below the break-even gives INF (spin-down wins up to the limit)', FluxWear::breakEvenWakesPerDay($drive, 15.0, 0.30, 'a_linear_lu', $be / 2) === INF);
$z = null;
try { $z = FluxWear::energyAndWakes(['window_days' => 0.0, 'gap_counts' => [], 'tail_min' => 0.0], 15.0, 5.0, 1.0, 100.0); } catch (Throwable $e) { $z = get_class($e); }
check('[U19] no observed time yet: zeros, not a division by zero', is_array($z) && $z['wakes_per_day'] === 0.0 && $z['kwh_saved_per_year'] === 0.0, json_encode($z));

// ---------------------------------------------------------------- U2: the detail row stays visible on a narrow screen
$css = (string)file_get_contents("$root/assets/flux.css");
check('[U2] the narrow-screen rule hides the first cell of summary rows only', str_contains($css, '.fc table.fe-t tr:not(.fe-det) > td:first-child { display: none; }') && !preg_match('/\.fe-t td:first-child\s*\{\s*display:\s*none/', $css));

// ---------------------------------------------------------------- test tooling: F14, F15, F16, U24, U25, U27, U28
$t = (string)file_get_contents("$repo/tests/flux-run-test.sh");
check('[F14] flux-run-test stops when mktemp fails, before any rm under $W', ($a = strpos($t, '|| { echo "FAIL mktemp')) !== false && $a < (int)strpos($t, 'rm -rf "$W/root"') && str_contains($t, '[ -n "$W" ] && [ -d "$W" ] || {'));
$t = (string)file_get_contents("$repo/tests/vm/vm-history.sh");
check('[F15] vm-history clears its report dir only after it holds the VM lock', ($a = strpos($t, 'flock -w')) !== false && ($b = strpos($t, 'rm -rf "$OUT"')) !== false && $b > $a);
$t = (string)file_get_contents("$repo/tests/vm/vm-test.sh");
check('[F16] vm-test exits non-zero when a step failed', str_contains($t, 'exit $((FAILS > 0))') && substr_count($t, 'fail ') >= 5);
check('[U28] vm-test waits for a last-run newer than the install', str_contains($t, 'T_INSTALL'));
check('[U24] flux-sampler names the stopping event it is started from', str_contains((string)file_get_contents("$root/scripts/flux-sampler"), 'event/stopping'));
$t = (string)file_get_contents("$repo/tests/replay/tools/from-collect.py");
check('[U25] from-collect gives eth0\'s driver to eth0 only', str_contains($t, '"driver": drv0 if m.group(1) == "eth0" else None'));
$t = (string)file_get_contents("$repo/tests/vm/fc-shot.js");
check('[U27] fc-shot waits for the reload set up before the click', ($a = strpos($t, "waitForEvent('framenavigated'")) !== false && $a < (int)strpos($t, "await p.click('#fc-run')"));

echo ($fails ? 'FAILED' : 'OK') . ": review findings, $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
