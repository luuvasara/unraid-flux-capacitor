<?php
/* LayoutE.php - the result of a check (2026.12.05e; layouts B + C, chosen by the user 2026-12-05):
 *   1. the answer in one sentence (draw, deepest package state, what holds it), the headline readings under it,
 *   2. a waterfall of where the watts go (measured total -> each reading -> "no reading"); every part with causes is a
 *      button that filters the table below to them, with "saves now" chips beside it,
 *   3. a sortable table, one row per cause (where, status, saves now, effort, undo), each row opening the full finding
 *      (FluxPage::card: evidence, effect, verdict, why, worth it, fix via + How to apply, care label, sources),
 *   4. spin-down economics, the board and slot map, what the measurement clears, notes, what was not checked.
 * It reads the engine's stack() only, keyed on rule ids, item kinds and PCI addresses (never on title text):
 * remainder.parts, finding rule/bdf/item_kind/effort/risk/effect.swap_w, slotmap[].bdf. FluxPage::stackHtml() calls it;
 * FluxGlossary::mark() then turns terms into popover buttons and Unraid page names into links. Every text from facts and
 * rules goes through FluxPage::h(). Behaviour (filter, expand, sort) is in assets/flux.js. */
declare(strict_types=1);

final class FluxLayoutE
{
    /** effort label and sort rank per rule "effort" value */
    public const EFFORT = ['unraid_setting' => ['Unraid setting', 1], 'workload_change' => ['Container or VM change', 2],
        'existing_plugin' => ['Plugin from Apps', 2], 'bios_change' => ['BIOS setting', 3], 'boot_param_or_go' => ['Driver option, reboot', 3],
        'vendor_firmware' => ["Maker's firmware update", 4], 'hardware_swap' => ['Hardware change', 5]];
    /** rules whose finding is about the CPU package, whatever their layer */
    private const CPU_RULES = ['bios-pkg-limit', 'bios-owns-aspm', 'workload-holds-package', 'workload-residue', 'wakeup-rate-high', 'vm-running',
        'governor-performance', 'idle-states-disabled', 'amd-chiplet-floor', 'sata-lpm-off', 'sata-lpm-hotplug', 'sata-hotplug-enclosure', 'nvidia-p0'];
    /** short fix names for the waterfall chips, per rule */
    private const FIX = ['workload-holds-package' => 'Quiet the busy workload', 'bios-pkg-limit' => 'Allow deeper package states in the BIOS',
        'spindown-never' => 'Turn on disk spin-down', 'hba-no-l1' => 'Replace the card', 'hba-unknown-aspm' => 'Replace the card',
        'empty-pool' => 'Remove the empty pool SSD', 'wol-on' => 'Turn off Wake-on-LAN', 'sata-lpm-off' => 'SATA link power management on',
        'bios-owns-aspm' => 'Hand ASPM to Linux in the BIOS', 'nvme-no-l1' => 'NVMe link power saving',
        'nvme-port-aspm-off' => "ASPM on for the drive's root port in the BIOS", 'nvme-l1-off' => "ASPM on for the drive's link",
        'realtek-port-no-aspm' => "ASPM on for the NIC's root port in the BIOS", 'sata-onboard-port-aspm-off' => "ASPM on for the controller's root port in the BIOS"];

    /** a per-disk saving: a range [lo, hi] for a quiet disk, one number when the background history measured the gaps
     *  (Engine sets eur_year as a float then; before 2026.12.06a this crashed the page with a day of history) */
    public static function eurYear($v): string
    {
        if (is_array($v) && is_numeric($v[0] ?? null) && is_numeric($v[1] ?? null)) return round((float)$v[0]) . '-' . round((float)$v[1]) . ' ' . FluxEcon::cur() . '/year';
        if (is_numeric($v)) return round((float)$v) . ' ' . FluxEcon::cur() . '/year';
        return '-';
    }

    private static function h($s): string
    {
        return FluxPage::h($s);
    }

    /** "8-20 W", "5 W", or $none */
    public static function w(?array $r, string $none = ''): string
    {
        if (!$r) return $none;
        [$a, $b] = [(int)round((float)$r[0]), (int)round((float)$r[1])];
        return ($a === $b ? "$a" : "$a-$b") . ' W';
    }

    /** the waterfall's parts: the engine's remainder.parts as [key, label, [min,max], line, bdf] */
    public static function parts(array $r): array
    {
        return array_map(fn($p) => ['key' => (string)$p['key'], 'label' => $p['key'] === 'card' ? self::cardLabel((string)$p['label']) : (string)$p['label'],
            'w' => [(float)$p['w_min'], (float)$p['w_max']], 'line' => (string)($p['line'] ?? ''), 'bdf' => $p['bdf'] ?? null,
            'declared' => !empty($p['declared']), 'over_w' => isset($p['over_w']) ? (float)$p['over_w'] : null], $r['parts'] ?? []);
    }

    /** a card's bar label: the first three words without vendor noise ("Broadcom / LSI SAS2008 card") */
    public static function cardLabel(string $l): string
    {
        $dev = trim((string)preg_replace('/\s+/', ' ', (string)preg_replace('/\[[^]]*\]|PCI-Express|Fusion-MPT|SAS-2|Controller|Co\.,? Ltd\.?|Corporation|Technology Inc\.|\bcard$/', '', $l)));
        return implode(' ', array_slice(explode(' ', $dev), 0, 4)) . ' card';
    }

    /** which waterfall part a finding belongs to: package findings to the CPU, device findings to their device's part,
     * disk findings to the hard disks, power supply findings to the PSU loss, the rest to "no reading" */
    public static function partOf(array $f, string $group, array $parts): string
    {
        $keys = array_column($parts, 'key');
        $bdf = ($f['bdf'] ?? '') !== '' ? FluxEngine::bdfKey((string)$f['bdf']) : null;
        $k = match (true) {
            $group === 'floor' || in_array($f['rule'], self::CPU_RULES, true) => 'cpu',
            ($f['item_kind'] ?? null) === 'nvme' => 'nvme',
            $bdf !== null && in_array($bdf, array_map(fn($p) => $p['bdf'] !== null ? FluxEngine::bdfKey((string)$p['bdf']) : '', $parts), true) => 'card',
            $f['rule'] === 'empty-pool' => 'ssd',
            $group === 'disks' => 'hdd',
            in_array('PSU1', $f['catalog'] ?? [], true) => 'psu',
            default => 'rest',
        };
        return in_array($k, $keys, true) ? $k : 'rest';
    }

    /** watts a fix saves on its own today, and a note: the limiting blocker's worth; a waiting blocker 0 W (or a card's own
     * draw when the engine prices a swap); spin-down from the quiet disks' kWh/year; a device's own watts */
    public static function savesNow(array $f, string $group, array $st): array
    {
        if (!empty($f['worth']['none'])) {
            return [[0, 0], 'nothing left to change on this unit'];
        }
        if (!empty($f['worth']['floor_shared'])) {   // another blocker with nothing left to change holds the same cap
            return [[0, 0], 'a part with nothing left to change holds the same cap'];
        }
        if ($group === 'floor') {
            return isset($f['worth']['w_min']) ? [[$f['worth']['w_min'], $f['worth']['w_max']], 'moves the package from ' . ($f['effect']['cap'] ?? '?') . ' to ' . ($f['worth']['to'] ?? 'the next cap')] : [null, ''];
        }
        if ($group === 'waiting') {
            $sw = $f['effect']['swap_w'] ?? null;
            return is_array($sw) ? [$sw, "the card's own draw; the sleep-state gain waits"] : [[0, 0], 'waits for the blocker above'];
        }
        if ($f['rule'] === 'spindown-never' && isset($st['economics']['quiet']['kwh_year'])) {
            $k = $st['economics']['quiet']['kwh_year'];
            return [[$k[0] / 8.76, $k[1] / 8.76], sprintf('%d-%d kWh/year from the disks that were quiet', $k[0], $k[1])];
        }
        return is_array($f['effect']['watts'] ?? null) ? [$f['effect']['watts'], ''] : [null, ''];
    }

    /** slot or socket from the engine's slot map: "PCIEX1_1 (chipset)", "CPU lanes, 01:00.0", or by group */
    public static function where(array $f, string $group, array $slotmap): string
    {
        if (($f['bdf'] ?? null) !== null && $f['bdf'] !== '') {
            $b = FluxEngine::bdfKey((string)$f['bdf']);
            foreach ($slotmap as $s) {
                if (($s['bdf'] ?? null) !== $b) continue;
                $side = $s['side'] === 'not stated' ? '' : $s['side'];
                return $s['slot'] !== null && $s['slot'] !== '' ? $s['slot'] . ($side !== '' ? " ($side)" : '') : ($side !== '' ? "$side lanes, $b" : $b);
            }
            return $b;
        }
        return match ($group) { 'floor' => 'CPU package', 'disks' => 'Array disks', default => '' };
    }

    /** short name for a finding: the device without vendor noise, then the problem */
    public static function name(array $f): string
    {
        if (preg_match('/^(.*?) \(([0-9a-f]{2}:[0-9a-f]{2}\.[0-9a-f])\): (.*)$/i', $f['title'], $m)) {
            $dev = trim(preg_replace('/\s+/', ' ', preg_replace('/\[[^]]*\]|PCI-Express|Fusion-MPT|SAS-2|Controller|Co\.,? Ltd\.?|Corporation|Technology Inc\.|Serial ATA AHCI/', '', $m[1])));
            return implode(' ', array_slice(explode(' ', $dev), 0, 4)) . ': ' . $m[3];
        }
        return $f['title'];
    }

    /** the one-sentence answer (empty when the check has neither a wall reading nor a measured package state) */
    public static function answer(array $facts, array $st): string
    {
        $r = $st['remainder'];
        $s = '';
        if ($r && !empty($r['other']) && !empty($r['overshoot']) && $r['other_w'] > ($r['overshoot']['ups_high_w'] ?? INF)) {
            $s = 'The UPS reads about <b>' . self::h(round((float)$r['wall_w'])) . ' W</b>, less than the ' . self::h(FluxEngine::wNum((float)$r['other_w'])) . ' W you declared for other devices on it, so this server\'s share cannot be worked out. ';
        } elseif ($r && !empty($r['other'])) {
            $s = 'This server draws about <b>' . self::h(round((float)$r['server_w'])) . ' W</b>: the UPS reads ' . self::h(round((float)$r['wall_w'])) . ' W, and ' . self::h(FluxEngine::wNum((float)$r['other_w'])) . ' W of it are other devices you declared. ';
        } elseif ($r) {
            $s = 'This server draws about <b>' . self::h(round((float)$r['wall_w'])) . ' W</b>. ';
        }
        $lim = array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'limiting'))[0] ?? null;
        $deep = $st['measured_deepest'];
        if ($lim && $deep !== null) {
            $irq = $facts['interrupts']['total_per_s'] ?? null;
            $why = match (true) {
                $lim['rule'] === 'workload-holds-package' && is_numeric($irq) => 'the workload wakes it ' . number_format((float)$irq) . ' times a second',
                $lim['rule'] === 'bios-pkg-limit' => 'the BIOS does not allow anything deeper',
                default => lcfirst($lim['title']),
            };
            $s .= 'The CPU package never sleeps deeper than <b>' . self::h($deep) . '</b>: ' . self::h($why) . '.';
        } elseif ($deep !== null) {
            $s .= 'The CPU package reached <b>' . self::h($deep) . '</b>.';
        }
        if ($r) {
            $s .= ' The readings explain ' . self::w($r['explained_w']) . '; ' . self::w($r['unattributed_w']) . ' have no reading.';
        }
        return trim($s);
    }

    public static function render(array $facts, array $st, ?string $taken = null): string
    {
        $o = [];
        $o[] = '<p class="fc-when">' . ($taken ?? '') . '</p>';
        $a = self::answer($facts, $st);
        if ($a !== '') $o[] = '<p class="fe-answer fc-scope">' . $a . '</p>';
        $o[] = '<div class="fc-head">';
        foreach (FluxRender::headline($facts, $st) as $l) $o[] = '<p>' . self::h($l) . '</p>';
        $o[] = '</div>';
        // the causes in stack order: limiting, waiting, disks, draw
        $causes = [];
        foreach ($st['blockers'] as $b) $causes[] = [$b, $b['status'] === 'limiting' ? 'floor' : 'waiting'];
        foreach ($st['disk'] as $b) $causes[] = [$b, 'disks'];
        foreach ($st['box'] as $b) $causes[] = [$b, 'draw'];
        $parts = $st['remainder'] ? self::parts($st['remainder']) : [];
        $lim = null;
        foreach ($causes as $i => [$f, $g]) {
            [$now, $note] = self::savesNow($f, $g, $st);
            $causes[$i] = ['f' => $f, 'g' => $g, 'now' => $now, 'note' => $note, 'part' => self::partOf($f, $g, $parts), 'n' => $i + 1];
            if ($g === 'floor') $lim ??= $causes[$i];
        }
        if ($parts) $o[] = self::waterfall($st['remainder'], $parts, $causes);
        if ($st['unexplained_pkg']) {
            $u = $st['unexplained_pkg'];
            $li = '';
            foreach ($u['evidence'] as $e) $li .= '<li>' . self::h($e) . '</li>';
            $o[] = '<div class="fc-card fc-lim"><p class="fc-tag">Not explained</p><p class="fc-title">' . self::h($u['title']) . '</p><ul>' . $li
                . '</ul><p><b>Candidates:</b> ' . self::h($u['candidates']) . '</p><p><b>Test:</b> ' . self::h($u['test']) . '</p></div>';
        }
        if ($causes) {
            $o[] = self::table($causes, $st, $lim);
        } else {
            $o[] = '<p class="fc-ok">' . self::h($st['measured_deepest'] !== null && FluxEcon::idx($st['measured_deepest']) >= FluxEcon::idx('PC6')
                ? 'Nothing holds the package: it reached ' . $st['measured_deepest'] . ', and no disk or draw finding.' : 'No cause found in the readings available.') . '</p>';
        }
        $o[] = self::extras($facts, $st);
        return implode("\n", $o);
    }

    private static function fixName(array $c): string
    {
        return self::FIX[$c['f']['rule']] ?? ('Fix ' . $c['n']);
    }

    private static function waterfall(array $r, array $parts, array $causes): string
    {
        $wall = (float)$r['wall_w'];
        $o = ['<section class="fe-wf" aria-labelledby="fe-wf-h"><h3 class="fc-h" id="fe-wf-h">Where the ' . self::h(round($wall)) . ' W go</h3>'];
        $o[] = '<p class="fc-muted fe-key">Each bar starts where the one above ends, so together they make the measured total. Solid: the low end of the reading; lighter: up to the high end. Choose a part to list only its causes in the table below.</p>';
        $o[] = '<div class="fe-chart">';
        $o[] = '<div class="fe-axis" aria-hidden="true"><span>0 W</span><span>' . self::h(round($wall / 2)) . ' W</span><span>' . self::h(round($wall)) . ' W</span></div>';
        $o[] = '<div class="fe-row fe-total"><span class="fe-label">Measured at the wall or UPS</span><span class="fe-track" aria-hidden="true"><span class="fe-bar" style="left:0;width:100%"></span></span><span class="fe-val">' . self::h(round($wall)) . ' W</span><span class="fe-fix"></span></div>';
        $cum = 0.0;
        foreach ($parts as $p) {
            $mid = ($p['w'][0] + $p['w'][1]) / 2;
            $left = $wall > 0 ? min($cum / $wall * 100, 100) : 0;
            $wmin = $wall > 0 ? max(0, min($p['w'][0] / $wall * 100, 100 - $left)) : 0;
            $wmax = $wall > 0 ? max(0, min($p['w'][1] / $wall * 100, 100 - $left)) : 0;
            $cum += $mid;
            $cs = array_values(array_filter($causes, fn($c) => $c['part'] === $p['key']));
            $chips = '';
            foreach ($cs as $c) {
                if ($c['now'] && $c['now'][1] > 0) $chips .= '<span class="fe-chip">' . self::h(self::fixName($c)) . ': saves ' . self::w($c['now']) . '</span>';
            }
            $nw = count(array_filter($cs, fn($c) => $c['g'] === 'waiting'));
            if ($nw) $chips .= '<span class="fe-chip fe-chip-wait">' . $nw . ' waiting: 0 W for now</span>';
            if ($p['declared']) {   // a device the user declared on the UPS: their estimate, said in words and drawn hatched
                $chips = '<span class="fe-chip fe-chip-est">Your estimate, not measured</span>';
            }
            if ($p['over_w'] !== null) {
                $chips .= '<span class="fe-chip fe-chip-over">Over by ' . self::h(FluxEngine::wNum(round($p['over_w'], 1))) . ' W: see below the chart</span>';
            }
            $btn = $cs
                ? '<button type="button" class="fe-part" data-part="' . self::h($p['key']) . '" aria-pressed="false" aria-controls="fe-t">' . self::h($p['label']) . ' <span class="fc-muted">(' . count($cs) . ')</span></button>'
                : '<span class="fe-part-none">' . self::h($p['label']) . ($p['declared'] ? '<span class="fe-sub">other device on the UPS, not this server</span>' : '') . '</span>';
            $o[] = '<div class="fe-row' . ($p['key'] === 'rest' ? ' fe-rest' : '') . ($p['declared'] ? ' fe-declared' : '') . '" title="' . self::h($p['line']) . '"><span class="fe-label">' . $btn . '</span>'
                . '<span class="fe-track" aria-hidden="true"><span class="fe-bar" style="left:' . round($left, 2) . '%;width:' . round($wmin, 2) . '%"></span><span class="fe-range" style="left:' . round(min(100, $left + $wmin), 2) . '%;width:' . round(max(0, $wmax - $wmin), 2) . '%"></span></span>'
                . '<span class="fe-val">' . self::w($p['w']) . '</span><span class="fe-fix">' . $chips . '</span></div>';
        }
        $o[] = '</div>';
        if (!empty($r['overshoot'])) $o[] = '<p class="fc-error fe-over" role="note">' . self::h($r['overshoot']['text']) . '</p>';
        $o[] = '<p class="fc-muted fe-src">Measured: ' . self::h($r['source']) . '</p>';
        if (!empty($r['other'])) $o[] = '<p class="fc-muted fe-src">Declared: the hatched rows marked "Your estimate" are the other devices on the UPS that you entered under "Other devices on the UPS". They are part of the UPS reading, not of this server, so they are taken off before the server\'s parts and the rest with no reading.</p>';
        $o[] = '</section>';
        return implode("\n", $o);
    }

    private static function table(array $causes, array $st, ?array $lim): string
    {
        $o = ['<section class="fe-causes" aria-labelledby="fe-t-h"><h3 class="fc-h" id="fe-t-h">Every cause, the limiting one first</h3>'];
        $o[] = '<p class="fe-filter" id="fe-filter" role="status"><span id="fe-filter-txt">All ' . count($causes) . ' causes.</span> <button type="button" id="fe-all" hidden>Show all causes</button></p>';
        $o[] = '<div class="fc-tablewrap"><table class="fe-t" id="fe-t"><caption class="fe-vh">Every cause found in this check; sortable</caption><thead><tr>'
            . '<th scope="col" class="fe-num" aria-sort="ascending"><button type="button" data-sort="0" data-type="num">Order</button></th>'
            . '<th scope="col"><button type="button" data-sort="1">Cause</button></th>'
            . '<th scope="col"><button type="button" data-sort="2">Where</button></th>'
            . '<th scope="col"><button type="button" data-sort="3" data-type="num">Status</button></th>'
            . '<th scope="col" class="fe-num"><button type="button" data-sort="4" data-type="num">Saves now</button></th>'
            . '<th scope="col"><button type="button" data-sort="5" data-type="num">Effort</button></th>'
            . '<th scope="col">Undo</th></tr></thead>';
        $rank = ['floor' => 1, 'waiting' => 2, 'disks' => 3, 'draw' => 4];
        $limName = !$lim ? 'the blocker above' : match ($lim['f']['rule']) {
            'workload-holds-package' => 'the busy workload', 'bios-pkg-limit' => 'the BIOS limit', default => 'row ' . $lim['n'] };
        foreach ($causes as $c) {
            $f = $c['f'];
            $id = 'fe-d' . $c['n'];
            $where = self::where($f, $c['g'], $st['slotmap'] ?? []);
            [$eff, $er] = self::EFFORT[$f['effort'] ?? ''] ?? ['Nothing to change', 9];
            $undo = FluxGlossary::riskLabel((string)($f['risk'] ?? 'none')) ?? 'Nothing to undo';
            $status = match ($c['g']) {
                'floor' => '<span class="fe-st fe-st-floor">Sets the floor now</span>',
                'waiting' => '<span class="fe-st fe-st-wait">Waiting</span><span class="fe-sub">0 W until ' . self::h($limName) . ' is fixed</span>',
                'disks' => '<span class="fe-st fe-st-disk">Disks</span>',
                default => '<span class="fe-st fe-st-draw">Draw</span>',
            };
            $tag = ['floor' => ['Limiting blocker', 'fc-lim'], 'waiting' => ['Hidden blocker', 'fc-hid'], 'disks' => ['Disks', 'fc-disk'], 'draw' => ['Draw', 'fc-draw']][$c['g']];
            $o[] = '<tbody class="fe-g" data-part="' . self::h($c['part']) . '" data-rule="' . self::h($f['rule']) . '"><tr>'
                . '<td class="fe-num" data-v="' . $c['n'] . '">' . $c['n'] . '</td>'
                . '<td data-v="' . self::h(self::name($f)) . '"><button type="button" class="fe-x" aria-expanded="false" aria-controls="' . $id . '">' . self::h(self::name($f)) . '</button></td>'
                . '<td data-v="' . self::h($where) . '">' . ($where !== '' ? self::h($where) : '<span class="fc-muted">-</span>') . '</td>'
                . '<td data-v="' . $rank[$c['g']] . '">' . $status . '</td>'
                . '<td class="fe-num" data-v="' . ($c['now'] ? ($c['now'][0] + $c['now'][1]) / 2 : -1) . '">' . ($c['now'] ? '<b>' . self::w($c['now']) . '</b>' . ($c['note'] !== '' ? '<span class="fe-sub">' . self::h($c['note']) . '</span>' : '') : '<span class="fc-muted">no figure</span>') . '</td>'
                . '<td data-v="' . $er . '">' . self::h($eff) . '</td>'
                . '<td>' . self::h($undo) . '</td></tr>'
                . '<tr class="fe-det" id="' . $id . '" hidden><td colspan="7">' . FluxPage::card($f, $tag[0], $tag[1]) . '</td></tr></tbody>';
        }
        $o[] = '</table></div><p class="fc-muted">Saves now: each fix on its own, with everything else as it is today. A waiting blocker would hold the CPU package too, but a shallower one holds it already: fixing it saves 0 W until that one is fixed. Flux Capacitor changes nothing itself.</p></section>';
        return implode("\n", $o);
    }

    /** below the table: spin-down economics, the board and slots, what the measurement clears, notes, what was not checked */
    private static function extras(array $facts, array $st): string
    {
        $o = [];
        $e = $st['economics'];
        if (isset($e['quiet']) || isset($e['if_spun_down']) || isset($e['wakers']) || !empty($e['per_disk']['rows'])) {
            $li = '';
            foreach (['quiet', 'if_spun_down'] as $k) {
                if (isset($e[$k])) $li .= '<li>' . self::h(is_array($e[$k]) ? $e[$k]['text'] : $e[$k]) . '</li>';
            }
            foreach (($e['wakers'] ?? []) as $w) {
                $li .= '<li>' . self::h(sprintf('%s on %s every %.0f min: %s', $w['by'], $w['disk'], $w['period_min'], $w['verdict'])) . '</li>';
            }
            $tbl = '';
            if (!empty($e['per_disk']['rows'])) {
                $rows = array_map(fn($r) => [$r['label'] ?? $r['disk'], $r['verdict'] === 'quiet' ? 'quiet, no I/O' : ($r['verdict'] === 'standby' ? 'in standby' : preg_replace('/ in the .*$/', '', (string)$r['why'])),
                    $r['verdict'] === 'standby' ? 'spins down already' : self::eurYear($r['eur_year'] ?? null)], $e['per_disk']['rows']);
                $tbl = FluxPage::table(['Disk', 'In the sample', 'If it could spin down'], $rows);
            }
            $o[] = '<details class="fe-more fc-econ"><summary>Is spin-down worth it, disk by disk</summary>' . ($li !== '' ? '<ul>' . $li . '</ul>' : '') . $tbl
                . (isset($e['wear']) ? '<p class="fc-muted">' . self::h(ucfirst((string)$e['wear'])) . '</p>' : '')
                . '<p class="fc-muted">Assumptions: ' . self::h($e['assumptions'] ?? '') . ' (start/stop rating)</p></details>';
        }
        $o[] = '<details class="fe-more"><summary>The board and its slots</summary>' . FluxPage::hardwareHtml($facts, $st) . '</details>';
        if ($st['contradicted']) {
            $li = '';
            foreach ($st['contradicted'] as $b) $li .= '<li>' . self::h($b['title']) . ': ' . self::h($b['note']) . '</li>';
            $o[] = '<details class="fe-more fc-scope"><summary>Suspects the measurement clears (' . count($st['contradicted']) . ')</summary><ul>' . $li . '</ul></details>';
        }
        $notes = array_merge($st['guards'], $st['info']);
        if ($notes) {
            $li = '';
            foreach ($notes as $g) $li .= '<li><b>' . self::h($g['title']) . '.</b> ' . self::h(ucfirst($g['effect']['text'])) . '. ' . self::h($g['explanation']['reason'])
                . self::h(FluxRender::noteTail($g, fn($r) => FluxGlossary::riskLabel($r) ?? '')) . '</li>';
            $o[] = '<details class="fe-more fc-scope"><summary>Reading the numbers right (' . count($notes) . ')</summary><ul class="fc-notes">' . $li . '</ul></details>';
        }
        if ($st['missing']) {
            $o[] = '<p class="fc-muted">Not checked (no reading for): ' . self::h(implode(', ', array_slice($st['missing'], 0, 25))) . '</p>';
        }
        return implode("\n", $o);
    }
}
