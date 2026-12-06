<?php
/* DiskTalkers.php - who wakes each hard disk, as the separate Disk Talkers plugin (Community Applications name
 * "Disk Talkers") attributes it. Flux Capacitor measures how often a disk wakes; Disk Talkers watches file access on the
 * array and pools and names the container, VM, host service or script behind it. This file only READS its
 * own JSON output (/tmp/disk.talkers/state.json, rewritten by its collector every 5 s): it never writes its files,
 * never starts or stops it and never calls its page or control scripts. No Disk Talkers code is used here.
 *
 * Fields relied on (learned from a real 2026.11.22a install, fixtures in tests/disktalkers/):
 *   generated_at (a time with its offset), ok, dependency_blocked / collector_mode, dependency.name,
 *   disks[].{id, kind, device} (id = the mount name: disk1, a pool name, an Unassigned Devices mount),
 *   history.periods.<weekly|daily>.{window_seconds, disks.<id>.{sessions[].trigger_talker.{name,kind}, top_talkers[].{name,kind,percent}}}.
 * Anything else in the file is ignored; a missing or wrongly typed field among these makes the whole file
 * "unrecognised" instead of a guess. Disk Talkers keeps only the 3 newest spin-ups per disk in that file.
 * Disks are matched to Flux Capacitor disks through the kit DriveMap records (kernel, md and mapper names, Unraid
 * slot), never by position. PHP 8.2 compatible. */
declare(strict_types=1);

final class FluxDiskTalkers
{
    public const ForumUrl = "https://forums.unraid.net/topic/198305-plugin-disk-talkers/";
    public const PageUrl = "/Tools/DiskTalkers";
    /** the collector writes every 5 s; older than this = not running now */
    public const STALE_S = 120;
    public const MAX_BYTES = 16 * 1024 * 1024;

    private static array $cache = [];

    private static function root(): string { return rtrim((string)(getenv('FLUX_TEST_ROOT') ?: ''), '/'); }

    /** Disk Talkers is installed: its plugin file or its page folder exists (Unraid keeps /var/log/plugins/<name>.plg for installed plugins) */
    public static function installed(): bool
    {
        $R = self::root();
        return is_file("$R/var/log/plugins/disk.talkers.plg") || is_dir("$R/usr/local/emhttp/plugins/disk.talkers");
    }

    public static function statePath(): string
    {
        return (string)(getenv('FLUX_DT_STATE') ?: self::root() . '/tmp/disk.talkers/state.json');
    }

    /**
     * The status of Disk Talkers data at $now:
     *   state: absent | unreadable | blocked | stale | unrecognised | ok
     *   why:   one plain sentence for the reader (empty for absent/ok)
     *   age:   seconds since Disk Talkers wrote the file (null when unknown)
     *   disks: Disk Talkers id => [id, kind, device, triggers => [[name, kind, count]], awake => [[name, kind, percent]]]
     *   period: the window the attribution covers, in seconds (null when Disk Talkers has no history yet)
     */
    public static function read(int $now, ?bool $installed = null, ?string $path = null): array
    {
        $installed ??= self::installed();
        $path ??= self::statePath();
        $base = ['state' => 'absent', 'why' => '', 'age' => null, 'disks' => [], 'period' => null];
        // not installed = absent, even with a state file: removing Disk Talkers leaves its last file in /tmp until a reboot
        // (seen on the test VM, 2026-12-06), and data from a removed plugin is no attribution
        if (!$installed) return $base;
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return ['state' => 'unreadable', 'why' => 'Disk Talkers is installed but has written no data yet (its collector may not be running).'] + $base;
        }
        $st = @stat($path);
        if ($st === false || !is_readable($path)) {
            return ['state' => 'unreadable', 'why' => 'Disk Talkers\' data file cannot be read (permission or I/O error).'] + $base;
        }
        if ($st['size'] > self::MAX_BYTES) {
            return ['state' => 'unrecognised', 'why' => 'Disk Talkers\' data file is larger than ' . (self::MAX_BYTES >> 20) . ' MB, so it was not read.'] + $base;
        }
        $key = $path . '|' . $st['mtime'] . '|' . $st['size'] . '|' . $st['ino'];
        if (!isset(self::$cache[$key])) {
            $raw = @file_get_contents($path);
            self::$cache = [$key => $raw === false ? ['state' => 'unreadable'] : self::parse($raw)];
        }
        $p = self::$cache[$key];
        if ($p['state'] === 'unreadable') {
            return ['state' => 'unreadable', 'why' => 'Disk Talkers\' data file cannot be read (permission or I/O error).'] + $base;
        }
        if ($p['state'] === 'unrecognised') {
            return ['state' => 'unrecognised', 'why' => 'Unrecognised Disk Talkers data (' . $p['why'] . '), so nothing is attributed. A newer Disk Talkers may have changed its format.'] + $base;
        }
        $age = $now - $p['generated'];
        if ($p['state'] === 'blocked') {
            return ['state' => 'blocked', 'age' => $age, 'why' => 'Disk Talkers is installed but its collector is not running: it reports that it needs ' . $p['dep'] . '.'] + $base;
        }
        if ($age > self::STALE_S || $age < -self::STALE_S) {
            return ['state' => 'stale', 'age' => $age, 'why' => $age > 0
                ? 'Disk Talkers\' data is ' . self::ago($age) . ' old (it writes every 5 seconds while it runs), so its collector is not running now and nothing is attributed.'
                : 'Disk Talkers\' data is dated ' . self::ago(-$age) . ' in the future (a clock change?), so nothing is attributed.'] + $base;
        }
        return ['state' => 'ok', 'age' => max(0, $age), 'disks' => $p['disks'], 'period' => $p['period']] + $base;
    }

    public static function ago(int $s): string
    {
        return $s === 1 ? '1 second' : ($s < 120 ? "$s seconds" : ($s < 7200 ? intdiv($s, 60) . ' minutes' : ($s < 172800 ? intdiv($s, 3600) . ' hours' : intdiv($s, 86400) . ' days')));
    }

    /** the file text -> [state => ok|blocked|unrecognised, ...]; never throws */
    public static function parse(string $raw): array
    {
        $bad = fn(string $why) => ['state' => 'unrecognised', 'why' => $why];
        $j = json_decode($raw, true, 64);
        if (!is_array($j) || array_is_list($j)) return $bad('not a JSON object');
        $gen = $j['generated_at'] ?? null;
        $t = is_string($gen) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $gen) ? strtotime($gen) : false;
        if ($t === false) return $bad('no readable generated_at time');
        if (($j['dependency_blocked'] ?? false) === true || ($j['collector_mode'] ?? '') === 'dependency-blocked') {
            $dep = is_array($j['dependency'] ?? null) && is_string($j['dependency']['name'] ?? null) ? self::clip($j['dependency']['name']) : 'a dependency';
            return ['state' => 'blocked', 'generated' => $t, 'dep' => $dep];
        }
        if (array_key_exists('ok', $j) && $j['ok'] !== true) return $bad('it reports ok = false');
        if (!is_array($j['disks'] ?? null) || !array_is_list($j['disks'])) return $bad('no disks list');
        $disks = [];
        foreach ($j['disks'] as $d) {
            if (!is_array($d) || !is_string($d['id'] ?? null) || $d['id'] === '') return $bad('a disk without an id');
            $disks[$d['id']] = ['id' => $d['id'], 'kind' => is_string($d['kind'] ?? null) ? $d['kind'] : '', 'device' => is_string($d['device'] ?? null) ? $d['device'] : '',
                'triggers' => [], 'awake' => []];
        }
        $period = null;
        $h = $j['history'] ?? null;
        if ($h !== null) {
            if (!is_array($h) || !is_array($h['periods'] ?? null)) return $bad('history without periods');
            $per = null;
            foreach (['weekly', 'daily'] as $k) if (isset($h['periods'][$k])) { $per = $h['periods'][$k]; break; }
            if ($per !== null) {
                if (!is_array($per) || !is_numeric($per['window_seconds'] ?? null) || !is_array($per['disks'] ?? null)) return $bad('a history period without window_seconds or disks');
                $period = (int)$per['window_seconds'];
                foreach ($per['disks'] as $id => $pd) {
                    $id = (string)$id;
                    if (!isset($disks[$id])) continue;
                    if (!is_array($pd) || !is_array($pd['sessions'] ?? []) || !is_array($pd['top_talkers'] ?? [])) return $bad('a history disk entry of an unknown shape');
                    $count = [];
                    foreach ($pd['sessions'] ?? [] as $s) {
                        $tt = is_array($s) ? ($s['trigger_talker'] ?? null) : null;
                        if (!is_array($tt) || !is_string($tt['name'] ?? null)) return $bad('a spin-up without trigger_talker.name');
                        $k = self::label((string)($tt['id'] ?? ''), $tt['name']) . "\0" . self::clip((string)($tt['kind'] ?? ''));
                        $count[$k] = ($count[$k] ?? 0) + 1;
                    }
                    arsort($count);
                    foreach ($count as $k => $c) { [$n, $kd] = explode("\0", (string)$k); $disks[$id]['triggers'][] = [$n, $kd, $c]; }
                    foreach ($pd['top_talkers'] ?? [] as $t2) {
                        if (!is_array($t2) || !is_string($t2['name'] ?? null) || !is_numeric($t2['percent'] ?? null)) return $bad('a top talker without name or percent');
                        $disks[$id]['awake'][] = [self::label((string)($t2['id'] ?? ''), $t2['name']), self::clip((string)($t2['kind'] ?? '')), (float)$t2['percent']];
                    }
                }
            }
        }
        return ['state' => 'ok', 'generated' => $t, 'disks' => $disks, 'period' => $period];
    }

    /** Disk Talkers two placeholder sources get a plain label (their ids are "service:Idle (spun up)" and
     *  "service:Unattributed activity"); every other source keeps the name Disk Talkers gives it */
    private static function label(string $id, string $name): string
    {
        if ($id === 'service:Idle (spun up)') return 'no source seen (idle while spun up)';
        if ($id === 'service:Unattributed activity') return 'no source seen (unattributed activity)';
        return self::clip($name);
    }

    private static function clip(string $s): string
    {
        $s = preg_replace('/[\x00-\x1f\x7f]/u', ' ', $s) ?? '';
        return mb_strlen($s) > 60 ? mb_substr($s, 0, 59) . '…' : $s;
    }

    /** every name one DriveMap record answers to, as [kernel names, slot, pool] */
    private static function names(array $r): array
    {
        $k = [];
        foreach (array_merge([(string)($r['device'] ?? '')], (array)($r['partitions'] ?? []), (array)($r['md'] ?? []), (array)($r['mapper'] ?? [])) as $x) {
            $x = basename((string)$x);
            if ($x !== '') $k[] = $x;
        }
        return [$k, (string)($r['slot'] ?? ''), (string)($r['pool'] ?? '')];
    }

    /**
     * Match Disk Talkers disks to Flux Capacitor: $flux = [name => kernel device], $drives = DriveMap::drives().
     * A Disk Talkers disk names its drive by its device (md1p1, /dev/sdb1, /dev/mapper/md1p1, nvme0n1p1); that name is looked up
     * in the DriveMap records (kernel, partition, md and mapper names), and only when it fits no record, by its id as an
     * Unraid slot. A pool entry of Disk Talkers covers every member of that pool. Returns [flux name => Disk Talkers id].
     */
    public static function match(array $dt, array $flux, array $drives): array
    {
        $byKernel = [];
        $bySlot = [];
        foreach ($drives as $i => $r) {
            [$k, $slot] = self::names($r);
            foreach ($k as $x) $byKernel[$x][] = $i;
            if ($slot !== '') $bySlot[$slot][] = $i;
        }
        $rec = [];   // Disk Talkers id => record index, only when exactly one record fits
        foreach ($dt as $id => $d) {
            $dev = basename(preg_replace('~^/dev/(mapper/)?~', '', (string)$d['device']) ?? '');
            $hits = array_unique($byKernel[$dev] ?? []);
            if (!$hits) $hits = array_unique($bySlot[(string)$id] ?? []);
            if (count($hits) === 1) $rec[$id] = $hits[0];
        }
        $out = [];
        foreach ($flux as $name => $dev) {
            $fi = array_unique($byKernel[(string)$dev] ?? []);
            if (count($fi) !== 1) continue;
            $fi = $fi[0];
            foreach ($rec as $id => $i) {
                if ($i === $fi) { $out[$name] = $id; break; }
            }
            if (isset($out[$name])) continue;
            $pool = (string)($drives[$fi]['pool'] ?? '');
            if ($pool !== '' && $pool !== 'array' && isset($dt[$pool]) && $dt[$pool]['kind'] === 'pool') $out[$name] = $pool;
        }
        return $out;
    }

    /** DriveMap records on this server, or [] when the kit is not there (tests pass their own) */
    public static function drives(): array
    {
        if (!class_exists('DriveMap')) {
            $f = __DIR__ . '/../kit/DriveMap.php';
            if (is_file($f)) require_once $f;
        }
        if (!class_exists('DriveMap')) return [];
        try {
            return (new DriveMap())->drives();
        } catch (Throwable $e) {
            return [];
        }
    }

    /** a talker kind as the page writes it */
    public static function kindLabel(string $k, string $name = ''): string
    {
        if (str_starts_with($name, 'no source seen')) return '';
        return ['container' => 'container', 'vm' => 'VM', 'service' => 'host service', 'script' => 'script', 'pid' => 'process', 'share' => 'share', 'user' => 'user'][$k] ?? ($k === '' ? '' : preg_replace('/[^a-z0-9 _-]/i', '', $k));
    }
}
