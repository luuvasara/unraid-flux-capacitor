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
$who = FluxHistoryView::whoHtml($ok, ['disk1' => 'disk1'], 'disk1');
check('fresh: the disk1 line names the container with its share', str_contains($who, 'fcdt-share-reader (container) ' . number_format($c[2] ?? 0, 0) . ' %'), strip_tags($who));
check('fresh: a placeholder source gets no kind label', str_contains($who, 'no source seen (idle while spun up) ') && !str_contains($who, 'spun up) (host service)'));
check('fresh: a source under 0.5 % of the awake time is left out', !str_contains($who, ' 0 %'), strip_tags($who));
check('control: the same line keeps the sources above it', str_contains($who, 'its awake time '));
