<?php
/* expect.php - included by tests/disktalkers-test.php: what was done on the test VM while fresh.json was collected, and
 * what Disk Talkers must therefore have attributed. Activity (2026-12-06): an alpine container named fcdt-share-reader
 * read files through the user share /mnt/user/absrc (on disk1 and disk2) for about 3 minutes; a host loop ran md5sum on
 * two files of /mnt/disk2. Disk Talkers had started 10 minutes earlier; the VM's virtual disks never spin down, so each
 * disk has one open spin-up session (from the collector's start) and its awake time is split between the sources. */
$has = function (array $rows, string $name, string $kind): ?array { foreach ($rows as $r) if ($r[0] === $name && $r[1] === $kind) return $r; return null; };
$d1 = $ok['disks']['disk1'] ?? null; $d2 = $ok['disks']['disk2'] ?? null;
check('fresh: disk1 and disk2 are in the file', $d1 !== null && $d2 !== null);
check('fresh: disk2 spin-up started with md5sum (host service), 1 of 1', $has($d2['triggers'] ?? [], 'md5sum', 'service') === ['md5sum', 'service', 1], json_encode($d2['triggers'] ?? null));
$c = $has($d1['awake'] ?? [], 'fcdt-share-reader', 'container');
check('fresh: disk1 awake time names the container', $c !== null && $c[2] > 0, json_encode($d1['awake'] ?? null));
check('fresh: disk2 awake time names md5sum and the container', $has($d2['awake'] ?? [], 'md5sum', 'service') !== null && $has($d2['awake'] ?? [], 'fcdt-share-reader', 'container') !== null, json_encode($d2['awake'] ?? null));
check('fresh: Disk Talkers\' idle placeholder reads "no source seen"', $has($d1['awake'] ?? [], 'no source seen (idle while spun up)', 'service') !== null);
$hw = FluxHistoryView::html(hist(['disk1' => 'sdb'], 1.0, 1.0), true, true, $ok, ['disk1' => 'disk1']);
$who = preg_match('~<tr><td>disk1</td>.*?</tr>~s', $hw, $mw) ? $mw[0] : '';
check('fresh: the disk1 row names the container in a chip with its share (containers unmarked)', str_contains($who, 'fcdt-share-reader <b>' . number_format($c[2] ?? 0, 0) . ' %</b>'), strip_tags($who));
check('fresh: the idle placeholder reads "no file access" (dashed chip), with no kind label', preg_match('~<span class="fc-dtc fc-dtc-none"[^>]*>no file access <b>\d+ %</b>~', $who) === 1 && !str_contains($who, 'no source seen'), strip_tags($who));
check('fresh: a source under 0.5 % of the awake time is left out', !str_contains($who, '<b>0 %</b>'), strip_tags($who));
check('control: the same row keeps the sources above it', substr_count($who, 'class="fc-dtc') >= 2);
