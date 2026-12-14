<?php
/* HistoryView.php - the "Background history" block of the page: coverage ("based on N days"), per hard disk the wake
 * rate scored against the per-drive break-even (catalog S10: score the wake rate, not the setting), what each spin-down
 * delay would mean (spin-vs-wear/model.py scenarios a_linear_lu, b_idema, c_none via Wear.php), the export for model.py,
 * interrupts and package residency over the window, and the on/off switch. Text from facts goes through h().
 * PHP 8.2 compatible. */
declare(strict_types=1);
require_once __DIR__ . '/Engine.php';
require_once __DIR__ . '/History.php';
require_once __DIR__ . '/DiskTalkers.php';
require_once __DIR__ . '/SpinDown.php';

final class FluxHistoryView
{
    private static function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    private static function num(float $x, int $d = 1): string
    {
        return is_infinite($x) ? 'never' : number_format($x, $x != 0 && abs($x) < 10 ? $d : 0);
    }

    /** the verdict on one disk's wake rate at a 15 min delay: [class, sentence]. The break-even is the 15 min one, so the
     *  rate it is compared with must be the 15 min one too: the spin-ups seen count only when the own delay of the disk is 15
     *  min. At another delay they are said as a fact next to the 15 min model figure, never compared (a disk at 2 hours
     *  wakes less than it would at 15 min, and "below the break-even" would then be wrong advice) */
    public static function verdict(array $d, float $days, ?array $spin = null): array
    {
        $r = $d['delays'][0];
        if ($spin !== null && $spin['min'] === 0) return self::offVerdict($d, $days, $spin);
        $lo = min($r['be']['a_linear_lu'], $r['be']['b_idema']);
        $hi = max($r['be']['a_linear_lu'], $r['be']['b_idema']);
        $seen = $d['spinups'] > 0;
        $same = $seen && $spin !== null && $spin['min'] === (int)$r['delay_min'];
        $rate = $same ? $d['spinups_per_day'] : $r['wakes_per_day'];
        $what = $same ? sprintf('%s spin-ups a day seen', self::num($rate)) : sprintf('%s wakes a day if it spun down after 15 min', self::num($rate))
            . ($seen ? sprintf(' (%s spin-ups a day seen at %s)', self::num((float)$d['spinups_per_day']), $spin !== null ? 'its delay of ' . FluxSpinDown::label((int)$spin['min']) : 'its own delay') : '');
        $be = sprintf('break-even %s (wear as load/unload rating) to %s (IDEMA example) wakes a day', self::num($r['be']['a_linear_lu']), self::num($r['be']['b_idema']));
        if ($days < 1) {
            return ['wait', "$what; less than a day of data is too little to judge"];
        }
        // no wake and no energy saved: the disk had no quiet 15 minutes at all (found on the test VM, 2026-12-07: a disk
        // busy the whole time read "Spin-down pays ... save about 0 EUR a year")
        if ($rate <= 0 && self::alwaysBusy($r)) {
            return ['busy', sprintf('no quiet 15 minutes in %s days: it is always in use, so spin-down would not stop it and there is nothing to save', self::num($days))];
        }
        if ($rate <= 0) {
            return ['good', sprintf('no wake%s in %s days: spin-down would save about %s %s a year, with no wear to pay for', $seen && !$same ? ' at 15 min' : '', self::num($days), self::num($r['net']['c_none']), FluxEcon::cur())];
        }
        if ($rate < $lo) {
            return ['good', "$what: below the $be, so spin-down pays under every wear reading"];
        }
        if ($rate > $hi) {
            return ['bad', "$what: above the $be. Spinning costs less, but something wakes this disk " . self::num($rate) . " times a day: find it (a container, a scan, a backup) before you change the setting"];
        }
        return ['open', "$what: between the $be. The data cannot decide; the most spin-down saves here is about " . self::num($r['net']['c_none']) . ' ' . FluxEcon::cur() . ' a year'];
    }

    /** no energy saved at the 15 min delay: the disk never had a quiet 15 minutes */
    private static function alwaysBusy(array $r): bool
    {
        return (float)$r['kwh_year'] < 0.05;
    }

    /** a hard disk in the table wakes: spin-ups were seen, or it would wake at a 15 min delay */
    public static function anyWakes(array $disks): bool
    {
        foreach ($disks as $d) {
            if ((float)($d['spinups_per_day'] ?? 0) > 0 || (float)($d['delays'][0]['wakes_per_day'] ?? 0) > 0) return true;
        }
        return false;
    }

    /** the one line about Disk Talkers above the wake-rate table (once per page); '' when there is nothing to say.
     *  $rows: disk name => its Disk Talkers entry (dtOf), for the line that names a source on most disks */
    public static function dtHtml(?array $dt, array $disks, array $rows = []): string
    {
        if ($dt === null) return '';
        $page = sprintf('<a href="%s">Open Disk Talkers</a>', FluxDiskTalkers::PageUrl);
        $forum = sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">its support thread</a>', FluxDiskTalkers::ForumUrl);
        if ($dt['state'] === 'absent') {
            if (!self::anyWakes($disks)) return '';
            return '<p class="fc-dt fc-dt-add" title="Why: the wake rate says how often a disk wakes, not what to change. Ex. Disk Talkers may show that a container reading /mnt/user wakes disk2 at every scan, so moving its data to a pool or rescheduling the scan is the fix, not the spin-down delay.">'
                . '<b>Who wakes these disks?</b> This page counts how often each hard disk wakes, not what wakes it. Disk Talkers, a separate plugin by another author, adds that detail: which container, VM, host service or file wakes each disk. '
                . 'Install it from Apps (Community Applications), search for "Disk Talkers"; see ' . $forum . '. This note goes away when its data is here.</p>';
        }
        if ($dt['state'] === 'ok') return self::dtStatus($dt, $rows);
        return '<p class="fc-dt fc-dt-warn" title="Flux Capacitor names a waker only from fresh Disk Talkers data; it never guesses one. Ex. data older than ' . (FluxDiskTalkers::STALE_S / 60) . ' minutes counts as stale, because its collector writes every 5 seconds.">Who wakes each disk: ' . self::h($dt['why']) . ' ' . $page . '.</p>';
    }

    /** spin-down is off for this disk (its own delay or the default is Never): no wake can happen, so no "too early" and
     *  no measured rate; with a day of gaps, what turning it on would do at 15 min */
    private static function offVerdict(array $d, float $days, array $spin): array
    {
        $r = $d['delays'][0];
        $lo = min($r['be']['a_linear_lu'], $r['be']['b_idema']);
        $hi = max($r['be']['a_linear_lu'], $r['be']['b_idema']);
        // the default is said once above the table (spinNote); a disk's own Never is said here
        $own = $spin['own'] ? 'Its own delay is Never. ' : '';
        if ($days < 1) return ['off', $own . 'Never stops, so no wake to count; a day of history shows what turning spin-down on would do'];
        $rate = (float)$r['wakes_per_day'];
        $if = 'If it spun down after 15 min: ' . self::num($rate) . ' wakes a day';
        $be = sprintf('the break-even %s-%s', self::num($lo), self::num($hi));
        $max = self::num($r['net']['c_none']) . ' ' . FluxEcon::cur() . ' a year';
        if ($rate <= 0 && self::alwaysBusy($r)) return ['off', $own . 'In use in every 15 minutes of ' . self::num($days) . ' days: spin-down would not stop it, so turning it on saves nothing here'];
        if ($rate <= 0) return ['off', $own . "No quiet gap long enough to wake from in " . self::num($days) . " days: turning spin-down on would save about $max, with no wear"];
        if ($rate < $lo) return ['off', $own . "$if, below $be, so turning it on pays (up to about $max)"];
        if ($rate > $hi) return ['off', $own . "$if, above $be, so leaving it spinning costs less unless what keeps it busy moves"];
        return ['off', $own . "$if, between $be: the data cannot decide"];
    }

    /** what parity is and what it does to spin-down, said once above the disk table when a parity disk is listed ('' otherwise).
     *  Sources (read 2026-12-11): docs.unraid.net/unraid-os/using-unraid-to/manage-storage/array/overview/ ("Array write modes":
     *  read/modify/write = "only the parity drive and the target data drive spin up"; turbo write = "all drives"; a file is read from
     *  the drive that holds it) and .../array/array-health-and-maintenance/ ("Parity checks": all data disks are read and compared with
     *  the parity disk(s)). The consequence for parity (written with any data disk, so it wakes most often) follows from those lines
     *  and is worded as a consequence, not as a measurement. The write method is Unraid's own setting, read from var.ini. */
    public static function parityNote(array $disks, ?array $spin): string
    {
        $par = [];
        foreach ($disks as $d) if (FluxEngine::isParity((string)$d['name'])) $par[] = FluxEngine::diskLabel((string)$d['name']);
        if (!$par) return '';
        $wm = FluxSpinDown::writeMethod($spin['write_method'] ?? null);
        $set = $wm === null ? 'This page could not read the write method (Settings, Disk Settings, Tunable md_write_method).'
            : 'Write method set now: <b>' . self::h($wm) . '</b>' . ($wm === 'read/modify/write' ? ': a write spins up the data disk and parity only.' : (str_starts_with($wm, 'reconstruct') ? ': a write spins up every disk in the array.' : '.'));
        return '<div class="fc-par fc-muted"><p><b>' . self::h(implode(' and ', $par)) . ': the parity ' . (count($par) > 1 ? 'disks' : 'disk') . '.</b> Parity holds no files, only the data to rebuild a failed disk, so reading a file wakes the data disk that holds it and not parity. '
            . 'Every write to any data disk also writes parity, so parity wakes with whichever data disk is written.</p>'
            . '<ul><li>' . $set . ' Read/modify/write wakes the data disk and parity; reconstruct write ("turbo write") wakes all array disks.</li>'
            . '<li>A parity check or rebuild reads every disk.</li>'
            . '<li>So parity usually has the most spin-ups, and it never sleeps if something writes to the array regularly. Ex. appdata or docker.img on an array disk, or the mover.</li></ul></div>';
    }

    /** the one line about spin-down settings above the table; '' when every disk spins down */
    public static function spinNote(?array $spin, array $disks): string
    {
        if ($spin === null || !$disks) return '';
        $off = 0;
        $own = $ownOff = [];
        foreach ($disks as $d) {
            $n = (string)$d['name'];
            $e = FluxSpinDown::effective($spin, $n);
            if ($e['min'] === 0) { $off++; if ($e['own']) $ownOff[] = $n; }
            elseif ($e['own'] && $e['min'] !== null) $own[] = self::h($n) . ' ' . FluxSpinDown::label($e['min']);
        }
        if (!$off) return '';
        $def = FluxSpinDown::minutes($spin['default'] ?? null);
        $n = count($disks);
        $txt = '<b>Spin-down is off for ' . ($off === $n ? 'every hard disk' : "$off of $n hard disks") . '.</b> Default spin down delay: ' . ($def === null ? 'not set' : FluxSpinDown::label($def));
        $txt .= $own ? '; own delay: ' . implode(', ', $own) : ($off === $n && !$ownOff ? ', and no disk has a delay of its own' : '');
        if ($ownOff) $txt .= '; own delay Never: ' . self::h(implode(', ', $ownOff));
        return '<p class="fc-sd">' . $txt . '. A disk that never stops never wakes, so for those the Wake rate column says what would happen if it spun down after 15 minutes. '
            . 'Why it matters: a stopped 3.5-inch disk draws 0.3-1.2 W instead of 3-7 W spinning. Ex. set Settings > Disk Settings, Default spin down delay, to 30 minutes, or give one disk its own delay on its page under Main.</p>';
    }

    // ------------------------------------------------------------ Disk Talkers per disk: "Woke it" + "Awake time" under each verdict

    /** a Disk Talkers source as the page writes it: placeholders get short plain names */
    private static function src(string $n): string
    {
        if (str_starts_with($n, 'no source seen (idle')) return 'no file access';
        if (str_starts_with($n, 'no source seen (unattributed')) return 'unattributed access';
        return $n;
    }

    /** the kind shown next to a source: containers are the common case and stay unmarked (the status line says so) */
    private static function kind(string $k, string $n): string
    {
        return str_starts_with($n, 'no source seen') || $k === 'container' ? '' : FluxDiskTalkers::kindLabel($k, $n);
    }

    /** one disk's Disk Talkers entry: null = none for it */
    private static function dtOf(?array $dt, array $map, string $name): ?array
    {
        $id = $map[$name] ?? null;
        return $id !== null && isset($dt['disks'][$id]) ? $dt['disks'][$id] + ['via' => $id !== $name ? $id : ''] : null;
    }

    /** the status line: source, window, age and units, said once; then, when one source is the top user of most disks,
     *  one line naming it (the per-disk chips repeat it on every row, this says the pattern once) */
    private static function dtStatus(array $dt, array $rows = []): string
    {
        $span = $dt['period'] ? 'its last ' . self::h(FluxDiskTalkers::ago((int)$dt['period'])) : 'no history period yet';
        $o = '<p class="fc-dt"><b>Who uses each disk</b>, from Disk Talkers: inferred from file access over ' . $span
            . ', data ' . self::h(FluxDiskTalkers::ago((int)$dt['age'])) . ' old. A percentage is the share of the disk\'s awake time; names are containers unless marked (VM, host service, script). '
            . sprintf('<a href="%s">Open Disk Talkers</a>', FluxDiskTalkers::PageUrl) . '</p>';
        $lead = self::leadSource($rows);
        if ($lead !== null) {
            [$n, $k, $ps, $of] = $lead;
            $kl = self::kind($k, $n);
            $o .= '<p class="fc-dt-lead"><b>' . self::h($n) . '</b>' . ($kl !== '' ? ' (' . self::h($kl) . ')' : '') . ' is the top source on ' . count($ps) . ' of ' . $of . ' disks: '
                . self::num(min($ps), 0) . (min($ps) != max($ps) ? '-' . self::num(max($ps), 0) : '') . ' % of their awake time. Moving its data, or its schedule, changes the most disks.</p>';
        }
        return $o;
    }

    /** the named source that is the top user (largest awake-time share) of more than half the disks Disk Talkers has an
     *  entry for, at least 3 of them: [name, kind, [disk => percent], disks with an entry]; null when none is. More than
     *  half means at most one source can qualify, so there are no ties to break. */
    public static function leadSource(array $rows): ?array
    {
        $top = [];
        $of = 0;
        $counted = [];
        foreach ($rows as $disk => $e) {
            if ($e === null) continue;
            // the members of a pool share one Disk Talkers record (via = its id): one record is one vote, not one per member
            $rec = ($e['via'] ?? '') !== '' ? (string)$e['via'] : (string)$disk;
            if (isset($counted[$rec])) continue;
            $counted[$rec] = true;
            $of++;
            $t = $e['awake'][0] ?? null;
            if ($t === null || self::src((string)$t[0]) !== $t[0]) continue;   // "no file access" is not a source to move
            $top[$t[0]] ??= [$t[0], (string)$t[1], [], 0];
            $top[$t[0]][2][$disk] = (float)$t[2];
        }
        foreach ($top as $t) if (count($t[2]) >= 3 && count($t[2]) * 2 > $of) { $t[3] = $of; return $t; }
        return null;
    }

    /** a source chip with its share as a bar behind the text */
    private static function chip(string $n, string $k, float $p): string
    {
        $s = self::src($n);
        $kl = self::kind($k, $n);
        return '<span class="fc-dtc' . ($s !== $n ? ' fc-dtc-none' : '') . '" style="--p:' . (int)round(max(0, min(100, $p))) . '%">' . self::h($s)
            . ($kl !== '' ? ' <span class="fc-dtc-k">' . self::h($kl) . '</span>' : '') . ' <b>' . self::num($p, 0) . ' %</b></span>';
    }

    private static function triggersTxt(array $e): string
    {
        $total = array_sum(array_column($e['triggers'], 2));
        $t = [];
        foreach (array_slice($e['triggers'], 0, 3) as [$n, $k, $c]) {
            $kl = self::kind($k, $n);
            $t[] = self::h(self::src($n)) . ($kl !== '' ? ' <span class="fc-dtc-k">' . self::h($kl) . '</span>' : '') . ' <b>' . $c . ' of ' . $total . '</b>';
        }
        return implode(', ', $t);
    }

    /** per disk, under the verdict: "Woke it" (the sources that started its recent spin-ups, with "N of M") and
     *  "Awake time" (a chip per source with its share); with spin-down off "Busy with" only, since no spin-up then comes from a waker */
    private static function cellA(?array $e, bool $off): string
    {
        if ($e === null) return '<div class="fc-dtw fc-muted">Disk Talkers: no entry for this disk (it watches disks with a mounted file system; parity has none).</div>';
        // divs, not dl: Unraid's stylesheets lay out dl/dt/dd as its settings form grid
        $o = '<div class="fc-dtw">';
        if ($e['triggers'] && !$off) $o .= '<div class="fc-dtw-r"><span class="fc-dtw-k">Woke it</span><span>' . self::triggersTxt($e) . ' <span class="fc-muted">of its recent spin-ups</span></span></div>';
        $c = [];
        foreach (array_slice($e['awake'], 0, 3) as [$n, $k, $p]) if ($p >= 0.5) $c[] = self::chip($n, $k, $p);
        $o .= '<div class="fc-dtw-r"><span class="fc-dtw-k">' . ($off ? 'Busy with' : 'Awake time') . '</span><span>' . ($c ? implode(' ', $c) : '<span class="fc-muted">no access recorded</span>') . '</span></div>';
        if ($e['via'] !== '') $o .= '<div class="fc-muted">' . (($e['kind'] ?? '') === 'pool' ? 'Disk Talkers counts the pool ' . self::h($e['via']) . ' as one disk; these numbers are for the whole pool.' : 'Disk Talkers calls this disk ' . self::h($e['via']) . '.') . '</div>';
        return $o . '</div>';
    }

    public static function html(?array $s, bool $enabled, bool $running, ?array $dt = null, array $map = [], ?array $spin = null): string
    {
        $o = ['<section class="fc-hist fc-scope" aria-labelledby="fc-hist-h"><h3 class="fc-h" id="fc-hist-h">Background history</h3>'];
        $btn = '<button type="button" id="fc-hist-toggle" data-on="' . ($enabled ? '0' : '1') . '">' . ($enabled ? 'Turn background history off' : 'Turn background history on') . '</button>'
            . ' <span id="fc-hist-msg" role="status"></span>';
        if (!$enabled) {
            $o[] = '<p>Background history is off. With it on, Flux Capacitor samples once a minute what wakes nothing (disk I/O counters, spin state, interrupts, package C-states) and keeps 14 days: 30 seconds show a moment, 24 hours a daily pattern, 14 days the real one. ' . $btn . '</p></section>';
            return implode("\n", $o);
        }
        if ($s === null || $s['samples'] < 2) {
            $o[] = '<p>' . ($running ? 'Collecting: one sample a minute; the first numbers appear here after a few minutes.' : 'Not running yet: it starts with the plugin and at every boot.') . ' ' . $btn . '</p></section>';
            return implode("\n", $o);
        }
        $days = (float)$s['days'];
        $span = $days >= 1 ? self::num($days) . ' days' : ($days * 24 >= 1 ? self::num($days * 24) . ' hours' : max(1, (int)round($days * 1440)) . ' minutes');
        $o[] = '<p class="fc-hist-cov"><b>Based on ' . $span . ' of data</b> (' . self::num((float)$s['coverage_pct'], 0) . ' % of the minutes sampled, '
            . self::h($s['samples']) . ' samples, from ' . self::h(date('Y-m-d H:i', (int)$s['window'][0])) . ').'
            . ($days < 1 ? ' Less than a day is a start; a day shows the daily pattern, 14 days the real one.' : ($days < 7 ? ' A week or two shows the weekly pattern too.' : ''))
            . ($s['last_snapshot'] ? ' Saved to the flash drive ' . self::h(date('Y-m-d H:i', (int)$s['last_snapshot'])) . ($s['snapshot_bytes'] ? ' (' . self::h(number_format((int)$s['snapshot_bytes'])) . ' bytes, once a day and when the array stops)' : '') . '.' : '')
            . (($s['snapshot_failed'] ?? null) ? ' <b>The last save to the flash drive failed</b> (' . self::h(date('Y-m-d H:i', (int)$s['snapshot_failed'])) . '; is the flash drive full or read-only?); it is tried again every 15 minutes.' : '')
            . ' ' . $btn . '</p>';
        // the numbers end at the last sample: a sampler that stopped is said, and its dead time is not counted as quiet
        if (($s['stale_s'] ?? 0) > FluxHistory::GAP_S) {
            $o[] = '<p class="fc-hist-stale"><b>No sample for ' . self::h(FluxDiskTalkers::ago((int)$s['stale_s'])) . '</b> (last one '
                . self::h(date('Y-m-d H:i', (int)$s['last_ts'])) . '): the numbers below end there. '
                . ($running ? 'The sampler is running; it writes once a minute, so this clears with its next sample.' : 'The sampler is not running: turning background history off and on starts it again.') . '</p>';
        }
        // a parity check or rebuild keeps every disk busy: its time and its spin-ups are left out of the rates below, and said so
        if (($s['resync_s'] ?? 0) > 0) {
            $when = implode(', ', array_map(fn($r) => date('Y-m-d H:i', (int)$r[0]) . ' to ' . date('Y-m-d H:i', (int)$r[1]), $s['resync']));
            $o[] = '<p class="fc-hist-resync"><b>Parity check or rebuild left out: ' . self::h(self::num($s['resync_s'] / 3600.0)) . ' h</b> (' . self::h($when)
                . '). Every disk is busy for the whole check, which says nothing about what wakes them, so that time and the spin-ups in it are not counted in "Spin-ups a day" or the wake rates below.</p>';
        }
        if ($s['disks']) {
            $o[] = self::spinNote($spin, $s['disks']);
            $pn = self::parityNote($s['disks'], $spin);
            if ($pn !== '') $o[] = $pn;
            $fresh = $dt !== null && $dt['state'] === 'ok';
            $rows = [];
            if ($fresh) foreach ($s['disks'] as $d) $rows[(string)$d['name']] = self::dtOf($dt, $map, (string)$d['name']);
            $note = self::dtHtml($dt, $s['disks'], $rows);
            if ($note !== '') $o[] = $note;
            $o[] = '<div class="fc-tablewrap"><table class="fc-table fc-hist-t"><caption class="fe-vh">Hard disks: wake rate against the break-even</caption><thead><tr>'
                . '<th scope="col">Disk</th><th scope="col">Drive</th><th scope="col" class="fe-num">Minutes with I/O</th><th scope="col" class="fe-num">Spin-ups a day</th><th scope="col">Wake rate</th></tr></thead><tbody>';
            foreach ($s['disks'] as $d) {
                $sp = $spin === null ? null : FluxSpinDown::effective($spin, (string)$d['name']);
                [$cls, $txt] = self::verdict($d, $days, $sp);
                $who = $fresh ? self::cellA($rows[(string)$d['name']], $sp !== null && $sp['min'] === 0) : '';
                $p = $d['profile'];
                $drive = self::h($p['name']) . ' <span class="fc-muted">(' . self::h(number_format($p['price_eur'], 0)) . ' ' . self::h(FluxEcon::cur()) . ')</span>';
                $o[] = '<tr><td>' . self::h(FluxEngine::diskLabel((string)$d['name'])) . '</td><td>' . $drive . '</td><td class="fe-num">' . self::h($d['minutes_with_io']) . '</td><td class="fe-num">'
                    . self::num((float)$d['spinups_per_day']) . '</td><td><span class="fc-hv fc-hv-' . $cls . '">' . self::h(['good' => 'Spin-down pays', 'bad' => 'Find the waker', 'open' => 'Cannot decide', 'wait' => 'Too early', 'off' => 'Spin-down off', 'busy' => 'Always busy'][$cls]) . '</span> ' . self::h($txt) . '.' . $who . '</td></tr>';
            }
            $o[] = '</tbody></table></div>';
            foreach ($s['disks'] as $d) {
                $rows = [];
                foreach ($d['delays'] as $r) {
                    $rows[] = [$r['delay_min'] . ' min', self::num((float)$r['wakes_per_day']), self::num((float)$r['kwh_year']) . ' kWh (' . self::num((float)$r['energy_eur']) . ' ' . FluxEcon::cur() . ')',
                        self::num((float)$r['net']['a_linear_lu']), self::num((float)$r['net']['b_idema']), self::num((float)$r['net']['c_none']),
                        self::num((float)$r['be']['a_linear_lu']) . ' / ' . self::num((float)$r['be']['b_idema'])];
                }
                $o[] = '<details class="fe-more"><summary>' . self::h(FluxEngine::diskLabel((string)$d['name'])) . ': what each spin-down delay would mean</summary>'
                    . FluxPage::table(['Delay', 'Wakes a day', 'Energy saved a year', 'Net ' . FluxEcon::cur() . '/year: wear as load/unload rating', 'IDEMA example', 'No wear', 'Break-even wakes a day (rating / IDEMA)'], $rows)
                    . '<p class="fc-muted">From the measured gaps between accesses: a gap longer than the delay means a spin-down and a wake. Positive net = spin-down wins. Electricity '
                    . self::h(FluxEcon::kwhPrice() . ' ' . FluxEcon::cur() . '/kWh (' . (FluxEcon::kwhIsDefault() ? FluxEcon::KWH_SOURCE . '; set your own below' : 'your setting') . ')') . '. Wear readings: the drive price over its load/unload rating per wake; the IDEMA R2-98 example (300 starts a month add 0.15 % per 1000 h), taken as linear; none (no field study measures a wear effect of spin-ups). '
                    . 'Drive: ' . self::h($d['profile']['name']) . ', ' . self::h($d['profile']['price_src']) . ', idle ' . self::h($d['profile']['p_idle_w']) . ' W, standby ' . self::h($d['profile']['p_standby_w']) . ' W.'
                    . ' <a href="/plugins/unraid-flux-capacitor/include/export.php?export=' . rawurlencode($d['name']) . '" download="flux-gaps-' . self::h($d['name']) . '.json">Download the access times</a> (JSON for model.py).</p></details>';
            }
        }
        $line = [];
        if ($s['irq_median'] !== null) $line[] = 'interrupts: median ' . self::num((float)$s['irq_median'], 0) . ' per second over ' . self::h($s['hours']) . ' hours';
        if ($s['residency']) {
            $r = [];
            foreach ($s['residency'] as $k => $v) if ($v >= 0.05) $r[] = $k . ' ' . self::num((float)$v) . ' %';
            $line[] = 'package C-states, average of the hours: ' . ($r ? implode(', ', $r) : 'none deeper than C0');
        }
        if ($line) $o[] = '<p class="fc-muted">' . self::h(ucfirst(implode('; ', $line))) . '.</p>';
        $o[] = '</section>';
        return implode("\n", $o);
    }
}
