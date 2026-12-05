<?php
/* host-stack-test.php - the engine's stack for two example servers (tests/hosts/example-*.facts.json, anonymised from
 * read-only captures) against stacks worked out by hand from the same captures. Each check is one line of those stacks. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Engine.php";
$rules = FluxEngine::loadRules("$root/rules");
$fails = 0; $n = 0;
function check(string $what, bool $ok): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fails++; }
$rid = fn(array $list, string $status = '') => array_column(array_filter($list, fn($b) => $status === '' || $b['status'] === $status), 'rule');
foreach (['example-a', 'example-b'] as $h) {
    $f = json_decode((string)file_get_contents(__DIR__ . "/hosts/$h.facts.json"), true);
    $st = (new FluxEngine($f, $rules))->stack();
    $lim = $rid($st['blockers'], 'limiting');
    $hid = $rid($st['blockers'], 'hidden');
    $disk = array_column($st['disk'], 'rule');
    $all = array_merge(array_column($st['guards'], 'rule'), array_column($st['box'], 'rule'), array_column($st['info'], 'rule'));
    if ($h === 'example-a') {
        check('example-a 1.1: the workload is the limiting blocker (package C0)', $lim === ['workload-holds-package']);
        check('example-a 2.1: LSI SAS2008 is a hidden blocker (0 W now)', in_array('hba-no-l1', $hid, true));
        check('example-a 2.2: RTL8125 ASPM off is a hidden blocker', in_array('realtek-l1-off', $hid, true));
        check('example-a 3.1: spin-down Never, no wake events', in_array('spindown-never', $disk, true));
        check('example-a 3.2: quiet drives priced (disk1, disk4, parity, parity2)', isset($st['economics']['quiet']) && count($st['economics']['quiet']['disks']) === 4);
        check('example-a 3.3a: reconstruct write flagged', in_array('reconstruct-write', $disk, true));
        check('example-a 3.5: empty SSD pool flagged', in_array('empty-pool', $all, true));
        check('example-a 4.3: UPS load % in 9 W steps (17 % x 900 W = 153 W)', in_array('ups-load-steps', $all, true) && abs(($st['remainder']['wall_w'] ?? 0) - 153.0) < 0.5);
        check('example-a: read SMART lines treated as an effect', in_array('read-smart-effect', $all, true));
        check('example-a C-10: SATA LPM attributed to autotweak', (bool)array_filter($st['blockers'], fn($b) => $b['rule'] === 'sata-lpm-off' && str_contains(implode(' ', $b['evidence']), 'autotweak')));
    } else {
        check('example-b 1.1: BIOS package limit C0 is the limiting blocker', $lim === ['bios-pkg-limit']);
        check('example-b 2.1: firmware keeps ASPM (FADT) is hidden', in_array('bios-owns-aspm', $hid, true));
        check('example-b 2.2: RTL8125 behind the FADT is hidden', in_array('realtek-behind-fadt', $hid, true));
        check('example-b 2.3: ASM1164 behind a switch on CPU lanes is hidden', in_array('cpu-lanes-shallow', $hid, true) || in_array('cpu-lanes-no-l1', $hid, true));
        check('example-b 2.5: workload residue noted, not limiting', in_array('workload-residue', $all, true) && !in_array('workload-holds-package', $lim, true));
        check('example-b 3.1: spin-down Never', in_array('spindown-never', $disk, true));
        check('example-b 4.1: UPS "W" is VA: range 180-198 W', in_array('ups-va-as-w', $all, true) && ($st['remainder']['source'] ?? '') !== '' && str_contains((string)$st['remainder']['source'], '180-198'));
        $u = $st['remainder']['unattributed_w'] ?? [0, 0];
        check(sprintf('example-b 4.2: an unexplained remainder of tens of W is shown (%.0f-%.0f W; hand-built: 50-90 W)', $u[0], $u[1]), $u[1] >= 50);
    }
}
printf("%s: host stacks, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
