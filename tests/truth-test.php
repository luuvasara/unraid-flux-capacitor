<?php
/* truth-test.php - one check (and a control) for each item of the 2026-12-11 truth audit fixed in 2026.12.11d: what the page
 * said against what the servers showed. Every check line carries its item id ([T5] .. [M13]), so truth-mutants.py can revert
 * one fix in a copy of the tree (FC_REPO) and require that this id fails. The slot fixtures (tests/truth/) are the PCIe
 * topology and SMBIOS slot records of two real boards, nothing else.
 * Run: php tests/truth-test.php   (FC_REPO=<copy> for a mutant or for the 2026.12.11c baseline) */
declare(strict_types=1);
$repo = rtrim((string)(getenv('FC_REPO') ?: __DIR__ . '/..'), '/');
$root = "$repo/src/usr/local/emhttp/plugins/unraid-flux-capacitor";
require_once "$root/include/Page.php";
require_once "$root/include/History.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }
$rules = FluxEngine::loadRules("$root/rules");
function eng(array $facts): FluxEngine { global $rules; return new FluxEngine($facts, $rules); }
function fired(array $facts, string $id): array { return array_values(array_filter(eng($facts)->findings(), fn($f) => $f['rule'] === $id)); }
$hostA = json_decode((string)file_get_contents(__DIR__ . '/hosts/example-a.facts.json'), true, 512, JSON_THROW_ON_ERROR);

$T = sys_get_temp_dir() . '/fc-truth-' . getmypid();
register_shutdown_function(function () use ($T) { if (is_dir($T)) exec('rm -rf ' . escapeshellarg($T)); });
function hroot(string $name): string
{
    global $T;
    $R = "$T/$name";
    foreach (['proc', 'var/local/emhttp', 'run', 'boot/config/plugins/unraid-flux-capacitor'] as $d) @mkdir("$R/$d", 0755, true);
    file_put_contents("$R/proc/cpuinfo", "vendor_id\t: AuthenticAMD\n");
    file_put_contents("$R/proc/stat", "cpu 1 2 3\nintr 0 0 0\n");
    file_put_contents("$R/var/local/emhttp/var.ini", "timeZone=\"UTC\"\nmdResyncPos=\"0\"\nmdResync=\"0\"\n");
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
/** 3 days of one disk, one tick a minute: outside the check it wakes at 06:00 and 18:00 (one minute of I/O, spun down 30 min
 *  later); from day 1 00:00 to day 2 00:00 a parity check keeps it spinning with I/O every minute. $varIni: the check is
 *  seen live in var.ini (mdResyncPos > 0), else it is only in parity-checks.log (a check from before the sampler) */
function threeDays(string $name, bool $check, bool $varIni): array
{
    global $t0;
    $R = hroot($name);
    if ($check && !$varIni) {   // the webGUI's line: local date (UTC here), duration, speed, status, errors, action, size, elapsed
        file_put_contents("$R/boot/config/parity-checks.log", gmdate('Y M j H:i:s', $t0 + 2 * 86400) . "|86400|277.8 MB/s|0|0|check P|24000|86400\n");
    }
    $io = 100; $sp = '1';
    for ($m = 0; $m < 3 * 1440; $m++) {
        $day = intdiv($m, 1440); $mm = $m % 1440;
        $inCheck = $check && $day === 1;
        if ($inCheck) { $sp = '0'; $io += 50; }
        elseif ($mm === 360 || $mm === 1080) { $sp = '0'; $io += 10; }
        elseif ($mm === 390 || $mm === 1110 || ($check && $day === 2 && $mm === 30)) $sp = '1';
        if ($varIni) file_put_contents("$R/var/local/emhttp/var.ini", "timeZone=\"UTC\"\nmdResyncPos=\"" . ($inCheck ? 1000 + $mm : 0) . "\"\nmdResync=\"" . ($inCheck ? 1 : 0) . "\"\n");
        hdisks($R, ['disk1' => ['sdb', 'WDC_1', $io, $sp]]);
        FluxHistory::tick($t0 + 60 * $m);
    }
    return [$R, FluxHistory::summary($t0 + 3 * 86400)];
}

$t0 = 1796000000 - 1796000000 % 86400;

// ---------------------------------------------------------------- T5: a parity check is left out of the spin-up rate
[$R, $s] = threeDays('t5-log', true, false);
$d1 = $s['disks'][0];
check('[T5] a check in parity-checks.log: 4 spin-ups in the 2 days outside it, 2 a day (2026.12.11c: 5 in 3 days, the check\'s start counted)',
    $d1['spinups'] === 4 && abs($d1['spinups_per_day'] - 2.0) < 0.01, json_encode([$d1['spinups'], $d1['spinups_per_day']]));
check('[T5] the check\'s day is out of the observed time', abs((float)FluxHistory::gaps('disk1', $t0 + 3 * 86400)['window_days'] - 2.0) < 0.01, (string)FluxHistory::gaps('disk1', $t0 + 3 * 86400)['window_days']);
$h = FluxHistoryView::html($s, true, true);
check('[T5] the page says the check was left out and why', str_contains($h, 'fc-hist-resync') && str_contains($h, 'Parity check or rebuild left out: 24 h') && str_contains($h, 'not counted'), substr(strip_tags($h), 0, 200));
$ex = FluxHistory::export('disk1', $t0 + 3 * 86400);
check('[T5] the export hands the check to model.py as a stretch to leave out, without its minutes of I/O',
    in_array([$t0 + 86400, $t0 + 2 * 86400], $ex['holes'] ?? [], true) && !array_filter($ex['accesses'], fn($t) => $t >= $t0 + 86400 && $t < $t0 + 2 * 86400), json_encode($ex['holes'] ?? null));
[$R, $s] = threeDays('t5-var', true, true);
$d1 = $s['disks'][0];
check('[T5] a check seen live in var.ini (no log line): the same 4 spin-ups, 2 a day', $d1['spinups'] === 4 && abs($d1['spinups_per_day'] - 2.0) < 0.01, json_encode([$d1['spinups'], $d1['spinups_per_day']]));
check('[T5] its stretch is kept in resync.tsv', is_file("$R/run/history/resync.tsv") && trim((string)file_get_contents("$R/run/history/resync.tsv")) === ($t0 + 86400) . "\t" . ($t0 + 2 * 86400));
[$R, $s] = threeDays('t5-none', false, false);
$d1 = $s['disks'][0];
check('[T5] control: no check: 6 spin-ups in 3 days, 2 a day, and no note', $d1['spinups'] === 6 && abs($d1['spinups_per_day'] - 2.0) < 0.01 && !str_contains(FluxHistoryView::html($s, true, true), 'fc-hist-resync') && ($s['resync_s'] ?? 0) === 0,
    json_encode([$d1['spinups'], $d1['spinups_per_day']]));
check('[T5] a paused check (Parity Check Tuning\'s elapsed time in field 8) spans start to end, not the running time',
    (function () use ($t0) { $R = hroot('t5-pause'); file_put_contents("$R/boot/config/parity-checks.log", "2026 Dec  9 14:27:05|162045|148.1 MB/s|0|0|check P|24000|223010\n");
        if (!method_exists('FluxHistory', 'parityLog')) return false;
        $r = FluxHistory::parityLog('Europe/Helsinki'); return $r === [[1796819225 - 223010, 1796819225]]; })());   // 14:27:05 EET = 12:27:05 UTC

// ---------------------------------------------------------------- M10: one sample a minute
$R = hroot('m10');
foreach ([0, 20, 59] as $sec) { hdisks($R, ['disk1' => ['sdb', 'WDC_1', 100 + $sec, '0']]); FluxHistory::tick($t0 + $sec); }
$st = json_decode((string)file_get_contents("$R/run/history/state.json"), true);
check('[M10] a sampler started again in the same minute adds no sample', (int)$st['samples'] === 1, (string)$st['samples']);
FluxHistory::tick($t0 + 60);
$st = json_decode((string)file_get_contents("$R/run/history/state.json"), true);
check('[M10] control: the next minute adds one', (int)$st['samples'] === 2, (string)$st['samples']);

// ---------------------------------------------------------------- T7: waker text: no "every unknown min", no file names, repeats grouped
$facts = ['schema_version' => 1, 'unraid' => ['plugins' => []], 'disks' => [], 'unspin' => ['present' => true, 'counts' => [], 'recent' => []]];
foreach ([['disk4', 6], ['disk5', 4], ['disk1', 1]] as [$dk, $k]) {
    for ($i = 0; $i < $k; $i++) $facts['unspin']['recent'][] = ['epoch' => $t0 + $i, 'disk' => $dk, 'label' => 'container qbittorrent', 'name' => 'qbittorrent', 'access' => 'read',
        'path' => "/mnt/$dk/Media/Example Folder $i/example file $i.mkv"];   // an older collector's record (2026.12.11c kept the path)
}
$f = fired($facts, 'waker-torrent');
$txt = json_encode($f);
check('[T7] no "every unknown min" for a record without a period', $f && !str_contains($txt, 'unknown min'), substr($txt, 0, 300));
check('[T7] no user folder or file name reaches a finding, the share does', $f && !str_contains($txt, 'Example Folder') && !str_contains($txt, 'example file') && str_contains($txt, 'share Media'), substr($txt, 0, 300));
$ev = implode(' / ', $f[0]['evidence'] ?? []);
check('[T7] the other records name their disk, equal ones once with a count', str_contains($ev, 'qbittorrent (on disk4), 5 times') && str_contains($ev, 'qbittorrent (on disk5), 4 times') && str_contains($ev, 'qbittorrent (on disk1)') && !str_contains($ev, 'qbittorrent; qbittorrent'), $ev);
check('[T7] "the same applies to N more" counts the records, not the groups', str_contains($ev, 'the same applies to 10 more'), $ev);
$facts['unspin']['recent'] = [['epoch' => $t0, 'disk' => 'disk4', 'label' => 'container qbittorrent', 'name' => 'qbittorrent', 'access' => 'read', 'share' => 'Media']];
check('[T7] control: a record from the new collector (share only) reads the same way', str_contains(json_encode(fired($facts, 'waker-torrent')), 'on disk4, share Media'));

// ---------------------------------------------------------------- T8: an empty pool is judged as a whole
$fa = $hostA;
foreach ($fa['disks'] as &$k) if (in_array($k['name'] ?? '', ['ssd', 'ssd2'], true)) $k['spundown'] = 1;
unset($k);
$e1 = fired($fa, 'empty-pool'); $e2 = fired($fa, 'empty-pool-standby');
check('[T8] a nearly empty pool whose 2 SSDs are in standby: no "saves 1-3 W", a note that says so', !$e1 && count($e2) === 1 && str_contains(implode(' ', $e2[0]['evidence']), '2 drives in it, all in standby'), json_encode([count($e1), $e2[0]['title'] ?? null]));
$e1 = fired($hostA, 'empty-pool');
check('[T8] control: the same pool awake gets the saving, with both members named', count($e1) === 1 && str_contains(implode(' ', $e1[0]['evidence']), 'ssd (sdk), ssd2 (sdl)'), json_encode($e1[0]['evidence'] ?? null));
check('[T8] a pool member without its own fsSize (ssd2) is never a pool of its own', !array_filter(fired($hostA, 'empty-pool'), fn($x) => str_contains($x['title'], 'ssd2')));

check('[T8] two pools "cache" and "cache2": the member "cache22" counts in "cache2" only', (function () {
    $f = ['schema_version' => 1, 'disks' => [
        ['name' => 'cache', 'device' => 'sdc', 'type' => 'Cache', 'fsSize' => 976761560, 'fsUsed' => 5776, 'spundown' => '1'],
        ['name' => 'cache2', 'device' => 'sdd', 'type' => 'Cache', 'fsSize' => 976761560, 'fsUsed' => 5776, 'spundown' => '0'],
        ['name' => 'cache22', 'device' => 'sde', 'type' => 'Cache', 'spundown' => '0']]];
    $p = array_column(eng($f)->derived()['pools'] ?? [], null, 'name');
    return ($p['cache']['n'] ?? 0) === 1 && ($p['cache']['awake'] ?? 1) === 0 && ($p['cache2']['n'] ?? 0) === 2; })());

// ---------------------------------------------------------------- T13 + M9: the slot table
$rows = fn(string $f) => array_column(eng(json_decode((string)file_get_contents(__DIR__ . "/truth/$f"), true))->derived()['slotmap'], null, 'slot');
$a = $rows('slots-bus-only.json');
check('[T13] firmware that writes the card\'s bus with a device that is not there ("07:1b.3"): the card is placed in its slot',
    str_contains((string)($a['PCIEX16_2']['device'] ?? ''), '07:00.0') && str_contains((string)($a['PCIEX16_3']['device'] ?? ''), '08:00.0') && str_contains((string)($a['PCIEX16_4']['device'] ?? ''), '04:00.0'),
    json_encode(array_map(fn($r) => $r['device'], $a)));
$unnamed = array_filter(eng(json_decode((string)file_get_contents(__DIR__ . '/truth/slots-bus-only.json'), true))->derived()['slotmap'], fn($r) => $r['slot'] === null);
check('[T13] no device is both in a named slot and "not named by the firmware"', !array_filter($unnamed, fn($r) => preg_match('/\((0[478]):00\.0\)/', (string)$r['device'])), json_encode(array_values(array_map(fn($r) => $r['device'], $unnamed))));
check('[T13] control: devices on bus 00-root ports without a slot record stay unnamed', (bool)array_filter($unnamed, fn($r) => str_contains((string)$r['device'], '06:00.0')));
$k = $rows('slots-switch-card.json');
check('[M9] a card with a PCIe switch: its 4 SATA controllers are all in its slot', substr_count((string)($k['Slot2']['device'] ?? ''), 'ASM1164') === 4, (string)($k['Slot2']['device'] ?? ''));
check('[M9] none of them is listed again as not named by the firmware', !array_filter($k, fn($r) => $r['slot'] === null && str_contains((string)$r['device'], 'ASM1164')));
$sf = json_decode((string)file_get_contents(__DIR__ . '/truth/slots-bus-only.json'), true);
$html = FluxPage::hardwareHtml($sf, eng($sf)->stack());
check('[T13] the kernel\'s slot "0" with nothing on its bus reads "kernel slot 0" and "empty", not "not stated"', (bool)preg_match('#kernel slot 0</td>.*?<td>empty</td>#s', $html), substr(strip_tags($html), 0, 0));

// ---------------------------------------------------------------- T13: the drive models were read
$fa = $hostA;
foreach ($fa['block'] as &$b) $b['model'] = 'EXAMPLE HDD 4TB';   // read from the drive, not in FluxEcon::DRIVES
unset($b);
$line = json_encode(eng($fa)->stack());
check('[T13] models read but not in the datasheet table are not called "not read"', !str_contains($line, 'the models were not read') && str_contains($line, 'were read but are not in the datasheet table'), '');
foreach ($fa['block'] as &$b) $b['model'] = '';
unset($b);
$line = json_encode(eng($fa)->stack());
check('[T13] control: with no model read it says so', str_contains($line, 'the models were not read'));

// ---------------------------------------------------------------- T13: the whole drive model in the history (the sysfs one is cut at 16)
$R = hroot('t13-model');
foreach (['sdx' => ['ST20000NM007D-3D', '8:64', 'ST20000NM007D-3DJ103'], 'sdy' => ['TOSHIBA HDWD120', '8:80', 'WDC_WD40EFPX-68C6CN0']] as $dev => [$m, $mm, $u]) {
    @mkdir("$R/sys/block/$dev/device", 0755, true); @mkdir("$R/run/udev/data", 0755, true);
    file_put_contents("$R/sys/block/$dev/device/model", "$m\n"); file_put_contents("$R/sys/block/$dev/dev", "$mm\n");
    file_put_contents("$R/run/udev/data/b$mm", "E:ID_ATA=1\nE:ID_MODEL=$u\n");
}
check('[T13] the history takes the whole model from udev ("ST20000NM007D-3DJ103", sysfs: "ST20000NM007D-3D")', method_exists('FluxHistory', 'model') && FluxHistory::model('sdx') === 'ST20000NM007D-3DJ103');
check('[T13] control: a udev model that does not extend the sysfs one is not taken', method_exists('FluxHistory', 'model') && FluxHistory::model('sdy') === 'TOSHIBA HDWD120');
hdisks($R, ['disk1' => ['sdx', 'ST_1', 100, '0']]);
file_put_contents("$R/sys/block/sdx/device/model", "ST20000NM007D-3D\n");   // hdisks wrote its own model
FluxHistory::tick($t0);
$st = json_decode((string)file_get_contents("$R/run/history/state.json"), true);
check('[T13] the sampler keeps the whole model', ($st['disks']['disk1']['model'] ?? '') === 'ST20000NM007D-3DJ103', (string)($st['disks']['disk1']['model'] ?? ''));

// ---------------------------------------------------------------- T13: one wording for the electricity price source
$hv = (string)file_get_contents("$root/include/HistoryView.php"); $en = (string)file_get_contents("$root/include/Engine.php");
check('[T13] the history and the assumptions name the price source from one constant', defined('FluxEcon::KWH_SOURCE') && !preg_match('/Eurostat 20\d\d-/', $hv . $en) && str_contains($line, constant('FluxEcon::KWH_SOURCE')), '');

// ---------------------------------------------------------------- M11: an empty list is said
$ev = eng($hostA)->fill('containers: {containers}; VMs: {vms}');   // the evidence line of irq-workload (10-platform.json)
check('[M11] "VMs: none", not "VMs: " with nothing after it', ($hostA['vms'] ?? null) === [] && str_ends_with($ev, 'VMs: none'), $ev);
check('[M11] control: running VMs are listed', (function () use ($hostA) { $f = $hostA; $f['vms'] = ['win11']; return str_contains(json_encode(eng($f)->findings()), 'VMs: win11'); })());

// ---------------------------------------------------------------- M12: a disk in standby is not priced "if it could spin down"
$fa = $hostA;
foreach ($fa['disks'] as &$k) if (($k['name'] ?? '') === 'disk1') $k['spundown'] = 1;
unset($k);
$pd = array_column(eng($fa)->stack()['economics']['per_disk']['rows'], null, 'disk');
check('[M12] disk1 in standby: verdict standby, no saving priced', ($pd['disk1']['verdict'] ?? '') === 'standby' && !isset($pd['disk1']['eur_year']), json_encode($pd['disk1'] ?? null));
check('[M12] control: disk4 awake and quiet still gets its saving', ($pd['disk4']['verdict'] ?? '') === 'quiet' && isset($pd['disk4']['eur_year']));
$lay = FluxLayoutE::render($fa, eng($fa)->stack());
check('[M12] the table says "spins down already" for it', str_contains($lay, 'spins down already'), '');

// ---------------------------------------------------------------- M13: ports with a link and no drive, as a neutral note
$fa = $hostA;
$fa['sata_nodrive'] = [['port' => 11, 'link' => '6.0 Gbps', 'detached' => true, 'model' => 'ST3000VN006-3CW10G'], ['port' => 33, 'link' => '6.0 Gbps', 'detached' => false, 'model' => '']];
$f = fired($fa, 'sata-link-no-drive');
$txt = json_encode($f);
check('[M13] the ports are named, the detached drive with its model', count($f) === 1 && str_contains($txt, 'ata11 (6.0 Gbps), ata33 (6.0 Gbps)') && str_contains($txt, 'ata11 (ST3000VN006-3CW10G)'), substr($txt, 0, 300));
check('[M13] a neutral note: no watts, "if you removed the drive, nothing to do"', ($f[0]['effect']['kind'] ?? '') === 'info' && empty($f[0]['effect']['watts']) && str_contains($txt, 'If you removed the drive, nothing to do'), json_encode($f[0]['effect'] ?? null));
$stA = eng($fa)->stack();
$layA = FluxLayoutE::render($fa, $stA);
check('[M13] the page note itself names the ports and the detached drive (info notes show no evidence lines)', str_contains($layA, 'ata11 (6.0 Gbps), ata33 (6.0 Gbps)') && str_contains($layA, 'detached: ata11 (ST3000VN006-3CW10G)'), '');
check('[M13] the note does not speak of power drawn', !preg_match('/draw(s)? power/i', (string)($f[0]['effect']['text'] ?? '')), (string)($f[0]['effect']['text'] ?? ''));
check('[M13] control: no such port, no note', !fired($hostA, 'sata-link-no-drive'));

echo ($fails ? 'FAILED' : 'OK') . ": truth audit items, $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
