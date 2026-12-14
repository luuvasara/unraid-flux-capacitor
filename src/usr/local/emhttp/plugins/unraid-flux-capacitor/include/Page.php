<?php
/* Page.php - the HTML of the "Why not lower?" tab: the run controls, the stack of the last check (FluxEngine), and a
 * glossary. All text from facts and rules goes through h() (htmlspecialchars). PHP 8.2 compatible. */
declare(strict_types=1);
require_once __DIR__ . '/Engine.php';
require_once __DIR__ . '/Render.php';
require_once __DIR__ . '/LayoutE.php';
require_once __DIR__ . '/HistoryView.php';
require_once __DIR__ . '/Glossary.php';

final class FluxPage
{
    public static function h($s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** a check is running: the marker exists and is younger than 700 s (a check takes at most 120 s plus the collector's
     * own time; an older marker is left from a check that was killed, and must not lock the page). The empty
     * placeholder of action.php counts for 60 s only: flux-run replaces it within a second, so an empty one older than that is from a
     * flux-run that never started. A marker flux-run wrote counts while flux-run holds its lock (it does for the whole
     * check): a run that was killed leaves the marker without a holder */
    public static function running(string $dir = '/var/run/unraid-flux-capacitor'): bool
    {
        clearstatcache(true, "$dir/running");   // PHP 8.2 keeps an old mtime after touch() in the same process
        $t = @filemtime("$dir/running");
        if ($t === false || time() - $t >= 700) return false;
        if (trim((string)@file_get_contents("$dir/running")) === '') return time() - $t < 60;
        $h = @fopen("$dir/lock", 'r');
        if ($h === false) return true;   // no lock file to ask: trust the age of the marker
        $free = flock($h, LOCK_SH | LOCK_NB);
        if ($free) flock($h, LOCK_UN);
        fclose($h);
        return !$free;
    }

    /** the running check: [start epoch, window s, reason] from the marker flux-run writes; action.php's first empty
     * marker counts as just started with the default window */
    public static function runInfo(string $dir): array
    {
        $p = preg_split('/\s+/', trim((string)@file_get_contents("$dir/running")));
        $start = ctype_digit($p[0] ?? '') ? (int)$p[0] : (int)(@filemtime("$dir/running") ?: time());
        $win = ctype_digit($p[1] ?? '') ? (int)$p[1] : 30;
        return [$start, $win, (string)($p[2] ?? 'manual')];
    }

    /** a key=value file of flux-run (last-run, auto-skipped) */
    public static function kv(string $file): array
    {
        $o = [];
        foreach (preg_split('/\R/', (string)@file_get_contents($file)) as $l) {
            if (preg_match('/^([a-z_]+)=(.*)$/', $l, $m)) {
                $o[$m[1]] = $m[2];
            }
        }
        return $o;
    }

    /** a duration in words: 45 s, 4 min, 3 h, 1 h 30 min, 2 days */
    public static function dur(int $s): string
    {
        $s = max(0, $s);
        if ($s < 60) return "$s s";
        if ($s < 3600) return intdiv($s, 60) . ' min';
        if ($s < 172800) return intdiv($s, 3600) . ' h' . ($s % 3600 >= 60 ? ' ' . intdiv($s % 3600, 60) . ' min' : '');
        return intdiv($s, 86400) . ' days';
    }

    /** how the shown result was taken, from last-run (only when it belongs to this facts.json) */
    public static function takenHow(string $dir, int $factsMtime): string
    {
        $r = self::kv("$dir/last-run");
        if (!isset($r['epoch']) || abs((int)$r['epoch'] - $factsMtime) > 15) {
            return '';
        }
        $how = [
            'page' => 'started automatically when this page opened without a result',
            'manual' => 'started with Run a check',
            'install' => 'automatic check after the plugin was installed or updated',
            'started' => 'automatic check ' . (($r['delay_h'] ?? '') !== '' ? self::h($r['delay_h']) . ' h ' : '') . 'after the array started',
        ][$r['reason'] ?? ''] ?? '';
        if (($r['reason'] ?? '') === 'started' && (int)($r['postponed_s'] ?? 0) >= 60 && ($r['waited'] ?? '') !== '') {
            $how .= ', postponed ' . self::dur((int)$r['postponed_s']) . ' while ' . $r['waited'] . ' ran';
        }
        return $how;
    }

    /** what the sampling looks at, for the progress line */
    public const SAMPLES = 'CPU package and core sleep states, PCIe and SATA link power, disk activity and spin state (from the kernel\'s counters), interrupts and the UPS load';

    private static function progressHtml(int $elapsed, int $win, bool $auto): string
    {
        $left = max(0, $win - $elapsed);
        $txt = ($auto ? 'No result yet, so a first check starts now. ' : '')
            . "Sampling this server for $win s: " . self::SAMPLES . '. '
            . ($left > 0 ? "About $left s left." : 'Reading the results.') . ' Nothing is changed and no disk is woken.';
        return '<div class="fc-progress" id="fc-progress" data-elapsed="' . $elapsed . '" data-window="' . $win . '"' . ($auto ? ' data-auto="1"' : '') . '>'
            . '<progress id="fc-bar" max="' . $win . '" value="' . min($elapsed, $win) . '" aria-label="Check progress"></progress> '
            . '<span id="fc-progress-text" class="fc-noterms">' . self::h($txt) . '</span></div>';
    }

    /** the optional PSU form's input: null when valid, else the message for the user. Only characters that cannot end
     * the quoted value in the cfg file or reach a shell (no quotes, $, backtick, backslash, newline) */
    public static function psuInputError(string $model, string $curve): ?string
    {
        if (!preg_match('/^[A-Za-z0-9 +._\/()-]{0,80}\z/', $model)) {
            return 'model: letters, digits and + . _ / ( ) - only, up to 80 characters';
        }
        $e = FluxEngine::parsePsuCurve($curve)['error'];   // the same parser the check uses: what saves is what is used; it names the bad pair
        if ($e !== null) {
            return $e;
        }
        if (!preg_match('/^[0-9.:,; %]{0,200}\z/', $curve)) {
            return 'table: only digits, . : , ; space and % are allowed, as pairs like 20:0.62, 40:0.80 (up to 200 characters)';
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
    private static function refineHtml(string $root, ?array $derived = null, ?string $cfgFile = null): string
    {
        $cfg = (string)@file_get_contents($cfgFile ?? FluxHistory::cfgFile());   // the same file every save writes (FLUX_CFG in tests)
        $get = fn(string $k): string => preg_match('/^' . $k . '="?([^"\r\n]*)"?\s*$/m', $cfg, $m) ? $m[1] : '';
        $opts = '';
        $models = FluxEngine::loadPsuModels("$root/rules");
        $classes = FluxEngine::loadPsuClasses("$root/rules");
        $opts = '';
        $units = [];
        foreach ($models as $m) {
            $units[(string)($m['name'] ?? '')] = true;
            $opts .= '<option value="' . self::h(trim(($m['name'] ?? '') . ' ' . ($m['input'] ?? ''))) . '">';
        }
        foreach ($classes as $c) {
            $opts .= '<option value="' . self::h('Class ' . ($c['label'] ?? '') . ' ' . ($c['input'] ?? '')) . '">';
        }
        $nUnits = count($units);
        return '<details class="fc-refine"><summary>Optional: tell Flux Capacitor your power supply</summary>'
            . '<p class="fc-muted">Nothing here is needed: the check already estimates the power supply loss as 13-20 % of the wall power. If you give the model, the loss is read from that unit\'s measured efficiency at your actual load, which can be several watts tighter at low load, where units differ most. The model is on the label on the unit. Ex. a unit measured at 88 % efficiency at your load: about 12 W at 100 W from the wall, instead of 13-20 W. Applies from the next check.</p>'
            . '<p><label for="fc-psu-model">Model</label> <input id="fc-psu-model" list="fc-psu-models" maxlength="80" size="40" value="' . self::h($get('PSU_MODEL')) . '" aria-describedby="fc-psu-model-h"> '
            . '<datalist id="fc-psu-models">' . $opts . '</datalist>'
            . '<span id="fc-psu-model-h" class="fc-muted fc-field-h">Ex. Corsair RM750x, or Corsair RM750x 115 V if your mains is 115 V (230 V is used when you do not say). The list holds measured curves for about ' . $nUnits . ' power supplies; type a few letters of the name or the part number and pick from it. Not listed: type <b>Class</b> and your unit\'s efficiency level (the badge on the box: Bronze, Silver, Gold, Platinum or Titanium, ex. Class Gold 230 V) to use the median of the measured units of that level, with their lowest and highest shown as the range. Nothing fits: the automatic 13-20 % estimate stays, unless you fill in your own table below.</span></p>'
            . '<p><label for="fc-psu-curve">or your own table</label> <input id="fc-psu-curve" maxlength="200" size="40" value="' . self::h($get('PSU_CURVE')) . '" placeholder="20:0.62, 40:0.80, 80:0.88" aria-describedby="fc-psu-curve-h"></p>'
            . '<div id="fc-psu-curve-h" class="fc-muted"><p>Efficiency is the share of the power drawn from the wall that reaches the parts; the rest is lost as heat in the supply.</p>'
            . '<p>The table is the unit\'s efficiency at a few loads, from its test report: pairs of <b>watts:efficiency</b>, where watts is the power the unit delivers to the parts (DC output) at that point.</p>'
            . '<ul><li>Give at least two pairs, separated by commas or spaces, each watts once.</li>'
            . '<li>Write the efficiency as 0.88 or as 88 (88 % also works).</li>'
            . '<li>Ex. <code>20:0.62, 40:0.80, 80:0.88</code>: at 20 W delivered it is 62 % efficient, at 80 W 88 %.</li>'
            . '<li>Find the numbers in the unit\'s independent test report (look for the load tests table: DC output watts and efficiency); the manufacturer\'s data sheet often lists only a few loads.</li>'
            . '<li>When filled in, the table is used instead of the model.</li></ul></div>'
            . '<p><button type="button" id="fc-psu-save">Save</button> <span id="fc-psu-msg" class="fc-muted" role="status"></span></p>'
            . '<p class="fc-muted" id="fc-psu-src">The next check uses: ' . self::h(FluxEngine::psuSource($get('PSU_MODEL'), $get('PSU_CURVE'), $models, $classes)) . '.</p></details>'
            . self::otherHtml($get('UPS_OTHER'), $derived)
            . self::pricesHtml();
    }

    /** why the "Other devices on the UPS" fields are closed, or null when the last check read watts from the UPS */
    public static function otherClosed(?array $derived): ?string
    {
        if ($derived === null) return 'No check result yet. The fields open once a check has read the UPS (the first check starts by itself).';
        if (($derived['wall_w'] ?? null) === null) return 'The last check found no power reading from a UPS: no UPS answered through NUT or apcupsd, or it reports neither watts nor a load percentage with its rated watts. With no UPS reading there is nothing to take these devices off.';
        if (empty($derived['ups_other_applies'])) return 'The total of the last check is a wall-meter reading, not the UPS, so devices on the UPS do not apply to it.';
        return null;
    }

    /** outlet groups the UPS meters itself: a measured figure to use instead of an estimate, when the devices sit on one group */
    private static function outletsHtml(array $outlets): string
    {
        if ($outlets === []) return '';
        $li = '';
        foreach ($outlets as $x) {
            $name = trim((string)($x['desc'] ?? '')) !== '' ? (string)$x['desc'] : 'Outlet group ' . (int)($x['n'] ?? 0);
            $li .= '<li>' . self::h($name) . ': ' . (is_numeric($x['realpower_w'] ?? null)
                ? self::h(FluxEngine::wNum((float)$x['realpower_w'])) . ' W'
                : self::h(FluxEngine::wNum((float)$x['power_va'])) . ' VA (apparent power; the watts are a little lower, about 90-99 % of it for a modern power supply)') . '</li>';
        }
        return '<div class="fc-note" id="fc-other-outlets"><p>This UPS measures some of its outlet groups itself (last check):</p><ul>' . $li
            . '</ul><p>If the other devices are on one of these groups and this server is not, a figure in W is a measurement: enter it below instead of an estimate. A figure in VA is not watts: enter about 90-99 % of it, which is still an estimate, or measure the watts.</p></div>';
    }

    /** "Other devices on the UPS" (GitHub issue 1): name + watts rows, the user's estimates; closed with the reason when there is no UPS reading */
    private static function otherHtml(string $saved, ?array $derived): string
    {
        $p = FluxEngine::parseOtherDevices($saved);
        $items = $p['error'] === null ? $p['items'] : [];
        $closed = self::otherClosed($derived);
        $dis = $closed !== null ? ' disabled' : '';
        $n = min(FluxEngine::OTHER_MAX_ITEMS, max(2, count($items) + 1));   // the saved entries and one empty row
        $rows = '';
        for ($i = 0; $i < $n; $i++) {
            $it = $items[$i] ?? null;
            $rows .= '<tr><td><input class="fc-other-name" aria-label="Device or group ' . ($i + 1) . ': name" maxlength="' . FluxEngine::OTHER_MAX_NAME . '" size="28" value="' . self::h($it['name'] ?? '') . '"' . ($i === 0 ? ' placeholder="Modem, router, switch"' : '') . $dis . '></td>'
                . '<td><input class="fc-other-w" aria-label="Device or group ' . ($i + 1) . ': watts" inputmode="decimal" maxlength="7" size="6" value="' . self::h($it !== null ? FluxEngine::wNum((float)$it['w']) : '') . '"' . ($i === 0 ? ' placeholder="22"' : '') . $dis . '> W</td></tr>';
        }
        $now = $items === [] ? 'Nothing declared: the whole UPS reading is taken as this server.'
            : 'Declared: ' . implode('; ', array_map(fn($x) => $x['name'] . ' ' . FluxEngine::wNum((float)$x['w']) . ' W', $items)) . ' (' . FluxEngine::wNum((float)$p['total_w']) . ' W in all).';
        return '<details class="fc-refine" id="fc-other"><summary>Optional: other devices on the UPS</summary>'
            . '<p class="fc-muted">The UPS reading is taken as this server. If the same UPS also powers other devices, give their watts here. They come off the UPS reading before the server\'s share is worked out, and the breakdown shows them as their own rows, marked "your estimate".</p>'
            . '<p class="fc-muted">Ex. a modem, a router and a switch that together draw about 22 W: one entry "Modem, router, switch" with 22. Devices that draw about the same all day can share one entry. These numbers are your estimates, not measurements: a plug-in power meter between the wall and the device (or a power strip with all of them) gives the figure. Leave this empty when the UPS powers only this server.</p>'
            . self::outletsHtml($derived['ups_outlets'] ?? [])
            . ($closed !== null ? '<p class="fc-note" role="note" id="fc-other-closed">' . self::h($closed) . '</p>' : '')
            . ($p['error'] !== null ? '<p class="fc-error" role="alert">The saved entries cannot be read (' . self::h($p['error']) . '), so none are used. Save them again.</p>' : '')
            . '<table class="fc-other-t"><caption class="fe-vh">Other devices on the UPS: name and watts</caption><thead><tr><th scope="col">Device or group</th><th scope="col">Watts</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p class="fc-muted fc-field-h" id="fc-other-h">Up to ' . FluxEngine::OTHER_MAX_ITEMS . ' entries, each 0-' . (int)FluxEngine::OTHER_MAX_W . ' W, with a dot for decimals (ex. 7.5). An empty row is skipped. Save to add another row.</p>'
            . '<p><button type="button" id="fc-other-save"' . $dis . '>Save</button> <span id="fc-other-msg" class="fc-muted" role="status"></span></p>'
            . '<p class="fc-muted" id="fc-other-now">' . self::h($now) . ($closed === null ? ' Applies at once to the result below.' : ($items === [] ? '' : ' Not used now: see the reason above.')) . '</p></details>';
    }

    /** the money settings: electricity price, drive price per TB, currency label (FluxHistory::money; empty = the default) */
    private static function pricesHtml(): string
    {
        $v = fn(string $k): string => self::h((string)FluxHistory::cfg($k, ''));
        return '<details class="fc-refine"><summary>Optional: your prices</summary>'
            . '<p class="fc-muted">Every yearly amount on this page is energy times your electricity price, and the spin-down figures also weigh wear against the drive\'s price. The defaults are examples, not your market: set your own and the page uses them at once. Leave a field empty for its default.</p>'
            . '<p><label for="fc-price-kwh">Electricity price per kWh</label> <input id="fc-price-kwh" inputmode="decimal" maxlength="10" size="8" value="' . $v('PRICE_KWH') . '" placeholder="0.2896" aria-describedby="fc-price-kwh-h"> '
            . '<span id="fc-price-kwh-h" class="fc-muted">Ex. 0.2896, the EU average for households (Eurostat, second half of 2025). Use the all-in price per kWh on your bill, taxes and network fees included, because a saved kWh saves all of them.</span></p>'
            . '<p><label for="fc-price-tb">Drive price per TB</label> <input id="fc-price-tb" inputmode="decimal" maxlength="10" size="8" value="' . $v('PRICE_PER_TB') . '" placeholder="45.5" aria-describedby="fc-price-tb-h"> '
            . '<span id="fc-price-tb-h" class="fc-muted">Ex. 45.5, an example price: the median of 8 NAS drives in a German price check (ComputerBase, 2026-11-15). Set what a replacement drive costs you per TB, because the wear readings charge part of that price per spin-up.</span></p>'
            . '<p><label for="fc-price-cur">Currency label</label> <input id="fc-price-cur" maxlength="8" size="6" value="' . $v('CURRENCY') . '" placeholder="EUR" aria-describedby="fc-price-cur-h"> '
            . '<span id="fc-price-cur-h" class="fc-muted">Ex. EUR, CHF or £. Only the label shown next to amounts: nothing is converted, so give both prices in this currency.</span></p>'
            . '<button type="button" id="fc-price-save">Save</button> <span id="fc-price-msg" class="fc-muted" role="status"></span></details>';
    }

    public static function stackHtml(string $root, string $dir = '/var/run/unraid-flux-capacitor'): string
    {
        $o = [];
        $running = self::running($dir);
        $o[] = '<div class="fc-controls">';
        $o[] = '<p class="fc-intro">Explains why this server does not idle lower: what holds the CPU package out of deep sleep, what keeps the disks spinning, and what each fix is worth, with sources. It reads only: nothing is changed and no disk is woken (no SMART or disk commands are sent).</p>';
        $o[] = '<p class="fc-muted fc-scope-line">Flux Capacitor shows where this server\'s power goes, part by part; for tracking use over days and months, Home Assistant\'s Energy dashboard or Grafana with Prometheus or InfluxDB work well alongside it.</p>';
        $o[] = '<label for="fc-window">Sample for</label> <select id="fc-window" title="Longer windows average out short bursts. Ex. 30 s for a quick look, 120 s on a busy server.">'
            . '<option value="10">10 s</option><option value="30" selected>30 s</option><option value="60">60 s</option><option value="120">120 s</option></select> '
            . '<button type="button" id="fc-run"' . ($running ? ' disabled' : '') . '>Run a check</button> <span id="fc-msg" class="fc-muted" role="status"></span>';
        $failed = !$running && is_file("$dir/facts.json.tmp");
        $hasFacts = is_file("$dir/facts.json");
        if ($running) {
            [$start, $win] = self::runInfo($dir);
            $o[] = self::progressHtml(max(0, time() - $start), $win, false);
        } elseif (!$hasFacts && !$failed) {
            // the analysis arrives by itself: with no result and nothing running, the page starts a 30 s check (flux.js)
            $o[] = self::progressHtml(0, 30, true);
        }
        $sch = preg_split('/\s+/', trim((string)@file_get_contents("$dir/scheduled")));
        if (!$running && ctype_digit($sch[1] ?? '') && (int)$sch[1] > time()) {
            $o[] = '<p class="fc-muted">An automatic check is planned in ' . self::dur((int)$sch[1] - time()) . ' (' . self::h(date('Y-m-d H:i', (int)$sch[1])) . '), after the array started, so it measures the normal idle. It waits while a parity check, a disk rebuild or the mover runs.</p>';
        }
        $sk = self::kv("$dir/auto-skipped");
        if (isset($sk['epoch']) && (!$hasFacts || (int)$sk['epoch'] > (int)@filemtime("$dir/facts.json"))) {
            $o[] = '<p class="fc-muted">The automatic check after the array started was given up after 24 h of waiting for ' . self::h($sk['waited'] ?? 'maintenance') . ' to finish. Run a check when the server is idle.</p>';
        }
        $o[] = '</div>';
        // action.php moves the collector's output into facts.json only when it is not empty, so a leftover facts.json.tmp
        // after the run means the last check gave no result: say so, with the start of its error output
        if ($failed) {
            $err = trim((string)@file_get_contents("$dir/collect.err", false, null, 0, 600));
            $o[] = '<p class="fc-error" role="alert">The last check ended without a result. '
                . ($err !== '' ? 'Its error output: ' . self::h($err) : 'It printed no error.') . ' Earlier results, if any, are shown below.</p>';
        }
        // the money settings first: every amount below uses them
        FluxHistory::applyMoney();
        // the background history (scripts/flux-sampler): its own block, and its measured gaps feed the disk economics
        $hist = FluxHistory::summary(time());
        // who wakes each disk, read-only from the separate Disk Talkers plugin's state file (DiskTalkers.php), matched by DriveMap
        $dt = FluxDiskTalkers::read(time());
        $map = [];
        if ($dt['state'] === 'ok' && $hist !== null && $hist['disks']) {
            $map = FluxDiskTalkers::match($dt['disks'], array_column($hist['disks'], 'dev', 'name'), FluxDiskTalkers::drives());
        }
        // each hard disk's spin-down delay from Unraid's own state/config (SpinDown.php): "Never" is said as such, not as "too early"
        $o[] = FluxHistoryView::html($hist, FluxHistory::enabled(), is_file(FluxHistory::runDir() . '/sampler.pid'), $dt, $map, FluxSpinDown::read());
        $facts = is_file("$dir/facts.json") ? json_decode((string)file_get_contents("$dir/facts.json"), true) : null;
        if (is_array($facts) && $hist !== null && $hist['days'] >= 1 && !isset($facts['disk_access'])) {
            $facts['disk_access'] = FluxHistory::diskAccess(time());
        }
        $eng = null;
        if (is_array($facts) && (int)($facts['schema_version'] ?? 0) === 1) {
            // "Other devices on the UPS" applies at once: the saved setting replaces the one the check recorded
            $facts['ups_other'] = (string)FluxHistory::cfg('UPS_OTHER', '');
            $eng = new FluxEngine($facts, FluxEngine::loadRules("$root/rules"));
        }
        $o[] = self::refineHtml($root, $eng?->derived());
        if ($eng === null) {
            $o[] = '<p class="fc-empty">' . ($running || !$failed ? 'The result appears here when the check ends; the page reloads by itself.' : 'No result yet. "Run a check" samples the server for the chosen time.') . ' A result stays until the next check or a reboot.</p>';
        } else {
            $st = $eng->stack();
            $o[] = FluxLayoutE::render($facts, $st, self::takenLine($dir, $facts));   // the result layout (2026.12.05e); render() stays for reference and tests
        }
        // every technical term gets its explanation where it is shown (Glossary.php), plus the list at the end; Unraid page
        // names and the server's disk names become links
        $disks = is_array($facts) ? array_values(array_filter(array_map(fn($x) => ($x['source'] ?? '') === 'array' && ($x['type'] ?? '') !== 'Flash' ? (string)($x['name'] ?? '') : '', $facts['disks'] ?? []))) : [];
        return FluxGlossary::mark(implode("\n", $o), $disks);
    }

    /** "Checked 4 min ago (automatic check 3 h after the array started), 30 s sample, ..." */
    public static function takenLine(string $dir, array $facts, ?int $now = null): string
    {
        $now ??= time();
        $at = strtotime((string)($facts['collected_at'] ?? '')) ?: (int)@filemtime("$dir/facts.json");
        $how = self::takenHow($dir, (int)@filemtime("$dir/facts.json"));
        return 'Checked ' . ($at ? self::dur($now - $at) . ' ago (' . self::h(date('Y-m-d H:i', $at)) . ')' : 'at an unknown time')
            . ($how !== '' ? ', ' . self::h($how) : '') . ', ' . self::h(round((float)($facts['window_s'] ?? 0))) . ' s sample, collector CPU time '
            . self::h($facts['self_cost']['cpu_s'] ?? '?') . ' s.';
    }

    public static function render(array $facts, array $st, ?string $taken = null): string
    {
        $o = [];
        $o[] = '<p class="fc-when">' . ($taken ?? ('Last check: ' . self::h($facts['collected_at'] ?? '?') . ', ' . self::h($facts['window_s'] ?? '?') . ' s window, collector CPU time ' . self::h($facts['self_cost']['cpu_s'] ?? '?') . ' s.')) . '</p>';
        $o[] = '<div class="fc-head">';
        foreach (FluxRender::headline($facts, $st) as $l) {
            $o[] = '<p>' . self::h($l) . '</p>';
        }
        $o[] = '</div>';
        $o[] = self::hardwareHtml($facts, $st);
        $lim = array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'limiting'));
        $hid = array_values(array_filter($st['blockers'], fn($b) => $b['status'] === 'hidden'));
        $o[] = '<h3 class="fc-h">1. What sets the package C-state floor</h3>';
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
            $o[] = '<h3 class="fc-h">2. Hidden blockers: each saves 0 W until the ones above are fixed</h3>';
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
            $o[] = '<div class="fc-econ"><p class="fc-tag">Spin-down: worth it?</p><ul>';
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
            $o[] = '</ul><p class="fc-muted">Assumptions: ' . self::h($e['assumptions']) . ' (start/stop rating)</p></div>';
        }
        if ($st['box']) {
            $o[] = '<h3 class="fc-h">4. Device draw and outside the box</h3>';
            foreach ($st['box'] as $f) {
                $o[] = self::card($f, 'Draw', 'fc-draw');
            }
        }
        if ($st['remainder']) {
            $r = $st['remainder'];
            $o[] = '<h3 class="fc-h">5. What the readings explain (unattributed remainder)</h3>';
            $o[] = '<p>' . self::h(sprintf('%.0f W in total: %s', $r['wall_w'], $r['source'])) . '</p><ul>';
            foreach ($r['lines'] as $l) {
                $o[] = '<li>' . self::h($l) . '</li>';
            }
            $o[] = '</ul><p>' . self::h(sprintf('Explained %.0f-%.0f W; not explained %.0f-%.0f W (%s).', $r['explained_w'][0], $r['explained_w'][1], $r['unattributed_w'][0], $r['unattributed_w'][1], $r['note'])) . '</p>';
            if (!empty($r['overshoot'])) $o[] = '<p class="fc-error" role="note">' . self::h($r['overshoot']['text']) . '</p>';
        }
        $notes = array_merge($st['guards'], $st['info']);
        if ($notes) {
            $o[] = '<h3 class="fc-h">Reading the numbers right</h3><ul class="fc-notes">';
            foreach ($notes as $g) {
                $o[] = '<li><b>' . self::h($g['title']) . '.</b> ' . self::h($g['effect']['text']) . '. ' . self::h($g['explanation']['reason'])
                    . self::h(FluxRender::noteTail($g, fn($r) => FluxGlossary::riskLabel($r) ?? '')) . '</li>';
            }
            $o[] = '</ul>';
        }
        if ($st['missing']) {
            $o[] = '<p class="fc-muted">Not checked (no reading for): ' . self::h(implode(', ', array_slice($st['missing'], 0, 25))) . '</p>';
        }
        return implode("\n", $o);
    }

    /** a command with a copy button (assets/flux.js copies the text of the code element) */
    private static function cmd(string $c): string
    {
        return '<span class="fc-cmd"><code>' . self::h($c) . '</code> <button type="button" class="fc-copy" aria-label="Copy the command ' . self::h($c) . '">Copy</button></span>';
    }

    /** "How to apply" for a command fix: what it gains, try it now, keep it, check it, undo it */
    public static function applyHtml(array $a): string
    {
        $o = ['<details class="fc-apply"><summary>How to apply</summary>'];
        $o[] = '<p><b>What it gains:</b> ' . self::h($a['gain'] ?? '') . '</p>';
        if (($a['persist'] ?? '') === 'sysdrivers') {
            $o[] = '<p><b>Where:</b> Unraid has a setting for this, so use it: Tools > System Drivers, find the driver, edit its modprobe options and enter ' . self::cmd((string)$a['cmd'])
                . ', save, then reboot (the driver reads its options when it loads). Unraid keeps the line in /boot/config/modprobe.d/ on the flash drive.</p>';
        } else {
            $o[] = '<p><b>Try it now</b> (gone after a reboot): open the web terminal (the &gt;_ icon in Unraid\'s top bar) and paste ' . self::cmd((string)$a['cmd']) . '</p>';
            $o[] = '<p><b>Keep it after reboots:</b> we suggest the User Scripts plugin (from Apps): add a script with this line, schedule "At Startup of Array". You can see, change and remove it in the web page, without editing files on the flash drive. The other way is a line in the go file, /boot/config/go on the flash drive, which Unraid runs at every boot (<a href="https://docs.unraid.net/unraid-os/troubleshooting/common-issues/boot-and-startup-failures/" target="_blank" rel="noopener noreferrer">Unraid docs: boot sequence</a>); edit it over the flash share or with the Config File Editor plugin.</p>';
        }
        $o[] = '<p><b>Check it worked:</b> ' . self::cmd((string)($a['verify'] ?? '')) . ' should show ' . self::h($a['expect'] ?? '') . '.</p>';
        $o[] = '<p><b>Undo:</b> ' . (preg_match('/^[a-z]/', (string)($a['undo'] ?? '')) && !str_contains((string)$a['undo'], ' the ') ? self::cmd((string)$a['undo']) : self::h($a['undo'] ?? ''))
            . (($a['persist'] ?? '') === 'sysdrivers' ? '' : ', and remove the line from the script or the go file') . '.</p></details>';
        return implode('', $o);
    }

    /** a small table: head + rows of text */
    public static function table(array $head, array $rows, string $cls = 'fc-table'): string
    {
        $o = ['<div class="fc-tablewrap"><table class="' . $cls . '"><thead><tr>'];
        foreach ($head as $h) $o[] = '<th scope="col">' . self::h($h) . '</th>';
        $o[] = '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $o[] = '<tr>' . implode('', array_map(fn($c) => '<td>' . self::h($c) . '</td>', $r)) . '</tr>';
        }
        $o[] = '</tbody></table></div>';
        return implode('', $o);
    }

    /** the board, its BIOS, and the slot map: which slot or socket is wired to the CPU or the chipset and what is in it */
    public static function hardwareHtml(array $facts, array $st): string
    {
        $h = $facts['host'] ?? [];
        $board = trim((string)($h['board'] ?? ''));
        $bios = trim((string)($h['bios_version'] ?? ''));
        $date = trim((string)($h['bios_date'] ?? ''));
        $o = ['<div class="fc-hw fc-scope"><p><b>Motherboard:</b> ' . self::h($board !== '' ? $board : 'not read')
            . ($bios !== '' ? '; <b>BIOS</b> ' . self::h($bios) . ($date !== '' ? ' (' . self::h($date) . ')' : '') : '')
            . '. The same names as in Tools > Hardware Profile; the devices are listed with the same ids in Tools > System Devices.</p>'];
        $rows = $st['slotmap'] ?? [];
        if ($rows) {
            $o[] = '<details class="fc-slots"><summary>Slots and sockets: wired to the CPU or the chipset</summary>';
            // a slot from the kernel's list (/sys/bus/pci/slots) has a number for a name and no usage field: no device on its
            // address means nothing is in it (the kernel enumerates every device that answers there)
            $o[] = self::table(['Slot or socket', 'Wired to', 'Port', 'In it now'], array_map(fn($r) => [
                $r['slot'] === null ? 'not named by the firmware' : (($r['kind'] ?? '') === 'kernel' ? 'kernel slot ' . $r['slot'] : $r['slot']),
                $r['side'],
                $r['port'] ?? 'not stated',
                $r['device'] ?? (strcasecmp((string)$r['usage'], 'Available') === 0 || ($r['kind'] ?? '') === 'kernel' ? 'empty' : ($r['usage'] !== '' ? strtolower($r['usage']) : 'not stated')),
            ], $rows));
            $o[] = '<p class="fc-muted">From the board\'s slot table (SMBIOS) and the kernel\'s PCI tree. "Not stated" means the data does not say; the board manual\'s block diagram does.</p></details>';
        } else {
            $o[] = '<p class="fc-muted">The board names no slots in its firmware table, so slots are not mapped here; the board manual\'s block diagram or slot table shows which slot is wired to the CPU or the chipset.</p>';
        }
        $o[] = '</div>';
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
        if (is_array($f['table'] ?? null) && !empty($f['table']['rows'])) {
            $t = self::table($f['table']['head'] ?? [], $f['table']['rows']) . (!empty($f['table']['note']) ? '<p class="fc-muted">' . self::h($f['table']['note']) . '</p>' : '');
            $o[] = !empty($f['table']['summary']) ? '<details class="fc-why"><summary>' . self::h($f['table']['summary']) . '</summary>' . $t . '</details>' : $t;
        }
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
        if (($f['verdict'] ?? '') !== '' && $f['verdict'] !== null) {
            $o[] = '<p class="fc-verdict"><b>Compared:</b> ' . self::h($f['verdict']) . '</p>';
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
                $o[] = '<li>' . self::h($x['tool']) . ': ' . self::h($x['how']) . (is_array($x['apply'] ?? null) ? self::applyHtml($x['apply']) : '') . '</li>';
            }
            $o[] = '</ul>';
        }
        $risk = FluxGlossary::riskLabel((string)($f['risk'] ?? 'none'));
        if ($risk !== null) {
            $o[] = '<p class="fc-risk">' . self::h($risk) . '</p>';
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
