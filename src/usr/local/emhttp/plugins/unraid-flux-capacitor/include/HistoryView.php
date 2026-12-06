<?php
/* HistoryView.php - the "Background history" block of the page: coverage ("based on N days"), per hard disk the wake
 * rate scored against the per-drive break-even (catalog S10: score the wake rate, not the setting), what each spin-down
 * delay would mean (spin-vs-wear/model.py scenarios a_linear_lu, b_idema, c_none via Wear.php), the export for model.py,
 * interrupts and package residency over the window, and the on/off switch. Text from facts goes through h().
 * PHP 8.2 compatible. */
declare(strict_types=1);
require_once __DIR__ . '/History.php';
require_once __DIR__ . '/DiskTalkers.php';

final class FluxHistoryView
{
    private static function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    private static function num(float $x, int $d = 1): string
    {
        return is_infinite($x) ? 'never' : number_format($x, $x != 0 && abs($x) < 10 ? $d : 0);
    }

    /** the verdict on one disk's wake rate at a 15 min delay: [class, sentence] */
    public static function verdict(array $d, float $days): array
    {
        $r = $d['delays'][0];
        $lo = min($r['be']['a_linear_lu'], $r['be']['b_idema']);
        $hi = max($r['be']['a_linear_lu'], $r['be']['b_idema']);
        $seen = $d['spinups'] > 0;
        $rate = $seen ? $d['spinups_per_day'] : $r['wakes_per_day'];
        $what = $seen ? sprintf('%s spin-ups a day seen', self::num($rate)) : sprintf('%s wakes a day if it spun down after 15 min', self::num($rate));
        $be = sprintf('break-even %s (wear as load/unload rating) to %s (IDEMA example) wakes a day', self::num($r['be']['a_linear_lu']), self::num($r['be']['b_idema']));
        if ($days < 1) {
            return ['wait', "$what; less than a day of data is too little to judge"];
        }
        if ($rate <= 0) {
            return ['good', sprintf('no wake in %s days: spin-down would save about %s %s a year, with no wear to pay for', self::num($days), self::num($r['net']['c_none']), FluxEcon::cur())];
        }
        if ($rate < $lo) {
            return ['good', "$what: below the $be, so spin-down pays under every wear reading"];
        }
        if ($rate > $hi) {
            return ['bad', "$what: above the $be. Spinning costs less, but something wakes this disk " . self::num($rate) . " times a day: find it (a container, a scan, a backup) before you change the setting"];
        }
        return ['open', "$what: between the $be. The data cannot decide; the most spin-down saves here is about " . self::num($r['net']['c_none']) . ' ' . FluxEcon::cur() . ' a year'];
    }

    /** a hard disk in the table wakes: spin-ups were seen, or it would wake at a 15 min delay */
    public static function anyWakes(array $disks): bool
    {
        foreach ($disks as $d) {
            if ((float)($d['spinups_per_day'] ?? 0) > 0 || (float)($d['delays'][0]['wakes_per_day'] ?? 0) > 0) return true;
        }
        return false;
    }

    /** the one line about Disk Talkers above the wake-rate table (once per page); '' when there is nothing to say */
    public static function dtHtml(?array $dt, array $disks): string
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
        if ($dt['state'] === 'ok') {
            $span = $dt['period'] ? 'over its last ' . self::h(FluxDiskTalkers::ago((int)$dt['period'])) : 'no history period yet';
            return '<p class="fc-dt" title="Disk Talkers infers the source from the file access it saw when a disk spun up; Flux Capacitor did not measure it. Ex. &quot;started with plex (container) 2 of 3&quot; = in 2 of the 3 newest spin-ups Disk Talkers kept, plex opened files on the disk first; &quot;its awake time plex (container) 60 %&quot; = plex used the disk for 60 % of the time it was spun up.">'
                . 'Who wakes each disk, as Disk Talkers attributes it (inferred from file access, ' . $span . '; its data is ' . self::h(FluxDiskTalkers::ago((int)$dt['age'])) . ' old). ' . $page . '.</p>';
        }
        return '<p class="fc-dt fc-dt-warn" title="Flux Capacitor names a waker only from fresh Disk Talkers data; it never guesses one. Ex. data older than ' . (FluxDiskTalkers::STALE_S / 60) . ' minutes counts as stale, because its collector writes every 5 seconds.">Who wakes each disk: ' . self::h($dt['why']) . ' ' . $page . '.</p>';
    }

    /** the per-disk line from Disk Talkers ('' unless its data is fresh) */
    public static function whoHtml(?array $dt, array $map, string $name): string
    {
        if ($dt === null || $dt['state'] !== 'ok') return '';
        $id = $map[$name] ?? null;
        if ($id === null || !isset($dt['disks'][$id])) {
            return '<br><span class="fc-dt-who fc-muted">Disk Talkers has no entry for this disk (it watches disks with a mounted file system; parity has none).</span>';
        }
        $d = $dt['disks'][$id];
        $lab = fn($n, $k) => self::h($n) . (FluxDiskTalkers::kindLabel($k, $n) !== '' ? ' (' . self::h(FluxDiskTalkers::kindLabel($k, $n)) . ')' : '');
        $parts = [];
        if ($d['triggers']) {
            $total = array_sum(array_column($d['triggers'], 2));
            $t = [];
            foreach (array_slice($d['triggers'], 0, 3) as [$n, $k, $c]) $t[] = $lab($n, $k) . ' ' . $c . ' of ' . $total;
            $parts[] = 'the spin-ups it kept started with ' . implode(', ', $t);
        }
        if ($d['awake']) {
            $t = [];
            foreach (array_slice($d['awake'], 0, 3) as [$n, $k, $p]) if ($p >= 0.5) $t[] = $lab($n, $k) . ' ' . self::num($p, 0) . ' %';
            if ($t) $parts[] = 'its awake time ' . implode(', ', $t);
        }
        $via = $id !== $name ? ' (as ' . self::h($id) . ')' : '';
        return '<br><span class="fc-dt-who">Disk Talkers' . $via . ': ' . ($parts ? implode('; ', $parts) : 'no spin-up or access recorded in its window') . '.</span>';
    }

    public static function html(?array $s, bool $enabled, bool $running, ?array $dt = null, array $map = []): string
    {
        $o = ['<section class="fc-hist fc-scope" aria-labelledby="fc-hist-h"><h3 class="fc-h" id="fc-hist-h">Background history</h3>'];
        $btn = '<button type="button" id="fc-hist-toggle" data-on="' . ($enabled ? '0' : '1') . '">' . ($enabled ? 'Turn background history off' : 'Turn background history on') . '</button>';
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
            . ' ' . $btn . '</p>';
        if ($s['disks']) {
            $note = self::dtHtml($dt, $s['disks']);
            if ($note !== '') $o[] = $note;
            $o[] = '<div class="fc-tablewrap"><table class="fc-table fc-hist-t"><caption class="fe-vh">Hard disks: wake rate against the break-even</caption><thead><tr>'
                . '<th scope="col">Disk</th><th scope="col">Drive</th><th scope="col" class="fe-num">Minutes with I/O</th><th scope="col" class="fe-num">Spin-ups a day</th><th scope="col">Wake rate</th></tr></thead><tbody>';
            foreach ($s['disks'] as $d) {
                [$cls, $txt] = self::verdict($d, $days);
                $p = $d['profile'];
                $drive = self::h($p['name']) . ' <span class="fc-muted">(' . self::h(number_format($p['price_eur'], 0)) . ' ' . self::h(FluxEcon::cur()) . ')</span>';
                $o[] = '<tr><td>' . self::h($d['name']) . '</td><td>' . $drive . '</td><td class="fe-num">' . self::h($d['minutes_with_io']) . '</td><td class="fe-num">'
                    . self::num((float)$d['spinups_per_day']) . '</td><td><span class="fc-hv fc-hv-' . $cls . '">' . self::h(['good' => 'Spin-down pays', 'bad' => 'Find the waker', 'open' => 'Cannot decide', 'wait' => 'Too early'][$cls]) . '</span> ' . self::h($txt) . '.' . self::whoHtml($dt, $map, (string)$d['name']) . '</td></tr>';
            }
            $o[] = '</tbody></table></div>';
            foreach ($s['disks'] as $d) {
                $rows = [];
                foreach ($d['delays'] as $r) {
                    $rows[] = [$r['delay_min'] . ' min', self::num((float)$r['wakes_per_day']), self::num((float)$r['kwh_year']) . ' kWh (' . self::num((float)$r['energy_eur']) . ' ' . FluxEcon::cur() . ')',
                        self::num((float)$r['net']['a_linear_lu']), self::num((float)$r['net']['b_idema']), self::num((float)$r['net']['c_none']),
                        self::num((float)$r['be']['a_linear_lu']) . ' / ' . self::num((float)$r['be']['b_idema'])];
                }
                $o[] = '<details class="fe-more"><summary>' . self::h($d['name']) . ': what each spin-down delay would mean</summary>'
                    . FluxPage::table(['Delay', 'Wakes a day', 'Energy saved a year', 'Net ' . FluxEcon::cur() . '/year: wear as load/unload rating', 'IDEMA example', 'No wear', 'Break-even wakes a day (rating / IDEMA)'], $rows)
                    . '<p class="fc-muted">From the measured gaps between accesses: a gap longer than the delay means a spin-down and a wake. Positive net = spin-down wins. Electricity '
                    . self::h(FluxEcon::kwhPrice() . ' ' . FluxEcon::cur() . '/kWh (' . (FluxEcon::kwhIsDefault() ? 'EU average, Eurostat 2025-S2; set your own below' : 'your setting') . ')') . '. Wear readings: the drive price over its load/unload rating per wake; the IDEMA R2-98 example (300 starts a month add 0.15 % per 1000 h), taken as linear; none (no field study measures a wear effect of spin-ups). '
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
