<?php
/* History.php - the background history (scripts/flux-sampler): one sample a minute of sources that wake nothing, kept
 * for 14 days as compact aggregates, and what the page makes of them.
 *   Read per sample: /proc/diskstats (each array or pool hard disk's completed reads + writes), Unraid's disks.ini
 *   (spundown, kept by emhttpd in RAM), /proc/stat (interrupts), and the package C-state residency counters in
 *   /dev/cpu/0/msr when that device already exists on an Intel CPU. Nothing here sends a command to a disk.
 *   Kept in RAM (/var/run/unraid-flux-capacitor/history): per disk the minutes with I/O as runs ("start minutes"),
 *   spin-up and spin-down events, one line per hour (samples, interrupts/s, package residency), coverage gaps.
 *   Persisted: one gzip snapshot of those files on the flash drive (/boot/config/plugins/unraid-flux-capacitor/
 *   history.json.gz), written at most once a day and when the array stops; never on an array or pool disk (persistPath
 *   refuses /mnt). A reboot without an array stop loses at most the hours since the last snapshot.
 * Tests: FLUX_TEST_ROOT (fixture root for /proc, /sys, /var/local/emhttp, /dev/cpu), FLUX_RUN_DIR, FLUX_SNAPSHOT, FLUX_CFG;
 * every function takes the time as an argument, so tests/history-test.php runs 14 days on a fake clock.
 * PHP 8.2 compatible. */
declare(strict_types=1);
require_once __DIR__ . '/Wear.php';

final class FluxHistory
{
    public const KEEP_S = 14 * 86400;
    public const SNAPSHOT_EVERY_S = 86400;
    public const GAP_S = 300;          // no sample for longer than this = a hole in the coverage
    public const DELAYS_MIN = [15, 30, 60, 120, 240];   // Unraid's spin-down delay choices shown on the page
    private const MSR = ['tsc' => 0x10, 'PC2' => 0x60D, 'PC3' => 0x3F8, 'PC6' => 0x3F9, 'PC7' => 0x3FA, 'PC8' => 0x630, 'PC9' => 0x631, 'PC10' => 0x632];

    public static function root(): string { return rtrim((string)(getenv('FLUX_TEST_ROOT') ?: ''), '/'); }
    public static function runDir(): string { return (getenv('FLUX_RUN_DIR') ?: '/var/run/unraid-flux-capacitor'); }
    public static function dir(): string { return self::runDir() . '/history'; }
    public static function cfgFile(): string { return getenv('FLUX_CFG') ?: '/boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg'; }

    /** where the snapshot goes: the plugin's folder on the flash drive. Refused anywhere under /mnt (array disks, pools,
     *  user shares): writing there would spin up the disks this history watches. */
    public static function persistPath(?string $p = null): string
    {
        $p ??= (getenv('FLUX_SNAPSHOT') ?: '/boot/config/plugins/unraid-flux-capacitor/history.json.gz');
        $norm = '/' . ltrim(preg_replace('~/+~', '/', $p), '/');
        if (preg_match('~^/mnt(/|$)~', $norm) || str_contains($norm, '/../')) {
            throw new RuntimeException("history: refusing to write $p (array, pool or share path)");
        }
        return $p;
    }

    /** the plugin's cfg: KEY="value" lines */
    public static function cfg(string $key, ?string $default = null): ?string
    {
        $t = is_file(self::cfgFile()) ? (string)file_get_contents(self::cfgFile()) : '';
        return preg_match('/^' . preg_quote($key, '/') . '="?([^"\r\n]*)"?\r?$/m', $t, $m) ? $m[1] : $default;
    }

    /** set one cfg key, keeping the others (the PSU form writes the same file) */
    public static function cfgSet(string $key, string $value): bool
    {
        $f = self::cfgFile();
        $t = is_file($f) ? (string)file_get_contents($f) : '';
        $line = $key . '="' . str_replace(['"', "\n", "\r"], '', $value) . '"';
        $t = preg_match('/^' . preg_quote($key, '/') . '=.*$/m', $t) ? preg_replace('/^' . preg_quote($key, '/') . '=.*$/m', $line, $t) : rtrim($t, "\n") . ($t !== '' ? "\n" : '') . $line . "\n";
        @mkdir(dirname($f), 0755, true);
        return file_put_contents($f, $t) !== false;
    }

    public static function enabled(): bool
    {
        return strtolower((string)self::cfg('SAMPLER', 'on')) !== 'off';
    }

    // ------------------------------------------------------------------ storage

    private static function readState(): array
    {
        $f = self::dir() . '/state.json';
        $s = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($s) ? $s : ['v' => 1, 'first_ts' => null, 'last_ts' => null, 'samples' => 0, 'last_snapshot' => null, 'last_prune' => null,
            'hour' => null, 'disks' => [], 'irq_prev' => null, 'msr_prev' => null];
    }

    private static function writeState(array $s): void
    {
        $f = self::dir() . '/state.json';
        file_put_contents("$f.tmp", json_encode($s));
        rename("$f.tmp", $f);
    }

    private static function append(string $file, string $line): void
    {
        file_put_contents(self::dir() . '/' . $file, $line . "\n", FILE_APPEND);
    }

    private static function lines(string $file): array
    {
        $f = self::dir() . '/' . $file;
        return is_file($f) ? array_values(array_filter(explode("\n", (string)file_get_contents($f)), fn($l) => $l !== '')) : [];
    }

    private static function safeName(string $n): string
    {
        return preg_replace('/[^a-z0-9_]/', '_', strtolower($n));
    }

    // ------------------------------------------------------------------ sources (non-waking)

    /** the array and pool hard disks from disks.ini: name => [dev, spundown, model, tb] (rotational only, no Flash) */
    public static function disks(): array
    {
        $R = self::root();
        $ini = @parse_ini_file("$R/var/local/emhttp/disks.ini", true, INI_SCANNER_RAW) ?: [];
        $out = [];
        foreach ($ini as $name => $d) {
            $dev = (string)($d['device'] ?? '');
            if ($dev === '' || ($d['type'] ?? '') === 'Flash' || !preg_match('/^[a-z0-9]+$/', $dev)) continue;
            $rot = trim((string)@file_get_contents("$R/sys/block/$dev/queue/rotational"));
            if (($d['rotational'] ?? $rot) !== '1' && $rot !== '1') continue;
            $model = trim((string)@file_get_contents("$R/sys/block/$dev/device/model"));
            $sec = (float)trim((string)@file_get_contents("$R/sys/block/$dev/size"));
            $out[(string)($d['name'] ?? $name)] = ['dev' => $dev, 'spundown' => (string)($d['spundown'] ?? ''), 'model' => $model,
                'tb' => $sec > 0 ? round($sec * 512 / 1e12, 1) : null];
        }
        return $out;
    }

    /** /proc/diskstats: dev => completed reads + writes */
    public static function diskIos(): array
    {
        $out = [];
        foreach (explode("\n", (string)@file_get_contents(self::root() . '/proc/diskstats')) as $l) {
            $f = preg_split('/\s+/', trim($l));
            if (count($f) >= 8) $out[$f[2]] = (int)$f[3] + (int)$f[7];
        }
        return $out;
    }

    public static function irqTotal(): ?int
    {
        return preg_match('/^intr (\d+)/m', (string)@file_get_contents(self::root() . '/proc/stat'), $m) ? (int)$m[1] : null;
    }

    /** the package residency counters, or null (no msr device, not Intel, or a read error as in a VM) */
    public static function msr(): ?array
    {
        $R = self::root();
        $dev = "$R/dev/cpu/0/msr";
        if (!is_readable($dev) || !str_contains((string)@file_get_contents("$R/proc/cpuinfo", false, null, 0, 4096), 'GenuineIntel')) return null;
        $h = @fopen($dev, 'rb');
        if (!$h) return null;
        $out = [];
        foreach (self::MSR as $k => $reg) {
            if (@fseek($h, $reg) !== 0) { fclose($h); return null; }
            $b = @fread($h, 8);
            if ($b === false || strlen($b) !== 8) { fclose($h); return null; }
            $out[$k] = unpack('P', $b)[1];
        }
        fclose($h);
        return $out;
    }

    // ------------------------------------------------------------------ one sample

    /** one sample at $now: accesses, spin events, interrupts, residency; hour lines, pruning and the daily snapshot */
    public static function tick(int $now): array
    {
        @mkdir(self::dir(), 0755, true);
        $s = self::readState();
        if ($s['last_ts'] !== null && $now - (int)$s['last_ts'] > self::GAP_S) {
            self::append('gaps.tsv', $s['last_ts'] . "\t" . $now);
        }
        $min = intdiv($now, 60) * 60;
        $ios = self::diskIos();
        $seen = [];
        foreach (self::disks() as $name => $d) {
            $seen[$name] = true;
            $p = $s['disks'][$name] ?? ['dev' => $d['dev'], 'ios' => null, 'spundown' => null, 'run' => null];
            $io = $ios[$d['dev']] ?? null;
            if ($p['dev'] !== $d['dev']) {   // another device under this name (a disk was replaced): start over
                $p = ['dev' => $d['dev'], 'ios' => null, 'spundown' => null, 'run' => $p['run'] ?? null];
            }
            if ($io !== null && $p['ios'] !== null && $io > $p['ios']) {
                $r = $p['run'];
                if ($r !== null && $min - $r[1] <= 60) {
                    $p['run'] = [$r[0], $min];
                } else {
                    if ($r !== null) self::append('runs-' . self::safeName($name) . '.tsv', $r[0] . "\t" . (intdiv($r[1] - $r[0], 60) + 1));
                    $p['run'] = [$min, $min];
                }
            }
            $p['ios'] = $io;   // a counter that went down (reboot, reset) only re-bases
            if ($p['spundown'] !== null && $d['spundown'] !== '' && $d['spundown'] !== $p['spundown']) {
                self::append('events.tsv', $now . "\t" . $name . "\t" . ($d['spundown'] === '1' ? 'down' : 'up'));
            }
            if ($d['spundown'] !== '') $p['spundown'] = $d['spundown'];
            $p['model'] = $d['model'];
            $p['tb'] = $d['tb'];
            $s['disks'][$name] = $p;
        }
        foreach ($s['disks'] as $name => $p) {
            if (!isset($seen[$name])) $s['disks'][$name]['ios'] = null;   // not in disks.ini now (array stopped): no access counted
        }
        // the hour
        $hour = intdiv($now, 3600) * 3600;
        if ($s['hour'] !== null && $s['hour']['h'] !== $hour) {
            self::closeHour($s['hour']);
            $s['hour'] = null;
        }
        $s['hour'] ??= ['h' => $hour, 'n' => 0, 'irq_sum' => 0.0, 'irq_n' => 0, 'res' => [], 'res_n' => 0];
        $s['hour']['n']++;
        $irq = self::irqTotal();
        if ($irq !== null && $s['irq_prev'] !== null && $irq >= $s['irq_prev'][1] && $now > $s['irq_prev'][0] && $now - $s['irq_prev'][0] <= self::GAP_S) {
            $s['hour']['irq_sum'] += ($irq - $s['irq_prev'][1]) / ($now - $s['irq_prev'][0]);
            $s['hour']['irq_n']++;
        }
        $s['irq_prev'] = $irq !== null ? [$now, $irq] : null;
        $m = self::msr();
        if ($m !== null && $s['msr_prev'] !== null && $m['tsc'] > $s['msr_prev']['tsc']) {
            $dt = $m['tsc'] - $s['msr_prev']['tsc'];
            foreach (self::MSR as $k => $_) {
                if ($k === 'tsc') continue;
                $d = $m[$k] - $s['msr_prev'][$k];
                if ($d >= 0) $s['hour']['res'][$k] = ($s['hour']['res'][$k] ?? 0.0) + 100.0 * $d / $dt;
            }
            $s['hour']['res_n']++;
        }
        $s['msr_prev'] = $m;
        $s['first_ts'] ??= $now;
        $s['last_ts'] = $now;
        $s['samples']++;
        if ($s['last_prune'] === null || $now - (int)$s['last_prune'] >= 3600) {
            self::prune($now);
            $s['last_prune'] = $now;
            if ((int)$s['first_ts'] < $now - self::KEEP_S) $s['first_ts'] = $now - self::KEEP_S;
        }
        self::writeState($s);
        if ($s['last_snapshot'] === null || $now - (int)$s['last_snapshot'] >= self::SNAPSHOT_EVERY_S) {
            self::snapshot($now);
        }
        return $s;
    }

    private static function closeHour(array $h): void
    {
        $res = [];
        foreach (['PC2', 'PC3', 'PC6', 'PC7', 'PC8', 'PC9', 'PC10'] as $k) {
            $res[] = $h['res_n'] > 0 && isset($h['res'][$k]) ? sprintf('%.2f', $h['res'][$k] / $h['res_n']) : '';
        }
        self::append('hourly.tsv', implode("\t", array_merge([$h['h'], $h['n'], $h['irq_n'] > 0 ? sprintf('%.1f', $h['irq_sum'] / $h['irq_n']) : ''], $res)));
    }

    /** drop what is older than 14 days (runs that ended before, events, hours, gaps) */
    public static function prune(int $now): void
    {
        $cut = $now - self::KEEP_S;
        foreach (glob(self::dir() . '/*.tsv') ?: [] as $f) {
            $b = basename($f);
            $keep = array_filter(self::lines($b), function ($l) use ($b, $cut) {
                $x = explode("\t", $l);
                return str_starts_with($b, 'runs-') ? (int)$x[0] + 60 * ((int)$x[1] - 1) >= $cut
                    : ($b === 'gaps.tsv' ? (int)$x[1] >= $cut : (int)$x[0] >= $cut);
            });
            file_put_contents($f, $keep ? implode("\n", $keep) . "\n" : '');
        }
    }

    // ------------------------------------------------------------------ persistence

    /** the RAM files as one gzip JSON on the flash drive (atomic: temp file + rename in the same folder) */
    public static function snapshot(int $now): ?int
    {
        $dir = self::dir();
        if (!is_file("$dir/state.json")) return null;
        $s = self::readState();
        $s['last_snapshot'] = $now;
        self::writeState($s);
        $files = [];
        foreach (glob("$dir/*") ?: [] as $f) {
            if (is_file($f) && !str_ends_with($f, '.tmp')) $files[basename($f)] = (string)file_get_contents($f);
        }
        $p = self::persistPath();
        @mkdir(dirname($p), 0755, true);
        $gz = gzencode(json_encode(['v' => 1, 'at' => $now, 'files' => $files]), 9);
        if ($gz === false || file_put_contents("$p.tmp", $gz) === false) return null;
        rename("$p.tmp", $p);
        return strlen($gz);
    }

    /** at start: the RAM files from the snapshot, when RAM has none (after a reboot) */
    public static function restore(): bool
    {
        $dir = self::dir();
        if (is_file("$dir/state.json")) return false;
        $p = self::persistPath();
        $j = is_file($p) ? json_decode((string)@gzdecode((string)file_get_contents($p)), true) : null;
        if (!is_array($j) || !is_array($j['files'] ?? null)) return false;
        @mkdir($dir, 0755, true);
        foreach ($j['files'] as $name => $body) {
            if (preg_match('/^[a-z0-9_.-]+$/i', (string)$name)) file_put_contents("$dir/" . basename((string)$name), (string)$body);
        }
        // counters restart at a reboot: re-base them, keep the open runs and the spin states
        $s = self::readState();
        foreach ($s['disks'] as $n => $d) $s['disks'][$n]['ios'] = null;
        $s['irq_prev'] = null;
        $s['msr_prev'] = null;
        self::writeState($s);
        return true;
    }

    // ------------------------------------------------------------------ reading it back

    /** a disk's minutes with I/O as runs [[start, minutes], ...], the open one included, oldest first */
    public static function runs(string $name, ?array $state = null): array
    {
        $out = [];
        foreach (self::lines('runs-' . self::safeName($name) . '.tsv') as $l) {
            [$a, $n] = array_map('intval', explode("\t", $l));
            $out[] = [$a, $n];
        }
        $r = ($state ?? self::readState())['disks'][$name]['run'] ?? null;
        if ($r !== null) $out[] = [(int)$r[0], intdiv((int)$r[1] - (int)$r[0], 60) + 1];
        return $out;
    }

    /** the window: from the first sample (at most 14 days back) to now */
    public static function window(int $now, ?array $state = null): ?array
    {
        $s = $state ?? self::readState();
        if ($s['first_ts'] === null) return null;
        return [max((int)$s['first_ts'], $now - self::KEEP_S), $now];
    }

    /** model.py load_gaps() input for one disk: {"window_start","window_end","accesses":[epoch,...]} (one per minute with I/O) */
    public static function export(string $name, int $now): ?array
    {
        $s = self::readState();
        $w = self::window($now, $s);
        if ($w === null || !isset($s['disks'][$name])) return null;
        $acc = [];
        foreach (self::runs($name, $s) as [$a, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $t = $a + 60 * $i;
                if ($t >= $w[0] && $t <= $w[1]) $acc[] = $t;
            }
        }
        return ['window_start' => $w[0], 'window_end' => $w[1], 'accesses' => $acc];
    }

    /** the same gaps as model.py gaps_from_accesses(export()), counted: ['window_days','gap_counts'=>[[min,n]..],'tail_min','accesses'] */
    public static function gaps(string $name, int $now, ?array $state = null): ?array
    {
        $s = $state ?? self::readState();
        $w = self::window($now, $s);
        if ($w === null) return null;
        $pairs = [];
        $prev = null;
        $count = 0;
        foreach (self::runs($name, $s) as [$a, $n]) {
            $first = $a >= $w[0] ? $a : $a + 60 * (int)ceil(($w[0] - $a) / 60);   // the run's minutes inside the window
            $last = $a + 60 * min($n - 1, (int)floor(($w[1] - $a) / 60));
            if ($first > $last || $first > $w[1]) continue;
            $m = intdiv($last - $first, 60) + 1;
            if ($prev !== null) $pairs[] = [($first - $prev) / 60.0, 1];
            if ($m > 1) $pairs[] = [1.0, $m - 1];
            $prev = $last;
            $count += $m;
        }
        $days = ($w[1] - $w[0]) / 86400.0;
        // merge equal gaps (model.py counts identical gaps once)
        $c = [];
        foreach ($pairs as [$g, $n]) { $k = sprintf('%.17g', $g); $c[$k] = ($c[$k] ?? 0) + $n; }
        $gc = [];
        foreach ($c as $k => $n) $gc[] = [(float)$k, $n];
        return ['window_days' => $days, 'gap_counts' => $gc, 'tail_min' => $prev === null ? $days * 1440.0 : ($w[1] - $prev) / 60.0, 'accesses' => $count];
    }

    /** gaps as the engine's facts.disk_access wants them: name => [span_h, gaps_min] (gap lists expanded) */
    public static function diskAccess(int $now): array
    {
        $s = self::readState();
        $out = [];
        foreach (array_keys($s['disks']) as $name) {
            $g = self::gaps((string)$name, $now, $s);
            if ($g === null || $g['window_days'] <= 0) continue;
            $list = [];
            foreach ($g['gap_counts'] as [$x, $n]) for ($i = 0; $i < $n; $i++) $list[] = $x;
            $out[$name] = ['span_h' => $g['window_days'] * 24.0, 'gaps_min' => $list];
        }
        return $out;
    }

    /** the money settings (PRICE_KWH, PRICE_PER_TB, CURRENCY in the cfg) as [kwh, per_tb, currency], each null when unset or
     *  invalid; moneyError() says what is wrong with an input */
    public static function money(): array
    {
        $k = self::cfg('PRICE_KWH', '');
        $t = self::cfg('PRICE_PER_TB', '');
        $c = self::cfg('CURRENCY', '');
        return [self::moneyError('kwh', (string)$k) === null && $k !== '' ? (float)$k : null,
            self::moneyError('per_tb', (string)$t) === null && $t !== '' ? (float)$t : null,
            self::moneyError('currency', (string)$c) === null && $c !== '' ? (string)$c : null];
    }

    public static function moneyError(string $field, string $v): ?string
    {
        if ($v === '') return null;   // empty = the default
        if ($field === 'currency') return preg_match('/^[\p{L}\p{Sc} .]{1,8}$/u', $v) ? null : 'Currency: up to 8 letters or a currency sign. Ex. EUR';
        if (!preg_match('/^\d{1,5}(\.\d{1,4})?$/', $v)) return ($field === 'kwh' ? 'Electricity price' : 'Drive price per TB') . ': a number with a dot. Ex. ' . ($field === 'kwh' ? '0.2896' : '45.5');
        $x = (float)$v;
        if ($field === 'kwh' && ($x <= 0 || $x > 5)) return 'Electricity price: between 0 and 5 per kWh. Ex. 0.2896';
        if ($field === 'per_tb' && ($x <= 0 || $x > 2000)) return 'Drive price per TB: between 0 and 2000. Ex. 45.5';
        return null;
    }

    /** put the money settings into FluxEcon (electricity, currency) and FluxWear (drive price per TB) */
    public static function applyMoney(): void
    {
        [$k, $t, $c] = self::money();
        FluxEcon::setMoney($k, $c);
        FluxWear::setPerTb($t);
    }

    /** everything the page shows */
    public static function summary(int $now): ?array
    {
        self::applyMoney();
        $s = self::readState();
        $w = self::window($now, $s);
        if ($w === null) return null;
        $span = max(1, $w[1] - $w[0]);
        $days = $span / 86400.0;
        $holes = 0;
        foreach (self::lines('gaps.tsv') as $l) {
            [$a, $b] = array_map('intval', explode("\t", $l));
            $holes += max(0, min($b, $w[1]) - max($a, $w[0]));
        }
        $coverage = max(0.0, min(100.0, 100.0 * ($span - $holes) / $span));
        $ups = [];
        foreach (self::lines('events.tsv') as $l) {
            [$t, $n, $e] = explode("\t", $l) + [null, null, null];
            if ((int)$t >= $w[0] && $e === 'up') $ups[$n] = ($ups[$n] ?? 0) + 1;
        }
        $disks = [];
        foreach ($s['disks'] as $name => $d) {
            $g = self::gaps((string)$name, $now, $s);
            $prof = FluxWear::profile($d['model'] ?? null, isset($d['tb']) ? (float)$d['tb'] : null);
            $rows = [];
            foreach (self::DELAYS_MIN as $t) {
                $r = ['delay_min' => $t];
                foreach (FluxWear::SCENARIOS as $sc) {
                    $v = FluxWear::verdict($g, $prof, (float)$t, FluxEcon::kwhPrice(), $sc);
                    $r['wakes_per_day'] = $v['wakes_per_day'];
                    $r['kwh_year'] = $v['kwh_saved_per_year'];
                    $r['energy_eur'] = $v['energy_eur_per_year'];
                    $r['net'][$sc] = $v['net_eur_per_year'];
                }
                $r['be'] = array_combine(FluxWear::SCENARIOS, array_map(fn($sc) => FluxWear::breakEvenWakesPerDay($prof, (float)$t, FluxEcon::kwhPrice(), $sc), FluxWear::SCENARIOS));
                $rows[] = $r;
            }
            $disks[] = ['name' => (string)$name, 'dev' => $d['dev'], 'model' => $d['model'] ?? '', 'profile' => $prof,
                'minutes_with_io' => $g['accesses'], 'spinups' => $ups[$name] ?? 0, 'spinups_per_day' => ($ups[$name] ?? 0) / $days,
                'spundown' => $d['spundown'] ?? null, 'delays' => $rows];
        }
        $hours = [];
        foreach (self::lines('hourly.tsv') as $l) {
            $x = explode("\t", $l);
            if ((int)$x[0] >= $w[0]) $hours[] = $x;
        }
        $irq = array_values(array_filter(array_map(fn($x) => $x[2] !== '' ? (float)$x[2] : null, $hours), fn($v) => $v !== null));
        sort($irq);
        $res = [];
        foreach (['PC2', 'PC3', 'PC6', 'PC7', 'PC8', 'PC9', 'PC10'] as $i => $k) {
            $v = array_values(array_filter(array_map(fn($x) => ($x[3 + $i] ?? '') !== '' ? (float)$x[3 + $i] : null, $hours), fn($v) => $v !== null));
            if ($v) $res[$k] = array_sum($v) / count($v);
        }
        return ['window' => $w, 'days' => $days, 'coverage_pct' => $coverage, 'samples' => (int)$s['samples'], 'disks' => $disks,
            'hours' => count($hours), 'irq_median' => $irq ? $irq[intdiv(count($irq) - 1, 2)] : null, 'residency' => $res,
            'last_snapshot' => $s['last_snapshot'], 'snapshot_bytes' => is_file(self::persistPath()) ? filesize(self::persistPath()) : null];
    }
}
