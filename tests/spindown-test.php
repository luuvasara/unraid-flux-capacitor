<?php
/* spindown-test.php - each hard disk's spin-down delay read from Unraid's own state/config (include/SpinDown.php) and
 * how the background history block says it (HistoryView.php): spin-down Never must read "Spin-down off", never "Too early";
 * a disk with its own delay keeps the normal verdict; the reverse (default on, one disk Never) and the flash fallback
 * (CRLF disk.cfg + pools/<pool>.cfg) are read the same way. Fixtures in tests/spindown/ (README there). */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
require_once __DIR__ . '/dt-options/fixture.php';
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }
function readAt(string $dir): array { putenv('FLUX_TEST_ROOT=' . __DIR__ . "/spindown/$dir"); $r = FluxSpinDown::read(); putenv('FLUX_TEST_ROOT'); return $r; }
$eff = fn(array $s, string $d) => FluxSpinDown::effective($s, $d);

// values as Unraid writes them (DiskSettings.page:311-324, DeviceInfo.page:915-929)
check('values: 0 = never, 15/30/45 = minutes, 1-9 = hours', FluxSpinDown::minutes('0') === 0 && FluxSpinDown::minutes('15') === 15 && FluxSpinDown::minutes('45') === 45
    && FluxSpinDown::minutes('1') === 60 && FluxSpinDown::minutes('9') === 540 && FluxSpinDown::minutes('') === null && FluxSpinDown::minutes('x') === null);
check('labels: Never, 30 minutes, 1 hour, 2 hours', FluxSpinDown::label(0) === 'Never' && FluxSpinDown::label(30) === '30 minutes' && FluxSpinDown::label(60) === '1 hour' && FluxSpinDown::label(120) === '2 hours');

// never: default 0, every disk "Use default"
$nv = readAt('never');
check('never: read from var.ini + disks.ini', $nv['source'] === 'var.ini' && $nv['default'] === '0' && count($nv['disks']) === 5, json_encode($nv));
check('never: every disk (array, parity, pool) is effectively never', array_sum(array_map(fn($d) => $eff($nv, $d)['min'] === 0 ? 1 : 0, ['parity', 'disk1', 'disk2', 'disk3', 'archive'])) === 5);
// mixed: default 0, disk3 own 30, the pool device archive own 45
$mx = readAt('mixed');
check('mixed: disk3 own 30 min, archive (pool) own 45 min, disk1 never', $eff($mx, 'disk3') === ['min' => 30, 'own' => true, 'default' => 0] && $eff($mx, 'archive')['min'] === 45 && $eff($mx, 'disk1')['min'] === 0);
// reverse: default 30, disk3 own Never, disk2 own "2" = 2 hours
$rv = readAt('reverse');
check('reverse: disk3 own Never, disk2 own 2 hours, disk1 the default 30', $eff($rv, 'disk3') === ['min' => 0, 'own' => true, 'default' => 30] && $eff($rv, 'disk2')['min'] === 120 && $eff($rv, 'disk1')['min'] === 30);
// flash fallback: no emhttp state; disk.cfg is CRLF
$fl = readAt('flash');
check('flash: CRLF disk.cfg read (default Never, disk3 30), pool cfg archive 1 hour', $fl['source'] === 'disk.cfg' && $eff($fl, 'disk1')['min'] === 0 && $eff($fl, 'disk3')['min'] === 30 && $eff($fl, 'archive')['min'] === 60, json_encode($fl));
check('nothing at all: unknown, not "never"', $eff(readAt('none-such'), 'disk1')['min'] === null);

// the page block (the example server: 9 hard disks + parity, Disk Talkers fresh)
[$s, $dt, $map, $spin] = dt_fixture('tower');   // default 0, all -1, half a day of history
$h = FluxHistoryView::html($s, true, true, $dt, $map, $spin);
check('never + half a day: no "Too early" anywhere', !str_contains($h, 'Too early'), (string)substr_count($h, 'Too early'));
check('never: every disk row says "Spin-down off"', substr_count($h, '>Spin-down off<') === count($s['disks']), (string)substr_count($h, '>Spin-down off<'));
check('never: one note above the table, with the setting, a reason and an example', substr_count($h, 'class="fc-sd"') === 1 && str_contains($h, 'Spin-down is off for every hard disk')
    && str_contains($h, 'Default spin down delay: Never') && str_contains($h, 'Why it matters') && str_contains($h, 'Ex. set Settings > Disk Settings'));
check('control: the same data without the settings still says "Too early" (the 06a reading)', str_contains(FluxHistoryView::html($s, true, true, $dt, $map), 'Too early'));
[$s2, $dt2, $map2, $spin2] = dt_fixture('mixed');   // disk3 own 30 min, 2 days
$h2 = FluxHistoryView::html($s2, true, true, $dt2, $map2, $spin2);
check('mixed: 9 of 10 off, disk3 named with its own delay', str_contains($h2, 'Spin-down is off for 9 of 10 hard disks') && str_contains($h2, 'own delay: disk3 30 minutes'));
preg_match('~<tr><td>disk3</td>.*?</tr>~s', $h2, $m3);
check('mixed: disk3 keeps the normal verdict', isset($m3[0]) && !str_contains($m3[0], 'Spin-down off') && str_contains($m3[0], 'spin-ups a day seen'), $m3[0] ?? '');
preg_match('~<tr><td>disk1</td>.*?</tr>~s', $h2, $m1);
check('mixed: disk1 (default Never) says what 15 min would do', isset($m1[0]) && str_contains($m1[0], 'Spin-down off') && str_contains($m1[0], 'If it spun down after 15 min'), $m1[0] ?? '');
$rvs = ['default' => '30', 'source' => 'var.ini', 'disks' => ['disk5' => '0'] + array_fill_keys(array_column($s2['disks'], 'name'), '-1')];
$rvs['disks']['disk5'] = '0';
$h3 = FluxHistoryView::html($s2, true, true, $dt2, $map2, $rvs);
check('reverse: 1 of 10 off, disk5 own Never said in the note and in its row', str_contains($h3, 'Spin-down is off for 1 of 10 hard disks') && str_contains($h3, 'own delay Never: disk5') && preg_match('~<tr><td>disk5</td>.*?Its own delay is Never~s', $h3) === 1);
$all = ['default' => '30', 'source' => 'var.ini', 'disks' => array_fill_keys(array_column($s2['disks'], 'name'), '-1')];
check('all on: no spin-down note', !str_contains(FluxHistoryView::html($s2, true, true, $dt2, $map2, $all), 'fc-sd'));

// Disk Talkers with spin-down off: "Busy with" (what keeps it busy), no "Woke it" (no spin-up comes from a waker then)
preg_match('~<tr><td>disk1</td>.*?</tr>~s', $h2, $a1); preg_match('~<tr><td>disk3</td>.*?</tr>~s', $h2, $a3);
check('off disk: "Busy with", no "Woke it"', str_contains($a1[0] ?? '', '<span class="fc-dtw-k">Busy with</span>') && !str_contains($a1[0] ?? '', 'Woke it') && !str_contains($a1[0] ?? '', 'Awake time'));
check('disk with its own delay: "Woke it" (2 of 3 recent spin-ups) + "Awake time"', str_contains($a3[0] ?? '', '<span class="fc-dtw-k">Woke it</span>') && str_contains($a3[0] ?? '', '<span class="fc-dtw-k">Awake time</span>')
    && str_contains($a3[0] ?? '', 'User Shares (shfs) <span class="fc-dtc-k">host service</span> <b>2 of 3</b>'), strip_tags($a3[0] ?? ''));
check('every disk spun down by default: no "Busy with", "Woke it" where Disk Talkers kept a spin-up', !str_contains(FluxHistoryView::html($s2, true, true, $dt2, $map2, $all), 'Busy with')
    && substr_count(FluxHistoryView::html($s2, true, true, $dt2, $map2, $all), '<span class="fc-dtw-k">Woke it</span>') === 9);
check('control: without the settings (06a reading) the disk rows say "Awake time", never "Busy with"', !str_contains(FluxHistoryView::html($s2, true, true, $dt2, $map2), 'Busy with'));

// a disk with no quiet 15 minutes at all (no wake, nothing saved; seen on the test VM 2026-12-07 as "Spin-down pays ... save about 0 EUR")
$busy = $s2; $busy['disks'][0]['delays'][0] = ['wakes_per_day' => 0.0, 'kwh_year' => 0.0, 'energy_eur' => 0.0, 'net' => ['a_linear_lu' => 0.0, 'b_idema' => 0.0, 'c_none' => 0.0]] + $busy['disks'][0]['delays'][0];
$calm = $s2; $calm['disks'][0]['delays'][0] = ['wakes_per_day' => 0.0] + $calm['disks'][0]['delays'][0];
$row = fn(string $h) => preg_match('~<tr><td>parity</td>.*?</tr>~s', $h, $m) ? strip_tags($m[0]) : '';
$rb = $row(FluxHistoryView::html($busy, true, true, $dt2, $map2, $all));
check('always in use, spin-down on: "Always busy", nothing to save, never "Spin-down pays"', str_contains($rb, 'Always busy') && str_contains($rb, 'nothing to save') && !str_contains($rb, 'Spin-down pays'), $rb);
check('control: no wake but energy saved (a quiet disk) still says "Spin-down pays"', str_contains($row(FluxHistoryView::html($calm, true, true, $dt2, $map2, $all)), 'Spin-down pays no wake'));
$ro = $row(FluxHistoryView::html($busy, true, true, $dt2, $map2, $spin2));
check('always in use, spin-down off: says turning it on saves nothing, not "would save about 0"', str_contains($ro, 'Spin-down off') && str_contains($ro, 'saves nothing here') && !str_contains($ro, 'would save about 0'), $ro);

echo "$n checks, $fails failed\n";
exit($fails ? 1 : 0);
