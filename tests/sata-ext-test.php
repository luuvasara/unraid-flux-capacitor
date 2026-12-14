<?php
/* sata-ext-test.php - SATA ports flagged external/hot-plug, one row each with the drive named by the kit's DriveMap.
 * Host: 16bay-sata-jbod from the hardware fixtures (kit/render/hwfx): a JBOD host card with four AHCI controllers
 * behind one PCIe switch, 12 drives. Added to it here: one onboard chipset port (00:17.0) and one plain add-in card
 * (0a:00.0) with a drive each, so all three kinds are in one table. The PCI devices are built from DriveMap's pci_path. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
$kit = __DIR__ . '/../kit';
require_once "$root/include/Engine.php";
require_once "$kit/render/hwfx/lib/hwfx.php";
require_once "$kit/runtime/drivemap/DriveMap.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }

$t = sys_get_temp_dir() . '/fc-sata-' . getmypid();
mkdir($t, 0700);
hwfx_load("$kit/render/hwfx/hosts/16bay-sata-jbod", $t);
$drives = [];
foreach ((new DriveMap(['root' => $t, 'cache' => null]))->drives() as $d) {
    if ($d['ata'] !== '') $drives[] = ['ata' => $d['ata'], 'label' => DriveMap::label($d), 'pci' => $d['pci'], 'pci_path' => $d['pci_path']];
}
exec('rm -rf ' . escapeshellarg($t));
check('DriveMap named the JBOD drives', count($drives) === 12, (string)count($drives));
$short = fn($b) => preg_replace('/^0000:/', '', $b);
$devs = [];
foreach ($drives as $dr) {
    $path = array_map($short, $dr['pci_path']);
    foreach ($path as $i => $b) {
        $isCtl = $i === count($path) - 1;
        $devs[$b] = ['bdf' => $b, 'name' => $isCtl ? 'ASMedia Technology Inc. ASM1164 Serial ATA AHCI Controller' : 'ASMedia Technology Inc. ASM2824 PCIe Gen3 Packet Switch',
            'class_code' => $isCtl ? '0106' : '0604', 'class' => '', 'vendor_device' => $isCtl ? '1b21:1164' : '1b21:2824', 'driver' => $isCtl ? 'ahci' : 'pcieport',
            'root_port' => $path[0], 'upstream' => array_slice($path, 0, $i), 'lanes' => 'cpu', 'aspm_cap' => 'L1', 'aspm_ctl' => 'L1 Enabled', 'width' => 1];
    }
}
$devs['00:01.0']['name'] = 'Intel Corporation 12th Gen Core Processor PCI Express x16 Controller #1';
$devs['00:17.0'] = ['bdf' => '00:17.0', 'name' => 'Intel Corporation Alder Lake-S PCH SATA Controller [AHCI Mode]', 'class_code' => '0106', 'class' => '', 'vendor_device' => '8086:7ae2',
    'driver' => 'ahci', 'root_port' => '00:17.0', 'upstream' => [], 'lanes' => 'root-complex', 'aspm_cap' => null, 'aspm_ctl' => null];
$devs['00:1c.0'] = ['bdf' => '00:1c.0', 'name' => 'Intel Corporation 700 Series Chipset Family PCIe Root Port #3', 'class_code' => '0604', 'class' => '', 'vendor_device' => '8086:7a38',
    'driver' => 'pcieport', 'root_port' => '00:1c.0', 'upstream' => [], 'lanes' => 'root-complex', 'aspm_cap' => 'L1', 'aspm_ctl' => 'L1 Enabled'];
$devs['0a:00.0'] = ['bdf' => '0a:00.0', 'name' => 'ASMedia Technology Inc. ASM1166 Serial ATA Controller', 'class_code' => '0106', 'class' => '', 'vendor_device' => '1b21:1166',
    'driver' => 'ahci', 'root_port' => '00:1c.0', 'upstream' => ['00:1c.0'], 'lanes' => 'chipset', 'aspm_cap' => 'L1', 'aspm_ctl' => 'L1 Enabled', 'width' => 1];
$drives[] = ['ata' => 'ata1', 'label' => 'disk1 (sda, WDC WD80EFPX, serial EXAMPLE01)', 'pci' => '0000:00:17.0', 'pci_path' => ['0000:00:17.0']];
$drives[] = ['ata' => 'ata40', 'label' => 'disk2 (sdq, WD40EFRX, serial EXAMPLE02)', 'pci' => '0000:0a:00.0', 'pci_path' => ['0000:00:1c.0', '0000:0a:00.0']];
$ports = array_map(fn($d) => (int)substr($d['ata'], 3), $drives);
$facts = ['schema_version' => 1, 'pcie' => ['devices' => array_values($devs)], 'drives' => $drives,
    'slots' => [['designation' => 'PCIEX16_1', 'type' => 'x16 PCI Express 5 x16', 'usage' => 'In Use', 'bus' => '0000:01:00.0', 'source' => 'smbios']],
    'sata_lpm_ext' => ['ports' => count($ports) + 4, 'populated' => count($ports), 'populated_ports' => $ports, 'sata_ports_with_a_drive' => count($ports)]];
$d = FluxEngine::derive($facts);
$rows = $d['sata_ext_rows'];
$by = []; foreach ($rows as $r) $by[$r['port']] = $r;
check('one row per flagged port with a drive', count($rows) === 14, (string)count($rows));
check('DriveMap label in the row (an unassigned drive says so)', ($by['ata32']['drive'] ?? '') === 'dev1 (unassigned, sdk, WDC WD40EFPX, serial EXJB01F1C74A)', $by['ata32']['drive'] ?? 'missing');
check('enclosure ports: expected, no action', ($by['ata32']['kind'] ?? '') === 'enclosure' && str_starts_with($by['ata32']['action'], 'expected, no action'));
check('enclosure controller and place', str_contains($by['ata32']['controller'], 'ASM1164') && $by['ata32']['where'] === 'in PCIe slot PCIEX16_1', $by['ata32']['where'] ?? '');
check('onboard port: BIOS Hot Plug switch', ($by['ata1']['kind'] ?? '') === 'onboard' && str_contains($by['ata1']['action'], 'BIOS: switch Hot Plug') && $by['ata1']['where'] === 'on the motherboard (chipset SATA)');
check('plain add-in card: boot parameter, not the BIOS', ($by['ata40']['kind'] ?? '') === 'card' && str_contains($by['ata40']['action'], 'ahci.mask_port_ext'));
check('counts: 2 actionable, 12 expected', $d['sata_ext_actionable'] === 2 && $d['sata_ext_expected'] === 12, $d['sata_ext_actionable'] . '/' . $d['sata_ext_expected']);
// the rules: the actionable finding and the "expected" note, both with the table
$st = (new FluxEngine($facts, FluxEngine::loadRules("$root/rules")))->findings();
$ids = array_column($st, 'rule');
check('rule sata-lpm-hotplug fires with the table', in_array('sata-lpm-hotplug', $ids, true) && count($st[array_search('sata-lpm-hotplug', $ids)]['table']['rows'] ?? []) === 14);
check('rule sata-hotplug-enclosure fires', in_array('sata-hotplug-enclosure', $ids, true));
// control: only enclosure ports -> no actionable finding, only the note
$encl = $facts;
$encl['drives'] = array_slice($drives, 0, 12);
$encl['sata_lpm_ext']['populated_ports'] = array_slice($ports, 0, 12);
$ids2 = array_column((new FluxEngine($encl, FluxEngine::loadRules("$root/rules")))->findings(), 'rule');
check('control: enclosure only -> no fix suggested', !in_array('sata-lpm-hotplug', $ids2, true) && in_array('sata-hotplug-enclosure', $ids2, true));
printf("%s: SATA hot-plug ports, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
