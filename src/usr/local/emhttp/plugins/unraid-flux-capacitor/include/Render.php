<?php
/* Render.php - the cause -> effect stack as plain text (CLI) and as HTML (the plugin page). Same order in both:
 * headline, limiting blocker(s), hidden blockers (0 W now), disks, device draw / outside the box, the unattributed
 * remainder, measurement notes, what was not checked. Every finding: evidence, effect, why (+ example), worth it,
 * fix via, sources with their [SRC]/[INF] marks. PHP 8.2 compatible. */
declare(strict_types=1);

final class FluxRender
{
    public static function headline(array $facts, array $st): array
    {
        $l = [];
        $r = $st['remainder'];
        if ($r && !empty($r['other'])) {   // one fact per line: the UPS reading, the declared devices, this server's share
            $l[] = sprintf('Draw at the UPS: about %.0f W (%s).', $r['wall_w'], $r['source']);
            $l[] = sprintf('Other devices on the UPS, declared by you: %s W (your estimate, not a measurement).', FluxEngine::wNum((float)$r['other_w']));
            $l[] = !empty($r['overshoot']) && $r['other_w'] > $r['overshoot']['ups_high_w']
                ? 'This server: its share cannot be worked out (more is declared than the UPS reads).'
                : sprintf('This server: about %.0f W.', $r['server_w']);
        } elseif ($r) {
            $l[] = sprintf('Draw: about %.0f W (%s).', $r['wall_w'], $r['source']);
        } else {
            $l[] = 'Draw: no wall or UPS reading (enter a wall-meter reading to get the unexplained remainder).';
        }
        $pk = $facts['rapl']['package_w'] ?? null;
        $m = $st['measured_deepest'];
        $lim = $st['pkg']['limit_state'];
        $p = [];
        if (is_numeric($pk)) {
            $p[] = sprintf('CPU package %.1f W (RAPL)', $pk);
        }
        if ($m !== null) {
            $p[] = 'deepest package state reached: ' . $m . ($st['pkg']['deep_pct'] !== null ? sprintf(' (PC6 or deeper %.1f %% of the window)', $st['pkg']['deep_pct']) : '');
        } elseif (!($facts['pkg_cstates']['available'] ?? false)) {
            $p[] = 'package C-states not measured: ' . ($facts['pkg_cstates']['reason'] ?? 'no counters in this input');
        }
        if ($lim !== null) {
            $p[] = 'BIOS package limit ' . $lim . (($facts['pkg_cstates']['pkg_cst_locked'] ?? null) ? ' (locked)' : '');
        }
        if ($p) {
            $l[] = ucfirst(implode('; ', $p)) . '.';
        }
        return $l;
    }

    public static function text(array $facts, array $st): string
    {
        $o = [];
        $host = trim((string)($facts['host']['product'] ?? '') . ' ' . ($facts['cpu']['model'] ?? ''));
        $o[] = 'Flux Capacitor: why this server does not idle lower' . ($host !== '' ? " ($host)" : '');
        $o[] = sprintf('Collected %s, %s s window. Reads only; changes nothing.', $facts['collected_at'] ?? 'unknown', $facts['window_s'] ?? '?');
        $o[] = '';
        foreach (self::headline($facts, $st) as $h) {
            $o[] = $h;
        }
        $o[] = '';
        $n = 0;
        $lim = array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'limiting'));
        $hid = array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'hidden'));
        $o[] = '== 1. What sets the package floor (limiting blocker first)';
        if (!$lim && !$st['unexplained_pkg']) {
            $o[] = $st['measured_deepest'] !== null && FluxEcon::idx($st['measured_deepest']) >= FluxEcon::idx('PC6')
                ? '   Nothing: the package reached ' . $st['measured_deepest'] . '.'
                : '   No package blocker found in the readings available.';
        }
        foreach ($lim as $b) {
            $o = array_merge($o, self::finding(++$n, 'LIMITING', $b));
        }
        if ($st['unexplained_pkg']) {
            $u = $st['unexplained_pkg'];
            $o[] = sprintf('%2d. NOT EXPLAINED  %s', ++$n, $u['title']);
            foreach ($u['evidence'] as $e) {
                $o[] = '      Evidence: ' . $e;
            }
            $o[] = '      Candidates: ' . $u['candidates'];
            $o[] = '      Test: ' . $u['test'];
        }
        if ($hid) {
            $o[] = '';
            $o[] = '== 2. Blockers hidden behind it (each saves 0 W until the ones above are fixed)';
            foreach ($hid as $b) {
                $o = array_merge($o, self::finding(++$n, 'HIDDEN', $b));
            }
        }
        if ($st['contradicted']) {
            $o[] = '';
            $o[] = '== Suspects the measurement clears';
            foreach ($st['contradicted'] as $b) {
                $o[] = sprintf('    - %s [%s]: %s', $b['title'], implode(',', $b['catalog']), $b['note']);
            }
        }
        $o[] = '';
        $o[] = '== 3. Disks';
        if (!$st['disk']) {
            $o[] = '   No disk finding.';
        }
        foreach ($st['disk'] as $f) {
            $o = array_merge($o, self::finding(++$n, 'DISKS', $f));
        }
        $e = $st['economics'];
        foreach (['quiet', 'if_spun_down', 'wear'] as $k) {
            if (isset($e[$k])) {
                $o[] = '    ' . ($k === 'wear' ? 'Wear:     ' : 'Worth it: ') . (is_array($e[$k]) ? $e[$k]['text'] : $e[$k]);
            }
        }
        foreach (($e['wakers'] ?? []) as $w) {
            $o[] = sprintf('    Waker %s on %s every %.0f min: %s', $w['by'], $w['disk'], $w['period_min'], $w['verdict']);
        }
        if (!empty($e['per_disk']['text'])) {
            $o[] = '    Per disk: ' . $e['per_disk']['text'];
            foreach ($e['per_disk']['rows'] as $r) {
                $o[] = sprintf('      %-10s %s', $r['label'] ?? $r['disk'], $r['why']);
            }
        }
        if (isset($e['if_spun_down']) || isset($e['quiet']) || isset($e['wakers'])) {
            $o[] = '    Assumptions: ' . $e['assumptions'];
        }
        if ($st['box']) {
            $o[] = '';
            $o[] = '== 4. Device draw and outside the box (adds on top of the package)';
            foreach ($st['box'] as $f) {
                $o = array_merge($o, self::finding(++$n, 'DRAW', $f));
            }
        }
        if ($st['remainder']) {
            $r = $st['remainder'];
            $o[] = '';
            $o[] = '== 5. What the readings explain';
            $o[] = sprintf('   %.0f W total (%s)', $r['wall_w'], $r['source']);
            foreach ($r['lines'] as $l) {
                $o[] = '   - ' . $l;
            }
            $o[] = sprintf('   Explained: %.0f-%.0f W. Unattributed: %.0f-%.0f W (%s).', $r['explained_w'][0], $r['explained_w'][1], $r['unattributed_w'][0], $r['unattributed_w'][1], $r['note']);
            if (!empty($r['overshoot'])) {
                $o[] = '   ' . $r['overshoot']['text'];
            }
        }
        $notes = array_merge($st['guards'], $st['info']);
        if ($notes) {
            $o[] = '';
            $o[] = '== Reading the numbers right';
            foreach ($notes as $g) {
                $o[] = '   - ' . $g['title'] . ': ' . $g['effect']['text'] . '. ' . $g['explanation']['reason'] . self::noteTail($g, fn($r) => 'Risk: ' . $r);
            }
        }
        if ($st['missing']) {
            $o[] = '';
            $o[] = '== Not checked (no reading for): ' . implode(', ', array_slice($st['missing'], 0, 25));
        }
        return implode("\n", $o) . "\n";
    }

    private static function finding(int $n, string $tag, array $f): array
    {
        $o = [];
        $o[] = sprintf('%2d. %-8s %s   [%s] confidence %s', $n, $tag, $f['title'], implode(',', $f['catalog']), $f['confidence']);
        foreach ($f['evidence'] as $e) {
            $o[] = '      Evidence: ' . $e;
        }
        $cap = $f['effect']['cap'] ? ' (package cap ' . $f['effect']['cap'] . ')' : '';
        $o[] = '      Effect:   ' . $f['effect']['text'] . $cap;
        if (is_array($f['effect']['watts'] ?? null)) {
            $o[] = sprintf('      Watts:    %s-%s W (reported range)', $f['effect']['watts'][0], $f['effect']['watts'][1]);
        }
        if (is_array($f['effect']['device_draw_w'] ?? null)) {
            $o[] = sprintf('      Own draw: %s-%s W', $f['effect']['device_draw_w'][0], $f['effect']['device_draw_w'][1]);
        }
        if (!empty($f['effect']['payback'])) {
            $o[] = '      Payback:  ' . $f['effect']['payback'];
        }
        $o[] = '      Why:      ' . $f['explanation']['reason'];
        if ($f['explanation']['example'] !== '') {
            $o[] = '      Example:  ' . $f['explanation']['example'];
        }
        if (isset($f['worth'])) {
            $o[] = '      Worth it: ' . $f['worth']['text'];
        }
        if (!empty($f['discriminating_test'])) {
            $o[] = '      Test:     ' . $f['discriminating_test'];
        }
        if (($f['verdict'] ?? null) !== null && $f['verdict'] !== '') {
            $o[] = '      Compared: ' . $f['verdict'];
        }
        foreach ($f['fix_via'] as $x) {
            $o[] = '      Fix via:  ' . $x['tool'] . ': ' . $x['how'];
        }
        if (($f['risk'] ?? 'none') !== 'none') {
            $o[] = '      Risk:     ' . $f['risk'];
        }
        foreach ($f['sources'] as $s) {
            $o[] = sprintf('      [%s] %s (%s) "%s"', $s['mark'], $s['url'], $s['date'], $s['quote']);
        }
        return $o;
    }

    /** what a note adds after its reason: its fixes (not the "none" / "no action" ones) and its risk, as plain text; '' when
     *  it has neither. A note can carry an undo step for a risky setting (forced-aspm-risk): without this the page and the
     *  CLI showed the warning but not what to do about it. $risk turns a risk key into its label ('none' is not passed) */
    public static function noteTail(array $g, callable $risk): string
    {
        $fx = [];
        foreach ($g['fix_via'] ?? [] as $x) {
            if (in_array(strtolower((string)($x['tool'] ?? '')), ['none', ''], true) || strtolower(trim((string)($x['how'] ?? ''))) === 'no action') continue;
            $fx[] = $x['tool'] . ': ' . $x['how'];
        }
        $r = (string)($g['risk'] ?? 'none');
        return ($fx ? ' What to do: ' . implode('; ', $fx) . '.' : '') . ($r !== 'none' ? ' ' . rtrim((string)$risk($r), '.') . '.' : '');
    }
}
