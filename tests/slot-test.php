<?php
/* slot-test.php - where a device is and how it is wired (Engine::place, slotMap, portSide), and the test move built
 * from the slot map. Hosts: an Intel board with the NVMe in a CPU-wired M.2 socket and a free socket behind a chipset
 * port; an AMD board (GPP bridges: CPU or chipset is not in the name -> "not stated"); a board without slot records.
 * Plus the example servers: example-b names M2_1 and PCIEX16_1 (a card with a PCIe switch maps through its upstream
 * port), example-a names no M.2 socket (its CPU NVMe is "not named by the firmware"). */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Engine.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }
function dev(string $bdf, string $name, string $cc, ?string $rp, array $up, string $lanes, ?string $drv = null): array
{
    return ['bdf' => $bdf, 'name' => $name, 'class_code' => $cc, 'class' => '', 'vendor_device' => '144d:a809', 'driver' => $drv,
        'root_port' => $rp, 'upstream' => $up, 'lanes' => $lanes, 'aspm_cap' => 'L1', 'aspm_ctl' => 'Disabled', 'width' => 4];
}
function facts(array $devs, array $slots, array $sys): array
{
    return ['schema_version' => 1, 'pcie' => ['devices' => $devs], 'slots' => $slots, 'pci_sysfs' => $sys, 'host' => ['board' => 'Example Z790 board']];
}
$intel = facts([
    dev('00:06.0', 'Intel Corporation 12th Gen Core Processor PCI Express x4 Controller #0', '0604', '00:06.0', [], 'root-complex'),
    dev('00:1c.4', 'Intel Corporation Raptor Lake PCH PCI Express Root Port #5', '0604', '00:1c.4', [], 'root-complex'),
    dev('00:1a.0', 'Intel Corporation Alder Lake-S PCH PCI Express Root Port #25', '0604', '00:1a.0', [], 'root-complex'),
    dev('07:00.0', 'Samsung Electronics Co Ltd NVMe SSD Controller SM981/PM981/PM983', '0108', '00:06.0', ['00:06.0'], 'cpu', 'nvme'),
    dev('0b:00.0', 'Samsung Electronics Co Ltd NVMe SSD Controller SM981/PM981/PM983', '0108', '00:1c.4', ['00:1c.4'], 'chipset', 'nvme'),
], [
    ['designation' => 'M2_1', 'type' => 'x4 PCI Express 4 x4', 'usage' => 'In Use', 'bus' => '0000:07:00.0', 'source' => 'smbios'],
    ['designation' => 'M2_2', 'type' => 'x4 PCI Express 4 x4', 'usage' => 'In Use', 'bus' => '0000:0b:00.0', 'source' => 'smbios'],
    ['designation' => 'M2_4', 'type' => 'x4 PCI Express 4 x4', 'usage' => 'Available', 'bus' => '0000:1d:00.0', 'source' => 'smbios'],
], ['00:06.0' => ['sec' => 7, 'sub' => 7, 'iommu_group' => ''], '00:1c.4' => ['sec' => 11, 'sub' => 11, 'iommu_group' => ''],
    '00:1a.0' => ['sec' => 29, 'sub' => 29, 'iommu_group' => ''], '07:00.0' => ['sec' => null, 'sub' => null, 'iommu_group' => '14']]);
$d = FluxEngine::derive($intel);
$nv = array_values(array_filter($d['devices'], fn($x) => $x['bdf'] === '07:00.0'))[0];
check('Intel: M.2 socket named', $nv['d']['location'] === "in the motherboard's M.2 socket M2_1", $nv['d']['location']);
check('Intel: wired to the CPU, with its port and name', str_contains($nv['d']['attach'], 'wired straight to the CPU through its port 00:06.0') && str_contains($nv['d']['attach'], 'Core Processor PCI Express x4 Controller'), $nv['d']['attach']);
check('Intel: System Devices ids with the IOMMU group', $nv['d']['sysdev'] === '[144d:a809] 07:00.0, IOMMU group 14', $nv['d']['sysdev']);
$m2_4 = array_values(array_filter($d['slotmap'], fn($r) => $r['slot'] === 'M2_4'))[0];
check('Intel: free socket M2_4 placed behind its chipset port by bus number', $m2_4['side'] === 'chipset' && $m2_4['port'] === '00:1a.0' && $m2_4['device'] === null, json_encode($m2_4));
check('Intel: test move names both sockets', str_contains($nv['d']['move'], 'from M2_1 (CPU) to the free M2_4, which the board\'s data shows wired to the chipset'), $nv['d']['move']);
check('Intel: the move says what a test is and how to undo it', str_contains($nv['d']['move'], 'experiment to confirm the cause') && str_contains($nv['d']['move'], 'move the device back'));

// the free socket's port not stated (no bus ranges): the move asks the manual
$noRange = $intel; $noRange['pci_sysfs'] = [];
$d2 = FluxEngine::derive($noRange);
$nv2 = array_values(array_filter($d2['devices'], fn($x) => $x['bdf'] === '07:00.0'))[0];
check('Intel, no bus ranges: free socket "not stated"', array_values(array_filter($d2['slotmap'], fn($r) => $r['slot'] === 'M2_4'))[0]['side'] === 'not stated');
check('Intel, no bus ranges: move only if the manual says chipset', str_contains($nv2['d']['move'], 'to the free M2_4 if the board manual lists it as wired to the chipset'), $nv2['d']['move']);

// AMD: GPP bridges carry no CPU/chipset word -> unknown, never a guess
$amd = facts([
    dev('00:01.2', 'Advanced Micro Devices, Inc. [AMD] Starship/Matisse GPP Bridge', '0604', '00:01.2', [], 'root-complex'),
    dev('01:00.0', 'Samsung Electronics Co Ltd NVMe SSD Controller SM981/PM981/PM983', '0108', '00:01.2', ['00:01.2'], 'unknown', 'nvme'),
], [], []);
$d3 = FluxEngine::derive($amd);
$a = array_values(array_filter($d3['devices'], fn($x) => $x['bdf'] === '01:00.0'))[0];
check('AMD: side unknown', FluxEngine::portSide('Advanced Micro Devices, Inc. [AMD] Starship/Matisse GPP Bridge') === 'unknown');
check('AMD: attachment says it is not known', $a['d']['attach'] === 'whether its port belongs to the CPU or the chipset is not known', $a['d']['attach']);
check('AMD: no slot records -> not named by the firmware, behind its port', $a['d']['location'] === 'not named by the firmware: behind root port 00:01.2', $a['d']['location']);
check('AMD: slot map row "not stated"', ($d3['slotmap'][0]['side'] ?? '') === 'not stated');
check('control: Intel names classify', FluxEngine::portSide('Intel Corporation 12th Gen Core Processor PCI Express x16 Controller #1') === 'cpu'
    && FluxEngine::portSide('Intel Corporation 700 Series Chipset Family PCIe Root Port #3') === 'chipset');

// the example servers (fixtures with generic slot names)
foreach (['example-a', 'example-b'] as $h) {
    $f = json_decode((string)file_get_contents(__DIR__ . "/hosts/$h.facts.json"), true);
    $dd = FluxEngine::derive($f)['devices'];
    $by = []; foreach ($dd as $x) $by[$x['bdf']] = $x['d'];
    if ($h === 'example-a') {
        check('example-a: CPU NVMe not named by the firmware', $by['01:00.0']['location'] === 'not named by the firmware: behind root port 00:06.0', $by['01:00.0']['location']);
        check('example-a: HBA in PCIe slot PCIEX1_1, chipset', $by['08:00.0']['location'] === 'in PCIe slot PCIEX1_1' && str_contains($by['08:00.0']['attach'], 'through the chipset'));
        check('example-a: an Available slot record does not claim the port behind it', !str_contains($by['01:00.0']['location'], 'PCIEX16'));
    } else {
        check('example-b: NVMe in M.2 socket M2_1', $by['07:00.0']['location'] === "in the motherboard's M.2 socket M2_1", $by['07:00.0']['location']);
        check('example-b: SATA controller behind the card\'s switch maps to PCIEX16_1', $by['03:00.0']['location'] === 'in PCIe slot PCIEX16_1', $by['03:00.0']['location']);
    }
}
// the interrupt rate in plain words (example-b's collector run: 10,588/s on 12 threads, deepest state C10 at 2000 us)
$f = json_decode((string)file_get_contents(__DIR__ . '/hosts/run/example-b.facts.json'), true);
[$gap, $verdict, $tbl] = FluxEngine::irqExplain($f, FluxEngine::derive($f)['devices']);
check('irq: average gap', str_contains($gap, '10,588 interrupts per second: on average one every 0.094 ms'), $gap);
check('irq: against the deepest state\'s target residency', str_contains($gap, '(C10) pays off only after about 2.0 ms') && str_contains($gap, 'keeps it awake'), $gap);
check('irq: averaging caveat', str_contains($gap, 'bursts'));
check('irq: verdict from the cases', str_starts_with($verdict, 'High: 84 times'), $verdict);
check('irq: timer ticks first, the network card by name', ($tbl['rows'][0][0] ?? '') === "timer ticks (the OS's own clock on each core)" && (bool)array_filter($tbl['rows'], fn($r) => str_starts_with($r[0], 'the network card eth0 (Realtek RTL8125')));
$low = $f; $low['interrupts'] = ['total_per_s' => 80, 'top' => []];
check('irq: low rate verdict', str_starts_with(FluxEngine::irqExplain($low, [])[1], 'Low:'));
$mid = $f; $mid['interrupts'] = ['total_per_s' => 160, 'top' => []];
check('irq: between the bands says No comparison yet', str_starts_with(FluxEngine::irqExplain($mid, [])[1], 'No comparison yet'));
printf("%s: slots, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
