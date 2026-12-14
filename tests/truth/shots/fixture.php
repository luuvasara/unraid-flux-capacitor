<?php
/* fixture.php - example data for the truth-audit screenshots (tests only, never shipped): truth_facts() = example-a with the
 * audit's cases put in (a disk and a pool in standby, Unspin records in the older path form, ports with a link and no drive,
 * the slot records of a board whose firmware writes the card's bus), truth_history() = 3 days with a parity check on day 2,
 * built with the tree's own History.php under $dir. Works on the 2026.12.11c tree too. */
function truth_facts(string $tests): array
{
    $f = json_decode((string)file_get_contents("$tests/hosts/example-a.facts.json"), true);
    $s = json_decode((string)file_get_contents("$tests/truth/slots-bus-only.json"), true);
    foreach (['pcie', 'slots', 'pci_sysfs'] as $k) $f[$k] = $s[$k];
    foreach ($f['disks'] as &$k) if (in_array($k['name'] ?? '', ['disk1', 'ssd', 'ssd2'], true)) $k['spundown'] = 1;
    unset($k);
    foreach ($f['block'] as $dev => &$b) $b['model'] = 'EXAMPLE HDD 4TB';
    unset($b);
    $f['vms'] = [];
    $f['sata_nodrive'] = [['port' => 11, 'link' => '6.0 Gbps', 'detached' => true, 'model' => 'ST3000VN006-3CW10G'], ['port' => 33, 'link' => '6.0 Gbps', 'detached' => false, 'model' => '']];
    $f['unspin'] = ['present' => true, 'counts' => [], 'recent' => []];
    foreach ([['disk4', 6], ['disk5', 4], ['disk1', 1]] as [$dk, $n]) {
        for ($i = 0; $i < $n; $i++) $f['unspin']['recent'][] = ['epoch' => 1796000000 + $i, 'disk' => $dk, 'label' => 'container qbittorrent', 'name' => 'qbittorrent',
            'access' => 'read', 'path' => "/mnt/$dk/Media/Example Folder $i/example file $i.mkv"];
    }
    return $f;
}
function truth_history(string $dir): array
{
    $t0 = 1796000000 - 1796000000 % 86400;
    $R = "$dir/hist";
    putenv("FLUX_TEST_ROOT=$R"); putenv("FLUX_RUN_DIR=$R/run"); putenv("FLUX_SNAPSHOT=$R/boot/config/plugins/unraid-flux-capacitor/history.json.gz");
    putenv("FLUX_CFG=$R/boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg");
    if (!is_file("$R/run/history/state.json")) {
        foreach (['proc', 'var/local/emhttp', 'run', 'boot/config/plugins/unraid-flux-capacitor', 'sys/block/sdb/queue', 'sys/block/sdb/device'] as $d) @mkdir("$R/$d", 0755, true);
        file_put_contents("$R/proc/cpuinfo", "vendor_id\t: AuthenticAMD\n");
        file_put_contents("$R/proc/stat", "cpu 1 2 3\nintr 0 0 0\n");
        file_put_contents("$R/var/local/emhttp/var.ini", "timeZone=\"UTC\"\nmdResyncPos=\"0\"\n");
        file_put_contents("$R/sys/block/sdb/queue/rotational", "1\n");
        file_put_contents("$R/sys/block/sdb/device/model", "WDC WD40EFPX-68C\n");
        file_put_contents("$R/sys/block/sdb/size", "7814037168\n");
        file_put_contents("$R/boot/config/parity-checks.log", gmdate('Y M j H:i:s', $t0 + 2 * 86400) . "|86400|277.8 MB/s|0|0|check P|24000|86400\n");
        $io = 100; $sp = '1';
        for ($m = 0; $m < 3 * 1440; $m++) {
            $day = intdiv($m, 1440); $mm = $m % 1440;
            if ($day === 1) { $sp = '0'; $io += 50; }
            elseif ($mm === 360 || $mm === 1080) { $sp = '0'; $io += 10; }
            elseif ($mm === 390 || $mm === 1110 || ($day === 2 && $mm === 30)) $sp = '1';
            file_put_contents("$R/var/local/emhttp/disks.ini", "[\"disk1\"]\nname=\"disk1\"\ndevice=\"sdb\"\nid=\"WDC_1\"\ntype=\"Data\"\nrotational=\"1\"\nspundown=\"$sp\"\n");
            file_put_contents("$R/proc/diskstats", sprintf("   8       0 sdb %d 0 0 0 0 0 0 0 0 0 0\n", $io));
            FluxHistory::tick($t0 + 60 * $m);
        }
    }
    return FluxHistory::summary($t0 + 3 * 86400);
}
