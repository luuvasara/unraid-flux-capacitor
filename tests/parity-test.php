<?php
/* parity-test.php - parity disks are labelled and explained: Unraid's own disks.ini section decides ("parity", "parity2" = slot 29
 * shown as "parity 2", never "disk29", never guessed from size), the explanation is shown once above the disk table with the write
 * method Unraid has set (var.ini md_write_method), and data disks and pools keep their names. Example data, placeholder models.
 * FC_PARITY_ROOT = a mutant copy of the plugin folder (tests/run-tests.sh parity_control). */
declare(strict_types=1);
$root = getenv('FC_PARITY_ROOT') ?: __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
require_once __DIR__ . '/dt-options/fixture.php';
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }

check('label: parity stays "parity"', FluxEngine::diskLabel('parity') === 'parity');
check('label: parity2 is "parity 2", not "disk29" or "parity2"', FluxEngine::diskLabel('parity2') === 'parity 2');
check('label: data disks and pools keep their names', FluxEngine::diskLabel('disk3') === 'disk3' && FluxEngine::diskLabel('cache') === 'cache' && FluxEngine::diskLabel('archive') === 'archive');
check('only the two parity sections are parity (a name like "parity_pool" or a big disk is not)', FluxEngine::isParity('parity') && FluxEngine::isParity('parity2') && !FluxEngine::isParity('disk29') && !FluxEngine::isParity('parity_pool') && !FluxEngine::isParity('disk1'));
check('write method names', FluxSpinDown::writeMethod('0') === 'read/modify/write' && str_starts_with((string)FluxSpinDown::writeMethod('1'), 'reconstruct write') && FluxSpinDown::writeMethod('auto') === 'auto' && FluxSpinDown::writeMethod('') === null && FluxSpinDown::writeMethod(null) === null && FluxSpinDown::writeMethod('7') === 'md_write_method = 7');

// read from var.ini of a fixture root
$tmp = sys_get_temp_dir() . '/fc-parity-' . getmypid(); @mkdir("$tmp/var/local/emhttp", 0700, true);
file_put_contents("$tmp/var/local/emhttp/var.ini", "spindownDelay=\"30\"\nmd_write_method=\"1\"\n");
file_put_contents("$tmp/var/local/emhttp/disks.ini", "[parity]\nname=\"parity\"\nspindownDelay=\"-1\"\n[disk1]\nname=\"disk1\"\nspindownDelay=\"-1\"\n");
putenv("FLUX_TEST_ROOT=$tmp"); $sp = FluxSpinDown::read(); putenv('FLUX_TEST_ROOT');
check('the write method is read from var.ini', ($sp['write_method'] ?? null) === '1', json_encode($sp));
array_map('unlink', glob("$tmp/var/local/emhttp/*")); @rmdir("$tmp/var/local/emhttp"); @rmdir("$tmp/var/local"); @rmdir("$tmp/var"); @rmdir($tmp);

// the page block: parity, parity 2 (added to the fixture), data disks, a pool
[$s, $dt, $map, $spin] = dt_fixture('mixed');
$s['disks'][] = ['name' => 'parity2'] + $s['disks'][0];
$html = fn(array $s, array $spin) => FluxHistoryView::html($s, true, true, $dt, $map, $spin);
$h = $html($s, $spin + ['write_method' => '0']);
check('table: the parity row reads "parity" and the second "parity 2"', str_contains($h, '<td>parity</td>') && str_contains($h, '<td>parity 2</td>') && !str_contains($h, '<td>parity2</td>'));
check('table: data disks and the pool keep their names', str_contains($h, '<td>disk3</td>') && str_contains($h, '<td>archive</td>'));
check('table: no parity disk is shown as a numbered data disk', !str_contains($h, 'disk29') && !str_contains($h, '<td>disk0</td>'));
check('details: the per-disk summary says "parity 2"', str_contains($h, 'parity 2: what each spin-down delay would mean'));
check('note: said once, names both parity disks', substr_count($h, 'class="fc-par') === 1 && str_contains($h, 'parity and parity 2: the parity disks'));
check('note: parity holds no files and is written with any data disk', str_contains($h, 'Parity holds no files') && str_contains($h, 'Every write to any data disk also writes parity'));
check('note: names read/modify/write vs reconstruct write, parity check, the example', str_contains($h, 'Read/modify/write wakes the data disk and parity') && str_contains($h, 'reconstruct write ("turbo write") wakes all array disks') && str_contains($h, 'A parity check or rebuild reads every disk') && str_contains($h, 'Ex. appdata or docker.img'));
check('note: write method 0 is shown as set now', str_contains($h, 'Write method set now: <b>read/modify/write</b>: a write spins up the data disk and parity only.'));
check('note: write method 1 says every disk spins up', str_contains($html($s, $spin + ['write_method' => '1']), 'reconstruct write (turbo write)</b>: a write spins up every disk in the array.'));
check('note: an unreadable write method is said, not guessed', str_contains($html($s, $spin + ['write_method' => null]), 'could not read the write method'));
$nop = $s; $nop['disks'] = array_values(array_filter($s['disks'], fn($d) => !FluxEngine::isParity($d['name'])));
check('note: no parity disk listed = no note', !str_contains($html($nop, $spin + ['write_method' => '0']), 'fc-par'));
// a data disk named by size or slot is never taken for parity
$big = $nop; $big['disks'][0]['name'] = 'disk1'; $big['disks'][0]['profile']['name'] = 'generic 20 TB';
check('note: the biggest disk is not parity unless Unraid says so', !str_contains($html($big, $spin + ['write_method' => '0']), 'fc-par'));
// the glossary explains the word where it is shown
$g = FluxGlossary::mark($h, []);
check('glossary: "parity" opens an explanation button on the page', str_contains($g, 'data-term="parity"'));
echo "$n checks, $fails failed\n";
exit($fails ? 1 : 0);
