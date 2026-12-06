<?php
/* fixture.php - example data in the shape of a real server (8 array disks, parity, one hard-disk pool; Disk Talkers over
 * 7 days with the same few containers on most disks), for the Disk Talkers per-disk lines, the page shots and the spin-down
 * settings. Names are example data. dt_fixture(scenario) -> [summary, Disk Talkers read() result, map, spin-down settings].
 * Scenarios: tower = spin-down Never everywhere (default 0, every disk "Use default"), half a day of history;
 * mixed = default Never, disk3 its own 30 min (it spins down and wakes), 2 days of history; on = default 30 min. */
declare(strict_types=1);

function dt_fixture(string $sc): array
{
    $days = $sc === 'tower' ? 0.5 : 2.0;
    $prof = fn($tb, $p) => ['name' => "generic $tb TB", 'price_eur' => $p, 'price_src' => "$tb TB x 45.5 EUR/TB (example price)", 'p_idle_w' => 5.2, 'p_standby_w' => 0.8];
    $delay = fn($w) => [['delay_min' => 15, 'wakes_per_day' => $w, 'kwh_year' => 38.0, 'energy_eur' => 11.0, 'net' => ['a_linear_lu' => 9.0, 'b_idema' => 6.5, 'c_none' => 11.0], 'be' => ['a_linear_lu' => 34.0, 'b_idema' => 20.0]],
        ['delay_min' => 30, 'wakes_per_day' => max(0, $w - 4), 'kwh_year' => 33.0, 'energy_eur' => 9.6, 'net' => ['a_linear_lu' => 8.0, 'b_idema' => 6.0, 'c_none' => 9.6], 'be' => ['a_linear_lu' => 24.0, 'b_idema' => 16.0]]];
    $disks = [];
    // name => [TB, minutes with I/O, spin-ups a day, wakes a day at 15 min]
    $spec = ['parity' => [14, 610, 0, 3.0], 'disk1' => [14, 540, 0, 6.0], 'disk2' => [12, 498, 0, 7.5], 'disk3' => [12, 220, $sc === 'mixed' ? 9.0 : 0, 9.0],
        'disk4' => [8, 470, 0, 5.0], 'disk5' => [8, 455, 0, 4.0], 'disk6' => [8, 430, 0, 6.5], 'disk7' => [8, 401, 0, 5.5], 'disk8' => [6, 120, 0, 42.0], 'archive' => [4, 35, 0, 1.0]];
    foreach ($spec as $n => [$tb, $io, $up, $w]) {
        $disks[] = ['name' => $n, 'dev' => 'sd' . chr(98 + count($disks)), 'model' => "generic $tb TB", 'profile' => $prof($tb, $tb * 45.5),
            'minutes_with_io' => (int)round($io * $days), 'spinups' => (int)round($up * $days), 'spinups_per_day' => (float)$up, 'delays' => $delay($w)];
    }
    $s = ['samples' => (int)round($days * 1440), 'days' => $days, 'coverage_pct' => 100.0, 'window' => [1765000000, 1765000000 + (int)($days * 86400)],
        'last_snapshot' => null, 'snapshot_bytes' => 0, 'disks' => $disks, 'irq_median' => 410.0, 'hours' => (int)($days * 24), 'residency' => ['PC2' => 61.0, 'PC3' => 22.0]];
    // Disk Talkers, as FluxDiskTalkers::read() returns it (placeholders already given their plain label by DiskTalkers.php)
    $I = 'no source seen (idle while spun up)'; $U = 'no source seen (unattributed activity)'; $sh = ['User Shares (shfs)', 'service'];
    $q = fn($p) => ['qbittorrent', 'container', $p]; $ra = fn($p) => ['radarr', 'container', $p]; $so = fn($p) => ['sonarr', 'container', $p]; $px = fn($p) => ['plex', 'container', $p];
    $dt = [
        'disk1' => [[[...$sh, 1]], [$q(63), $ra(14), $so(13), [$I, 'service', 10]]],
        'disk2' => [[[...$sh, 1]], [$q(71), $so(12), $ra(9), [$I, 'service', 8]]],
        'disk3' => [$sc === 'mixed' ? [[...$sh, 2], ['plex', 'container', 1]] : [[...$sh, 1]], [$q(58), $px(21), $ra(11), [$I, 'service', 10]]],
        'disk4' => [[[...$sh, 1]], [$q(66), $ra(15), $so(11), [$I, 'service', 8]]],
        'disk5' => [[[...$sh, 1]], [$q(61), $so(18), $ra(12), [$I, 'service', 9]]],
        'disk6' => [[[...$sh, 1]], [$q(69), $ra(13), $so(10), [$I, 'service', 8]]],
        'disk7' => [[[...$sh, 1]], [$q(64), $ra(16), $so(12), [$I, 'service', 8]]],
        'disk8' => [[['plex', 'container', 1]], [$px(48), $q(30), [$I, 'service', 22]]],
        'archive' => [[[...$sh, 1]], [[$I, 'service', 87], ['mover', 'script', 9], [$U, 'service', 4]]],
    ];
    $dd = [];
    foreach ($dt as $id => [$t, $a]) $dd[$id] = ['id' => $id, 'kind' => $id === 'archive' ? 'pool' : 'array', 'device' => '', 'triggers' => $t, 'awake' => $a];
    $read = ['state' => 'ok', 'why' => '', 'age' => 3, 'disks' => $dd, 'period' => 604800];
    $map = array_combine(array_keys($dt), array_keys($dt));
    $spin = ['default' => $sc === 'on' ? '30' : '0', 'source' => 'var.ini', 'disks' => array_fill_keys(array_keys($spec), '-1')];
    if ($sc === 'mixed') $spin['disks']['disk3'] = '30';
    return [$s, $read, $map, $spin];
}
