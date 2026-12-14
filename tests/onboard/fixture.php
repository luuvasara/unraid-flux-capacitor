<?php
/* fixture.php - example data for an Asustor AS6706T (tests only, never shipped): onboard_facts() = example-a's CPU, disks and
 * settings with the PCIe devices of a Jasper Lake NAS board: the ASMedia ASM1166 [1b21:1166] that carries the six bays on
 * root port 00:1c.0, two NVMe drives in M.2 sockets, no other storage controller. The drives and the enclosure record are the
 * ones the collector reads from the kit's AS6706T host (kit/render/as6706t-fixture.php, hwfx host asustor-as6706t):
 * onboard-test.php compares them with a collector run on that tree. Example values: link states, names of the root ports,
 * the C-state residencies of example-a. $aspm sets the ASM1166's [LnkCap, LnkCtl] (null, null: not read). Works on the
 * 2026.12.12a tree too (it ignores "enclosures"). */
function onboard_facts(string $tests, ?string $cap = 'L0s L1', ?string $ctl = 'Disabled', string $lanes = 'chipset'): array
{
    $f = json_decode((string)file_get_contents("$tests/hosts/example-a.facts.json"), true);
    $rp = fn(string $bdf, string $n, string $vd) => ['bdf' => $bdf, 'name' => "Intel Corporation Jasper Lake PCI Express Root Port #$n", 'class' => 'PCI bridge',
        'class_code' => '0604', 'vendor_device' => $vd, 'driver' => 'pcieport', 'root_port' => $bdf, 'upstream' => [], 'lanes' => 'chipset',
        'aspm_cap' => 'L0s L1', 'aspm_ctl' => 'L1 Enabled', 'width' => 1];
    $ep = fn(string $bdf, string $root, string $vd, string $name, string $cc, string $drv, ?string $c, ?string $l) => ['bdf' => $bdf, 'name' => $name,
        'class' => '', 'class_code' => $cc, 'vendor_device' => $vd, 'driver' => $drv, 'root_port' => $root, 'upstream' => [$root],
        'lanes' => $lanes === 'cpu' && $bdf === '01:00.0' ? 'cpu' : 'chipset', 'aspm_cap' => $c, 'aspm_ctl' => $l, 'width' => 1];
    $f['pcie']['devices'] = [
        ['bdf' => '00:00.0', 'name' => 'Intel Corporation Jasper Lake Host Bridge', 'class' => 'Host bridge', 'class_code' => '0600', 'vendor_device' => '8086:4e24',
         'driver' => '', 'root_port' => null, 'upstream' => [], 'lanes' => 'root-complex', 'aspm_cap' => null, 'aspm_ctl' => null],
        $rp('00:1c.0', '1', '8086:4dbc'), $rp('00:1c.4', '5', '8086:4dbd'), $rp('00:1c.6', '7', '8086:4dbe'),
        $ep('01:00.0', '00:1c.0', '1b21:1166', 'ASMedia Technology Inc. ASM1166 Serial ATA Controller', '0106', 'ahci', $cap, $ctl),
        $ep('02:00.0', '00:1c.4', '144d:a808', 'Samsung Electronics Co Ltd NVMe SSD Controller SM981/PM981/PM983', '0108', 'nvme', 'L1', 'L1 Enabled'),
        $ep('03:00.0', '00:1c.6', '144d:a808', 'Samsung Electronics Co Ltd NVMe SSD Controller SM981/PM981/PM983', '0108', 'nvme', 'L1', 'L1 Enabled'),
    ];
    $f['host']['board'] = 'Jasper Lake Client Platform';
    $f['slots'] = [];
    $f['pci_sysfs'] = [];
    $f['sata'] = [];
    // as the collector reads them on the kit's AS6706T host (onboard-test.php checks they still match)
    $f['drives'] = [];
    foreach (['b', 'c', 'd', 'e', 'f', 'g'] as $i => $l) {
        $f['drives'][] = ['ata' => 'ata' . ($i + 1), 'label' => 'disk' . ($i + 1) . " (sd$l)", 'slot' => 'disk' . ($i + 1), 'device' => "sd$l",
            'pci' => '0000:01:00.0', 'pci_path' => ['0000:00:1c.0', '0000:01:00.0'], 'port_no' => $i + 1];
    }
    $f['enclosures'] = [['profile' => 'asustor-as6706t', 'name' => 'Asustor AS6706T', 'card' => 'ASM1166 on the board', 'switch' => 'none',
        'controllers' => ['0000:01:00.0'], 'bays' => 6]];
    return $f;
}
