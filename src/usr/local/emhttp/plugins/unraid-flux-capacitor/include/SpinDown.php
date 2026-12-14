<?php
/* SpinDown.php - each hard disk's spin-down delay as Unraid itself has it set, read from Unraid's own state and config
 * files (never by asking the disks). Read only.
 *
 * How Unraid decides (webgui source, unraid/webgui master 6ed056248, 2026-11-18):
 *   - the default: Settings > Disk Settings "Default spin down delay", var.ini spindownDelay
 *     (DiskSettings.page:311-324: "0" = Never, "15"/"30"/"45" = minutes, "1".."9" = hours);
 *   - per device: the device page "Spin down delay", disks.ini [name] spindownDelay ("-1" = Use default, "0" = Never,
 *     then the same values), shown for array data and parity disks AND for pool devices
 *     (DeviceInfo.page:913 `diskType('Data','Parity') || isPool($tag)`, options :915-929);
 *   - the effective rule, as Unraid's own SMART page applies it (Selftest.page:22): no value or 0 = never spins down,
 *     -1 = the default, and a default of 0 = never.
 * Live state: /var/local/emhttp/var.ini and /var/local/emhttp/disks.ini (emhttpd writes both; disks.ini has a section
 * per array and pool device). Fallback when they are missing (array stopped early in boot, tests): the flash files
 * /boot/config/disk.cfg (spindownDelay, diskSpindownDelay.N by slot: parity 0, diskN N, parity2 29) and
 * /boot/config/pools/<pool>.cfg (diskSpindownDelay; seen on a single-device pool of the test VM). Flash files are
 * written with CRLF line ends. PHP 8.2 compatible. */
declare(strict_types=1);

final class FluxSpinDown
{
    private static function root(): string { return rtrim((string)(getenv('FLUX_TEST_ROOT') ?: ''), '/'); }

    /** a setting value -> minutes: 0 = never, null = not a value Unraid offers */
    public static function minutes($v): ?int
    {
        if ($v === null || $v === '' || !preg_match('/^-?\d+$/', (string)$v)) return null;
        $n = (int)$v;
        if ($n <= 0) return 0;
        return $n <= 9 ? $n * 60 : $n;   // "1".."9" are hours, "15"/"30"/"45" minutes (DiskSettings.page:316-324)
    }

    /** the array write method as Unraid names it (Settings > Disk Settings, Tunable md_write_method): "0" = read/modify/write (the
     *  default), "1" = reconstruct write ("turbo write"), "auto"; null when nothing says. Values: the docs name the two modes and
     *  the default (docs.unraid.net/unraid-os/using-unraid-to/manage-storage/array/overview/, "Array write modes"); the numbers
     *  0 and 1 are what `mdcmd set md_write_method 0|1` takes (forums.unraid.net/topic/157724). Any other value is shown as it is. */
    public static function writeMethod($v): ?string
    {
        if ($v === null || $v === '') return null;
        return ['0' => 'read/modify/write', '1' => 'reconstruct write (turbo write)', 'auto' => 'auto'][strtolower((string)$v)] ?? 'md_write_method = ' . $v;
    }

    /** "Never", "30 minutes", "2 hours" */
    public static function label(int $min): string
    {
        if ($min <= 0) return 'Never';
        return $min % 60 === 0 ? ($min === 60 ? '1 hour' : ($min / 60) . ' hours') : "$min minutes";
    }

    /** the CRLF-safe key=value lines of a flash cfg file, or [] */
    private static function cfg(string $f): array
    {
        if (!is_readable($f)) return [];
        $o = [];
        foreach (preg_split('/\r?\n/', (string)@file_get_contents($f)) as $l) {
            if (preg_match('/^([A-Za-z0-9_.]+)="?([^"]*)"?$/', $l, $m)) $o[$m[1]] = $m[2];
        }
        return $o;
    }

    /**
     * The settings: [default => raw|null, source => var.ini|disk.cfg|none, disks => [name => raw]].
     * raw values stay as Unraid writes them ("-1", "0", "30", "2"); effective() turns them into minutes.
     */
    public static function read(): array
    {
        $R = self::root();
        $out = ['default' => null, 'source' => 'none', 'disks' => [], 'write_method' => null];
        $var = @parse_ini_file("$R/var/local/emhttp/var.ini", false, INI_SCANNER_RAW);
        $dsk = @parse_ini_file("$R/var/local/emhttp/disks.ini", true, INI_SCANNER_RAW);
        if (is_array($var) && isset($var['md_write_method'])) $out['write_method'] = (string)$var['md_write_method'];   // Unraid's own live value (Settings > Disk Settings, Tunable md_write_method)
        if (is_array($var) && isset($var['spindownDelay'])) {
            $out['default'] = (string)$var['spindownDelay'];
            $out['source'] = 'var.ini';
        }
        if (is_array($dsk)) {
            foreach ($dsk as $sec => $d) {
                if (is_array($d) && array_key_exists('spindownDelay', $d)) $out['disks'][(string)($d['name'] ?? $sec)] = (string)$d['spindownDelay'];
            }
        }
        if ($out['source'] === 'var.ini' && $out['disks']) return $out;
        // fallback: the flash files
        $c = self::cfg("$R/boot/config/disk.cfg");
        if ($out['write_method'] === null && isset($c['md_write_method'])) $out['write_method'] = $c['md_write_method'];
        if ($out['default'] === null && isset($c['spindownDelay'])) {
            $out['default'] = $c['spindownDelay'];
            $out['source'] = 'disk.cfg';
        }
        foreach ($c as $k => $v) {
            if (!preg_match('/^diskSpindownDelay\.(\d+)$/', $k, $m)) continue;
            $n = (int)$m[1];
            $name = $n === 0 ? 'parity' : ($n === 29 ? 'parity2' : "disk$n");
            $out['disks'][$name] ??= $v;
        }
        foreach (glob("$R/boot/config/pools/*.cfg") ?: [] as $f) {
            $p = self::cfg($f);
            if (isset($p['diskSpindownDelay'])) $out['disks'][basename($f, '.cfg')] ??= $p['diskSpindownDelay'];
        }
        return $out;
    }

    /**
     * One disk: [min => minutes (0 = never) | null when nothing says, own => true when the disk has its own delay
     * (not "Use default"), default => the default in minutes | null].
     */
    public static function effective(array $s, string $name): array
    {
        $def = self::minutes($s['default'] ?? null);
        $raw = $s['disks'][$name] ?? null;
        if ($raw === null || $raw === '') {
            // no per-device value: a disk.cfg slot without a line uses the default; in disks.ini Unraid itself says never (Selftest.page:22)
            return ['min' => ($s['source'] ?? '') === 'var.ini' && $s['disks'] ? 0 : $def, 'own' => false, 'default' => $def];
        }
        if ((int)$raw === -1) return ['min' => $def, 'own' => false, 'default' => $def];
        return ['min' => self::minutes($raw), 'own' => true, 'default' => $def];
    }
}
