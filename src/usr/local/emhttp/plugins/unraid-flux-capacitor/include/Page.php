<?php
/* Page.php - the HTML of the "Why not lower?" tab: the run controls, the stack of the last check (FluxEngine), and a
 * glossary. All text from facts and rules goes through h() (htmlspecialchars). PHP 8.2 compatible. */
declare(strict_types=1);
require_once __DIR__ . '/Engine.php';
require_once __DIR__ . '/Render.php';

final class FluxPage
{
    /** every term the page uses, in plain words with an example (the educational-choices rule) */
    public const TERMS = [
        'Package C-state' => 'How deeply the whole CPU chip (cores, cache, memory controller, PCIe) sleeps. PC2 is shallow, PC8-PC10 deep. Ex. a box at PC2 draws 7-14 W more at the wall than the same box at PC8 (Intel 12th-14th gen reports).',
        'Core C-state' => 'How deeply one core sleeps (C1, C6, C10). Cores can sleep deep while the package stays awake, so core numbers alone are not the saving.',
        'Limiting blocker' => 'The thing that holds the package at the shallowest state. Fix it first: fixes below it save 0 W until it is gone.',
        'Hidden blocker' => 'A blocker that would hold the package too, but a shallower one above it holds it already. Necessary, not sufficient.',
        'ASPM' => 'Active State Power Management: a PCIe link sleeps (L1) between transfers. Every device must allow it for the chipset to sleep. Ex. a NIC with ASPM Disabled keeps the package at PC3.',
        'L1 / L1 substates' => 'L1 is the PCIe link sleep state; L1.1 and L1.2 sleep deeper. LnkCap says what the device can do, LnkCtl what is switched on.',
        'LnkCap / LnkCtl' => 'Lines of lspci -vvv. LnkCap "ASPM not supported" = the hardware cannot; LnkCap "L1" with LnkCtl "Disabled" = a driver or BIOS turned it off (can change).',
        'CPU lanes / chipset lanes' => 'A slot wired to the CPU (x16, first M.2) or to the chipset. On Intel desktops a device on CPU lanes often keeps the package at PC2.',
        'RAPL' => 'The CPU\'s own energy counter: CPU package watts, measured. It does not include disks, fans, the PSU or the board.',
        'MSR 0xE2' => 'A CPU register the BIOS writes at boot: the deepest package C-state allowed. Ex. 0 = the package never sleeps.',
        'SATA link power management' => 'SATA links sleep between commands (med_power_with_dipm). Unraid\'s kernel keeps the firmware setting unless a tool writes it.',
        'Spin-down' => 'Stopping a hard disk\'s motor after a quiet time. A 3.5-inch disk drops from 3-7 W to 0.3-1.2 W. Each spin-up costs wear (start/stop cycles), not much energy.',
        'Start/stop rating' => 'How many spin-ups a drive is designed for, typically 50,000. Waking a disk more often than every 53 minutes uses that up within 5 years.',
        'Unattributed remainder' => 'Wall or UPS watts minus what the readings explain. Motherboard, RAM, fans and anything else on the UPS are in it.',
        'UPS VA vs W' => 'VA is apparent power; real watts = VA x power factor (0.90-0.99 for a modern PSU). Some UPS units report VA labelled as W.',
        '[SRC] / [INF]' => '[SRC] = stated by the source quoted; [INF] = an inference from it, not stated there.',
    ];

    public static function h($s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** a check is running: the marker exists and is younger than 700 s (a check takes at most 120 s plus the collector's
     * own time; an older marker is left from a check that was killed, and must not lock the page) */
    public static function running(string $dir = '/var/run/unraid-flux-capacitor'): bool
    {
        $t = @filemtime("$dir/running");
        return $t !== false && (time() - $t) < 700;
    }

    /** the optional PSU form's input: null when valid, else the message for the user. Only characters that cannot end
     * the quoted value in the cfg file or reach a shell (no quotes, $, backtick, backslash, newline) */
    public static function psuInputError(string $model, string $curve): ?string
    {
        if (!preg_match('/^[A-Za-z0-9 +._\/()-]{0,80}\z/', $model) || !preg_match('/^[0-9.:,; %]{0,200}\z/', $curve)) {
            return 'model: letters, digits and + . _ / ( ) - only (80 characters); table: pairs like 20:0.62, 40:0.80';
        }
        return null;
    }

    /** a link only for http(s) addresses; anything else is shown as text */
    public static function link(string $url, string $text): string
    {
        if (!preg_match('~^https?://[^\s"<>]+\z~i', $url)) {
            return self::h($text);
        }
        return '<a href="' . self::h($url) . '" target="_blank" rel="noopener noreferrer">' . self::h($text) . '</a>';
    }

    /** the optional refinement form: secondary by rule, closed by default; the analysis never needs it */
    private static function refineHtml(string $root): string
    {
        $cfg = (string)@file_get_contents('/boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg');
        $get = fn(string $k): string => preg_match('/^' . $k . '="?([^"\r\n]*)"?\s*$/m', $cfg, $m) ? $m[1] : '';
        $opts = '';
        foreach (FluxEngine::loadPsuModels("$root/rules") as $m) {
            $opts .= '<option value="' . self::h($m['name'] ?? '') . '">';
        }
        return '<details class="fc-refine"><summary>Optional: tell Flux Capacitor your power supply</summary>'
            . '<p class="fc-muted">Nothing here is needed: the check already estimates the power supply loss as 13-20 % of the wall power. If you give the model, the loss is read from that unit\'s measured efficiency at your actual load, which can be several watts tighter at low load, where units differ most. The model is on the label on the unit. Ex. a unit measured at 88 % efficiency at your load: about 12 W at 100 W from the wall, instead of 13-20 W. Applies from the next check.</p>'
            . '<label for="fc-psu-model">Model</label> <input id="fc-psu-model" list="fc-psu-models" maxlength="80" size="40" value="' . self::h($get('PSU_MODEL')) . '" title="Ex. the model name on the label (a model in the list uses its measured curve)">'
            . '<datalist id="fc-psu-models">' . $opts . '</datalist> '
            . '<label for="fc-psu-curve">or your own table</label> <input id="fc-psu-curve" maxlength="200" size="30" value="' . self::h($get('PSU_CURVE')) . '" placeholder="20:0.62, 40:0.80, 80:0.88" title="DC watts:efficiency pairs from the unit\'s Cybenetics report, at least two. Ex. 20:0.62, 40:0.80, 80:0.88. Used instead of the model when given.">'
            . ' <button type="button" id="fc-psu-save">Save</button> <span id="fc-psu-msg" class="fc-muted" role="status"></span></details>';
    }

    public static function stackHtml(string $root, string $dir = '/var/run/unraid-flux-capacitor'): string
    {
        $o = [];
        $running = self::running($dir);
        $o[] = '<div class="fc-controls">';
        $o[] = '<p class="fc-intro">Explains why this server does not idle lower: what holds the CPU package out of deep sleep, what keeps the disks spinning, and what each fix is worth, with sources. It reads only: nothing is changed and no disk is woken (no SMART or disk commands are sent).</p>';
        $o[] = '<label for="fc-window">Sample for</label> <select id="fc-window" title="Longer windows average out short bursts. Ex. 30 s for a quick look, 120 s on a busy server.">'
            . '<option value="10">10 s</option><option value="30" selected>30 s</option><option value="60">60 s</option><option value="120">120 s</option></select> '
            . '<button type="button" id="fc-run"' . ($running ? ' disabled' : '') . '>Run a check</button> <span id="fc-msg" class="fc-muted" role="status"></span>';
        if ($running) {
            $o[] = '<span id="fc-running" hidden></span>';
        }
        $o[] = '</div>';
        // action.php moves the collector's output into facts.json only when it is not empty, so a leftover facts.json.tmp
        // after the run means the last check gave no result: say so, with the start of its error output
        if (!$running && is_file("$dir/facts.json.tmp")) {
            $err = trim((string)@file_get_contents("$dir/collect.err", false, null, 0, 600));
            $o[] = '<p class="fc-error" role="alert">The last check ended without a result. '
                . ($err !== '' ? 'Its error output: ' . self::h($err) : 'It printed no error.') . ' Earlier results, if any, are shown below.</p>';
        }
        $o[] = self::refineHtml($root);
        $facts = is_file("$dir/facts.json") ? json_decode((string)file_get_contents("$dir/facts.json"), true) : null;
        if (!is_array($facts) || (int)($facts['schema_version'] ?? 0) !== 1) {
            $o[] = '<p class="fc-empty">No check has run since the server started. "Run a check" samples the server for the chosen time; the result stays until the next check or a reboot.</p>';
        } else {
            $st = (new FluxEngine($facts, FluxEngine::loadRules("$root/rules")))->stack();
            $o[] = self::render($facts, $st);
        }
        $o[] = '<details class="fc-gloss"><summary>What the words mean</summary><dl>';
        foreach (self::TERMS as $t => $d) {
            $o[] = '<dt>' . self::h($t) . '</dt><dd>' . self::h($d) . '</dd>';
        }
        $o[] = '</dl></details>';
        return implode("\n", $o);
    }

    private static function term(string $label, string $key): string
    {
        return '<abbr class="fc-term" tabindex="0" title="' . self::h(self::TERMS[$key] ?? '') . '">' . self::h($label) . '</abbr>';
    }

    public static function render(array $facts, array $st): string
    {
        $o = [];
        $o[] = '<p class="fc-when">Last check: ' . self::h($facts['collected_at'] ?? '?') . ', ' . self::h($facts['window_s'] ?? '?') . ' s window, collector CPU time ' . self::h($facts['self_cost']['cpu_s'] ?? '?') . ' s.</p>';
        $o[] = '<div class="fc-head">';
        foreach (FluxRender::headline($facts, $st) as $l) {
            $o[] = '<p>' . self::h($l) . '</p>';
        }
        $o[] = '</div>';
        $lim = array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'limiting'));
        $hid = array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'hidden'));
        $o[] = '<h3 class="fc-h">1. What sets the ' . self::term('package C-state', 'Package C-state') . ' floor</h3>';
        if (!$lim && !$st['unexplained_pkg']) {
            $o[] = '<p class="fc-ok">' . self::h($st['measured_deepest'] !== null && FluxEcon::idx($st['measured_deepest']) >= FluxEcon::idx('PC6')
                ? 'Nothing: the package reached ' . $st['measured_deepest'] . '.' : 'No package blocker found in the readings available.') . '</p>';
        }
        foreach ($lim as $b) {
            $o[] = self::card($b, 'Limiting blocker', 'fc-lim');
        }
        if ($st['unexplained_pkg']) {
            $u = $st['unexplained_pkg'];
            $o[] = '<div class="fc-card fc-lim"><p class="fc-tag">Not explained</p><p class="fc-title">' . self::h($u['title']) . '</p><ul>';
            foreach ($u['evidence'] as $e) {
                $o[] = '<li>' . self::h($e) . '</li>';
            }
            $o[] = '</ul><p><b>Candidates:</b> ' . self::h($u['candidates']) . '</p><p><b>Test:</b> ' . self::h($u['test']) . '</p></div>';
        }
        if ($hid) {
            $o[] = '<h3 class="fc-h">2. ' . self::term('Hidden blockers', 'Hidden blocker') . ': each saves 0 W until the ones above are fixed</h3>';
            foreach ($hid as $b) {
                $o[] = self::card($b, 'Hidden blocker', 'fc-hid');
            }
        }
        if ($st['contradicted']) {
            $o[] = '<h3 class="fc-h">Suspects the measurement clears</h3><ul>';
            foreach ($st['contradicted'] as $b) {
                $o[] = '<li>' . self::h($b['title']) . ': ' . self::h($b['note']) . '</li>';
            }
            $o[] = '</ul>';
        }
        $o[] = '<h3 class="fc-h">3. Disks</h3>';
        if (!$st['disk']) {
            $o[] = '<p class="fc-ok">No disk finding.</p>';
        }
        foreach ($st['disk'] as $f) {
            $o[] = self::card($f, 'Disks', 'fc-disk');
        }
        $e = $st['economics'];
        if (isset($e['quiet']) || isset($e['if_spun_down']) || isset($e['wakers'])) {
            $o[] = '<div class="fc-econ"><p class="fc-tag">' . self::term('Spin-down', 'Spin-down') . ': worth it?</p><ul>';
            foreach (['quiet', 'if_spun_down', 'wear'] as $k) {
                if (isset($e[$k])) {
                    $o[] = '<li>' . self::h(is_array($e[$k]) ? $e[$k]['text'] : $e[$k]) . '</li>';
                }
            }
            foreach (($e['wakers'] ?? []) as $w) {
                $o[] = '<li>' . self::h(sprintf('%s on %s every %.0f min: %s', $w['by'], $w['disk'], $w['period_min'], $w['verdict'])) . '</li>';
            }
            if (!empty($e['per_disk']['text'])) {
                $o[] = '<li>' . self::h($e['per_disk']['text']) . '<ul>';
                foreach ($e['per_disk']['rows'] as $r) {
                    $o[] = '<li>' . self::h($r['disk'] . ': ' . $r['why']) . '</li>';
                }
                $o[] = '</ul></li>';
            }
            $o[] = '</ul><p class="fc-muted">Assumptions: ' . self::h($e['assumptions']) . ' (' . self::term('start/stop rating', 'Start/stop rating') . ')</p></div>';
        }
        if ($st['box']) {
            $o[] = '<h3 class="fc-h">4. Device draw and outside the box</h3>';
            foreach ($st['box'] as $f) {
                $o[] = self::card($f, 'Draw', 'fc-draw');
            }
        }
        if ($st['remainder']) {
            $r = $st['remainder'];
            $o[] = '<h3 class="fc-h">5. What the readings explain (' . self::term('unattributed remainder', 'Unattributed remainder') . ')</h3>';
            $o[] = '<p>' . self::h(sprintf('%.0f W in total: %s', $r['wall_w'], $r['source'])) . '</p><ul>';
            foreach ($r['lines'] as $l) {
                $o[] = '<li>' . self::h($l) . '</li>';
            }
            $o[] = '</ul><p>' . self::h(sprintf('Explained %.0f-%.0f W; not explained %.0f-%.0f W (%s).', $r['explained_w'][0], $r['explained_w'][1], $r['unattributed_w'][0], $r['unattributed_w'][1], $r['note'])) . '</p>';
        }
        $notes = array_merge($st['guards'], $st['info']);
        if ($notes) {
            $o[] = '<h3 class="fc-h">Reading the numbers right</h3><ul class="fc-notes">';
            foreach ($notes as $g) {
                $o[] = '<li><b>' . self::h($g['title']) . '.</b> ' . self::h($g['effect']['text']) . '. ' . self::h($g['explanation']['reason']) . '</li>';
            }
            $o[] = '</ul>';
        }
        if ($st['missing']) {
            $o[] = '<p class="fc-muted">Not checked (no reading for): ' . self::h(implode(', ', array_slice($st['missing'], 0, 25))) . '</p>';
        }
        return implode("\n", $o);
    }

    public static function card(array $f, string $tag, string $cls): string
    {
        $o = ['<div class="fc-card ' . $cls . '">'];
        $o[] = '<p class="fc-tag">' . self::h($tag) . ' <span class="fc-conf" title="high = measured on this server; medium = a measured reading plus a sourced rule; low = inferred">confidence ' . self::h($f['confidence']) . '</span> <span class="fc-cat" title="Cause id in the Flux Capacitor catalog">' . self::h(implode(', ', $f['catalog'])) . '</span></p>';
        $o[] = '<p class="fc-title">' . self::h($f['title']) . '</p>';
        $o[] = '<p class="fc-q">Question: ' . self::h($f['question']) . '</p>';
        $o[] = '<ul class="fc-ev">';
        foreach ($f['evidence'] as $e) {
            $o[] = '<li>' . self::h($e) . '</li>';
        }
        $o[] = '</ul>';
        $o[] = '<p><b>Effect:</b> ' . self::h($f['effect']['text']) . ($f['effect']['cap'] ? ' (package cap ' . self::h($f['effect']['cap']) . ')' : '') . '</p>';
        if (is_array($f['effect']['watts'] ?? null)) {
            $o[] = '<p><b>Watts:</b> ' . self::h($f['effect']['watts'][0] . '-' . $f['effect']['watts'][1]) . ' W (reported range)</p>';
        }
        if (is_array($f['effect']['device_draw_w'] ?? null)) {
            $o[] = '<p><b>Own draw:</b> ' . self::h($f['effect']['device_draw_w'][0] . '-' . $f['effect']['device_draw_w'][1]) . ' W</p>';
        }
        if (!empty($f['effect']['payback'])) {
            $o[] = '<p><b>Payback:</b> ' . self::h($f['effect']['payback']) . '</p>';
        }
        $o[] = '<p><b>Why:</b> ' . self::h($f['explanation']['reason']) . '</p>';
        if ($f['explanation']['example'] !== '') {
            $o[] = '<p><b>Example:</b> ' . self::h($f['explanation']['example']) . '</p>';
        }
        if (isset($f['worth'])) {
            $o[] = '<p><b>Worth it:</b> ' . self::h($f['worth']['text']) . '</p>';
        }
        if (!empty($f['discriminating_test'])) {
            $o[] = '<p><b>Test:</b> ' . self::h($f['discriminating_test']) . '</p>';
        }
        if ($f['fix_via']) {
            $o[] = '<p><b>Fix via</b> (Flux Capacitor changes nothing itself):</p><ul>';
            foreach ($f['fix_via'] as $x) {
                $o[] = '<li>' . self::h($x['tool']) . ': ' . self::h($x['how']) . '</li>';
            }
            $o[] = '</ul>';
        }
        if (($f['risk'] ?? 'none') !== 'none') {
            $o[] = '<p><b>Risk:</b> ' . self::h(str_replace('_', ' ', $f['risk'])) . '</p>';
        }
        $o[] = '<details class="fc-src"><summary>Sources (' . count($f['sources']) . ')</summary><ul>';
        foreach ($f['sources'] as $s) {
            $url = (string)($s['url'] ?? '');
            $o[] = '<li>[' . self::h($s['mark'] ?? '') . '] ' . self::link($url, (string)(parse_url($url, PHP_URL_HOST) ?: $url)) . ' (' . self::h($s['date'] ?? '') . '): "' . self::h($s['quote'] ?? '') . '"</li>';
        }
        $o[] = '</ul></details></div>';
        return implode("\n", $o);
    }
}
