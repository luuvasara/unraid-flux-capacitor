<?php
/* disktalkers-test.php - who wakes each disk, read from the separate Disk Talkers plugin's state file (include/DiskTalkers.php)
 * and shown in the background history block (HistoryView.php). Fixtures in tests/disktalkers/ were captured from a real
 * Disk Talkers 2026.11.22a install on the Unraid 7.4.0 test VM (README there): its state file while collecting
 * (fresh.json), before python3 was present (blocked.json), and DriveMap's records of the same VM (drivemap.json).
 * Cases: installed + fresh, installed + stale (the fresh file read 10 minutes later), not installed, installed without a
 * file, unreadable, blocked, malformed (the fresh file cut short), unknown shapes (one field changed each), too large.
 * Mapping: through DriveMap's records, never by position (controls: shuffled and swapped entries).
 * The note for a missing Disk Talkers: once per page, only when a hard disk wakes, gone once data is there. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }

$F = __DIR__ . '/disktalkers';
$fresh = "$F/fresh.json";
$fj = json_decode((string)file_get_contents($fresh), true);
$gen = strtotime($fj['generated_at']);
$T = sys_get_temp_dir() . '/fc-dt-' . getmypid(); mkdir($T, 0700);
$put = function (string $name, $data) use ($T): string { $f = "$T/$name"; file_put_contents($f, is_string($data) ? $data : json_encode($data)); return $f; };

// a history summary like FluxHistory::summary(): disks as $names, one woken $wakes times a day at a 15 min delay
function hist(array $names, float $spin = 0.0, float $wakes = 0.0): array
{
    $delay = ['delay_min' => 15, 'wakes_per_day' => $wakes, 'kwh_year' => 30.0, 'energy_eur' => 8.7,
        'net' => ['a_linear_lu' => 5.0, 'b_idema' => 2.0, 'c_none' => 8.7], 'be' => ['a_linear_lu' => 14.0, 'b_idema' => 3.0]];
    $disks = [];
    foreach ($names as $nm => $dev) {
        $disks[] = ['name' => $nm, 'dev' => $dev, 'model' => 'M', 'minutes_with_io' => 10, 'spinups' => $spin > 0 ? 3 : 0, 'spinups_per_day' => $spin,
            'profile' => ['name' => 'generic 4 TB', 'price_eur' => 182.0, 'price_src' => 'example', 'p_idle_w' => 4.0, 'p_standby_w' => 0.5], 'delays' => [$delay]];
    }
    return ['samples' => 100, 'days' => 2.0, 'coverage_pct' => 99.0, 'window' => [time() - 172800, time()], 'last_snapshot' => null, 'snapshot_bytes' => 0,
        'disks' => $disks, 'irq_median' => null, 'hours' => 48, 'residency' => []];
}

// ------------------------------------------------------------ installed + fresh
$t0 = microtime(true);
$ok = FluxDiskTalkers::read($gen + 10, true, $fresh);
$ms = (microtime(true) - $t0) * 1000;
check('fresh: state ok', $ok['state'] === 'ok', $ok['state'] . ' ' . $ok['why']);
check('fresh: age from generated_at', $ok['age'] === 10, (string)$ok['age']);
check('fresh: every disk of the file is read', count($ok['disks']) === count($fj['disks']), count($ok['disks']) . ' of ' . count($fj['disks']));
check('fresh: the history window is the weekly period', $ok['period'] === (int)($fj['history']['periods']['weekly']['window_seconds'] ?? -1), (string)$ok['period']);
check(sprintf('fresh: %d KB parsed in %.1f ms (< 200 ms)', intdiv((int)filesize($fresh), 1024), $ms), $ms < 200);
$t0 = microtime(true); FluxDiskTalkers::read($gen + 11, true, $fresh); $ms2 = (microtime(true) - $t0) * 1000;
check(sprintf('fresh: the second read of the same file uses the cache (%.2f ms)', $ms2), $ms2 < max(1.0, $ms / 2));
require __DIR__ . '/disktalkers/expect.php';   // the activity planted on the VM and what Disk Talkers must have attributed

check('ages read as words: 1 second, 10 seconds, 10 minutes, 7 days', FluxDiskTalkers::ago(1) === '1 second' && FluxDiskTalkers::ago(10) === '10 seconds' && FluxDiskTalkers::ago(600) === '10 minutes' && FluxDiskTalkers::ago(604800) === '7 days');

// ------------------------------------------------------------ stale, future, not installed, no file, unreadable, too large
$st = FluxDiskTalkers::read($gen + 600, true, $fresh);
check('stale: 10 minutes later the same file is stale', $st['state'] === 'stale' && str_contains($st['why'], '10 minutes old'), $st['state'] . ' ' . $st['why']);
check('stale: nothing attributed', $st['disks'] === []);
check('control: at the stale limit it is still fresh', FluxDiskTalkers::read($gen + FluxDiskTalkers::STALE_S, true, $fresh)['state'] === 'ok');
check('future: a file dated 10 minutes ahead is not trusted', FluxDiskTalkers::read($gen - 600, true, $fresh)['state'] === 'stale');
$ab = FluxDiskTalkers::read($gen, false, "$T/none.json");
check('not installed: absent, no reason text', $ab['state'] === 'absent' && $ab['why'] === '');
$left = FluxDiskTalkers::read($gen + 10, false, $fresh);
check('removed, its last file left in /tmp (as on the VM): absent, so the note shows, not the old data', $left['state'] === 'absent' && $left['disks'] === []);
$nf = FluxDiskTalkers::read($gen, true, "$T/none.json");
check('installed, no file yet: unreadable, says so', $nf['state'] === 'unreadable' && str_contains($nf['why'], 'written no data'), $nf['why']);
$locked = $put('locked.json', (string)file_get_contents($fresh)); chmod($locked, 0);
if (is_readable($locked)) {
    echo "skip unreadable: running as root reads a mode-0 file\n";
} else {
    $ur = FluxDiskTalkers::read($gen, true, $locked);
    check('unreadable (mode 0, as Disk Talkers keeps it 0600 root): says it cannot be read', $ur['state'] === 'unreadable' && str_contains($ur['why'], 'cannot be read'), $ur['state']);
}
$big = "$T/big.json"; $h = fopen($big, 'w'); ftruncate($h, FluxDiskTalkers::MAX_BYTES + 1); fclose($h);
check('too large: not read', FluxDiskTalkers::read($gen, true, $big)['state'] === 'unrecognised');

// ------------------------------------------------------------ blocked (real capture before python3 was installed)
$bj = json_decode((string)file_get_contents("$F/blocked.json"), true);
$bl = FluxDiskTalkers::read(strtotime($bj['generated_at']) + 5, true, "$F/blocked.json");
check('blocked: collector not running, names the dependency', $bl['state'] === 'blocked' && str_contains($bl['why'], 'Python'), $bl['state'] . ' ' . $bl['why']);

// ------------------------------------------------------------ malformed and unknown shapes: never a guess, never a crash
$raw = (string)file_get_contents($fresh);
$variants = [
    'malformed: the file cut in half' => substr($raw, 0, intdiv(strlen($raw), 2)),
    'malformed: empty file' => '',
    'unknown: a list at the top' => json_encode([$fj]),
    'unknown: no generated_at' => json_encode(array_diff_key($fj, ['generated_at' => 1])),
    'unknown: disks is an object' => json_encode(['disks' => ['disk1' => $fj['disks'][0]]] + $fj),
    'unknown: a disk without id' => json_encode(['disks' => [['name' => 'disk1']]] + $fj),
    'unknown: history without periods' => json_encode(['history' => ['default_period' => 'daily']] + $fj),
    'unknown: weekly period without window_seconds' => json_encode(array_replace_recursive($fj, ['history' => ['periods' => ['weekly' => ['window_seconds' => 'a week']]]])),
    'unknown: ok = false' => json_encode(['ok' => false] + $fj),
];
$sid = null;
foreach ($fj['history']['periods']['weekly']['disks'] ?? [] as $k => $v) if (!empty($v['sessions'])) { $sid = $k; break; }
if ($sid !== null) {
    $v = $fj; $v['history']['periods']['weekly']['disks'][$sid]['sessions'][0]['trigger_talker'] = 'plex';
    $variants['unknown: trigger_talker is a string'] = json_encode($v);
}
$tid = null;
foreach ($fj['history']['periods']['weekly']['disks'] ?? [] as $k => $v) if (!empty($v['top_talkers'])) { $tid = $k; break; }
if ($tid !== null) {
    $v = $fj; unset($v['history']['periods']['weekly']['disks'][$tid]['top_talkers'][0]['percent']);
    $variants['unknown: a top talker without percent'] = json_encode($v);
}
check('the shape variants cover sessions and top talkers', $sid !== null && $tid !== null, "sessions in $sid, top talkers in $tid");
foreach ($variants as $what => $text) {
    $f = $put('v.json', $text); touch($f, time() + count(glob("$T/*")));   // a new mtime: no cache hit from the last variant
    clearstatcache();
    $r = FluxDiskTalkers::read($gen + 5, true, $f);
    $html = FluxHistoryView::dtHtml($r, hist(['disk1' => 'sdb'], 2.0)['disks']);
    check($what . ': unrecognised, said plainly', $r['state'] === 'unrecognised' && str_contains($html, 'Unrecognised Disk Talkers data') && $r['disks'] === [], $r['state'] . ' ' . $r['why']);
}
$f = $put('v.json', json_encode(['unknown_new_key' => [1, 2]] + $fj)); touch($f, time() + 999); clearstatcache();
check('control: an extra unknown key alone is still read', FluxDiskTalkers::read($gen + 5, true, $f)['state'] === 'ok');

// ------------------------------------------------------------ mapping through DriveMap, never by position
$drives = json_decode((string)file_get_contents("$F/drivemap.json"), true);
$flux = [];
foreach ($drives as $d) if (preg_match('/^disk\d+$/', $d['slot']) || $d['slot'] === 'parity') $flux[$d['slot']] = $d['device'];
$map = FluxDiskTalkers::match($ok['disks'], $flux, $drives);
$want = [];
foreach ($ok['disks'] as $id => $d) if (isset($flux[$id])) $want[$id] = $id;
ksort($map); ksort($want);
check('map: every array data disk Disk Talkers watches is matched to the same Unraid slot', $map === $want && $want !== [], json_encode($map));
check('map: parity has no Disk Talkers entry (no file system)', !isset($map['parity']));
$shuf = $ok['disks']; $shuf = array_reverse($shuf, true);
$m2 = FluxDiskTalkers::match($shuf, array_reverse($flux, true), $drives); ksort($m2);
check('control: reversed order, same matches', $m2 === $want, json_encode($m2));
$ids = array_keys($want);
if (count($ids) >= 2) {
    [$a, $b] = $ids;
    $sw = $ok['disks'];
    [$sw[$a]['device'], $sw[$b]['device']] = [$sw[$b]['device'], $sw[$a]['device']];
    $m3 = FluxDiskTalkers::match($sw, $flux, $drives);
    check("control: with $a and $b's devices swapped, the device decides, not the id or the position", ($m3[$a] ?? '') === $b && ($m3[$b] ?? '') === $a, json_encode($m3));
}
$nodev = $ok['disks']; foreach ($nodev as &$d) $d['device'] = '/dev/nothing9'; unset($d);
$m4 = FluxDiskTalkers::match($nodev, $flux, $drives); ksort($m4);
check('fallback: a device no record knows is matched by its Unraid slot id', $m4 === $want, json_encode($m4));
$pool = [['slot' => 'tank', 'pool' => 'tank', 'device' => 'sdx', 'partitions' => ['sdx1'], 'md' => [], 'mapper' => []],
         ['slot' => 'tank2', 'pool' => 'tank', 'device' => 'sdy', 'partitions' => ['sdy1'], 'md' => [], 'mapper' => []]];
$m5 = FluxDiskTalkers::match(['tank' => ['id' => 'tank', 'kind' => 'pool', 'device' => '/dev/sdx1', 'triggers' => [], 'awake' => []]], ['tank' => 'sdx', 'tank2' => 'sdy'], $pool);
check('pool: both members of a hard disk pool get the pool entry', ($m5['tank'] ?? '') === 'tank' && ($m5['tank2'] ?? '') === 'tank', json_encode($m5));
check('unknown disk: no match, no guess', FluxDiskTalkers::match($ok['disks'], ['disk9' => 'sdq'], $drives) === []);

// ------------------------------------------------------------ the page block
$names = $flux;
$wake = hist($names, 2.0, 2.0);
$calm = hist($names, 0.0, 0.0);
$hAbs = FluxHistoryView::html($wake, true, true, $ab, []);
check('not installed + a disk wakes: the note once per page', substr_count($hAbs, 'Who wakes these disks?') === 1 && substr_count($hAbs, 'fc-dt-add') === 1, (string)substr_count($hAbs, 'Who wakes these disks?'));
check('the note: what it adds, CA name, forum link, a reason + example tooltip', str_contains($hAbs, 'which container, VM, host service or file wakes each disk') && str_contains($hAbs, '"Disk Talkers"')
    && str_contains($hAbs, 'href="' . FluxDiskTalkers::ForumUrl . '"') && preg_match('/class="fc-dt fc-dt-add" title="Why: [^"]+Ex\. /', $hAbs) === 1);
check('the note: no per-disk lines', !str_contains($hAbs, 'fc-dtw'));
check('not installed + no disk wakes: no note', !str_contains(FluxHistoryView::html($calm, true, true, $ab, []), 'Who wakes these disks?'));
check('not installed + no hard disk: no note', !str_contains(FluxHistoryView::html(hist([]), true, true, $ab, []), 'Disk Talkers'));
check('control: wakes only at the 15 min delay (no spin-up seen) also shows it', str_contains(FluxHistoryView::html(hist($names, 0.0, 1.0), true, true, $ab, []), 'Who wakes these disks?'));
$hOk = FluxHistoryView::html($wake, true, true, $ok, $map);
check('fresh: the note is gone', !str_contains($hOk, 'Who wakes these disks?'));
check('fresh: one status line with the age, the window and a link to the Disk Talkers page', substr_count($hOk, '<b>Who uses each disk</b>, from Disk Talkers') === 1 && str_contains($hOk, '10 seconds old') && str_contains($hOk, 'href="/Tools/DiskTalkers"'));
check('fresh: the attribution is labelled inferred and the unit is said once (share of the awake time; containers unmarked)', str_contains($hOk, 'inferred from file access')
    && substr_count($hOk, "A percentage is the share of the disk's awake time") === 1 && str_contains($hOk, 'names are containers unless marked'));
check('fresh: the status line explains nothing in a hover-only title any more', preg_match('/class="fc-dt" title=/', $hOk) === 0);
check('fresh: parity says Disk Talkers has no entry for it', !isset($names['parity']) || str_contains($hOk, 'Disk Talkers: no entry for this disk'));
// per disk under the verdict: "Woke it" (N of M recent spin-ups) and "Awake time" chips; the 06a sentence is gone
$withAwake = array_filter($map, fn($id) => !empty($ok['disks'][$id]['awake']));
$withTrig = array_filter($map, fn($id) => !empty($ok['disks'][$id]['triggers']));
check('fresh: the example data has disks with awake time and with spin-ups', $withAwake !== [] && $withTrig !== [], count($withAwake) . ' / ' . count($withTrig));
check('fresh: an "Awake time" line per disk with awake time, each source a chip with its number', substr_count($hOk, '<span class="fc-dtw-k">Awake time</span>') === count($withAwake)
    && preg_match('~<span class="fc-dtc[^"]*" style="--p:\d+%">[^<]+(?:<span class="fc-dtc-k">[^<]+</span>)? <b>\d+ %</b></span>~', $hOk) === 1, (string)substr_count($hOk, 'fc-dtw-k">Awake time'));
check('fresh: a "Woke it" line per disk with spin-ups, saying what the count is of', substr_count($hOk, '<span class="fc-dtw-k">Woke it</span>') === count($withTrig)
    && preg_match('~fc-dtw-k">Woke it</span><span>.*? <b>\d+ of \d+</b>.*?of its recent spin-ups~', $hOk) === 1);
check('fresh: the 06a sentence is gone (no "the spin-ups it kept", no "(container)", no repeated "Disk Talkers:" per row)', !str_contains($hOk, 'the spin-ups it kept') && !str_contains($hOk, '(container)')
    && !str_contains($hOk, 'as Disk Talkers attributes it') && substr_count($hOk, 'Disk Talkers:') - substr_count($hOk, 'from Disk Talkers:') <= substr_count($hOk, 'Disk Talkers: no entry'),
    json_encode([str_contains($hOk, 'the spin-ups it kept'), str_contains($hOk, '(container)'), substr_count($hOk, 'Disk Talkers:'), substr_count($hOk, 'Disk Talkers: no entry')]));
$hSt = FluxHistoryView::html($wake, true, true, $st, []);
check('stale: says so, names no source', str_contains($hSt, 'not running now') && !str_contains($hSt, 'fc-dtw') && !str_contains($hSt, 'fc-dtc') && !str_contains($hSt, 'Who wakes these disks?'));
$hBl = FluxHistoryView::html($wake, true, true, $bl, []);
check('blocked: says the collector is not running', str_contains($hBl, 'collector is not running') && !str_contains($hBl, 'fc-dtw'));
$evil = $ok; $k0 = array_key_first($evil['disks']); $evil['disks'][$k0]['triggers'] = [['<img src=x onerror=alert(1)>', 'container', 1]];
check('a source name with markup is escaped', !str_contains(FluxHistoryView::html(hist([$k0 => 'sdb'], 1.0), true, true, $evil, [$k0 => $k0]), '<img src=x'));
$page = FluxGlossary::mark($hAbs);
check('glossary: "Disk Talkers" opens its explanation', str_contains($page, 'popovertarget="fc-tip-disktalkers"') && str_contains($page, 'id="fc-tip-disktalkers"'));
$pOk = FluxGlossary::mark($hOk);
check('glossary: "Woke it" and "Awake time" open their explanation (a button: keyboard Tab + Enter, touch)', preg_match('~<button[^>]*popovertarget="fc-tip-dt-woke"~', $pOk) === 1 && preg_match('~<button[^>]*popovertarget="fc-tip-dt-awake"~', $pOk) === 1
    && str_contains($pOk, 'id="fc-tip-dt-woke"') && str_contains($pOk, 'id="fc-tip-dt-awake"'));

// ------------------------------------------------------------ the line naming a source that tops most disks (example data: 8 array disks, parity, a pool)
require_once __DIR__ . '/dt-options/fixture.php';
[$xs, $xdt, $xmap, $xspin] = dt_fixture('on');
$hx = FluxHistoryView::html($xs, true, true, $xdt, $xmap, $xspin);
check('lead: qbittorrent named once as the top source on 7 of 9 disks, with the range', substr_count($hx, 'class="fc-dt-lead"') === 1 && str_contains($hx, '<b>qbittorrent</b> is the top source on 7 of 9 disks: 58-71 % of their awake time'),
    preg_match('~<p class="fc-dt-lead">.*?</p>~', $hx, $mm) ? strip_tags($mm[0]) : 'none');
$split = $xdt;
foreach (['disk1', 'disk2', 'disk4'] as $d) { [$a0, $a1] = $split['disks'][$d]['awake']; $split['disks'][$d]['awake'][0] = $a1; $split['disks'][$d]['awake'][1] = $a0; }
check('lead control: on 4 of 9 disks (not more than half) no source is named', !str_contains(FluxHistoryView::html($xs, true, true, $split, $xmap, $xspin), 'fc-dt-lead'));
$idle = $xdt;
foreach ($idle['disks'] as $d => $e) $idle['disks'][$d]['awake'] = [['no source seen (idle while spun up)', 'service', 90.0]];
check('lead: "no file access" is never named as the source to move', !str_contains(FluxHistoryView::html($xs, true, true, $idle, $xmap, $xspin), 'fc-dt-lead'));
$two = array_slice($xdt['disks'], 0, 2, true);
check('lead: with fewer than 3 disks no line (one row says it already)', FluxHistoryView::leadSource(array_map(fn($e) => $e + ['via' => ''], $two)) === null);

// ------------------------------------------------------------ read-only: nothing here writes, starts, stops or calls Disk Talkers
$src = (string)file_get_contents("$root/include/DiskTalkers.php");
$code = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $src);
check('DiskTalkers.php: no write, exec or HTTP call', preg_match('/file_put_contents|fopen|unlink|rename\(|touch\(|chmod|exec\(|shell_exec|system\(|passthru|proc_open|popen|curl_|fsockopen|control\.php|rc\.disk\.talkers/', $code) === 0);
check('control: the same pattern catches a planted call', preg_match('/file_put_contents|exec\(|control\.php/', 'exec("/usr/local/emhttp/plugins/disk.talkers/scripts/rc.disk.talkers stop")') === 1);

exec('rm -rf ' . escapeshellarg($T));
echo "$n checks, $fails failed\n";
exit($fails ? 1 : 0);
