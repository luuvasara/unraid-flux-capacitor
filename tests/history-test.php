<?php
/* history-test.php - the background history (include/History.php) over 15 days on a fake clock, one sample a minute,
 * against a fixture root: three array hard disks (one woken 4 times a day, one busy 2 h a day plus a stray access every
 * 40 min, one never touched), one SSD pool (not tracked), interrupts, MSR residency counters, a 1 h hole in the
 * sampling, and a reboot on day 7 (snapshot, RAM gone, restore, counters restart).
 * Checks: 14 days kept and older data pruned; accesses, spin-ups and coverage as planted; the export is model.py's
 * load_gaps() input and gives the same energy and wakes in model.py as the page's gaps do in PHP; the reboot counts no
 * false access; the snapshot size (flash bytes per day); every file written lies in the RAM dir or the snapshot file, and
 * the snapshot path refuses /mnt (controls: the same check flags a planted write, /boot is accepted). */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/History.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }

$T = sys_get_temp_dir() . '/fc-hist-' . getmypid();
$R = "$T/root";
foreach (['proc', 'var/local/emhttp', 'dev/cpu/0', 'boot/config/plugins/unraid-flux-capacitor', 'run'] as $d) mkdir("$R/$d", 0755, true);
$disks = ['disk1' => ['sdb', 'WDC WD40EFPX-68C', 7814037168], 'disk2' => ['sdc', 'ST24000NT002-3N1', 46875541504], 'disk3' => ['sdd', 'SOME 8TB DRIVE', 15628053168]];
foreach ($disks as $name => [$dev, $model, $sec]) {
    mkdir("$R/sys/block/$dev/queue", 0755, true); mkdir("$R/sys/block/$dev/device", 0755, true);
    file_put_contents("$R/sys/block/$dev/queue/rotational", "1\n");
    file_put_contents("$R/sys/block/$dev/device/model", "$model\n");
    file_put_contents("$R/sys/block/$dev/size", "$sec\n");
}
mkdir("$R/sys/block/nvme0n1/queue", 0755, true); file_put_contents("$R/sys/block/nvme0n1/queue/rotational", "0\n");
file_put_contents("$R/proc/cpuinfo", "vendor_id\t: GenuineIntel\n");
putenv("FLUX_TEST_ROOT=$R"); putenv("FLUX_RUN_DIR=$R/run"); putenv("FLUX_SNAPSHOT=$R/boot/config/plugins/unraid-flux-capacitor/history.json.gz");
putenv("FLUX_CFG=$R/boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg");

$io = ['sdb' => 1000, 'sdc' => 5000, 'sdd' => 77, 'nvme0n1' => 0];
$spun = ['disk1' => 0, 'disk2' => 0, 'disk3' => 1];
$last1 = 0;
$irq = 0; $msr = ['tsc' => 0, 'PC2' => 0, 'PC3' => 0, 'PC6' => 0, 'PC7' => 0, 'PC8' => 0, 'PC9' => 0, 'PC10' => 0];
$regs = ['tsc' => 0x10, 'PC2' => 0x60D, 'PC3' => 0x3F8, 'PC6' => 0x3F9, 'PC7' => 0x3FA, 'PC8' => 0x630, 'PC9' => 0x631, 'PC10' => 0x632];
function writeFixtures(): void
{
    global $R, $io, $spun, $disks, $irq, $msr, $regs;
    $ds = '';
    foreach ($io as $dev => $v) $ds .= sprintf("   8       0 %s %d 0 0 0 %d 0 0 0 0 0 0\n", $dev, intdiv($v, 2), $v - intdiv($v, 2));
    file_put_contents("$R/proc/diskstats", $ds);
    $ini = '';
    foreach ($disks as $name => [$dev]) $ini .= "[\"$name\"]\nname=\"$name\"\ndevice=\"$dev\"\ntype=\"Data\"\nrotational=\"1\"\nspundown=\"{$spun[$name]}\"\n";
    $ini .= "[cache]\nname=\"cache\"\ndevice=\"nvme0n1\"\ntype=\"Cache\"\nrotational=\"0\"\nspundown=\"0\"\n[flash]\nname=\"flash\"\ndevice=\"sda\"\ntype=\"Flash\"\n";
    file_put_contents("$R/var/local/emhttp/disks.ini", $ini);
    file_put_contents("$R/proc/stat", "cpu 1 2 3\nintr $irq 0 0\n");
    $b = str_repeat("\0", 0x640);
    foreach ($regs as $k => $off) $b = substr_replace($b, pack('P', $msr[$k]), $off, 8);
    file_put_contents("$R/dev/cpu/0/msr", $b);
}

$t0 = 1796000000 - 1796000000 % 86400;   // a midnight
$start = microtime(true);
$plan1 = 0;
for ($t = $t0; $t < $t0 + 15 * 86400; $t += 60) {
    $day = intdiv($t - $t0, 86400);
    $sod = ($t - $t0) % 86400;
    if ($day === 3 && $sod >= 36000 && $sod < 39600) continue;   // a 1 h hole: no sample (the sampler was not running)
    // disk1: one access every 6 h; it spins down 15 min after the access and up at the next one
    if ($sod % 21600 === 0) { $io['sdb'] += 3; if ($spun['disk1'] === 1) $spun['disk1'] = 0; $last1 = $t; $plan1++; }
    elseif ($spun['disk1'] === 0 && $t - $last1 >= 900) $spun['disk1'] = 1;
    // disk2: busy 20:00-22:00 every minute, else a stray access every 40 min
    if ($sod >= 72000 && $sod < 79200) $io['sdc'] += 50; elseif ($sod % 2400 === 0) $io['sdc'] += 1;
    $io['nvme0n1'] += 9;   // the SSD pool is busy all the time: not tracked
    $irq += 500 * 60;
    $msr['tsc'] += 60000000000; $msr['PC2'] += 6000000000; $msr['PC10'] += 18000000000;
    if ($day === 7 && $sod === 0) {   // a reboot: snapshot at the array stop, RAM gone, counters restart
        FluxHistory::snapshot($t - 60);
        exec('rm -rf ' . escapeshellarg("$R/run/history"));
        check('restore after a reboot: the snapshot is read back', FluxHistory::restore());
        $io = array_map(fn($v) => 10, $io); $irq = 1000; foreach ($msr as $k => $v) $msr[$k] = 1000;
        $tRestart = $t;
    }
    writeFixtures();
    FluxHistory::tick($t);
}
$now = $t - 60;
$secs = microtime(true) - $start;
check(sprintf('15 days of samples in %.1f s', $secs), true);
$s = FluxHistory::summary($now);
check('the window is 14 days', abs($s['days'] - 14.0) < 0.01, (string)$s['days']);
check('coverage counts the 1 h hole only when it is inside the window', $s['coverage_pct'] > 99.0 && $s['coverage_pct'] <= 100.0, (string)$s['coverage_pct']);
$by = []; foreach ($s['disks'] as $d) $by[$d['name']] = $d;
check('three hard disks tracked, the SSD pool and the flash not', array_keys($by) == ['disk1', 'disk2', 'disk3'], implode(',', array_keys($by)));
check('disk1: 4 minutes with I/O a day (56 in 14 days)', abs($by['disk1']['minutes_with_io'] - 56) <= 1, (string)$by['disk1']['minutes_with_io']);
check('disk1: about 4 spin-ups a day seen in disks.ini', abs($by['disk1']['spinups_per_day'] - 4.0) < 0.2, (string)$by['disk1']['spinups_per_day']);
check('disk3: never touched, no access, no spin-up', $by['disk3']['minutes_with_io'] === 0 && $by['disk3']['spinups'] === 0);
$d15 = $by['disk1']['delays'][0];
// 4 accesses a day; the one at the reboot is not seen (counters restart) and the 6 h gap across the 1 h hole is unknown
// (no sample: neither idle nor a wake), so 53 wakes over the observed time: 14 days minus the 61 min without a sample
$obs = (14 * 86400 - 3660) / 86400;
check('disk1 at a 15 min delay: 53 wakes over the observed 13.96 days (about 3.8 a day)', abs($d15['wakes_per_day'] - 53 / $obs) < 0.01, (string)$d15['wakes_per_day']);
$d2 = $by['disk2']['delays'][0];
check('disk2 at 15 min: the stray accesses wake it (about 33 a day)', $d2['wakes_per_day'] > 30 && $d2['wakes_per_day'] < 36, (string)$d2['wakes_per_day']);
check('disk2 at 60 min: no wake (every gap is 40 min or less)', $by['disk2']['delays'][2]['wakes_per_day'] < 0.2, (string)$by['disk2']['delays'][2]['wakes_per_day']);
check('a known model gets its drives.tsv profile, an unknown one the generic', !$by['disk1']['profile']['generic'] && $by['disk1']['profile']['key'] === 'wdredplus4' && $by['disk3']['profile']['generic']);
check('interrupts: median 500 per second', abs((float)$s['irq_median'] - 500.0) < 0.5, (string)$s['irq_median']);
// the fixture is a file, so registers 0x3F8-0x3FA and 0x630-0x632 overlap there (the real msr device reads each register
// on its own): only PC2 and PC10 (written last) are checked
check('residency: PC2 10 %, PC10 30 %', abs($s['residency']['PC2'] - 10.0) < 0.1 && abs($s['residency']['PC10'] - 30.0) < 0.1, json_encode($s['residency']));
// nothing older than 14 days is kept
$old = 0;
foreach (glob("$R/run/history/runs-*.tsv") as $f) foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) { [$a, $m] = explode("\t", $l); if ((int)$a + 60 * ((int)$m - 1) < $now - 14 * 86400 - 3600) $old++; }
check('runs older than 14 days are pruned', $old === 0, (string)$old);
// the reboot: counters went down, no access may be counted for it
$ex = FluxHistory::export('disk3', $now);
check('the reboot counted no false access (disk3 stays at 0)', $ex !== null && $ex['accesses'] === []);
// the export is model.py's input, and model.py agrees with the PHP gaps
$ex = FluxHistory::export('disk2', $now);
check('export: model.py load_gaps() form', isset($ex['window_start'], $ex['window_end'], $ex['accesses']) && is_int($ex['accesses'][0] ?? null));
file_put_contents("$T/disk2.json", json_encode($ex));
$py = shell_exec(sprintf('cd %s && python3 -I -c %s %s 2>&1', escapeshellarg(__DIR__ . '/wear'), escapeshellarg(
    'import json,sys; sys.path.insert(0, "."); import model; g=model.load_gaps(sys.argv[1]); d=model.load_drives("drives.tsv")["ironwolfpro24"]; '
    . 'e=model.energy_and_wakes(g,15.0,d["p_idle_w"],d["p_standby_w"],d["spinup_extra_j"]); print(json.dumps(e))'), escapeshellarg("$T/disk2.json")));
$pyE = json_decode((string)$py, true);
$g = FluxHistory::gaps('disk2', $now);
$d = FluxWear::drive('ironwolfpro24');
$phE = FluxWear::energyAndWakes($g, 15.0, $d['p_idle_w'], $d['p_standby_w'], $d['spinup_extra_j']);
check('model.py on the export = the page on its gaps (wakes/day, kWh/yr)', is_array($pyE) && abs($pyE['wakes_per_day'] - $phE['wakes_per_day']) < 1e-9 && abs($pyE['kwh_saved_per_year'] - $phE['kwh_saved_per_year']) < 1e-6, trim((string)$py) . ' vs ' . json_encode($phE));
// flash: one snapshot a day, its size
$b = FluxHistory::snapshot($now);
check(sprintf('snapshot of 14 days, 3 disks: %d bytes (written once a day and at array stop)', (int)$b), $b !== null && $b < 65536, (string)$b);
// writes: only the RAM dir and the snapshot file
$bad = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($R, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = substr($f->getPathname(), strlen($R));
    if ($f->getMTime() >= (int)$start && !preg_match('~^/run/history/|^/boot/config/plugins/unraid-flux-capacitor/history\.json\.gz$|^/(proc|sys|var/local/emhttp|dev/cpu/0)/~', $p)) $bad[] = $p;
}
check('every file written is in the RAM dir or the snapshot file', !$bad, implode(', ', array_slice($bad, 0, 5)));
touch("$R/mnt-probe");
$bad2 = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($R, FilesystemIterator::SKIP_DOTS)) as $f) {
    $p = substr($f->getPathname(), strlen($R));
    if ($f->getMTime() >= (int)$start && !preg_match('~^/run/history/|^/boot/config/plugins/unraid-flux-capacitor/history\.json\.gz$|^/(proc|sys|var/local/emhttp|dev/cpu/0)/~', $p)) $bad2[] = $p;
}
check('control: a planted write elsewhere is flagged', in_array('/mnt-probe', $bad2, true));
foreach (['/mnt/disk1/history.json.gz', '/mnt/cache/flux/h.gz', '/mnt/user/appdata/x.gz', '//mnt//disk2/x', '/boot/../mnt/disk1/x'] as $p) {
    $ok = false; try { FluxHistory::persistPath($p); } catch (RuntimeException $e) { $ok = true; }
    check("the snapshot path refuses $p", $ok);
}
check('control: the flash path is accepted', FluxHistory::persistPath('/boot/config/plugins/unraid-flux-capacitor/history.json.gz') !== '');
// the 30 s check's disk economics take the measured gaps (Page.php feeds facts.disk_access from the history)
require_once "$root/include/Engine.php";
$f = array_replace_recursive(json_decode((string)file_get_contents(__DIR__ . '/hosts/run/example-a.facts.json'), true),
    array_diff_key(json_decode((string)file_get_contents(__DIR__ . '/hosts/run/example-a.overlay.json'), true), ['_note' => 1]));
$rules = FluxEngine::loadRules("$root/rules");
$before = array_column((new FluxEngine($f, $rules))->stack()['economics']['per_disk']['rows'], null, 'disk');
$f['disk_access'] = FluxHistory::diskAccess($now);
// the history fixture has disk1 on sdb, example-a has it on sdd: a measurement from another device is not this drive's
$mis = array_column((new FluxEngine($f, $rules))->stack()['economics']['per_disk']['rows'], null, 'disk');
check('control: history of disk1 taken on sdb is not used for the disk1 on sdd', abs((float)($mis['disk1']['spinups_per_day'] ?? -1) - (float)($before['disk1']['spinups_per_day'] ?? -1)) < 1e-9, (string)($mis['disk1']['spinups_per_day'] ?? ''));
foreach ($f['disks'] as $i => $k) if (isset($f['disk_access'][$k['name'] ?? ''])) $f['disks'][$i]['device'] = $f['disk_access'][$k['name']]['dev'];
$after = array_column((new FluxEngine($f, $rules))->stack()['economics']['per_disk']['rows'], null, 'disk');
check(sprintf('engine: disk1 from the history - about 3.8 spin-ups a day over the observed 13.96 days (%.2f; one window alone: %s)', (float)($after['disk1']['spinups_per_day'] ?? -1), (string)($before['disk1']['verdict'] ?? '?')),
    abs((float)($after['disk1']['spinups_per_day'] ?? -1) - 53 / $obs) < 0.05 && ($before['disk1']['verdict'] ?? '') !== ($after['disk1']['verdict'] ?? ''));
// the page block: coverage, the wake-rate verdicts, the delay tables, escaping
require_once "$root/include/Page.php";
$h = FluxHistoryView::html($s, true, true);
check('page: "based on 14 days of data" with the coverage', str_contains($h, 'Based on 14 days of data') && str_contains($h, '% of the minutes sampled'));
check('page: disk1 (4 wakes a day, WD Red Plus 4TB) - spin-down pays', (bool)preg_match('~<td>disk1</td>.*?fc-hv-good~s', $h));
check('page: disk2 (about 33 wakes a day, IronWolf Pro 24TB) - find the waker', (bool)preg_match('~<td>disk2</td>.*?fc-hv-bad~s', $h));
check('page: disk3 (never touched) - spin-down pays, no wear', (bool)preg_match('~<td>disk3</td>.*?fc-hv-good">[^<]*</span> no wake~s', $h));
check('page: one delay table per disk, five delays each', substr_count($h, 'what each spin-down delay would mean') === 3 && substr_count($h, '<td>240 min</td>') === 3);
check('page: a download of the access times per disk', substr_count($h, 'include/export.php?export=') === 3);
check('under a day the span reads in hours, under an hour in minutes', str_contains(FluxHistoryView::html(['days' => 0.25] + $s, true, true), 'Based on 6.0 hours of data') && str_contains(FluxHistoryView::html(['days' => 4 / 1440] + $s, true, true), 'Based on 4 minutes of data'));
check('control: under a day there is no verdict yet', str_contains(FluxHistoryView::html(['days' => 0.5] + $s, true, true), 'Too early'));
check('off: the block says so and offers to switch it on', str_contains(FluxHistoryView::html(null, false, false), 'Background history is off') && str_contains(FluxHistoryView::html(null, false, false), 'data-on="1"'));
$x = $s; $x['disks'][0]['name'] = '<img src=x>';
check('a disk name with markup is escaped', !str_contains(FluxHistoryView::html($x, true, true), '<img src=x>'));
// money settings: defaults, the user's prices and currency, validation
check('defaults: EU average electricity, example 45.5 per TB, EUR', FluxEcon::kwhPrice() == 0.2896 && FluxWear::perTb() == 45.5 && FluxEcon::cur() === 'EUR'
    && str_contains($h, FluxEcon::KWH_SOURCE . '; set your own below') && str_contains(FluxEcon::KWH_SOURCE, 'Eurostat 2025-S2') && str_contains($h, 'example price'));
$net0 = $s['disks'][0]['delays'][0]['net']['c_none'];
file_put_contents(getenv('FLUX_CFG'), "PRICE_KWH=\"0.5792\"\nPRICE_PER_TB=\"20\"\nCURRENCY=\"CHF\"\n");
$s2 = FluxHistory::summary($now);
$h2 = FluxHistoryView::html($s2, true, true);
check('settings: twice the electricity price doubles the no-wear net', abs($s2['disks'][0]['delays'][0]['net']['c_none'] - 2 * $net0) < 1e-6 * max(1, abs($net0)), $s2['disks'][0]['delays'][0]['net']['c_none'] . ' vs ' . $net0);
check('settings: drives priced at capacity x 20', abs($s2['disks'][0]['profile']['price_eur'] - 80.0) < 1e-9 && abs($s2['disks'][1]['profile']['price_eur'] - 480.0) < 0.5);
check('settings: the currency label is shown, the defaults are not claimed', str_contains($h2, ' CHF') && !str_contains($h2, ' EUR') && str_contains($h2, 'your setting') && !str_contains($h2, 'Eurostat 2025-S2; set'));
$eco = (new FluxEngine($f, $rules))->stack()['economics'];
check('settings: the 30 s check uses them too (assumptions name CHF/kWh, your setting)', str_contains($eco['assumptions'], '0.5792 CHF/kWh (your setting)'), $eco['assumptions']);
$pg = FluxPage::stackHtml($root, $T . '/nodir');
check('page: the prices form shows the saved values with Ex. and a reason per field', str_contains($pg, 'id="fc-price-kwh"') && str_contains($pg, 'value="0.5792"') && str_contains($pg, 'value="CHF"') && substr_count($pg, '-h" class="fc-muted">Ex. ') === 3);
foreach ([['kwh', '0,29'], ['kwh', '-1'], ['kwh', '9'], ['per_tb', 'abc'], ['currency', '<b>'], ['currency', '%s']] as [$f, $x]) {
    check("input refused: $f \"$x\"", FluxHistory::moneyError($f, $x) !== null);
}
check('control: valid inputs and empty pass', FluxHistory::moneyError('kwh', '0.2896') === null && FluxHistory::moneyError('per_tb', '45.5') === null
    && FluxHistory::moneyError('currency', 'CHF') === null && FluxHistory::moneyError('currency', '€') === null && FluxHistory::moneyError('kwh', '') === null);
file_put_contents(getenv('FLUX_CFG'), "PRICE_KWH=\"bad\"\n");
FluxHistory::applyMoney();
check('control: an invalid stored value falls back to the default', FluxEcon::kwhPrice() == 0.2896);
// cfg: the switch keeps the other keys
file_put_contents(getenv('FLUX_CFG'), "PSU_MODEL=\"X\"\nPSU_CURVE=\"\"\n");
FluxHistory::cfgSet('SAMPLER', 'off');
check('switched off: SAMPLER="off", the PSU keys kept', !FluxHistory::enabled() && FluxHistory::cfg('PSU_MODEL') === 'X');
FluxHistory::cfgSet('SAMPLER', 'on');
check('control: default and "on" are enabled', FluxHistory::enabled());
// the CLI loop ends after --duration (both spellings; 2026.12.05f first ignored the option and ran on)
foreach (['--duration 2 --interval 10', '--duration=2 --interval=10'] as $args) {
    $t1 = microtime(true);
    exec('timeout 40 php ' . escapeshellarg("$root/scripts/flux-sampler") . " run $args 2>&1", $out, $rc);
    $el = microtime(true) - $t1;
    check(sprintf('flux-sampler run %s ends by itself (%.1f s, rc %d)', $args, $el, $rc), $rc === 0 && $el < 15, implode(' ', $out));
}
check('control: the loop left no pid file behind', !is_file(getenv('FLUX_RUN_DIR') . '/sampler.pid'));
exec('rm -rf ' . escapeshellarg($T));
printf("%s: history, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
