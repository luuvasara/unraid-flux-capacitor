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
    public const SNAPSHOT_RETRY_S = 900;   // after a failed snapshot, the next try
    public const GAP_S = 300;          // no sample for longer than this = a hole in the coverage
    public const DELAYS_MIN = [15, 30, 60, 120, 240];   // the spin-down delay choices of Unraid shown on the page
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

    /** set one cfg key, keeping the others (the PSU form, the prices and the history switch write the same file). Two saves
     *  at once must not lose a key: the read-change-write runs under a lock (a file in RAM, not on the flash drive), and the
     *  new text goes to a temp file that replaces the cfg in one rename, so a reader never sees a half-written or empty cfg.
     *  True only when the whole text was written and the rename worked. */
    public static function cfgSet(string $key, string $value): bool
    {
        $f = self::cfgFile();
        @mkdir(dirname($f), 0755, true);
        @mkdir(self::runDir(), 0755, true);
        $lk = @fopen(self::runDir() . '/cfg.lock', 'c');
        if ($lk === false || !flock($lk, LOCK_EX)) {
            if ($lk) fclose($lk);
            return false;
        }
        try {
            $t = is_file($f) ? (string)file_get_contents($f) : '';
            $line = $key . '="' . str_replace(['"', "\n", "\r"], '', $value) . '"';
            $t = preg_match('/^' . preg_quote($key, '/') . '=.*$/m', $t) ? preg_replace('/^' . preg_quote($key, '/') . '=.*$/m', $line, $t) : rtrim($t, "\n") . ($t !== '' ? "\n" : '') . $line . "\n";
            if (@file_put_contents("$f.tmp", $t) !== strlen($t) || !@rename("$f.tmp", $f)) {
                @unlink("$f.tmp");
                return false;
            }
            return true;
        } finally {
            flock($lk, LOCK_UN);
            fclose($lk);
        }
    }

    /** the history switch of the page: save SAMPLER, then start or stop the sampler with $script and report whether that worked.
     *  [saved, on, applied, error]: applied is false when the script exits non-zero (it did not start or stop), so the page can
     *  say "saved, but the sampler did not start" instead of showing it on. */
    public static function samplerSwitch(bool $on, string $script): array
    {
        $saved = self::cfgSet('SAMPLER', $on ? 'on' : 'off');
        $out = [];
        $rc = 1;
        exec(escapeshellarg($script) . ($on ? ' start' : ' stop') . ' 2>&1', $out, $rc);
        $r = ['saved' => $saved, 'on' => $on, 'applied' => $rc === 0];
        if ($rc !== 0) $r['error'] = trim(implode(' ', array_slice($out, -3))) ?: "exit code $rc";
        return $r;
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

    /** the array and pool hard disks from disks.ini: name => [dev, spundown, model, tb, id] (rotational only, no Flash). id is
     *  the identity of the drive (disks.ini id = model and serial, else the wwid of the kernel): a slot name or a device name can move
     *  to another drive, the id does not */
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
            $model = self::model($dev);
            $sec = (float)trim((string)@file_get_contents("$R/sys/block/$dev/size"));
            $id = trim((string)($d['id'] ?? ''));
            if ($id === '') $id = trim((string)@file_get_contents("$R/sys/block/$dev/device/wwid"));
            $out[(string)($d['name'] ?? $name)] = ['dev' => $dev, 'spundown' => (string)($d['spundown'] ?? ''), 'model' => $model,
                'tb' => $sec > 0 ? round($sec * 512 / 1e12, 1) : null, 'id' => $id];
        }
        return $out;
    }

    /** a drive's model: sysfs device/model is the 16-character SCSI INQUIRY product ("ST24000NM002H-3K"); udev's database
     *  (RAM) has the whole ATA model (ID_MODEL, spaces as "_"), taken when it starts with the sysfs text */
    public static function model(string $dev): string
    {
        $R = self::root();
        $m = trim((string)preg_replace('/\s+/', ' ', (string)@file_get_contents("$R/sys/block/$dev/device/model")));
        $mm = trim((string)@file_get_contents("$R/sys/block/$dev/dev"));
        if ($mm !== '' && preg_match('/^E:ID_MODEL=(.+)$/m', (string)@file_get_contents("$R/run/udev/data/b$mm"), $x)) {
            $u = trim((string)preg_replace('/\s+/', ' ', str_replace('_', ' ', $x[1])));
            if (strlen($u) > strlen($m) && str_starts_with($u, $m)) return $u;
        }
        return $m;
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

    /** the package residency counters, or null (no msr device, not Intel, or a read error as in a VM). A register is read
     *  at the file offset of its number. PHP before 8.3 refuses fseek() on a character device ("Stream does not support
     *  seeking", seen with php 7.4 and 8.2 on /dev/zero; 8.3 seeks), and Unraid 6.12 ships PHP 8.2: there the counters
     *  are read with dd (coreutils, seeks with lseek as the msr device of the kernel expects) */
    public static function msr(): ?array
    {
        $R = self::root();
        $dev = "$R/dev/cpu/0/msr";
        if (!is_readable($dev) || !str_contains((string)@file_get_contents("$R/proc/cpuinfo", false, null, 0, 4096), 'GenuineIntel')) return null;
        $h = @fopen($dev, 'rb');
        if (!$h) return null;
        $out = [];
        foreach (self::MSR as $k => $reg) {
            if (@fseek($h, $reg) !== 0) { fclose($h); return self::msrDd($dev); }
            $b = @fread($h, 8);
            if ($b === false || strlen($b) !== 8) { fclose($h); return null; }
            $out[$k] = unpack('P', $b)[1];
        }
        fclose($h);
        return $out;
    }

    /** the same registers through dd, one 8-byte read at the offset of each register; null unless every read gave 8 bytes */
    public static function msrDd(string $dev): ?array
    {
        $cmd = 'for r in ' . implode(' ', array_map('intval', self::MSR)) . '; do dd if=' . escapeshellarg($dev)
            . ' bs=8 count=1 skip=$r iflag=skip_bytes status=none || exit 1; done 2>/dev/null';
        $p = @popen($cmd, 'r');
        if ($p === false) return null;
        $b = (string)stream_get_contents($p);
        if (pclose($p) !== 0 || strlen($b) !== 8 * count(self::MSR)) return null;
        $out = [];
        $i = 0;
        foreach (self::MSR as $k => $_) $out[$k] = unpack('P', substr($b, 8 * $i++, 8))[1];
        return $out;
    }

    // ------------------------------------------------------------------ one sample

    /** one sample at $now: accesses, spin events, interrupts, residency; hour lines, pruning and the daily snapshot */
    public static function tick(int $now): array
    {
        @mkdir(self::dir(), 0755, true);
        $s = self::readState();
        // one sample a minute: a sampler started again within the same minute (plugin update, page switch, a restart) adds none,
        // or the hour line would count 61-62 samples and the minute's I/O twice
        if ($s['last_ts'] !== null && intdiv($now, 60) === intdiv((int)$s['last_ts'], 60)) {
            return $s;
        }
        if ($s['last_ts'] !== null && $now - (int)$s['last_ts'] > self::GAP_S) {
            self::append('gaps.tsv', $s['last_ts'] . "\t" . $now);
        }
        $min = intdiv($now, 60) * 60;
        $ios = self::diskIos();
        $seen = [];
        foreach (self::disks() as $name => $d) {
            $seen[$name] = true;
            $p = $s['disks'][$name] ?? null;
            if ($p !== null && ($p['id'] ?? '') !== '' && $d['id'] !== '' && $p['id'] !== $d['id']) {
                // another drive in this slot (a replacement): its own series starts now; the runs and spin
                // events of the old drive would otherwise be priced with the model and size of the new one
                self::dropDisk((string)$name);
                $p = null;
            }
            $p ??= ['dev' => $d['dev'], 'ios' => null, 'spundown' => null, 'run' => null, 'since' => $now];
            $io = $ios[$d['dev']] ?? null;
            if ($p['dev'] !== $d['dev']) {   // the same drive (or one without an id) under another device name: the counter re-bases, the series stays
                $p = ['dev' => $d['dev'], 'ios' => null, 'spundown' => null] + $p;
            }
            if ($d['id'] !== '') $p['id'] = $d['id'];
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
        // a parity check, parity sync or rebuild (var.ini mdResyncPos > 0, pauses included): its stretch is kept, so the page can
        // leave it out of the observed time (every disk is busy then, which says nothing about what wakes them)
        $rs = self::resyncState();
        if ($rs['running']) {
            $s['resync'] = [(int)($s['resync'][0] ?? $now), $now];
        } elseif (isset($s['resync'])) {
            self::append('resync.tsv', (int)$s['resync'][0] . "\t" . $now);
            unset($s['resync']);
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
        // a failed snapshot (flash full or read-only) is tried again after SNAPSHOT_RETRY_S, not every minute
        $due = $s['last_snapshot'] === null || $now - (int)$s['last_snapshot'] >= self::SNAPSHOT_EVERY_S;
        $backoff = ($s['last_snapshot_try'] ?? null) !== null && $now - (int)$s['last_snapshot_try'] < self::SNAPSHOT_RETRY_S;
        if ($due && !$backoff) {
            self::snapshot($now);
            $s = self::readState();
        }
        return $s;
    }

    /** the series of a slot ends (another drive took the slot): its runs file and its spin events go */
    private static function dropDisk(string $name): void
    {
        @unlink(self::dir() . '/runs-' . self::safeName($name) . '.tsv');
        $keep = array_filter(self::lines('events.tsv'), fn($l) => (explode("\t", $l)[1] ?? '') !== $name);
        if (is_file(self::dir() . '/events.tsv')) file_put_contents(self::dir() . '/events.tsv', $keep ? implode("\n", $keep) . "\n" : '');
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
                    : (in_array($b, ['gaps.tsv', 'resync.tsv'], true) ? (int)($x[1] ?? 0) >= $cut : (int)$x[0] >= $cut);
            });
            file_put_contents($f, $keep ? implode("\n", $keep) . "\n" : '');
        }
    }

    // ------------------------------------------------------------------ persistence

    /** why the last snapshot() returned null ('' after a good one) */
    public static string $snapshotError = '';

    /** the RAM files as one gzip JSON on the flash drive (atomic: temp file + rename in the same folder). last_snapshot is
     *  set only after the whole file was written and renamed into place: a full or read-only flash leaves it as it was (the
     *  page then does not say "saved"), records the try, and tick() tries again after SNAPSHOT_RETRY_S */
    public static function snapshot(int $now): ?int
    {
        $dir = self::dir();
        self::$snapshotError = '';
        if (!is_file("$dir/state.json")) { self::$snapshotError = 'no history yet'; return null; }
        $s = self::readState();
        $saved = $s;
        $saved['last_snapshot'] = $now;   // what the snapshot holds: the state as it is once this write succeeded
        unset($saved['last_snapshot_try']);
        $files = [];
        foreach (glob("$dir/*") ?: [] as $f) {
            if (is_file($f) && !str_ends_with($f, '.tmp')) $files[basename($f)] = (string)file_get_contents($f);
        }
        $files['state.json'] = (string)json_encode($saved);
        $p = self::persistPath();
        @mkdir(dirname($p), 0755, true);
        $gz = gzencode((string)json_encode(['v' => 1, 'at' => $now, 'files' => $files]), 9);
        $err = $gz === false ? 'could not compress' : null;
        if ($err === null && @file_put_contents("$p.tmp", $gz) !== strlen($gz)) $err = 'could not write ' . $p . '.tmp (flash full or read-only?)';
        if ($err === null && !@rename("$p.tmp", $p)) $err = 'could not rename the snapshot into place';
        if ($err !== null) {
            @unlink("$p.tmp");
            $s = self::readState();
            $s['last_snapshot_try'] = $now;
            self::writeState($s);
            self::$snapshotError = $err;
            return null;
        }
        $s = self::readState();
        $s['last_snapshot'] = $now;
        unset($s['last_snapshot_try']);
        self::writeState($s);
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
        // a tick between reading the TSV and the state can have closed this run into the TSV already: count it once
        $lastStart = $out ? $out[count($out) - 1][0] : null;
        if ($r !== null && (int)$r[0] !== $lastStart) $out[] = [(int)$r[0], intdiv((int)$r[1] - (int)$r[0], 60) + 1];
        return $out;
    }

    /** the window: from the first sample (at most 14 days back) to the last sample plus one interval, and never past now.
     *  A sampler that stopped leaves no hole line (the next tick writes it), so the window must end where the data ends:
     *  otherwise the dead time counts as covered and as idle */
    public static function window(int $now, ?array $state = null): ?array
    {
        $s = $state ?? self::readState();
        if ($s['first_ts'] === null) return null;
        $end = $s['last_ts'] !== null ? min($now, (int)$s['last_ts'] + 60) : $now;
        return [max((int)$s['first_ts'], $now - self::KEEP_S), max($end, (int)$s['first_ts'])];
    }

    /** the unsampled stretches (gaps.tsv: last sample before, first sample after) inside [$a, $b], clipped, oldest first */
    public static function holes(int $a, int $b): array
    {
        $out = [];
        foreach (self::lines('gaps.tsv') as $l) {
            [$x, $y] = array_map('intval', explode("\t", $l) + [0, 0]);
            $x = max($x, $a);
            $y = min($y, $b);
            if ($y > $x) $out[] = [$x, $y];
        }
        usort($out, fn($p, $q) => $p[0] <=> $q[0]);
        return $out;
    }

    /** Unraid's resync state from var.ini (RAM, kept by emhttpd): running = mdResyncPos > 0 (a check, sync or rebuild that is
     *  running or paused), tz = the server's time zone (timeZone; the PHP CLI default is UTC on Unraid) */
    public static function resyncState(): array
    {
        $v = @parse_ini_file(self::root() . '/var/local/emhttp/var.ini', false, INI_SCANNER_RAW) ?: [];
        return ['running' => (int)($v['mdResyncPos'] ?? 0) > 0, 'tz' => (string)($v['timeZone'] ?? '')];
    }

    /** the finished checks, syncs and rebuilds in Unraid's /boot/config/parity-checks.log: [[start, end], ...]. A line is
     *  "date|duration s|speed|status|errors|action|size" in the server's local time (scripts/parity_history of the webGUI);
     *  the Parity Check Tuning plugin adds the elapsed time from start to end (pauses included) as field 8. Without it the
     *  stretch is the duration before the end (a check paused overnight is then shorter than it was) */
    public static function parityLog(string $tz): array
    {
        $f = self::root() . '/boot/config/parity-checks.log';
        if (!is_readable($f)) return [];
        try {
            $zone = new DateTimeZone($tz !== '' ? $tz : date_default_timezone_get());
        } catch (Exception $e) {
            $zone = new DateTimeZone(date_default_timezone_get());
        }
        $out = [];
        foreach (explode("\n", (string)@file_get_contents($f)) as $l) {
            $x = explode('|', trim($l));
            if (count($x) < 2 || !ctype_digit(trim($x[1]))) continue;
            $d = DateTime::createFromFormat('!Y M j H:i:s', (string)preg_replace('/\s+/', ' ', trim($x[0])), $zone);
            if ($d === false) continue;
            $end = $d->getTimestamp();
            $len = (int)trim($x[1]);
            $wall = isset($x[7]) && ctype_digit(trim($x[7])) && (int)trim($x[7]) >= $len ? (int)trim($x[7]) : $len;
            if ($wall > 0) $out[] = [$end - $wall, $end];
        }
        return $out;
    }

    /** the parity check, parity sync and rebuild stretches inside [$a, $b], merged, oldest first: the ones the sampler saw
     *  (resync.tsv, the open one in the state) and the ones in parity-checks.log (checks from before the sampler or this version) */
    public static function resyncs(int $a, int $b, ?array $state = null): array
    {
        $s = $state ?? self::readState();
        $list = [];
        foreach (self::lines('resync.tsv') as $l) {
            [$x, $y] = array_map('intval', explode("\t", $l) + [0, 0]);
            $list[] = [$x, $y];
        }
        if (is_array($s['resync'] ?? null)) $list[] = [(int)$s['resync'][0], (int)$s['resync'][1] + 60];
        foreach (self::parityLog(self::resyncState()['tz']) as $p) $list[] = $p;
        return self::merge($list, $a, $b);
    }

    /** intervals clipped to [$a, $b] and merged where they overlap or touch, oldest first */
    public static function merge(array $list, int $a, int $b): array
    {
        $c = [];
        foreach ($list as [$x, $y]) {
            $x = max((int)$x, $a);
            $y = min((int)$y, $b);
            if ($y > $x) $c[] = [$x, $y];
        }
        usort($c, fn($p, $q) => $p[0] <=> $q[0]);
        $out = [];
        foreach ($c as $iv) {
            $n = count($out);
            if ($n && $iv[0] <= $out[$n - 1][1]) $out[$n - 1][1] = max($out[$n - 1][1], $iv[1]);
            else $out[] = $iv;
        }
        return $out;
    }

    /** a run of minutes with I/O [first, last] without the minutes inside a resync stretch (start <= minute < end): the pieces */
    private static function cut(int $first, int $last, array $rs): array
    {
        $out = [[$first, $last]];
        foreach ($rs as [$x, $y]) {
            $next = [];
            foreach ($out as [$p, $q]) {
                $lo = intdiv($x + 59, 60) * 60;   // the first minute start >= $x
                $hi = intdiv($y - 1, 60) * 60;    // the last minute start < $y
                if ($hi < $p || $lo > $q || $lo > $hi) { $next[] = [$p, $q]; continue; }
                if ($p < $lo) $next[] = [$p, $lo - 60];
                if ($q > $hi) $next[] = [$hi + 60, $q];
            }
            $out = $next;
        }
        return $out;
    }

    /** the window of one disk: the history window, from the moment the series of this drive started (a replaced drive starts anew) */
    private static function diskWindow(string $name, int $now, array $s): ?array
    {
        $w = self::window($now, $s);
        if ($w === null) return null;
        $since = $s['disks'][$name]['since'] ?? null;
        return [$since !== null ? min($w[1], max($w[0], (int)$since)) : $w[0], $w[1]];
    }

    /** model.py load_gaps() input for one disk: {"window_start","window_end","accesses":[epoch,...],"holes":[[a,b],...]} (one
     *  access per minute with I/O; holes = the stretches with no sample, which model.py leaves out of the gaps and the span) */
    public static function export(string $name, int $now): ?array
    {
        $s = self::readState();
        $w = self::diskWindow($name, $now, $s);
        if ($w === null || !isset($s['disks'][$name])) return null;
        $rs = self::resyncs($w[0], $w[1], $s);
        $inRs = function (int $t) use ($rs): bool {
            foreach ($rs as [$x, $y]) if ($t >= $x && $t < $y) return true;
            return false;
        };
        $acc = [];
        foreach (self::runs($name, $s) as [$a, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $t = $a + 60 * $i;
                if ($t >= $w[0] && $t <= $w[1] && !$inRs($t)) $acc[] = $t;
            }
        }
        // a parity check or rebuild is handed over as a hole: model.py leaves it out of the gaps and the span, as gaps() does
        return ['window_start' => $w[0], 'window_end' => $w[1], 'accesses' => $acc, 'holes' => self::merge(array_merge(self::holes($w[0], $w[1]), $rs), $w[0], $w[1])];
    }

    /** the same gaps as model.py gaps_from_accesses(export()), counted: ['window_days','gap_counts'=>[[min,n]..],'tail_min','accesses'].
     *  Only observed time counts: a gap that spans a hole in the sampling is left out (what happened in the hole is unknown, so
     *  it is neither idle time nor a wake), window_days is the window minus the holes, and the tail starts after the last hole */
    public static function gaps(string $name, int $now, ?array $state = null): ?array
    {
        $s = $state ?? self::readState();
        $w = self::diskWindow($name, $now, $s);
        if ($w === null) return null;
        // left out: the holes (no sample) and the parity check / rebuild stretches (every disk busy: nothing to learn about wakes)
        $rs = self::resyncs($w[0], $w[1], $s);
        $out = self::merge(array_merge(self::holes($w[0], $w[1]), $rs), $w[0], $w[1]);
        $crosses = function (int $a, int $b) use ($out): bool {
            foreach ($out as [$x, $y]) if ($x < $b && $y > $a) return true;
            return false;
        };
        $pairs = [];
        $prev = null;
        $count = 0;
        foreach (self::runs($name, $s) as [$a, $n]) {
            $first = $a >= $w[0] ? $a : $a + 60 * (int)ceil(($w[0] - $a) / 60);   // the run's minutes inside the window
            $last = $a + 60 * min($n - 1, (int)floor(($w[1] - $a) / 60));
            if ($first > $last || $first > $w[1]) continue;
            foreach (self::cut($first, $last, $rs) as [$first, $last]) {
                $m = intdiv($last - $first, 60) + 1;
                if ($prev !== null && !$crosses($prev, $first)) $pairs[] = [($first - $prev) / 60.0, 1];
                if ($m > 1) $pairs[] = [1.0, $m - 1];
                $prev = $last;
                $count += $m;
            }
        }
        $obs = ($w[1] - $w[0]) - array_sum(array_map(fn($h) => $h[1] - $h[0], $out));
        $days = max(0, $obs) / 86400.0;
        $tailFrom = $prev;
        if ($prev !== null) foreach ($out as [$x, $y]) if ($y > $tailFrom && $x < $w[1]) $tailFrom = $y;
        // merge equal gaps (model.py counts identical gaps once)
        $c = [];
        foreach ($pairs as [$g, $n]) { $k = sprintf('%.17g', $g); $c[$k] = ($c[$k] ?? 0) + $n; }
        $gc = [];
        foreach ($c as $k => $n) $gc[] = [(float)$k, $n];
        return ['window_days' => $days, 'gap_counts' => $gc, 'tail_min' => $prev === null ? $days * 1440.0 : ($w[1] - $tailFrom) / 60.0, 'accesses' => $count];
    }

    /** gaps as the engine's facts.disk_access wants them: name => [span_h, gaps_min, dev, id] (gap lists expanded). dev and
     *  id say which drive the gaps belong to: the engine attaches them only to the same drive */
    public static function diskAccess(int $now): array
    {
        $s = self::readState();
        $out = [];
        foreach (array_keys($s['disks']) as $name) {
            $g = self::gaps((string)$name, $now, $s);
            if ($g === null || $g['window_days'] <= 0) continue;
            $list = [];
            foreach ($g['gap_counts'] as [$x, $n]) for ($i = 0; $i < $n; $i++) $list[] = $x;
            $out[$name] = ['span_h' => $g['window_days'] * 24.0, 'gaps_min' => $list, 'dev' => (string)($s['disks'][$name]['dev'] ?? ''), 'id' => (string)($s['disks'][$name]['id'] ?? '')];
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
        $holes = array_sum(array_map(fn($h) => $h[1] - $h[0], self::holes($w[0], $w[1])));
        $coverage = max(0.0, min(100.0, 100.0 * ($span - $holes) / $span));
        // spin-ups during a parity check or rebuild (its start spins every disk up) are left out with its time
        $rs = self::resyncs($w[0], $w[1], $s);
        $ups = [];
        foreach (self::lines('events.tsv') as $l) {
            [$t, $n, $e] = explode("\t", $l) + [null, null, null];
            if ((int)$t < $w[0] || $e !== 'up') continue;
            foreach ($rs as [$x, $y]) if ((int)$t >= $x && (int)$t < $y) continue 2;
            $ups[$n] = ($ups[$n] ?? 0) + 1;
        }
        $disks = [];
        foreach ($s['disks'] as $name => $d) {
            $g = self::gaps((string)$name, $now, $s);
            $obsDays = (float)$g['window_days'];   // observed days of this drive: holes and the time before a replacement left out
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
                'minutes_with_io' => $g['accesses'], 'spinups' => $ups[$name] ?? 0, 'spinups_per_day' => $obsDays > 0 ? ($ups[$name] ?? 0) / $obsDays : 0.0,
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
            'resync' => $rs, 'resync_s' => array_sum(array_map(fn($r) => $r[1] - $r[0], $rs)),
            'last_ts' => $s['last_ts'] !== null ? (int)$s['last_ts'] : null, 'stale_s' => $s['last_ts'] !== null ? max(0, $now - (int)$s['last_ts']) : null,
            'hours' => count($hours), 'irq_median' => $irq ? $irq[intdiv(count($irq) - 1, 2)] : null, 'residency' => $res,
            'last_snapshot' => $s['last_snapshot'], 'snapshot_failed' => $s['last_snapshot_try'] ?? null, 'snapshot_bytes' => is_file(self::persistPath()) ? filesize(self::persistPath()) : null];
    }
}
