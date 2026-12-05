<?php
/* Engine.php - facts JSON (schema 1, as scripts/flux-collect prints it) -> findings and the cause -> effect stack.
 *
 *   1. derive(): normalised views of the raw facts under "d." (device kinds, ASPM classes, package state, disks)
 *   2. rules/*.json are evaluated against facts + d (a small condition language, see evalCond); each match is a finding
 *   3. stack(): package blockers are chained (limiting blocker first, hidden ones after: fixing a hidden one saves 0 W
 *      now, model/scoring-model.md section 3), checked against the measured package residency, then disk and
 *      outside-the-box findings, the disk economics (Econ.php) and the unattributed remainder (wall minus explained).
 *
 * Read-only: the engine only reads the facts document and its own rules. PHP 8.2 compatible. */
declare(strict_types=1);
require_once __DIR__ . '/Econ.php';

final class FluxEngine
{
    /** a rule regex as a PCRE with a delimiter no rule uses ('/' appears in rules, ex. "btrfs filesystem show/...") */
    private static function rx($want): string
    {
        return "\x01" . str_replace("\x01", '', (string)$want) . "\x01i";
    }

    public const CONF_RANK = ['low' => 1, 'medium' => 2, 'high' => 3];
    /** MSR 0xE2 bits 3:0 on Intel client CPUs (Intel SDM vol. 4, MSR_PKG_CST_CONFIG_CONTROL, 6th gen and later) */
    public const E2_LIMIT = [0 => 'C0', 1 => 'PC2', 2 => 'PC3', 3 => 'PC6', 4 => 'PC7', 5 => 'PC7', 6 => 'PC8', 7 => 'PC9', 8 => 'PC10'];
    /** sourced ranges for the step from a package cap to the next deeper state (scoring-model.md 3.3; community rows) */
    public const STEP_W = [
        'C0' => [8.0, 20.0, 'no source measured C0 -> PC2 alone; assumed at least the PC2 -> PC8 range [INF]'],
        'PC2' => [7.0, 14.0, 'PC2 vs about PC8: "roughly 12-14w extra" (Gadient, 2024-04-28); 8-15 W incl. a card (r/homelab 1i4boif)'],
        'PC3' => [0.0, 9.0, 'PC3 vs PC8: "about 7-9 watts more" (mattgadient.com commenter, 2023-11-02); counter-example 0 W (r/homelab 1kqx1az, 2025-05-20)'],
        'PC6' => [0.0, 3.0, 'PC6 vs PC8: "about 0.6w" (r/homelab 1iyy4fh, 2025-02-26); PC6 -> PC10 17 -> 12 W with SATA LPM (powertop thread p60, 2026-08-16)'],
        'PC7' => [0.0, 1.0, 'PC7 vs PC8: no same-machine pair found [INF]'],
        'PC8' => [0.0, 0.0, 'PC8 -> PC10: no same-machine saving found; one counter-example cost 2.5 W more'],
        'PC9' => [0.0, 0.0, ''],
        'PC10' => [0.0, 0.0, ''],
    ];

    private array $facts;
    private array $d = [];
    private array $rules = [];
    private array $missing = [];

    public function __construct(array $facts, array $rules, ?array $psuModels = null)
    {
        $this->facts = $facts;
        $this->rules = $rules;
        $this->d = self::derive($facts, $psuModels ?? self::loadPsuModels(dirname(__DIR__) . '/rules'));
    }

    /** rules/psu-curves.json: {"models": {id: {name, aliases[], points[[dc_w, eff]], source...}}}; [] when absent or unreadable */
    public static function loadPsuModels(string $dir): array
    {
        $r = json_decode((string)@file_get_contents(rtrim($dir, '/') . '/psu-curves.json'), true);
        return is_array($r) && is_array($r['models'] ?? null) ? $r['models'] : [];
    }

    /** the curve for the optional PSU refinement: the user's own table first, then a model from the data file; null = none set / unknown.
     *  Returns ['name', 'points' => [[dc_w, eff]...] sorted, 'source', 'note'] */
    public static function psuCurve($psu, array $models): ?array
    {
        if (!is_array($psu)) {
            return null;
        }
        $pts = [];
        foreach (preg_split('/[\s,;]+/', trim((string)($psu['curve'] ?? ''))) ?: [] as $pair) {
            if (preg_match('/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/', $pair, $m)) {
                $e = (float)$m[2] > 1.0 ? (float)$m[2] / 100.0 : (float)$m[2];
                if ((float)$m[1] > 0 && $e > 0.3 && $e <= 1.0) {
                    $pts[] = [(float)$m[1], $e];
                }
            }
        }
        if (count($pts) >= 2) {
            usort($pts, fn($a, $b) => $a[0] <=> $b[0]);
            return ['name' => trim((string)($psu['model'] ?? '')) ?: 'your efficiency table', 'points' => $pts, 'source' => 'efficiency points you entered', 'short' => 'efficiency points you entered', 'note' => ''];
        }
        $want = strtolower(trim((string)($psu['model'] ?? '')));
        if ($want === '') {
            return null;
        }
        foreach ($models as $id => $m) {
            $names = array_map('strtolower', array_merge([(string)$id, (string)($m['name'] ?? '')], (array)($m['aliases'] ?? [])));
            if (in_array($want, $names, true) && is_array($m['points'] ?? null) && count($m['points']) >= 2) {
                $p = $m['points'];
                usort($p, fn($a, $b) => $a[0] <=> $b[0]);
                $src = trim(($m['source'] ?? '') . (($m['source_url'] ?? '') !== '' ? ', ' . $m['source_url'] : '') . (($m['report_date'] ?? '') !== '' ? ', report ' . $m['report_date'] : ''));
                return ['name' => (string)($m['name'] ?? $id), 'points' => $p, 'source' => $src, 'short' => (string)($m['source_short'] ?? ($m['source'] ?? '')), 'note' => (string)($m['caveat'] ?? '')];
            }
        }
        return ['name' => (string)$psu['model'], 'points' => [], 'source' => '', 'note' => 'unknown'];
    }

    /** efficiency at DC watts: linear between points, the end points held outside them */
    public static function psuEff(float $dc, array $pts): float
    {
        $n = count($pts);
        if ($dc <= $pts[0][0]) {
            return (float)$pts[0][1];
        }
        for ($i = 0; $i < $n - 1; $i++) {
            if ($dc <= $pts[$i + 1][0]) {
                [$x0, $e0] = $pts[$i];
                [$x1, $e1] = $pts[$i + 1];
                return (float)($e0 + ($e1 - $e0) * ($dc - $x0) / ($x1 - $x0));
            }
        }
        return (float)$pts[$n - 1][1];
    }

    /** wall = DC / eff(DC), solved by iteration from the wall reading; returns [dc_w, eff, loss_w] */
    public static function psuSolve(float $wall, array $pts): array
    {
        $dc = $wall * 0.9;
        for ($i = 0; $i < 60; $i++) {
            $n = $wall * self::psuEff($dc, $pts);
            if (abs($n - $dc) < 0.001) {
                $dc = $n;
                break;
            }
            $dc = $n;
        }
        return [$dc, self::psuEff($dc, $pts), $wall - $dc];
    }

    /** rules/*.json, sorted by file name; each file holds an array of rules */
    public static function loadRules(string $dir): array
    {
        $out = [];
        $files = glob(rtrim($dir, '/') . '/*.json') ?: [];
        sort($files);
        foreach ($files as $f) {
            $r = json_decode((string)file_get_contents($f), true);
            if (!is_array($r)) {
                throw new RuntimeException("rules file is not valid JSON: $f");
            }
            if (!array_is_list($r)) {   // psu-curves.json is data (an object), not a list of rules
                continue;
            }
            foreach ($r as $rule) {
                $rule['_file'] = basename($f);
                $out[] = $rule;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ derive
    public static function derive(array $f, array $psuModels = []): array
    {
        $d = [];
        $devs = $f['pcie']['devices'] ?? [];
        $byBdf = [];
        foreach ($devs as $x) {
            if (isset($x['bdf'])) {
                $byBdf[$x['bdf']] = $x;
            }
        }
        $dd = [];
        foreach ($devs as $x) {
            $cc = strtolower((string)($x['class_code'] ?? ''));
            $vd = strtolower((string)($x['vendor_device'] ?? ''));
            $ven = substr($vd, 0, 4);
            $nm = (string)($x['name'] ?? '');
            $cls = (string)($x['class'] ?? '');
            $drv = (string)($x['driver'] ?? '');
            $bdf = (string)($x['bdf'] ?? '');
            $bridge = $cc === '0604' || stripos($cls, 'PCI bridge') !== false;
            $onBus0 = (bool)preg_match('/^(0000:)?00:/', $bdf);
            $cap = $x['aspm_cap'] ?? null;
            $ctl = $x['aspm_ctl'] ?? null;
            $l1cap = $cap === null ? null : (bool)preg_match('/\bL1\b/', (string)$cap);
            $l1on = $ctl === null ? null : (bool)preg_match('/\bL1\b.*Enabled/', (string)$ctl);
            if ($cap === null && $ctl === null) {
                $state = 'unknown';
            } elseif ($l1cap === false) {
                $state = 'no_l1_hw';
            } elseif ($l1on === false) {
                $state = 'l1_off';
            } elseif ($l1on === true) {
                $state = 'l1_on';
            } else {
                $state = 'unknown';
            }
            $kind = 'other';
            if ($bridge) {
                $kind = 'bridge';
            } elseif ($ven === '1a03') {
                $kind = 'bmc';
            } elseif ($cc === '0107' || preg_match('/SAS|Fusion-MPT|MegaRAID|HBA/i', $nm) || in_array($drv, ['mpt2sas', 'mpt3sas', 'megaraid_sas', 'aacraid', 'mpi3mr'], true)) {
                $kind = 'hba';
            } elseif ($cc === '0106' || $cc === '0101' || stripos($cls, 'SATA') !== false) {
                $kind = ($ven === '8086' || $ven === '1022' || $onBus0) ? 'sata_onboard' : 'sata_card';
            } elseif ($cc === '0108' || stripos($cls, 'Non-Volatile') !== false || $drv === 'nvme') {
                $kind = 'nvme';
            } elseif ($cc === '0200' || stripos($cls, 'Ethernet') !== false) {
                $isRtk = $ven === '10ec' || in_array($drv, ['r8169', 'r8125', 'r8168', 'r8126'], true) || preg_match('/Realtek|RTL81\d\d/i', $nm);
                $kind = $isRtk ? 'nic_realtek' : ($drv === 'igc' || in_array($vd, ['8086:15f3', '8086:125c', '8086:125b', '8086:15f2'], true) ? 'nic_igc' : 'nic');
                if ($kind === 'nic' && preg_match('/10G|10-Gigabit|X540|X550|X710|AQC|Aquantia|ConnectX|82599/i', $nm)) {
                    $kind = 'nic_10g';
                }
            } elseif ($cc === '0300' || $cc === '0302' || stripos($cls, 'VGA') !== false || stripos($cls, '3D controller') !== false) {
                $kind = ($ven === '10de' || $drv === 'nvidia' || preg_match('/NVIDIA|GeForce|Quadro|\bRTX\b|\bGTX\b/i', $nm)) ? 'gpu_nvidia' : ($ven === '8086' && $onBus0 ? 'igpu' : 'gpu');
            } elseif (in_array($cc, ['0400', '0480'], true) || stripos($cls, 'Multimedia') !== false) {
                $kind = 'multimedia';
            } elseif ($cc === '0c03' || stripos($cls, 'USB') !== false) {
                $kind = 'usb_ctrl';
            } elseif ($ven === '1a03') {
                $kind = 'bmc';
            } elseif ($cc === '0280' || stripos($cls, 'Network controller') !== false) {
                $kind = 'wifi';
            }
            $root = $x['root_port'] ?? null;
            $parent = null;
            $up = $x['upstream'] ?? [];
            if (is_array($up) && $up) {
                $parent = $byBdf[end($up)] ?? null;
            }
            $endpoint = !$bridge && !($onBus0 && $root === $bdf);
            if (!$bridge && $onBus0 && $root === null) {
                $endpoint = false;   // integrated function on bus 0 (posted fixtures without topology fall back to bus number)
            }
            if (!$bridge && !$onBus0 && $root === null) {
                $endpoint = true;
            }
            $x['d'] = [
                'kind' => $kind, 'endpoint' => $endpoint, 'aspm_state' => $state, 'l1_capable' => $l1cap, 'l1_on' => $l1on,
                'vendor' => $ven, 'parent_aspm_ctl' => $parent['aspm_ctl'] ?? null,
                'parent_l1_off' => $parent ? !preg_match('/\bL1\b.*Enabled/', (string)($parent['aspm_ctl'] ?? '')) && isset($parent['aspm_ctl']) : null,
                'link_up' => !(isset($x['width']) && (int)$x['width'] === 0),
                'cpu_lanes' => ($x['lanes'] ?? '') === 'cpu',
                'l12_capable' => (bool)(($x['l1ss_cap']['ASPM_L1.2'] ?? false)),
                'l12_on' => (bool)(($x['l1ss_ctl']['ASPM_L1.2'] ?? false)),
                'label' => trim(self::shortName($nm) . ($bdf !== '' ? " ($bdf)" : '')),
            ];
            $dd[] = $x;
        }
        $d['devices'] = $dd;
        // BIOS hides ASPM: every PCIe root port (bridge on bus 0) that reports a link capability says "ASPM not supported".
        // Root ports are Intel/AMD silicon that supports L1; "not supported" on all of them is the firmware clearing the
        // capability (seen on a box with FADT "ASPM unsupported" and all root ports "not supported"). Needs at least two ports.
        $rp = array_filter($dd, fn($x) => $x['d']['kind'] === 'bridge' && preg_match('/^(0000:)?00:/', (string)($x['bdf'] ?? '')) && isset($x['aspm_cap']));
        $rpNo = array_filter($rp, fn($x) => stripos((string)$x['aspm_cap'], 'not supported') !== false);
        $d['root_ports'] = count($rp);
        $d['root_ports_no_aspm'] = count($rpNo);
        $d['bios_hides_aspm'] = count($rp) >= 2 && count($rpNo) === count($rp);
        $fadt = !empty($f['firmware_aspm']['fadt_unsupported']);
        $d['firmware_owns_aspm'] = $fadt || $d['bios_hides_aspm'];
        $d['firmware_aspm_evidence'] = implode('; ', array_filter([
            $fadt ? 'boot log: FADT indicates ASPM is unsupported, using BIOS configuration' : null,
            $d['bios_hides_aspm'] ? sprintf('all %d PCIe root ports report LnkCap "ASPM not supported": the BIOS hides the capability', count($rp)) : null,
        ])) ?: 'none';
        $d['endpoints'] = array_values(array_filter($dd, fn($x) => $x['d']['endpoint'] && $x['d']['link_up']));

        // package state
        $pk = $f['pkg_cstates'] ?? [];
        $res = $pk['residency_pct'] ?? null;
        $deepest = null;
        $deepPct = null;
        if (is_array($res) && ($pk['available'] ?? true) !== false && array_filter($res, 'is_numeric')) {
            $deepPct = 0.0;
            foreach (FluxEcon::PKG_ORDER as $s) {
                $v = $res[$s] ?? null;
                if (is_numeric($v) && (float)$v >= 0.5) {
                    $deepest = $s;
                }
                if (is_numeric($v) && FluxEcon::idx($s) >= FluxEcon::idx('PC6')) {
                    $deepPct += (float)$v;
                }
            }
            $deepest = $deepest ?? 'C0';
        }
        if ($deepest === null && isset($pk['deepest_reported']) && in_array($pk['deepest_reported'], FluxEcon::PKG_ORDER, true)) {
            $deepest = $pk['deepest_reported'];
        }
        $lim = $pk['pkg_cst_limit_raw'] ?? null;
        $d['pkg'] = [
            'measured' => $deepest !== null,
            'deepest' => $deepest,
            'deepest_idx' => $deepest !== null ? FluxEcon::idx($deepest) : null,
            'deep_pct' => $deepPct,
            'shallow' => $deepest !== null ? FluxEcon::idx($deepest) <= FluxEcon::idx('PC3') : null,
            'limit_state' => is_int($lim) && isset(self::E2_LIMIT[$lim]) ? self::E2_LIMIT[$lim] : null,
            'limit_idx' => is_int($lim) && isset(self::E2_LIMIT[$lim]) ? FluxEcon::idx(self::E2_LIMIT[$lim]) : null,
            'counters_available' => (bool)($pk['available'] ?? false),
        ];
        // OS view of idle: share of time cores requested a deep state (C6 and deeper by name)
        $core = null;
        $acpi = false;
        foreach (($f['cpuidle']['states'] ?? []) as $s) {
            $n = (string)($s['name'] ?? '');
            if (preg_match('/_ACPI$/', $n)) {
                $acpi = true;
            }
            if (preg_match('/^C(\d+)/', $n, $m) && (int)$m[1] >= 6 && is_numeric($s['residency_pct'] ?? null)) {
                $core = ($core ?? 0.0) + (float)$s['residency_pct'];
            }
        }
        $d['core_deep_pct'] = $core;
        $d['acpi_fallback'] = $acpi || ($f['cpuidle']['driver'] ?? '') === 'acpi_idle';
        $d['is_intel'] = ($f['cpu']['vendor'] ?? '') === 'GenuineIntel';
        $d['is_amd'] = ($f['cpu']['vendor'] ?? '') === 'AuthenticAMD';

        // wall watts: a meter reading, else the UPS. Per-driver meaning (cases/SUMMARY.md D6): APC usbhid has no realpower
        // (load % x nominal, in 1 % steps); Eaton 5S reports realpower == power, i.e. VA, so W = VA x PF 0.90-0.99.
        $wall = null;
        $wsrc = null;
        $range = null;
        $u = $f['ups'] ?? null;
        $vaAsW = is_array($u) && is_numeric($u['realpower_w'] ?? null) && is_numeric($u['power_va'] ?? null) && abs((float)$u['realpower_w'] - (float)$u['power_va']) < 1.0;
        if (is_numeric($f['wall']['watts'] ?? null)) {
            $wall = (float)$f['wall']['watts'];
            $wsrc = 'wall meter (' . ($f['wall']['source'] ?? 'entered') . ')';
            $range = [$wall, $wall];
        } elseif (is_array($u) && is_numeric($u['realpower_w'] ?? null) && (float)$u['realpower_w'] > 0) {
            $va = (float)$u['realpower_w'];
            if ($vaAsW) {
                $range = [round($va * 0.90, 1), round($va * 0.99, 1)];
                $wall = round(($range[0] + $range[1]) / 2, 1);
                $wsrc = sprintf('UPS reports %s "W" = its VA reading; real W = VA x power factor 0.90-0.99 = %.0f-%.0f W (taken as this server)', $u['realpower_w'], $range[0], $range[1]);
            } else {
                $wall = $va;
                $range = [$va, $va];
                $wsrc = 'UPS real power (taken as this server)';
            }
        } elseif (is_array($u) && is_numeric($u['load_pct'] ?? null) && is_numeric($u['realpower_nominal_w'] ?? null)) {
            $wall = (float)$u['load_pct'] / 100.0 * (float)$u['realpower_nominal_w'];
            $step = (float)$u['realpower_nominal_w'] / 100.0;
            $range = [round($wall - $step / 2, 1), round($wall + $step / 2, 1)];
            $d['ups_step_w'] = round($step, 1);
            $wsrc = sprintf('UPS load %s %% x %s W nominal = %.0f W, in %.1f W steps (no real-power reading; taken as this server)', $u['load_pct'], $u['realpower_nominal_w'], $wall, $step);
        }
        $d['ups_va_as_w'] = $vaAsW;
        $d['wall_w_range'] = $range ? sprintf('%.0f-%.0f W', $range[0], $range[1]) : null;
        $d['wall_range'] = $range;
        $d['wall_w'] = $wall;
        $d['wall_source'] = $wsrc;
        // PSU loss: automatic 13-20 % of the wall reading; the optional PSU model / own table replaces it with the measured curve
        $d['psu_loss_lo'] = $wall !== null ? $wall * 0.13 : null;
        $d['psu_loss_hi'] = $wall !== null ? $wall * 0.20 : null;
        $d['psu_basis'] = 'estimated; the PSU model is not readable from the OS';
        $d['psu_refined'] = false;
        $d['psu_loss_w'] = $wall !== null ? sprintf('%.0f-%.0f W', $wall * 0.13, $wall * 0.20) : null;
        $d['psu_loss_text'] = $wall !== null ? sprintf('at %.0f W from the wall, a PSU at 80-87 %% efficiency (one reviewed unit at low load; yours may differ) loses about %.0f-%.0f W', $wall, $wall * 0.13, $wall * 0.20) : null;
        $cv = $wall !== null ? self::psuCurve($f['psu'] ?? null, $psuModels) : null;
        if ($cv !== null && $cv['points'] === []) {
            $d['psu_loss_text'] .= sprintf('. The PSU model you entered ("%s") is not in the curve table, so the automatic estimate stays', $cv['name']);
        } elseif ($cv !== null) {
            $r0 = $range ?? [$wall, $wall];
            $a = self::psuSolve((float)$r0[0], $cv['points']);
            $b = self::psuSolve((float)$r0[1], $cv['points']);
            $m = self::psuSolve($wall, $cv['points']);
            $lo = min($a[2], $b[2]);
            $hi = max($a[2], $b[2]);
            $d['psu_loss_lo'] = $lo;
            $d['psu_loss_hi'] = $hi;
            $d['psu_refined'] = true;
            $d['psu_basis'] = 'refined by your PSU model (' . $cv['short'] . ')';
            $d['psu_loss_w'] = abs($hi - $lo) < 0.5 ? sprintf('%.0f W', $m[2]) : sprintf('%.0f-%.0f W', $lo, $hi);
            $edge = $m[0] < $cv['points'][0][0] ? sprintf(' (the DC load is below the lowest measured point, %.0f W; that point is held)', $cv['points'][0][0]) : '';
            $d['psu_loss_text'] = sprintf('at %.0f W from the wall the DC load solves to about %.0f W at %.1f %% efficiency (wall = DC / efficiency(DC); %s; source: %s)%s, so the PSU loses about %s%s',
                $wall, $m[0], $m[1] * 100, $cv['name'], $cv['source'], $edge, $d['psu_loss_w'], $cv['note'] !== '' ? '. Caveat: ' . $cv['note'] : '');
        }

        // disks: Unraid slot number for per-disk overrides, spinning state, I/O in the window
        $ds = $f['diskstats_delta'] ?? [];
        $blk = is_array($f['block'] ?? null) ? $f['block'] : [];
        $disks = [];
        $spin = 0;
        $hdd = 0;
        $standby = 0;
        $stale = [];
        foreach (($f['disks'] ?? []) as $k) {
            $dv = (string)($k['device'] ?? '');
            // devs.ini keeps entries for drives that were pulled (seen: four entries absent from /sys/block): when the
            // run lists the block devices, an unassigned entry without one is stale and is not counted
            if ($blk && ($k['source'] ?? '') === 'unassigned' && $dv !== '' && !isset($blk[$dv])) {
                $stale[] = $dv;
                continue;
            }
            $rotv = $k['rotational'] ?? ($blk[$dv]['rotational'] ?? null);
            $rot = (string)$rotv === '1';
            $type = (string)($k['type'] ?? '');
            if (!$rot || $type === 'Flash' || ($k['transport'] ?? '') === 'usb') {
                continue;
            }
            $sec = (string)($k['section'] ?? $k['name'] ?? '');
            $slot = null;
            if ($sec === 'parity') {
                $slot = '0';
            } elseif ($sec === 'parity2') {
                $slot = '29';
            } elseif (preg_match('/^disk(\d+)$/', $sec, $m)) {
                $slot = $m[1];
            }
            $dev = (string)($k['device'] ?? '');
            $io = $ds[$dev] ?? null;
            // writes since boot: /proc/diskstats (collector 2026.12.05a+), else Unraid's own counter (since the array start)
            $life = $blk[$dev]['writes_since_boot'] ?? ($k['numWrites'] ?? null);
            $k['d'] = ['slot' => $slot, 'spinning' => isset($k['spundown']) ? (int)$k['spundown'] === 0 : null,
                'io_reads' => $io['reads'] ?? null, 'io_writes' => $io['writes'] ?? null,
                'model' => $blk[$dev]['model'] ?? ($k['model'] ?? null), 'writes_since_boot' => is_numeric($life) ? (int)$life : null,
                'override' => $slot !== null ? ($f['unraid']['per_disk_spindown'][$slot] ?? null) : null];
            $hdd++;
            if ($k['d']['spinning'] === true) {
                $spin++;
            } elseif ($k['d']['spinning'] === false) {
                $standby++;
            }
            $disks[] = $k;
        }
        $d['hdds'] = $disks;
        $d['stale_devs'] = $stale;
        $d['hdd_count'] = $hdd;
        $d['hdd_spinning'] = $spin;
        $d['hdd_standby'] = $standby;
        $d['pollers'] = array_values(array_filter(array_map('strval', $f['containers'] ?? []), fn($c) => (bool)preg_match('/scrutiny|netdata|telegraf|hddtemp|dash-?dot|glances|smartctl|prometheus-node|diskover|homeassistant|home-assistant/i', $c)));
        $d['containers_lc'] = array_map('strtolower', array_map('strval', $f['containers'] ?? []));
        // with spin-down Never nothing wakes a disk yet: the running containers that would
        $cand = [];
        foreach (['SMART/temperature poller' => 'scrutiny|netdata|telegraf|hddtemp|dash-?dot|glances|smart-?ctl|homeassistant|home-assistant',
                  'seeding torrent client' => 'qbittorrent|deluge|transmission|rtorrent|qbit', 'media server scheduled tasks' => 'plex|jellyfin|emby',
                  '*arr refresh tasks' => 'sonarr|radarr|lidarr|bazarr|readarr|huntarr'] as $what => $rx) {
            $hit = array_values(array_filter(array_map('strval', $f['containers'] ?? []), fn($c) => (bool)preg_match("/$rx/i", $c)));
            if ($hit) {
                $cand[] = $what . ' (' . implode(', ', $hit) . ')';
            }
        }
        $d['waker_candidates'] = $cand ? implode('; ', $cand) : null;
        $d['plugins_lc'] = array_map('strtolower', array_map('strval', $f['unraid']['plugins'] ?? []));
        // wakers: posted ones plus Unspin's own records (it names the program, container, VM or SMB client)
        $wk = is_array($f['wakers'] ?? null) ? $f['wakers'] : [];
        foreach (($f['unspin']['recent'] ?? []) as $u) {
            $wk[] = ['disk' => $u['disk'] ?? null, 'by' => $u['name'] ?? '', 'kind' => $u['label'] ?? '', 'path' => $u['path'] ?? null, 'source' => 'unspin'];
        }
        $d['wakers'] = $wk;
        // who wrote the SATA link policy (cases/SUMMARY.md C-10: Unraid's kernel default is keep_firmware_settings, so any
        // other value was written by a tool: autotweak, Tips and Tweaks, powertop in the go file)
        $w = $f['writers'] ?? [];
        $pol = [];
        foreach (($f['sata'] ?? []) as $h) {
            if (isset($h['policy'])) {
                $pol[$h['policy']][] = $h['host'] ?? '?';
            }
        }
        $d['sata_policies'] = implode('; ', array_map(fn($k, $v) => $k . ' on ' . implode(' ', $v), array_keys($pol), array_values($pol))) ?: 'unknown';
        $writer = 'no tool on record wrote the policy';
        if (($w['autotweak']['installed'] ?? false) && ($w['autotweak']['sata_link_pm'] ?? '') !== '') {
            $writer = 'set by autotweak (its setting SATA_LINK_PM="' . $w['autotweak']['sata_link_pm'] . '"): change it there';
        } elseif ($w['go_sets_lpm'] ?? false) {
            $writer = 'set by a line in /boot/config/go';
        } elseif ($w['tips_and_tweaks']['installed'] ?? false) {
            $writer = 'Tips and Tweaks is installed (it may set it)';
        }
        $d['sata_writer'] = $writer;
        // SATA ports flagged external/hot-plug: only ports with a drive matter (empty and dummy ports are noise)
        $ext = $f['sata_lpm_ext'] ?? null;
        if (is_array($ext) && is_numeric($ext['populated'] ?? null)) {
            $d['sata_ext_populated'] = (int)$ext['populated'];
            $d['sata_ext_text'] = sprintf('%d populated SATA port(s) flagged external/hot-plug (ata%s); %d flagged in all, the rest empty',
                $ext['populated'], implode(', ata', $ext['populated_ports'] ?? []), $ext['ports'] ?? 0);
        } elseif (is_numeric($f['sata_lpm_ext_ports'] ?? null)) {
            // a posted case quotes the lines of the ports in question: count them. A run of the pre-2026.12.05a collector
            // counted every flagged port, empty ones too (seen: 80 of 104 ports, 11 with a drive): populated unknown.
            $withDrive = [];
            foreach ($blk as $b) {
                if (preg_match('#/ata(\d+)$#', (string)($b['transport_path'] ?? ''), $m)) {
                    $withDrive[$m[1]] = true;
                }
            }
            $d['sata_ext_populated'] = $blk ? null : (int)$f['sata_lpm_ext_ports'];
            $d['sata_ext_text'] = $blk
                ? sprintf('%d ports flagged external/hot-plug in the boot log, %d SATA ports have a drive; which flagged ports have one was not read (collector before 2026.12.05a). Empty and dummy ports are harmless', $f['sata_lpm_ext_ports'], count($withDrive))
                : sprintf('boot log: ata<N> ... lpm-pol N ext (%d lines)', $f['sata_lpm_ext_ports']);
        }
        $d['sata'] = [];
        foreach (($f['sata'] ?? []) as $h) {
            $c = $h['controller'] ?? null;
            $ck = null;
            foreach ($dd as $x) {
                if ($c !== null && ($x['bdf'] ?? null) === $c) {
                    $ck = $x['d']['kind'];
                }
            }
            $h['d'] = ['controller_kind' => $ck];
            $d['sata'][] = $h;
        }
        return $d;
    }

    /** payback of a hardware swap on the card's own draw alone (FluxEcon::paybackYears, sim.py payback) */
    public static function payback(?array $sw): ?string
    {
        if (!$sw || !is_numeric($sw['cost_eur'] ?? null) || !is_array($sw['saving_w'] ?? null)) {
            return null;
        }
        $p = FluxEcon::C['price_eur_kwh_eu_2025s2'];
        [$lo, $hi] = $sw['saving_w'];
        return sprintf('replacing it with %s saves %s-%s W of card draw alone, %.0f-%.0f EUR/year: payback %.1f-%.1f years. Any package-state gain comes on top, and only once the blockers above it are gone.',
            $sw['by'] ?? 'a lower-power part', $lo, $hi, FluxEcon::annual((float)$lo, $p)[1], FluxEcon::annual((float)$hi, $p)[1],
            FluxEcon::paybackYears((float)$sw['cost_eur'], (float)$hi, $p), FluxEcon::paybackYears((float)$sw['cost_eur'], (float)$lo, $p));
    }

    public static function shortName(string $n): string
    {
        $n = preg_replace('/\s*\[[0-9a-f]{4}:[0-9a-f]{4}\]|\s*\(rev [0-9a-f]+\)/i', '', $n) ?? $n;
        $n = str_replace(['Semiconductor Co., Ltd.', 'Corporation', 'Electronics Co Ltd', 'Technology Inc.', 'Technology', 'Inc.'], '', $n);
        return trim((string)preg_replace('/\s+/', ' ', $n));
    }

    // ------------------------------------------------------------------ condition language
    /** value at a dotted path; "item." is the current foreach item, "d." the derived view, anything else the raw facts */
    public function get(string $path, ?array $item = null)
    {
        if (str_starts_with($path, 'item.')) {
            $cur = $item;
            $path = substr($path, 5);
        } elseif (str_starts_with($path, 'd.')) {
            $cur = $this->d;
            $path = substr($path, 2);
        } else {
            $cur = $this->facts;
        }
        foreach (explode('.', $path) as $p) {
            if (is_array($cur) && array_key_exists($p, $cur)) {
                $cur = $cur[$p];
            } else {
                return null;
            }
        }
        return $cur;
    }

    /** a condition node: {all:[]}, {any:[]}, {not:{}}, {fact, op, value}, {count:{in, where}, op, value}. Unknown facts make
     *  a comparison false (never "fine" and never "bad"); `missing` and `known` test for that explicitly. */
    public function evalCond($c, ?array $item = null): bool
    {
        if ($c === null || $c === []) {
            return true;
        }
        if (isset($c['all'])) {
            foreach ($c['all'] as $x) {
                if (!$this->evalCond($x, $item)) {
                    return false;
                }
            }
            return true;
        }
        if (isset($c['any'])) {
            foreach ($c['any'] as $x) {
                if ($this->evalCond($x, $item)) {
                    return true;
                }
            }
            return false;
        }
        if (isset($c['not'])) {
            return !$this->evalCond($c['not'], $item);
        }
        if (isset($c['count'])) {
            $list = $this->get($c['count']['in'], $item);
            $n = 0;
            foreach ((is_array($list) ? $list : []) as $el) {
                if ($this->evalCond($c['count']['where'] ?? null, is_array($el) ? $el : ['value' => $el])) {
                    $n++;
                }
            }
            return self::compare($n, $c['op'] ?? 'ge', $c['value'] ?? 1);
        }
        $v = $this->get((string)($c['fact'] ?? ''), $item);
        $op = $c['op'] ?? 'truthy';
        if ($op === 'missing') {
            return $v === null || $v === '' || $v === [];
        }
        if ($op === 'known') {
            return !($v === null || $v === '' || $v === []);
        }
        if ($v === null) {
            $mk = $this->missingKey((string)($c['fact'] ?? ''));
            if ($mk !== '' && !in_array($mk, $this->missing, true)) {
                $this->missing[] = $mk;
            }
            return false;
        }
        return self::compare($v, $op, $c['value'] ?? null);
    }

    private function missingKey(string $p): string
    {
        // name the facts input the user could supply, never an internal derived path (d.*, item.*)
        if (str_starts_with($p, 'd.pkg.')) {
            return 'pkg_cstates';
        }
        // posted-only fields (replay fixtures) are not something the collector could read
        if (str_starts_with($p, 'd.') || str_starts_with($p, 'item.') || in_array($p, ['gpu.nvidia_pstate', 'pkg_cstates.deepest_reported', 'wall', 'wall.watts', 'wakers'], true)) {
            return '';
        }
        return $p;
    }

    public static function compare($v, string $op, $want): bool
    {
        switch ($op) {
            case 'truthy': return (bool)$v;
            case 'falsy': return !$v;
            case 'eq': return is_numeric($v) && is_numeric($want) ? (float)$v == (float)$want : $v === $want;
            case 'ne': return is_numeric($v) && is_numeric($want) ? (float)$v != (float)$want : $v !== $want;
            case 'in': return in_array($v, (array)$want, true) || (is_numeric($v) && in_array((string)$v, array_map('strval', (array)$want), true));
            case 'nin': return !in_array($v, (array)$want, true);
            case 'lt': return is_numeric($v) && (float)$v < (float)$want;
            case 'le': return is_numeric($v) && (float)$v <= (float)$want;
            case 'gt': return is_numeric($v) && (float)$v > (float)$want;
            case 'ge': return is_numeric($v) && (float)$v >= (float)$want;
            case 're': return is_scalar($v) && (bool)preg_match(self::rx($want), (string)$v);
            case 'nre': return is_scalar($v) && !preg_match(self::rx($want), (string)$v);
            case 'contains': return is_array($v) && in_array($want, $v, true);
            case 'contains_re':
                foreach ((is_array($v) ? $v : []) as $el) {
                    if (is_scalar($el) && preg_match(self::rx($want), (string)$el)) {
                        return true;
                    }
                }
                return false;
        }
        throw new InvalidArgumentException("unknown op $op");
    }

    /** {item.name} / {d.pkg.deepest} / {facts.path} placeholders in rule texts */
    public function fill(string $t, ?array $item = null): string
    {
        return (string)preg_replace_callback('/\{([a-zA-Z0-9_.\-]+)\}/', function ($m) use ($item) {
            $v = $this->get($m[1], $item);
            if (is_bool($v)) {
                return $v ? 'yes' : 'no';
            }
            if (is_array($v)) {
                return implode(', ', array_map(fn($x) => is_scalar($x) ? (string)$x : json_encode($x), $v));
            }
            return $v === null ? 'unknown' : (string)$v;
        }, $t);
    }

    // ------------------------------------------------------------------ findings
    public function findings(): array
    {
        $out = [];
        foreach ($this->rules as $r) {
            $items = [null];
            if (isset($r['foreach'])) {
                $list = $this->get($r['foreach']);
                $items = is_array($list) ? array_values($list) : [];
            }
            $hits = [];
            foreach ($items as $it) {
                if ($this->evalCond($r['condition'] ?? null, $it)) {
                    $hits[] = $it;
                }
            }
            $more = [];
            if (count($hits) > 2) {   // one finding for many equal devices: the first one's text, every subject in the evidence
                foreach (array_slice($hits, 1) as $h) {
                    $more[] = $this->fill((string)($r['subject'] ?? '{item.d.label}'), $h);
                }
                $hits = [$hits[0]];
            }
            foreach ($hits as $it) {
                $eff = $r['effect'] ?? [];
                $cap = $eff['cap'] ?? null;
                if (isset($eff['cap_fact'])) {
                    $cap = $this->get($eff['cap_fact'], $it);
                }
                $out[] = [
                    'rule' => $r['id'], 'catalog' => $r['catalog'] ?? [], 'layer' => $r['layer'] ?? '', 'question' => $r['question'] ?? '',
                    'title' => $this->fill((string)($r['title'] ?? $r['id']), $it),
                    'subject' => $it !== null ? $this->fill((string)($r['subject'] ?? '{item.d.label}'), $it) : ($r['subject'] ?? null),
                    'evidence' => array_merge(array_map(fn($e) => $this->fill($e, $it), $r['evidence'] ?? []),
                        $more ? ['the same applies to ' . count($more) . ' more: ' . implode('; ', $more)] : []),
                    'effect' => ['kind' => $eff['kind'] ?? 'info', 'cap' => $cap, 'text' => $this->fill((string)($eff['text'] ?? ''), $it),
                        'watts' => $eff['watts'] ?? null, 'device_draw_w' => $eff['device_draw_w'] ?? null, 'payback' => self::payback($eff['swap'] ?? null)],
                    'confidence' => $r['confidence'] ?? 'medium',
                    'explanation' => ['reason' => $this->fill((string)($r['explanation']['reason'] ?? ''), $it),
                        'example' => $this->fill((string)($r['explanation']['example'] ?? ''), $it)],
                    'sources' => $r['sources'] ?? [], 'fix_via' => $r['fix_via'] ?? [], 'risk' => $r['risk'] ?? 'none',
                    'effort' => $r['effort'] ?? null, 'named' => $r['named'] ?? true, 'discriminating_test' => isset($r['discriminating_test']) ? $this->fill($r['discriminating_test'], $it) : null,
                ];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ the stack
    public function stack(): array
    {
        $all = $this->findings();
        $pkg = $this->d['pkg'];
        $blockers = [];
        $other = [];
        foreach ($all as $f) {
            if ($f['effect']['kind'] === 'pkg_cap' && is_string($f['effect']['cap']) && in_array($f['effect']['cap'], FluxEcon::PKG_ORDER, true)) {
                $blockers[] = $f;
            } else {
                $other[] = $f;
            }
        }
        // the measurement can contradict a predicted cap: a device "capping PC3" while the package reached PC8 did not limit
        $measured = $pkg['measured'] ? $pkg['deepest'] : null;
        foreach ($blockers as &$b) {
            $b['status'] = 'candidate';
            if (!empty($this->facts['host']['virtual'])) {
                $b['status'] = 'contradicted';
                $b['note'] = 'this is a virtual machine: its devices are emulated and its package state is the host\'s, so this says nothing about real hardware (run the check on the host)';
            } elseif ($measured !== null && FluxEcon::idx($measured) > FluxEcon::idx($b['effect']['cap'])) {
                $b['status'] = 'contradicted';
                $b['note'] = "the package reached $measured, deeper than the {$b['effect']['cap']} this finding predicts, so on this machine it did not limit";
            }
        }
        unset($b);
        $live = array_values(array_filter($blockers, fn($b) => $b['status'] !== 'contradicted'));
        $reach = $live ? FluxEcon::reach(array_map(fn($b) => $b['effect']['cap'], $live)) : null;
        // sort: shallowest cap first; within one cap, higher confidence first
        usort($live, function ($a, $b) {
            $c = FluxEcon::idx($a['effect']['cap']) <=> FluxEcon::idx($b['effect']['cap']);
            return $c ?: (self::CONF_RANK[$b['confidence']] ?? 0) <=> (self::CONF_RANK[$a['confidence']] ?? 0);
        });
        $caps = array_values(array_unique(array_map(fn($b) => $b['effect']['cap'], $live)));
        foreach ($live as &$b) {
            $b['status'] = $b['effect']['cap'] === $reach ? 'limiting' : 'hidden';
            if ($b['status'] === 'limiting') {
                $next = null;
                foreach ($caps as $c) {
                    if (FluxEcon::idx($c) > FluxEcon::idx($reach)) {
                        $next = $c;
                        break;
                    }
                }
                $tied = count(array_filter($live, fn($x) => $x['effect']['cap'] === $reach));
                $b['worth'] = $this->stepWorth($reach, $next, $tied);
            } else {
                $b['worth'] = ['w_min' => 0.0, 'w_max' => 0.0, 'text' => 'saves 0 W while a shallower blocker above it remains: necessary, not sufficient'];
            }
        }
        unset($b);
        $contradicted = array_values(array_filter($blockers, fn($b) => $b['status'] === 'contradicted'));

        // a measured shallow package that no blocker explains
        $unexplained = null;
        if ($measured !== null && FluxEcon::idx($measured) <= FluxEcon::idx('PC3') && ($reach === null || FluxEcon::idx($reach) > FluxEcon::idx($measured))) {
            $unexplained = [
                'title' => "Package reaches only $measured and no reading here explains it",
                'evidence' => array_values(array_filter([
                    $this->d['core_deep_pct'] !== null ? sprintf('cores asked for C6 or deeper %.0f %% of the time (OS view)', $this->d['core_deep_pct']) : null,
                    is_numeric($this->facts['interrupts']['total_per_s'] ?? null) ? sprintf('%.0f interrupts per second; busiest: %s', $this->facts['interrupts']['total_per_s'], $this->topIrq()) : null,
                    $this->facts['containers'] ?? null ? count($this->facts['containers']) . ' containers and ' . count($this->facts['vms'] ?? []) . ' VMs running' : null,
                ])),
                'candidates' => 'workload that keeps a core busy (containers, VMs, a busy NIC), a device whose limit the OS cannot see (latency tolerance reports, firmware), or a BIOS setting',
                'test' => 'compare a quiet window: stop the containers and VMs for 10 minutes, then collect again. If the package goes deeper, the workload holds it; if not, a device or a BIOS setting does (unplug or disable devices one at a time)',
            ];
        }

        // disks and outside-the-box
        $disk = array_values(array_filter($other, fn($f) => in_array($f['effect']['kind'], ['disk_wake', 'disk_never_sleeps'], true)));
        $box = array_values(array_filter($other, fn($f) => in_array($f['effect']['kind'], ['device_draw', 'outside_box', 'cpu_busy'], true)));
        $guards = array_values(array_filter($other, fn($f) => in_array($f['effect']['kind'], ['measurement_trap', 'guard', 'risk'], true)));
        $info = array_values(array_filter($other, fn($f) => !in_array($f, $disk, true) && !in_array($f, $box, true) && !in_array($f, $guards, true)));

        return [
            'reach_predicted' => $reach, 'measured_deepest' => $measured, 'pkg' => $pkg,
            'blockers' => $live, 'contradicted' => $contradicted, 'unexplained_pkg' => $unexplained,
            'disk' => $disk, 'box' => $box, 'guards' => $guards, 'info' => $info,
            'economics' => empty($this->facts['host']['virtual']) ? $this->diskEconomics() : [], // virtual disks: no motor to price
            'remainder' => $this->remainder($live, $box),
            'named' => $this->named($live, $disk, $box, $guards, $info),
            'missing' => $this->missing,
        ];
    }

    private function topIrq(): string
    {
        $t = $this->facts['interrupts']['top'][0] ?? null;
        return $t ? sprintf('%s %s (%.0f/s)', $t['irq'] ?? '', $t['name'] ?? '', $t['per_s'] ?? 0) : 'unknown';
    }

    private function stepWorth(string $from, ?string $next, int $tied): array
    {
        $to = $next ?? 'PC8';
        [$lo, $hi, $src] = self::STEP_W[$from] ?? [0.0, 0.0, ''];
        // the example table gives one machine's number for the same step (an example, never a promise)
        $ex = null;
        try {
            $st = FluxEcon::PLATFORMS['intel_desktop_modern'];
            if (FluxEcon::idx($from) >= FluxEcon::idx('PC2')) {
                $ex = FluxEcon::powerAt($st, $from) - FluxEcon::powerAt($st, $to);
            }
        } catch (Throwable $e) {
            $ex = null;
        }
        $txt = sprintf('fixing %s moves the package from %s to %s (the next cap)', $tied > 1 ? "all $tied of these together" : 'this alone', $from, $to);
        $txt .= sprintf('; typically %.0f-%.0f W at the wall on Intel 12th-14th gen desktops', $lo, $hi);
        if ($ex !== null) {
            $txt .= sprintf(' (example machine: %.1f W)', $ex);
        }
        $txt .= '. Same-machine counter-examples exist: confirm with a wall meter.';
        return ['w_min' => $lo, 'w_max' => $hi, 'example_w' => $ex, 'to' => $to, 'text' => $txt, 'source' => $src];
    }

    /** spinning HDDs: what spin-down would be worth, and wear when a periodic waker is known (Unspin or posted) */
    private function diskEconomics(): array
    {
        $C = FluxEcon::C;
        $out = [];
        $price = $C['price_eur_kwh_eu_2025s2'];
        $pi = $C['hdd_ironwolfpro24_idle_a_w'];
        $ps = $C['hdd_ironwolfpro24_standby_w'];
        $e = $C['hdd_spinup_extra_j_default'];
        $timer = $this->facts['unraid']['spindown_delay_default'] ?? null;
        $budget = FluxEcon::ssBudgetMinGap($C['hdd_ss_rating_typical'], 5);
        $out['assumptions'] = sprintf('example drive Seagate IronWolf Pro 24 TB: idle %.2f W, standby %.2f W, spin-up %d J extra (inference, 37-640 J), %.4f EUR/kWh (EU average, Eurostat 2026-05-05), start/stop rating %d over 5 years: a periodic waker faster than every %.1f min uses up the rating',
            $pi, $ps, $e, $price, $C['hdd_ss_rating_typical'], $budget);
        $out['budget_gap_min'] = $budget;
        $out['spinning'] = $this->d['hdd_spinning'];
        if ($this->d['hdd_spinning'] > 0) {
            $p = FluxEcon::hddPattern(480, (float)(is_numeric($timer) && $timer > 0 ? $timer : 30), $pi, $ps, $e, $price, 5, $C['hdd_ss_rating_typical'], $C['hdd_lu_rating_nas'], $this->d['hdd_spinning']);
            $out['if_spun_down'] = sprintf('%d spinning HDDs: if each could stay down between accesses 8 h apart, about %.0f kWh/year (%.0f EUR/year) in all, %d spin-ups per drive per year (%.0f %% of a 50,000 rating in 5 years)',
                $this->d['hdd_spinning'], $p['kwh_per_year'], $p['money_per_year'], (int)round($p['spins_per_year']), $p['ss_rating_used_pct']);
            $out['if_spun_down_kwh'] = $p['kwh_per_year'];
        }
        // quiet drives: spinning, no I/O in the window (cases/SUMMARY.md D4), priced per drive from its datasheet
        // (FluxEcon::DRIVES; the example drive when the model is unknown) with the sim.py hdd_pattern port: low = an access
        // every 4 h from the drive's lowest idle (EPC Idle_C where published), high = one access a day from full idle
        $quiet = [];
        $unused = [];
        $lo = $hi = $kLo = $kHi = 0.0;
        $wearDay = $wear4h = 0.0;
        $known = 0;
        $t = (float)(is_numeric($timer) && $timer > 0 ? $timer : 30);
        foreach ($this->d['hdds'] as $k) {
            if ($k['d']['spinning'] === true && $k['d']['io_reads'] === 0 && $k['d']['io_writes'] === 0) {
                $sh = FluxEcon::driveSheet($k['d']['model']);
                $name = (string)($k['name'] ?? $k['device'] ?? '?');
                $quiet[] = $name . ($sh['known'] ? ' ' . $sh['model'] : '');
                $known += $sh['known'] ? 1 : 0;
                $pl = FluxEcon::hddPattern(240, $t, $sh['idle_low'], $sh['standby'], $e, $price, 5, $sh['rating'], $C['hdd_lu_rating_nas']);
                $ph = FluxEcon::hddPattern(1440, $t, $sh['idle'], $sh['standby'], $e, $price, 5, $sh['rating'], $C['hdd_lu_rating_nas']);
                $lo += $pl['money_per_year'];
                $hi += $ph['money_per_year'];
                $kLo += $pl['kwh_per_year'];
                $kHi += $ph['kwh_per_year'];
                $wearDay = max($wearDay, $ph['ss_rating_used_pct']);
                $wear4h = max($wear4h, $pl['ss_rating_used_pct']);
                if ($k['d']['writes_since_boot'] === 0) {
                    $unused[] = $name;
                }
            }
        }
        if ($quiet) {
            $days = is_numeric($this->facts['host']['uptime_s'] ?? null) ? (float)$this->facts['host']['uptime_s'] / 86400.0 : null;
            $txt = sprintf('%d spinning HDDs had no I/O in the %s s window (%s)', count($quiet), $this->facts['window_s'] ?? '?', implode(', ', $quiet));
            if ($unused) {
                $txt .= sprintf('; %d of them wrote nothing since %s: unused, not just quiet', count($unused), $days !== null ? sprintf('boot %.1f days ago', $days) : 'boot');
            }
            // SATA SSDs that wrote nothing since boot either: they do not spin, but they draw idle power (a datacenter SATA SSD datasheet: 1.3 W)
            $ssd = [];
            $blk = is_array($this->facts['block'] ?? null) ? $this->facts['block'] : [];
            foreach (($this->facts['disks'] ?? []) as $k) {
                $dv = (string)($k['device'] ?? '');
                $b = $blk[$dv] ?? null;
                if ($b !== null && (string)($b['rotational'] ?? '') === '0' && ($k['transport'] ?? '') === 'ata' && ($b['writes_since_boot'] ?? null) === 0
                    && ($this->facts['diskstats_delta'][$dv]['writes'] ?? null) === 0) {
                    $ssd[] = (string)($k['name'] ?? $dv);
                }
            }
            if ($ssd) {
                $txt .= sprintf('; %d SATA SSDs (%s) wrote nothing since boot as well: they do not spin, and draw about 0.5-1.3 W each at idle', count($ssd), implode(', ', $ssd));
            }
            $txt .= sprintf('. Spin-down for the HDDs is worth about %.0f-%.0f kWh/year, %.0f-%.0f EUR/year (an access every 4 h from the lowest idle, to one a day from full idle; %s)',
                $kLo, $kHi, $lo, $hi, $known === count($quiet) ? 'watts from each model\'s datasheet' : ($known ? "datasheet watts for $known of them, the example drive for the rest" : 'watts of the example drive; the models were not read'));
            $txt .= sprintf(', at %.1f-%.0f %% of the start/stop rating in 5 years (one access a day to every 4 h)', $wearDay, $wear4h);
            $out['quiet'] = ['disks' => $quiet, 'unused' => $unused, 'eur_year' => [round($lo, 1), round($hi, 1)], 'kwh_year' => [round($kLo), round($kHi)],
                'rating_used_pct' => [round($wearDay, 1), round($wear4h, 1)], 'text' => $txt . '; a week of access history settles the gap'];
            $be = FluxEcon::spinupBreakEvenS($pi, $ps, $e);
            $out['wear'] = sprintf('Spin-down\'s real cost is wear, not the spin-up surge: one spin-up takes about %d J extra (37-640 J reported), the energy the drive saves in %.0f s of standby. What limits it is the start/stop count against the drive\'s rating, so a waker more often than every %.0f min is the thing to fix.',
                (int)$e, $be, $budget);
        }
        $out['per_disk'] = $this->accessVerdicts($t, $e, $price);
        $per = [];
        foreach (($this->facts['unspin']['counts'] ?? []) as $c) {
            $per[(string)($c['disk'] ?? '?')] = ($per[(string)($c['disk'] ?? '?')] ?? 0) + (int)($c['count'] ?? 0);
        }
        foreach (($this->facts['wakers'] ?? []) as $w) {
            if (is_numeric($w['period_min'] ?? null) && (float)$w['period_min'] > 0) {
                $gap = (float)$w['period_min'];
                $t = (float)(is_numeric($timer) && $timer > 0 ? $timer : 30);
                $p = FluxEcon::hddPattern($gap, $t, $pi, $ps, $e, $price, 5, $C['hdd_ss_rating_typical'], $C['hdd_lu_rating_nas']);
                $out['wakers'][] = ['by' => $w['by'] ?? '?', 'disk' => $w['disk'] ?? '?', 'period_min' => $gap, 'pattern' => $p,
                    'verdict' => $gap <= $t ? 'the disk never spins down (the waker comes before the timer ends): 0 spin-ups, 0 saving'
                        : ($gap < $budget ? sprintf('red for wear: %d spin-ups a year, %.0f %% of the start/stop rating in 5 years; removing the waker is the fix, not a different timer', (int)round($p['spins_per_year']), $p['ss_rating_used_pct'])
                            : sprintf('inside the wear budget: %d spin-ups a year', (int)round($p['spins_per_year'])))];
            }
        }
        if ($per) {
            $out['unspin_wakeups'] = $per;
        }
        return $out;
    }

    /** per disk: does "spin-down would only spin it up again" hold? From measured access gaps (facts.disk_access, the
     *  resident sampler: gaps between accesses in minutes over span_h hours) when present, else from one window plus the
     *  since-boot counters. Gap pricing per gap with the sim.py hdd_cycle port; wear against the drive's start/stop rating. */
    private function accessVerdicts(float $timer, float $eJ, float $price): array
    {
        $acc = is_array($this->facts['disk_access'] ?? null) ? $this->facts['disk_access'] : [];
        $win = $this->facts['window_s'] ?? '?';
        $groups = [];
        $rows = [];
        foreach ($this->d['hdds'] as $k) {
            $dev = (string)($k['device'] ?? '');
            $name = (string)($k['name'] ?? $dev);
            $sh = FluxEcon::driveSheet($k['d']['model']);
            $who = [];
            foreach (($this->d['wakers'] ?? []) as $w) {
                if (in_array((string)($w['disk'] ?? ''), [$name, $dev], true) && ($w['by'] ?? '') !== '') {
                    $who[(string)$w['by']] = true;
                }
            }
            $row = ['disk' => $name, 'device' => $dev, 'woken_by' => array_keys($who)];
            $a = $acc[$dev] ?? ($acc[$name] ?? null);
            if (is_array($a) && is_array($a['gaps_min'] ?? null) && is_numeric($a['span_h'] ?? null) && (float)$a['span_h'] > 0) {
                $g = array_map('floatval', $a['gaps_min']);
                sort($g);
                $n = count($g);
                $days = (float)$a['span_h'] / 24.0;
                $wh = 0.0;
                $spins = 0;
                foreach ($g as $x) {
                    $c = FluxEcon::hddCycle($x, $timer, $sh['idle'], $sh['standby'], $eJ);
                    if ($c['spun_down']) {
                        $spins++;
                        $wh += $c['saved_wh'];
                    }
                }
                $perDay = $spins / $days;
                $eur = $wh / $days * 365.0 / 1000.0 * $price;
                $wear = 100.0 * $perDay * 365.0 * 5 / $sh['rating'];
                $row += ['median_gap_min' => $n ? $g[intdiv($n - 1, 2)] : null, 'p90_gap_min' => $n ? $g[(int)min($n - 1, ceil(0.9 * $n) - 1)] : null,
                    'spinups_per_day' => round($perDay, 1), 'eur_year' => round($eur, 1), 'rating_used_pct' => round($wear, 1), 'span_h' => (float)$a['span_h']];
                if ($spins === 0) {
                    $v = 'holds';
                    $why = sprintf('every gap shorter than the %.0f min delay (median %.0f, p90 %.0f min over %.0f h): it would never spin down', $timer, $row['median_gap_min'], $row['p90_gap_min'], $a['span_h']);
                } elseif ($eur <= 0 || $wear >= 100) {
                    $v = 'holds';
                    $why = sprintf('%.1f spin-ups a day with a %.0f min delay (median gap %.0f, p90 %.0f min): %s', $perDay, $timer, $row['median_gap_min'], $row['p90_gap_min'],
                        $wear >= 100 ? sprintf('%.0f %% of its start/stop rating in 5 years, wear outweighs %.0f EUR/year', $wear, $eur) : 'the saving does not cover the spin-ups');
                } else {
                    $v = 'fails';
                    $why = sprintf('median gap %.0f, p90 %.0f min over %.0f h: a %.0f min delay gives %.1f spin-ups a day (%.0f %% of its rating in 5 years) and saves about %.0f EUR/year', $row['median_gap_min'], $row['p90_gap_min'], $a['span_h'], $timer, $perDay, $wear, $eur);
                }
            } else {
                $r = $k['d']['io_reads'];
                $w = $k['d']['io_writes'];
                if (is_int($r) && is_int($w) && $r + $w > 0) {
                    $v = 'holds-now';
                    $why = sprintf('%d reads, %d writes in the %s s window', $r, $w, $win);
                } elseif ($k['d']['writes_since_boot'] === 0) {
                    $v = 'unused';
                    $why = 'no I/O in the window and no write since boot';
                } elseif ($r === 0 && $w === 0) {
                    $v = 'quiet';
                    $why = sprintf('no I/O in the %s s window', $win);
                } else {
                    $v = 'unknown';
                    $why = 'no I/O reading for this disk';
                }
            }
            if (in_array($v, ['unused', 'quiet'], true)) {
                $pl = FluxEcon::hddPattern(240, $timer, $sh['idle_low'], $sh['standby'], $eJ, $price, 5, $sh['rating'], FluxEcon::C['hdd_lu_rating_nas']);
                $ph = FluxEcon::hddPattern(1440, $timer, $sh['idle'], $sh['standby'], $eJ, $price, 5, $sh['rating'], FluxEcon::C['hdd_lu_rating_nas']);
                $row['eur_year'] = [round($pl['money_per_year'], 1), round($ph['money_per_year'], 1)];
                $why .= sprintf('; spin-down would save about %.0f-%.0f EUR/year if its gap is 4-24 h (%s)', $pl['money_per_year'], $ph['money_per_year'], $sh['known'] ? $sh['model'] . ' datasheet' : 'example drive');
            }
            $row['verdict'] = $v;
            $row['why'] = $why . ($row['woken_by'] ? '; woken by ' . implode(', ', $row['woken_by']) : '');
            $rows[] = $row;
            $groups[$v][] = $name;
        }
        $txt = [];
        $label = [
            'holds' => 'the assumption holds (measured gaps): %s',
            'fails' => 'the assumption does not hold (measured gaps; spin-down pays): %s',
            'holds-now' => 'accessed in the window, so the assumption holds for now: %s',
            'unused' => 'unused (no write since boot, no I/O in the window): the assumption does not hold: %s',
            'quiet' => 'no access in the window: the assumption is untested: %s',
            'unknown' => 'no I/O reading: %s',
        ];
        foreach ($label as $v => $fmt) {
            if (!empty($groups[$v])) {
                $txt[] = sprintf($fmt, implode(', ', $groups[$v]));
            }
        }
        $measured = isset($groups['holds']) || isset($groups['fails']);
        return ['rows' => $rows, 'text' => $txt ? 'does spin-down only spin them up again? ' . implode('; ', $txt) . '.'
            . ($measured ? '' : ' A gap needs hours of access history: one window shows only whether a disk was touched just now.') : null];
    }

    /** wall watts minus what this run can account for (Home Assistant's "unattributed remainder") */
    private function remainder(array $blockers, array $box): ?array
    {
        $wall = $this->d['wall_w'];
        if ($wall === null) {
            return null;
        }
        $lines = [];
        $lo = 0.0;
        $hi = 0.0;
        $pkgW = $this->facts['rapl']['package_w'] ?? null;
        if (is_numeric($pkgW)) {
            $lines[] = sprintf('CPU package %.1f W (measured, RAPL)', $pkgW);
            $lo += (float)$pkgW;
            $hi += (float)$pkgW;
        }
        $sp = $this->d['hdd_spinning'];
        $sb = $this->d['hdd_standby'];
        if ($sp + $sb > 0) {
            // per drive from its datasheet when the model is in FluxEcon::DRIVES (lowest idle to full idle), else the range
            $hl = $hh = 0.0;
            $known = 0;
            foreach ($this->d['hdds'] as $k) {
                $sh = FluxEcon::driveSheet($k['d']['model']);
                $known += $sh['known'] ? 1 : 0;
                if ($k['d']['spinning'] === true) {
                    $hl += $sh['known'] ? $sh['idle_low'] : 3.1;
                    $hh += $sh['known'] ? $sh['idle'] : 6.64;
                } elseif ($k['d']['spinning'] === false) {
                    $hl += $sh['known'] ? $sh['standby'] : 0.3;
                    $hh += $sh['known'] ? $sh['standby'] : 1.2;
                }
            }
            $lines[] = sprintf('%d spinning HDDs, %d in standby: %.0f-%.0f W (%s)', $sp, $sb, $hl, $hh,
                $known ? "datasheet idle of $known model(s), 3.1-6.6 W for the rest" : 'datasheet range 3.1-6.6 W spinning, 0.3-1.2 W standby');
            $lo += $hl;
            $hi += $hh;
        }
        $ssd = 0;
        foreach (($this->facts['disks'] ?? []) as $k) {
            $b = $this->facts['block'][(string)($k['device'] ?? '')] ?? null;
            if ($b !== null && (string)($b['rotational'] ?? '') === '0' && ($k['transport'] ?? '') === 'ata') {
                $ssd++;
            }
        }
        if ($ssd) {
            $lines[] = sprintf('%d SATA SSDs x 0.5-1.3 W idle (datacenter SATA SSD datasheet: 1.3 W)', $ssd);
            $lo += $ssd * 0.5;
            $hi += $ssd * 1.3;
        }
        $nv = count(array_filter($this->d['endpoints'], fn($x) => $x['d']['kind'] === 'nvme'));
        if ($nv) {
            $lines[] = sprintf('%d NVMe drives x 0.5-3 W idle (typical datasheet range)', $nv);
            $lo += $nv * 0.5;
            $hi += $nv * 3;
        }
        foreach ($this->d['endpoints'] as $x) {
            if ($x['d']['kind'] === 'hba') {
                $lines[] = $x['d']['label'] . ' 8-13 W (card draw, product briefs and forum reports)';
                $lo += 8;
                $hi += 13;
            }
        }
        // PSU loss at 80-87 % efficiency (RM750 low-load points; an unknown PSU can be worse)
        $lines[] = $this->d['psu_refined'] ? 'power supply loss, ' . $this->d['psu_basis'] : 'power supply loss at 80-87 % efficiency (one reviewed PSU; yours may differ)';
        $lo += $this->d['psu_loss_lo'];
        $hi += $this->d['psu_loss_hi'];
        return ['wall_w' => $wall, 'source' => $this->d['wall_source'], 'explained_w' => [$lo, $hi],
            'unattributed_w' => [max(0.0, $wall - $hi), max(0.0, $wall - $lo)], 'lines' => $lines,
            'note' => 'motherboard, RAM, fans, NICs and add-in cards are in the remainder; they have no reading here. The UPS load is taken as this server: a switch or KVM on the same UPS would add a few W (an 8-port gigabit switch: 3 W max; a 24-port: 13.6 W max, vendor datasheets)'];
    }

    /** the causes this run names, for the replay scorer: limiting blockers + disk/outside/trap findings of medium+ confidence */
    private function named(array $blockers, array $disk, array $box, array $guards, array $info): array
    {
        $ids = [];
        $add = function (array $f) use (&$ids) {
            foreach ($f['catalog'] as $c) {
                $ids[$c] = max($ids[$c] ?? 0, self::CONF_RANK[$f['confidence']] ?? 1);
            }
        };
        foreach ($blockers as $b) {
            if ($b['status'] === 'limiting') {
                $add($b);
            }
        }
        foreach (array_merge($disk, $box, $guards, $info) as $f) {
            if (($f['named'] ?? true) && (self::CONF_RANK[$f['confidence']] ?? 1) >= 2) {
                $add($f);
            }
        }
        $hidden = [];
        foreach ($blockers as $b) {
            if ($b['status'] === 'hidden') {
                foreach ($b['catalog'] as $c) {
                    $hidden[$c] = true;
                }
            }
        }
        return ['primary' => array_keys($ids), 'hidden' => array_keys($hidden)];
    }

    public function derived(): array
    {
        return $this->d;
    }
}
