<?php
/* Wear.php - spin-down vs drive wear, in money: the functions of research/power-lens/spin-vs-wear/model.py (commit
 * a729976) that the page needs, ported line for line. tests/wear-test.php checks the port against vectors produced by
 * model.py itself (tests/wear/make-vectors.py). Scenarios (REPORT.md there):
 *   a_linear_lu  drive price / its load/unload rating, charged per wake (RATED number, used as if it were a wear meter)
 *   b_idema      the IDEMA R2-98 example adder (300 starts/month add 0.15 %/1000 h), taken as linear, x drive price
 *   c_none       no measurable wear effect (no field study measures one): only energy counts
 * Drive price: always capacity x a price per TB, a user setting (PRICE_PER_TB in the plugin's cfg). The default is an
 * example price, not a market claim for the user's country: the median EUR/TB of 8 NAS and enterprise drives in
 * ComputerBase's price check of 2026-11-15 (Germany, cheapest listing, no marketplace sellers), 45.5 EUR/TB.
 * Drive power and ratings: the RATED datasheet rows below by model prefix; other models get the datasheet power FluxEcon
 * knows (or the example drive), the NAS load/unload rating 600,000 and 300 J per spin-up, and are marked generic.
 * PHP 8.2 compatible. */
declare(strict_types=1);
require_once __DIR__ . '/Econ.php';

final class FluxWear
{
    public const SCENARIOS = ['a_linear_lu', 'b_idema', 'c_none'];
    /** IDEMA R2-98 3.3: 0.15 %/1000 h at 3600 starts/yr, linear (an assumption: only the example point is stated) */
    public const IDEMA_AFR_PER_1K_STARTS_YR = 0.0015 * 8.76 / 3.6;
    /** default drive price per TB (see the header): median of 52.5, 47.0, 48.75, 44.38, 43.69, 44.95, 42.5, 46.04 */
    public const PER_TB_DEFAULT = 45.5;
    public const PER_TB_SOURCE = 'example price: median of 8 NAS drives in a German price check, ComputerBase 2026-11-15';
    private static ?float $perTb = null;
    public const SERVICE_YEARS = 5.0;
    public const BE_DAYS = 3650.0;
    /** RATED datasheet rows: key => [name, model prefix (as sysfs/Unraid show it), capacity TB, idle W, low-power idle W,
     *  standby W, spin-up J, start/stop rating, load/unload rating, power source]. No prices: see PER_TB_DEFAULT. */
    public const DRIVES = [
        'wdredplus4' => ['WD Red Plus 4TB', 'WDC WD40EFPX', 4, 3.1, null, 0.3, 300, null, 600000, 'WD Red Plus product brief 2025-03'],
        'wdredplus8' => ['WD Red Plus 8TB', 'WDC WD80EFPX', 8, 3.4, null, 0.4, 300, null, 600000, 'WD Red Plus product brief 2025-03'],
        'ironwolf12' => ['Seagate IronWolf 12TB', 'ST12000VN0008', 12, 4.88, 2.52, 1.17, 300, null, 600000, 'IronWolf 12-18TB manual'],
        'n300_12' => ['Toshiba N300 12TB', 'TOSHIBA HDWG51C', 12, 3.30, null, 0.41, 300, null, 300000, 'Toshiba N300 data sheet'],
        'ironwolfpro24' => ['Seagate IronWolf Pro 24TB', 'ST24000NT002', 24, 6.64, 3.10, 1.20, 300, null, 600000, 'IronWolf Pro manual 207967700 Rev B'],
        'wdredpro24' => ['WD Red Pro 24TB', 'WDC WD240KFGX', 24, 3.9, null, 1.2, 300, null, 600000, 'WD Red Pro data sheet'],
    ];

    /** the drive price per TB in use: the user's setting, else the example default */
    public static function perTb(): float { return self::$perTb ?? self::PER_TB_DEFAULT; }
    public static function setPerTb(?float $v): void { self::$perTb = $v !== null && $v > 0 ? $v : null; }
    public static function perTbIsDefault(): bool { return self::$perTb === null; }

    /** Python's round(): half to even (model.py's busy_then_quiet uses it) */
    public static function pyRound(float $x): int
    {
        $f = floor($x);
        $d = $x - $f;
        if (abs($d - 0.5) < 1e-12) {
            return (int)((fmod($f, 2.0) == 0.0) ? $f : $f + 1);
        }
        return (int)round($x);
    }

    /** a DRIVES key => the profile model.py's load_drives() gives (price = capacity x perTb()) */
    public static function drive(string $key, ?float $capacityTb = null): array
    {
        $r = self::DRIVES[$key];
        $tb = $capacityTb !== null && $capacityTb > 0 ? $capacityTb : (float)$r[2];
        return ['key' => $key, 'name' => $r[0], 'price_eur' => round($tb * self::perTb(), 2), 'capacity_tb' => $tb, 'p_idle_w' => (float)$r[3],
            'p_idle_epc_w' => $r[4], 'p_standby_w' => (float)$r[5], 'spinup_extra_j' => (float)$r[6], 'ss_rating' => $r[7],
            'lu_rating' => (float)$r[8], 'generic' => false, 'power_src' => $r[9], 'price_src' => self::priceSrc($tb)];
    }

    private static function priceSrc(float $tb): string
    {
        return sprintf('%.1f TB x %s %s/TB (%s)', $tb, rtrim(rtrim(number_format(self::perTb(), 2, '.', ''), '0'), '.'), FluxEcon::cur(),
            self::perTbIsDefault() ? self::PER_TB_SOURCE . '; set your own' : 'your setting');
    }

    /** the profile for a disk: its datasheet row by model, else generic (FluxEcon's datasheet power); price capacity x perTb() */
    public static function profile(?string $model, ?float $capacityTb): array
    {
        $m = strtoupper(trim((string)$model));
        foreach (self::DRIVES as $k => $r) {
            if ($m !== '' && str_starts_with($m, strtoupper($r[1]))) {
                return self::drive($k, $capacityTb);
            }
        }
        $sh = FluxEcon::driveSheet($model);
        $tb = $capacityTb !== null && $capacityTb > 0 ? $capacityTb : 8.0;
        return ['key' => null, 'name' => $model !== null && $model !== '' ? $model : 'unknown drive', 'price_eur' => round($tb * self::perTb(), 2),
            'capacity_tb' => $tb, 'p_idle_w' => (float)$sh['idle'], 'p_idle_epc_w' => null, 'p_standby_w' => (float)$sh['standby'],
            'spinup_extra_j' => FluxEcon::C['hdd_spinup_extra_j_default'], 'ss_rating' => null, 'lu_rating' => (float)FluxEcon::C['hdd_lu_rating_nas'],
            'generic' => true, 'power_src' => $sh['known'] ? $sh['source'] : 'example drive (IronWolf Pro 24TB datasheet)',
            'price_src' => self::priceSrc($tb)];
    }

    /** model.py gaps_from_accesses: access times -> gaps in minutes; the head before the first access is dropped, the tail
     *  after the last is kept (standby, no wake). Gaps as [minutes => count] pairs: [[gap, n], ...] */
    public static function gapsFromAccesses(array $accesses, float $ws, float $we): array
    {
        $ts = array_values(array_filter(array_map('floatval', $accesses), fn($t) => $ws <= $t && $t <= $we));
        sort($ts);
        $days = ($we - $ws) / 86400.0;
        if (!$ts) {
            return ['window_days' => $days, 'gaps_min' => [], 'tail_min' => $days * 1440.0];
        }
        $g = [];
        for ($i = 1, $n = count($ts); $i < $n; $i++) {
            $g[] = ($ts[$i] - $ts[$i - 1]) / 60.0;
        }
        return ['window_days' => $days, 'gaps_min' => $g, 'tail_min' => ($we - $ts[count($ts) - 1]) / 60.0];
    }

    /** model.py energy_and_wakes: per-year spin-downs (= wakes) and kWh saved vs never spinning down. gaps_min may also be
     *  given as 'gap_counts' => [[gap, n], ...] (the same gaps, counted) */
    public static function energyAndWakes(array $g, float $timer, float $pIdle, float $pStandby, float $eJ): array
    {
        $wakes = 0;
        $wh = 0.0;
        $standby = 0.0;
        $pairs = $g['gap_counts'] ?? null;
        if ($pairs === null) {
            $c = [];
            foreach ($g['gaps_min'] as $x) {
                $k = sprintf('%.17g', (float)$x);
                $c[$k] = ($c[$k] ?? 0) + 1;
            }
            $pairs = [];
            foreach ($c as $k => $n) $pairs[] = [(float)$k, $n];
        }
        foreach ($pairs as [$gap, $n]) {
            $cy = FluxEcon::hddCycle((float)$gap, $timer, $pIdle, $pStandby, $eJ);
            if ($cy['spun_down']) {
                $wakes += $n;
                $wh += $cy['saved_wh'] * $n;
                $standby += $cy['standby_min'] * $n;
            }
        }
        $tail = (float)($g['tail_min'] ?? 0.0);
        if ($tail > $timer) {
            $standby += $tail - $timer;
            $wh += ($pIdle - $pStandby) * ($tail - $timer) / 60.0;
        }
        $days = (float)$g['window_days'];
        if ($days <= 0) {   // no observed time yet (the page opened in the second of the first sample): nothing to scale
            return ['wakes_per_year' => 0.0, 'wakes_per_day' => 0.0, 'kwh_saved_per_year' => 0.0, 'standby_h_per_day' => 0.0];
        }
        $scale = 365.0 / $days;
        return ['wakes_per_year' => $wakes * $scale, 'wakes_per_day' => $wakes / $days, 'kwh_saved_per_year' => $wh * $scale / 1000.0,
            'standby_h_per_day' => $standby / 60.0 / $days];
    }

    /** model.py wear_cost_per_year, for the three scenarios the page shows */
    public static function wearCostPerYear(string $scenario, float $wakesPerYear, array $drive): float
    {
        $price = (float)$drive['price_eur'];
        if ($wakesPerYear <= 0 || $scenario === 'c_none') {
            return 0.0;
        }
        return match ($scenario) {
            'a_linear_lu' => $wakesPerYear * $price / (float)$drive['lu_rating'],
            'b_idema' => min(self::IDEMA_AFR_PER_1K_STARTS_YR * $wakesPerYear / 1000.0, 1.0) * $price,
            default => throw new InvalidArgumentException($scenario),
        };
    }

    /** model.py verdict: net EUR/year of spinning down (positive = spin-down wins) */
    public static function verdict(array $g, array $drive, float $timer, float $price, string $scenario): array
    {
        $ew = self::energyAndWakes($g, $timer, (float)$drive['p_idle_w'], (float)$drive['p_standby_w'],
            (float)($drive['spinup_extra_j'] ?: FluxEcon::C['hdd_spinup_extra_j_default']));
        $energy = $ew['kwh_saved_per_year'] * $price;
        $wear = self::wearCostPerYear($scenario, $ew['wakes_per_year'], $drive);
        return $ew + ['energy_eur_per_year' => $energy, 'wear_eur_per_year' => $wear, 'net_eur_per_year' => $energy - $wear,
            'spin_down_wins' => $energy - $wear > 0];
    }

    /** model.py busy_then_quiet_gaps(w, 2 h, days, include_burst=False), as counted gaps */
    private static function quietGaps(float $w, float $days): array
    {
        $n = max(self::pyRound($w * $days), 1);
        return ['window_days' => $days, 'gap_counts' => [[(24.0 - 2.0) * 60.0 * $days / $n, $n]], 'tail_min' => 0.0];
    }

    /** model.py break_even_wakes_per_day: wakes/day above which spinning 24/7 costs less (INF: spin-down always wins up
     *  to 400/day; 0: it never wins) */
    public static function breakEvenWakesPerDay(array $drive, float $timer, float $price, string $scenario, float $hi = 400.0): float
    {
        $win = fn(float $w) => self::verdict(self::quietGaps($w, self::BE_DAYS), $drive, $timer, $price, $scenario)['net_eur_per_year'] > 0;
        $prevW = null;
        $prevWin = null;
        $w = 0.05;
        while ($w <= $hi) {
            $ok = $win($w);
            if ($prevWin === null && !$ok) {
                return 0.0;
            }
            if ($prevWin && !$ok) {
                [$lo, $up] = [$prevW, $w];
                for ($i = 0; $i < 40; $i++) {
                    $mid = ($lo + $up) / 2;
                    [$lo, $up] = $win($mid) ? [$mid, $up] : [$lo, $mid];
                }
                return $lo;
            }
            [$prevW, $prevWin] = [$w, $ok];
            $w = $w > 1 ? $w * 1.05 : $w + 0.05;
        }
        // the steps rarely land on $hi itself: when the last sample won but $hi loses, the break-even lies between them
        if ($prevWin && $prevW < $hi && !$win($hi)) {
            [$lo, $up] = [$prevW, $hi];
            for ($i = 0; $i < 40; $i++) {
                $mid = ($lo + $up) / 2;
                [$lo, $up] = $win($mid) ? [$mid, $up] : [$lo, $mid];
            }
            return $lo;
        }
        return INF;
    }

    /** model.py per_wake_break_even_standby_min with cost_per_wake at 730 wakes/year (its default) */
    public static function perWakeBreakEvenStandbyMin(array $drive, float $price, string $scenario): float
    {
        $dp = (float)$drive['p_idle_w'] - (float)$drive['p_standby_w'];
        if ($dp <= 0) {
            return INF;
        }
        $cpw = self::wearCostPerYear($scenario, 730.0, $drive) / 730.0;
        $eJ = (float)($drive['spinup_extra_j'] ?: FluxEcon::C['hdd_spinup_extra_j_default']);
        return 60.0 * ($cpw / ($price / 1000.0) + $eJ / 3600.0) / $dp;
    }
}
