<?php
/* Econ.php - the economics of research/power-lens/model/sim.py, ported line for line (same constants, same formulas).
 * tests/sim-test.php checks this port against vectors produced by sim.py itself (tests/sim/make-vectors.py).
 * Every constant is a row of constants.tsv in that model, with its source; the plugin quotes them, never invents.
 * PHP 8.2 compatible. */
declare(strict_types=1);

final class FluxEcon
{
    /** constants.tsv rows used by the plugin (name => value); sim.py's C dict */
    public const C = [
        'hdd_ironwolfpro24_idle_a_w' => 6.64,
        'hdd_ironwolfpro24_idle_b_w' => 4.08,
        'hdd_ironwolfpro24_idle_c_w' => 3.10,
        'hdd_ironwolfpro24_standby_w' => 1.20,
        'hdd_ironwolfpro24_standby_to_ready_s' => 30.0,
        'hdd_ironwolfpro24_start_12v_peak_a' => 2.01,
        'hdd_ironwolfpro24_start_5v_peak_a' => 0.853,
        'hdd_wdredplus4_idle_w' => 3.1,
        'hdd_wdredplus4_standby_w' => 0.3,
        'hdd_hc570_idle_a_w' => 5.7,
        'hdd_hc570_standby_z_w' => 1.3,
        'hdd_hc570_standby_exit_s' => 15.0,
        'hdd_lu_rating_nas' => 600000,
        'hdd_lu_rating_desktop' => 300000,
        'hdd_ss_rating_typical' => 50000,
        'hdd_spinup_extra_j_measured_2008' => 37.0,
        'hdd_spinup_extra_j_default' => 300.0,
        'hdd_spinup_extra_j_upper' => 640.0,
        'psu_rm750_eff_19_5w' => 0.80103,
        'psu_rm750_eff_40w' => 0.85039,
        'psu_rm750_eff_59w' => 0.86615,
        'psu_rm750_eff_80w' => 0.86791,
        'psu_rm750x_eff_20w_claimed' => 0.67,
        'hba_lsi9300_8i_nominal_w' => 13.0,
        'price_eur_kwh_eu_2025s2' => 0.2896,
        'nvme_default_ps_max_latency_us' => 100000,
    ];

    /** the money settings of the page (the plugin's cfg: PRICE_KWH, CURRENCY; FluxHistory::applyMoney sets them). Unset:
     *  the EU average electricity price (Eurostat, 2025-S2) and EUR. The vector tests use the defaults. */
    /** where the default price comes from, in one wording for every place that shows it (2026.12.11c said "Eurostat 2025-S2"
     *  in the history and "Eurostat 2026-05-05", the day it was read, in the assumptions) */
    public const KWH_SOURCE = 'EU average for households, Eurostat 2025-S2';
    private static ?float $kwh = null;
    private static string $cur = 'EUR';
    public static function setMoney(?float $kwh, ?string $cur): void
    {
        self::$kwh = $kwh !== null && $kwh > 0 ? $kwh : null;
        self::$cur = $cur !== null && trim($cur) !== '' ? trim($cur) : 'EUR';
    }
    public static function kwhPrice(): float { return self::$kwh ?? self::C['price_eur_kwh_eu_2025s2']; }
    public static function kwhIsDefault(): bool { return self::$kwh === null; }
    public static function cur(): string { return self::$cur; }

    /** drive datasheets for the spin-down price (vendor data sheets and manuals, read 2026-12-05). Model prefix (sysfs model is cut at 16 characters) => idle W, low idle W (EPC Idle_C, null = none
     *  published), standby W (null = not published), start/stop or load/unload rating (null = not published), source. */
    public const DRIVES = [
        'ST20000NM007D' => [5.61, 2.77, 0.91, null, 'Seagate Exos X20 SATA product manual 200562700 Rev B (2021-10)'],
        'WDC  WUH721816' => [5.6, 3.0, 1.1, 50000, 'WD Ultrastar DC HC550 SATA specification (2024-02), start/stop 50,000'],
        'TOSHIBA MG08ACA' => [4.0, null, null, null, 'Toshiba MG08 product manual Rev 03 (2021-07)'],
        'WDC WD80EFZZ' => [4.1, null, 0.4, null, 'WD Red Plus data sheet (2025-09)'],
        'ST4000VN006' => [3.96, null, 0.5, null, 'Seagate IronWolf DS1904-20-2111US'],
        'TOSHIBA HDWD120' => [4.4, null, null, null, 'Toshiba P300 data sheet, HDWD120 column'],
        'WDC WD20EZBX' => [3.7, null, 0.4, null, 'WD Blue 3.5-inch data sheet (2025-09)'],
    ];

    /** the datasheet row for a drive model, or the example drive (IronWolf Pro 24 TB) when the model is not in the table */
    public static function driveSheet(?string $model): array
    {
        $m = strtoupper(trim((string)$model));
        foreach (self::DRIVES as $k => $r) {
            if ($m !== '' && str_starts_with($m, strtoupper($k))) {
                return ['model' => $k, 'known' => true, 'idle' => $r[0], 'idle_low' => $r[1] ?? $r[0], 'standby' => $r[2] ?? 1.0,
                    'standby_known' => $r[2] !== null, 'rating' => $r[3] ?? self::C['hdd_ss_rating_typical'], 'source' => $r[4]];
            }
        }
        return ['model' => $model, 'known' => false, 'idle' => self::C['hdd_ironwolfpro24_idle_a_w'], 'idle_low' => self::C['hdd_ironwolfpro24_idle_c_w'],
            'standby' => self::C['hdd_ironwolfpro24_standby_w'], 'standby_known' => true, 'rating' => self::C['hdd_ss_rating_typical'], 'source' => 'example drive'];
    }

    /** package C-state order, shallow to deep; C0 = never idles */
    public const PKG_ORDER = ['C0', 'PC2', 'PC3', 'PC6', 'PC7', 'PC8', 'PC9', 'PC10'];

    /** sim.py PLATFORMS: ONE example machine class assembled from community rows, not a law (scoring-model.md 3.3) */
    public const PLATFORMS = [
        'intel_desktop_modern' => ['PC2' => 22.0, 'PC3' => 18.0, 'PC6' => 10.1, 'PC8' => 9.5, 'PC10' => 9.5],
    ];

    public const EFFORT = ['unraid_setting' => 1.0, 'workload_change' => 1.0, 'existing_plugin' => 1.5, 'boot_param_or_go' => 2.0, 'bios_change' => 3.0, 'vendor_firmware' => 4.0, 'hardware_swap' => 5.0];
    public const RISK = ['none' => 0.0, 'recoverable' => 0.15, 'link_or_device_drop' => 0.4, 'data_path' => 0.7];

    public static function spinupBreakEvenS(float $pIdle, float $pStandby, float $eJ): float
    {
        $dp = $pIdle - $pStandby;
        return $dp <= 0 ? INF : $eJ / $dp;
    }

    /** one access gap: last access at t=0, next at t=gap (minutes); spin-down at t=timer if gap > timer */
    public static function hddCycle(float $gapMin, float $timerMin, float $pIdle, float $pStandby, float $eJ): array
    {
        if ($gapMin <= $timerMin) {
            return ['spun_down' => false, 'standby_min' => 0.0, 'saved_wh' => 0.0];
        }
        $standby = $gapMin - $timerMin;
        return ['spun_down' => true, 'standby_min' => $standby, 'saved_wh' => ($pIdle - $pStandby) * $standby / 60.0 - $eJ / 3600.0];
    }

    /** a repeating access gap (worst case: a periodic waker) */
    public static function hddPattern(float $gapMin, float $timerMin, float $pIdle, float $pStandby, float $eJ, float $price,
                                      float $years, float $ssRating, float $luRating, int $drives = 1): array
    {
        $c = self::hddCycle($gapMin, $timerMin, $pIdle, $pStandby, $eJ);
        $gapsDay = 1440.0 / $gapMin;
        $spinsDay = $c['spun_down'] ? $gapsDay : 0.0;
        $kwhDay = $c['spun_down'] ? $c['saved_wh'] * $gapsDay / 1000.0 : 0.0;
        $kwhYear = $kwhDay * 365.0;
        $spinsYear = $spinsDay * 365.0;
        return [
            'spun_down' => $c['spun_down'],
            'standby_fraction' => $c['spun_down'] ? $c['standby_min'] / $gapMin : 0.0,
            'spins_per_day' => $spinsDay,
            'spins_per_year' => $spinsYear,
            'kwh_per_day' => $kwhDay * $drives,
            'kwh_per_year' => $kwhYear * $drives,
            'money_per_year' => $kwhYear * $price * $drives,
            'ss_rating_used_pct' => $ssRating ? 100.0 * $spinsYear * $years / $ssRating : NAN,
            'lu_rating_used_pct' => $luRating ? 100.0 * $spinsYear * $years / $luRating : NAN,
            'years_to_ss_rating' => $spinsYear ? $ssRating / $spinsYear : INF,
            'break_even_standby_s' => self::spinupBreakEvenS($pIdle, $pStandby, $eJ),
        ];
    }

    /** shortest periodic gap (minutes) that stays inside a start/stop rating over $years */
    public static function ssBudgetMinGap(float $ssRating, float $years): float
    {
        return 1440.0 / ($ssRating / ($years * 365.0));
    }

    public static function idx(string $state): int
    {
        $i = array_search($state, self::PKG_ORDER, true);
        if ($i === false) {
            throw new InvalidArgumentException("unknown package state $state");
        }
        return $i;
    }

    /** power at $state; an unmeasured state falls back to the nearest shallower measured one (never invents a saving) */
    public static function powerAt(array $stateW, string $state): float
    {
        for ($i = self::idx($state); $i >= 0; $i--) {
            $s = self::PKG_ORDER[$i];
            if (isset($stateW[$s])) {
                return (float)$stateW[$s];
            }
        }
        throw new InvalidArgumentException("no measured power at or above $state");
    }

    /** shallowest of a set of caps */
    public static function reach(array $caps): string
    {
        $best = null;
        foreach ($caps as $c) {
            if ($best === null || self::idx($c) < self::idx($best)) {
                $best = $c;
            }
        }
        return $best ?? 'PC10';
    }

    /** sim.py chain(): blockers name => deepest state it allows; platform cap; marginal saving per blocker; ladder */
    public static function chain(array $blockers, array $stateW, string $platformCap = 'PC10'): array
    {
        $caps = $blockers;
        $caps['_platform'] = $platformCap;
        $now = self::reach($caps);
        $pNow = self::powerAt($stateW, $now);
        $marginal = [];
        foreach ($blockers as $name => $_) {
            $rest = $caps;
            unset($rest[$name]);
            $s = self::reach($rest);
            $marginal[$name] = ['reach_if_fixed_alone' => $s, 'saving_w' => round($pNow - self::powerAt($stateW, $s), 3)];
        }
        $ladder = [];
        for ($i = self::idx($now) + 1; $i <= self::idx($platformCap); $i++) {
            $t = self::PKG_ORDER[$i];
            if (!isset($stateW[$t])) {
                continue;
            }
            $need = [];
            foreach ($blockers as $n => $cap) {
                if (self::idx($cap) < $i) {
                    $need[] = (string)$n;
                }
            }
            sort($need);
            $ladder[] = ['target' => $t, 'fix_set' => $need, 'saving_w' => round($pNow - self::powerAt($stateW, $t), 3)];
        }
        return ['state' => $now, 'power_w' => $pNow, 'marginal' => $marginal, 'ladder' => $ladder];
    }

    /** AC wall power for a DC load, linear interpolation of measured efficiency points [[dc_w, eff], ...] */
    public static function wallW(float $dc, array $pts): float
    {
        usort($pts, fn($a, $b) => $a[0] <=> $b[0]);
        $n = count($pts);
        if ($dc <= $pts[0][0]) {
            $eff = $pts[0][1];
        } elseif ($dc >= $pts[$n - 1][0]) {
            $eff = $pts[$n - 1][1];
        } else {
            $eff = $pts[0][1];
            for ($i = 0; $i < $n - 1; $i++) {
                [$x0, $e0] = $pts[$i];
                [$x1, $e1] = $pts[$i + 1];
                if ($x0 <= $dc && $dc <= $x1) {
                    $eff = $e0 + ($e1 - $e0) * ($dc - $x0) / ($x1 - $x0);
                    break;
                }
            }
        }
        return $dc / $eff;
    }

    /** [kWh/year, money/year] for a constant saving */
    public static function annual(float $w, float $price): array
    {
        $kwh = $w * 8760.0 / 1000.0;
        return [$kwh, $kwh * $price];
    }

    public static function paybackYears(float $cost, float $savingW, float $price): float
    {
        $m = self::annual($savingW, $price)[1];
        return $m > 0 ? $cost / $m : INF;
    }

    public static function priority(float $savingW, float $price, float $pApplies, string $effort, string $risk,
                                    float $cost = 0.0, float $horizon = 5.0): array
    {
        $money = self::annual($savingW, $price)[1];
        $value = ($pApplies * $money * $horizon - $cost) * (1.0 - self::RISK[$risk]);
        return ['annual_money' => $money, 'value_horizon' => $value, 'score' => $value / self::EFFORT[$effort],
                'payback_years' => $cost ? self::paybackYears($cost, $savingW * $pApplies, $price) : 0.0];
    }

    /** sim.py examples(): the worked examples E1-E8, for the vector test */
    public static function examples(): array
    {
        $C = self::C;
        $price = $C['price_eur_kwh_eu_2025s2'];
        $iw = [$C['hdd_ironwolfpro24_idle_a_w'], $C['hdd_ironwolfpro24_standby_w']];
        $e = $C['hdd_spinup_extra_j_default'];
        $r = [];
        $r['E1_break_even_s'] = [
            'measured_2008_37J' => self::spinupBreakEvenS($iw[0], $iw[1], $C['hdd_spinup_extra_j_measured_2008']),
            'default_300J' => self::spinupBreakEvenS($iw[0], $iw[1], $e),
            'upper_640J' => self::spinupBreakEvenS($iw[0], $iw[1], $C['hdd_spinup_extra_j_upper']),
        ];
        $r['E2_30_45_idleA'] = self::hddPattern(45, 30, $iw[0], $iw[1], $e, $price, 5, $C['hdd_ss_rating_typical'], $C['hdd_lu_rating_nas']);
        $r['E2_30_45_idleC'] = self::hddPattern(45, 30, $C['hdd_ironwolfpro24_idle_c_w'], $C['hdd_ironwolfpro24_standby_w'], $e, $price, 5,
            $C['hdd_ss_rating_typical'], $C['hdd_lu_rating_nas']);
        $r['E3_30_then_45_down'] = self::hddPattern(75, 30, $iw[0], $iw[1], $e, $price, 5, $C['hdd_ss_rating_typical'], $C['hdd_lu_rating_nas']);
        $r['E4_fixed_waker_8h'] = self::hddPattern(480, 30, $iw[0], $iw[1], $e, $price, 5, $C['hdd_ss_rating_typical'], $C['hdd_lu_rating_nas']);
        $r['E5_min_gap_for_50k_5y_min'] = self::ssBudgetMinGap($C['hdd_ss_rating_typical'], 5);
        $st = self::PLATFORMS['intel_desktop_modern'];
        $r['E6_chain'] = self::chain(['hba_no_aspm' => 'PC2', 'realtek_l1_off' => 'PC3'], $st);
        $rm = [[19.51, $C['psu_rm750_eff_19_5w']], [39.96, $C['psu_rm750_eff_40w']], [59.447, $C['psu_rm750_eff_59w']], [79.841, $C['psu_rm750_eff_80w']]];
        $good = self::wallW(20, $rm);
        $bad = 20 / $C['psu_rm750x_eff_20w_claimed'];
        $r['E7_psu'] = ['wall_good_w' => $good, 'wall_bad_w' => $bad, 'delta_w' => $bad - $good, 'kwh_year' => self::annual($bad - $good, $price)[0],
            'money_year' => self::annual($bad - $good, $price)[1], 'payback_100eur_years' => self::paybackYears(100, $bad - $good, $price)];
        $chainGain = self::powerAt($st, 'PC2') - self::powerAt($st, 'PC8');
        $hbaGain = $C['hba_lsi9300_8i_nominal_w'] - 2.0;
        $total = $chainGain + $hbaGain;
        $r['E8_hba_swap'] = ['chain_gain_w' => $chainGain, 'card_gain_w' => $hbaGain, 'total_w' => $total, 'money_year' => self::annual($total, $price)[1],
            'payback_40eur_years' => self::paybackYears(40, $total, $price),
            'priority' => self::priority($total, $price, 0.8, 'hardware_swap', 'link_or_device_drop', 40)];
        return $r;
    }
}
