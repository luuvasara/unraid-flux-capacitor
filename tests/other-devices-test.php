<?php
/* other-devices-test.php - "Other devices on the UPS" (2026.12.14a, GitHub issue 1), on example data only.
 * One rule: declared watts are part of the UPS load, not of this server. So they come off the UPS reading before the
 * server's share, the PSU loss and the "no reading" rest are worked out; they are their own parts, marked declared; a sum
 * above the reading is said (never a negative or a silent 0); a wall-meter total or no UPS reading leaves them out and the
 * form says why. Each block has a control: the same facts without the entries give the old numbers.
 * FC_OTHER_ROOT: the mutant copies of tests/other-mutants.py. */
declare(strict_types=1);
$root = getenv('FC_OTHER_ROOT') ?: __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }
$rules = FluxEngine::loadRules("$root/rules");
$a = json_decode((string)file_get_contents(__DIR__ . '/hosts/run/example-a.facts.json'), true);   // UPS: 16 % of 900 W, no realpower
$b = json_decode((string)file_get_contents(__DIR__ . '/hosts/run/example-b.facts.json'), true);   // UPS: realpower = VA = 200
$run = function (array $f, string $other) use ($rules): array {
    $f['ups_other'] = $other;
    $e = new FluxEngine($f, $rules);
    return [$e->stack(), $e->derived(), $f];
};
$part = fn(array $st, string $k) => array_values(array_filter($st['remainder']['parts'], fn($p) => $p['key'] === $k));

// ---- the parser: what saves is what the check reads
$p = FluxEngine::parseOtherDevices('Modem, router, switch=22|Camera=4.5');
check('parser: two entries, a group name with commas kept', $p['error'] === null && count($p['items']) === 2 && $p['items'][0]['name'] === 'Modem, router, switch' && $p['total_w'] === 26.5, json_encode($p));
check('parser: "22 W" reads as 22', FluxEngine::parseOtherDevices('Switch=22 W')['total_w'] === 22.0);
check('parser: 0 W and 2000 W are allowed', FluxEngine::parseOtherDevices('A=0|B=2000')['error'] === null);
check('parser: empty = no entries, no error', FluxEngine::parseOtherDevices('') === ['items' => [], 'total_w' => 0.0, 'error' => null]);
foreach (['Switch=-5' => 'negative watts', 'Switch=abc' => 'letters as watts', 'Switch=2001' => 'above 2000 W', 'Switch=7,5' => 'a decimal comma',
          'Switch=' => 'no watts', '=22' => 'no name', 'Sw"itch=22' => 'a double quote', 'Sw$(id)=22' => 'a $ and parentheses command',
          '<b>x</b>=22' => 'markup', 'A=1|B=1|C=1|D=1|E=1|F=1|G=1' => 'seven entries', str_repeat('x', 41) . '=1' => 'a 41-character name',
          "Sw\nitch=22" => 'a newline'] as $in => $why) {
    check("parser refuses $why", FluxEngine::parseOtherDevices($in)['error'] !== null && FluxEngine::parseOtherDevices($in)['items'] === []);
}
check('parser: the error names the entry and the rule', str_contains((string)FluxEngine::parseOtherDevices('Modem=22|Camera=x')['error'], 'entry 2 (Camera)'));
// the form rows: empty rows skipped; a name with the separators cannot smuggle in a second entry
$j = FluxEngine::joinOtherDevices(['Modem, router, switch', '', 'Camera'], ['22', '', '4.5']);
check('form: rows join to the cfg value, empty rows skipped', $j === ['value' => 'Modem, router, switch=22|Camera=4.5', 'error' => null], json_encode($j));
check('form: a name with "=" or "|" is refused (control: it would split into two entries)', FluxEngine::joinOtherDevices(['A=5|B'], ['10'])['error'] !== null
    && count(FluxEngine::parseOtherDevices('A=5|B=10')['items']) === 2);
check('form: watts with "|" are refused', FluxEngine::joinOtherDevices(['A'], ['5|B=9'])['error'] !== null);
check('form: a name without watts is refused, naming it', str_contains((string)FluxEngine::joinOtherDevices(['Modem'], [''])['error'], 'Modem'));
check('form: all rows empty = none', FluxEngine::joinOtherDevices(['', ''], ['', '']) === ['value' => '', 'error' => null]);

// ---- the engine on a load-percentage UPS (example A: 16 % of 900 W = 144 W, 9 W steps)
[$s0, $d0] = $run($a, '');
[$s1, $d1] = $run($a, 'Modem, router, switch=22');
check('control: nothing declared, the server is the whole reading', $d0['server_w'] === $d0['wall_w'] && $part($s0, 'other') === []);
check('declared 22 W: the UPS total stays as read', $d1['wall_w'] === $d0['wall_w'] && $s1['remainder']['wall_w'] === $s0['remainder']['wall_w']);
check('declared 22 W: this server = reading - 22', abs($d1['server_w'] - ($d0['wall_w'] - 22)) < 0.01, (string)$d1['server_w']);
$o = $part($s1, 'other');
check('declared 22 W: its own part, first, marked declared, named as typed', count($o) === 1 && $s1['remainder']['parts'][0]['key'] === 'other' && !empty($o[0]['declared'])
    && $o[0]['label'] === 'Modem, router, switch' && $o[0]['w_min'] === 22.0 && $o[0]['w_max'] === 22.0);
check('declared 22 W: the PSU loss is worked out from the server share (13-20 % of reading - 22)', abs($d1['psu_loss_lo'] - 0.13 * ($d0['wall_w'] - 22)) < 0.01
    && abs($d1['psu_loss_hi'] - 0.20 * ($d0['wall_w'] - 22)) < 0.01 && abs($d0['psu_loss_lo'] - 0.13 * $d0['wall_w']) < 0.01);
// rest = range - declared - readings: the high end drops by 22 less the smaller PSU loss
$psuDrop = $d0['psu_loss_lo'] - $d1['psu_loss_lo'];
$r0 = $part($s0, 'rest')[0]; $r1 = $part($s1, 'rest')[0];
check('declared 22 W: "no reading" high end = old high end - 22 + the smaller PSU loss', abs(($r0['w_max'] - $r1['w_max']) - (22 - $psuDrop)) < 0.01, "$r0[w_max] -> $r1[w_max]");
check('declared 22 W: explained = the server parts only (declared parts are not "explained" by readings)', abs(array_sum(array_column(array_filter($s1['remainder']['parts'], fn($p) => !in_array($p['key'], ['rest', 'other'], true)), 'w_min')) - $s1['remainder']['explained_w'][0]) < 0.01);
check('declared 22 W: one line per part (the waterfall tooltip)', count($s1['remainder']['parts']) === count($s1['remainder']['lines']) + 1);
check('declared 22 W: no overshoot', $s1['remainder']['overshoot'] === null);
check('declared 22 W: the source says the server is the reading less the declared devices', str_contains($s1['remainder']['source'], 'less 22 W of other devices you declared') && !str_contains($s1['remainder']['source'], 'taken as this server'));
check('control: nothing declared, the source still says "taken as this server"', str_contains($s0['remainder']['source'], 'taken as this server'));
$steps = array_values(array_filter($s1['guards'], fn($g) => $g['rule'] === 'ups-load-steps'))[0] ?? null;
$steps0 = array_values(array_filter($s0['guards'], fn($g) => $g['rule'] === 'ups-load-steps'))[0] ?? null;
check('the load-steps note says 22 W are declared devices', $steps !== null && str_contains($steps['explanation']['reason'], '22 W of it are other devices on the UPS that you declared'));
check('control: with nothing declared the note points to the setting', $steps0 !== null && str_contains($steps0['explanation']['reason'], 'declare them under "Other devices on the UPS"'));

// ---- overshoot: never a negative, never a silent 0
[$s2, $d2] = $run($a, 'Big=140');
$r2 = $part($s2, 'rest')[0];
check('140 W declared: no part is negative', min(array_column($s2['remainder']['parts'], 'w_min')) >= 0 && min(array_column($s2['remainder']['parts'], 'w_max')) >= 0);
check('140 W declared: the overshoot is given with its watts', is_array($s2['remainder']['overshoot']) && $s2['remainder']['overshoot']['w'] > 0 && ($r2['over_w'] ?? null) === $s2['remainder']['overshoot']['w']);
$ot = (string)($s2['remainder']['overshoot']['text'] ?? '');
check('140 W declared: the text says by how much and the likely causes (estimate too high, UPS reads low, its steps)', str_starts_with($ot, 'Over by ') && str_contains($ot, 'the estimate is too high')
    && str_contains($ot, 'reads low at this light load') && str_contains($ot, 'in steps of 9 W') && str_contains($ot, 'plug-in power meter'), $ot);
[$s3, $d3] = $run($a, 'Huge=400');
check('400 W declared (more than the UPS reads): said so, the server share is not worked out', $d3['ups_other_exceeds'] === true
    && str_contains((string)$s3['remainder']['overshoot']['text'], 'cannot be worked out') && $d3['server_w'] === 0.0 && $d3['psu_loss_lo'] === 0.0);
check('400 W declared: the answer line says the share cannot be worked out, not "draws about 0 W"', str_contains(FluxLayoutE::answer($a, $s3), 'cannot be worked out') && !str_contains(FluxLayoutE::answer($a, $s3), 'draws about <b>0 W'));
check('control: 22 W declared, the answer line gives the server share and the UPS reading', str_contains(FluxLayoutE::answer($a, $s1), 'This server draws about <b>' . round($d1['server_w']) . ' W</b>: the UPS reads ' . round($d1['wall_w']) . ' W'));
check('control: nothing declared, no overshoot', $s0['remainder']['overshoot'] === null);

// ---- a VA-as-W UPS (example B): the server range is the PF range less the declared watts
[$sb, $db] = $run($b, 'Switch=10');
check('VA reading: server range = 180-198 W less 10 W', $db['server_range'] === [170.0, 188.0], json_encode($db['server_range']));

// ---- where they do not apply: a wall-meter total; no UPS reading
$w = $a; $w['wall'] = ['watts' => 100, 'source' => 'entered'];
[$sw, $dw] = $run($w, 'Switch=10');
[$sw0, $dw0] = $run($w, '');
[$su0, $du0] = $run($a, '');
check('a wall-meter total with nothing saved: the form is still closed, and the note does not ask to declare UPS devices (CodeRabbit 14a)',
    FluxPage::otherClosed($dw0) !== null && str_contains((string)FluxPage::otherClosed($dw0), 'wall-meter') && str_contains($sw0['remainder']['note'], 'wall-meter reading')
    && !str_contains($sw0['remainder']['note'], 'declare them under'));
check('control: a UPS total with nothing saved: the form is open and the note points to the setting', FluxPage::otherClosed($du0) === null && str_contains($su0['remainder']['note'], 'declare them under "Other devices on the UPS"'));
check('a wall-meter total: the entries are not used, and why is said', $dw['ups_other'] === [] && $dw['server_w'] === 100.0 && $dw['ups_other_ignored'] !== null && FluxPage::otherClosed($dw) !== null);
$nu = $a; $nu['ups'] = null;
[$sn, $dn] = $run($nu, 'Switch=10');
check('no UPS reading: no remainder, the form is closed with the reason', $sn['remainder'] === null && str_contains((string)FluxPage::otherClosed($dn), 'no power reading from a UPS'));
check('no check yet: the form is closed with the reason', str_contains((string)FluxPage::otherClosed(null), 'No check result yet'));
check('control: a UPS reading opens the form', FluxPage::otherClosed($d1) === null);
[$sx, $dx] = $run($a, 'Bad"name=5');
check('a hand-edited cfg value that does not parse: nothing is used, the error is kept for the page', $dx['ups_other'] === [] && $dx['ups_other_error'] !== null && $dx['server_w'] === $d0['wall_w']);

// ---- the page as Unraid shows it, with the setting in the cfg file
$T = sys_get_temp_dir() . '/fc-other-' . getmypid(); @mkdir("$T/run", 0700, true);
putenv("FLUX_CFG=$T/flux.cfg"); putenv("FLUX_RUN_DIR=$T/hist"); putenv("FLUX_SNAPSHOT=$T/history.json.gz");
file_put_contents("$T/flux.cfg", "SAMPLER=\"off\"\n");
check('cfg: the save keeps the other keys and reads back as saved', FluxHistory::cfgSet('UPS_OTHER', 'Modem, router & switch=22') && FluxHistory::cfg('UPS_OTHER') === 'Modem, router & switch=22' && FluxHistory::cfg('SAMPLER') === 'off');
file_put_contents("$T/run/facts.json", json_encode($a + ['ups_other' => '']));   // the check ran before the setting was saved
$page = FluxPage::stackHtml($root, "$T/run");
check('page: the saved setting applies at once (the check recorded none)', str_contains($page, 'This server draws about <b>' . round($a['ups']['load_pct'] / 100 * 900 - 22) . ' W</b>'));
check('page: the declared row is drawn hatched, labelled in words, the name escaped', str_contains($page, 'fe-row fe-declared') && str_contains($page, 'Modem, router &amp; switch') && !str_contains($page, 'router & switch')
    && str_contains($page, 'Your estimate, not measured') && str_contains($page, 'other device on the UPS, not this server'));
check('page: the form shows the saved row and one empty row, open', substr_count($page, 'class="fc-other-name"') === 2 && str_contains($page, 'value="Modem, router &amp; switch"') && !preg_match('/class="fc-other-name"[^>]* disabled/', $page));
check('page: the help text gives an example and says these are estimates, a plug-in meter gives the figure', str_contains($page, 'Ex. a modem, a router and a switch') && str_contains($page, 'your estimates, not measurements') && str_contains($page, 'plug-in power meter'));
// no UPS in the last check: the same saved setting, the form closed with the reason, nothing subtracted
file_put_contents("$T/run/facts.json", json_encode(array_replace($a, ['ups' => null])));
$page2 = FluxPage::stackHtml($root, "$T/run");
check('page without a UPS reading: the fields are disabled and the reason is shown', (bool)preg_match('/class="fc-other-name"[^>]* disabled/', $page2) && str_contains($page2, 'id="fc-other-closed"') && str_contains($page2, 'id="fc-other-save" disabled')
    && str_contains($page2, 'Not used now: see the reason above.') && !str_contains($page2, 'Applies at once to the result below.'));
check('page with a UPS reading: the saved entries are said to apply at once', str_contains($page, 'Applies at once to the result below.') && !str_contains($page, 'Not used now'));
check('page without a UPS reading: no declared row', !str_contains($page2, 'fe-declared'));
// a UPS that meters its outlet groups: the measured figures are offered in the form, names escaped; none without them
$ao = $a; $ao['ups']['outlets'] = [['n' => 1, 'desc' => 'PowerShare <Outlet> 1', 'realpower_w' => 18, 'power_va' => null], ['n' => 2, 'desc' => '', 'realpower_w' => null, 'power_va' => 25]];
file_put_contents("$T/run/facts.json", json_encode($ao));
$page4 = FluxPage::stackHtml($root, "$T/run");
check('page: metered outlet groups are offered as measurements, names escaped, VA said as VA', str_contains($page4, 'id="fc-other-outlets"') && str_contains($page4, 'PowerShare &lt;Outlet&gt; 1: 18 W')
    && str_contains(strip_tags($page4), 'Outlet group 2: 25 VA (apparent power') && str_contains(strip_tags($page4), 'A figure in VA is not watts: enter about 90-99 % of it, which is still an estimate') && !str_contains($page4, '<Outlet>'));
check('control: a UPS without metered outlet groups shows no such block', !str_contains($page, 'fc-other-outlets'));
// a cfg value someone wrote by hand with markup: refused by the parser, never printed raw
FluxHistory::cfgSet('UPS_OTHER', '<img src=x onerror=alert(1)>=5');
file_put_contents("$T/run/facts.json", json_encode($a));
$page3 = FluxPage::stackHtml($root, "$T/run");
check('page: a hand-written markup value is not used and not printed raw', !str_contains($page3, '<img src=x') && str_contains($page3, 'The saved entries cannot be read') && !str_contains($page3, 'fe-declared'));
array_map('unlink', array_filter(glob("$T/{,run/,hist/}*", GLOB_BRACE), 'is_file'));
@rmdir("$T/run"); @rmdir("$T/hist"); @rmdir($T);
putenv('FLUX_CFG'); putenv('FLUX_RUN_DIR'); putenv('FLUX_SNAPSHOT');

// ---- the text output: one fact per line
$txt = FluxRender::text($a + ['ups_other' => 'Modem, router, switch=22'], $s1);
check('text: the UPS reading, the declared devices and the server share are three lines', str_contains($txt, "Draw at the UPS: about 144 W") && str_contains($txt, "\nOther devices on the UPS, declared by you: 22 W (your estimate, not a measurement).\nThis server: about 122 W."), substr($txt, 0, 600));
echo "\n$n checks, $fails failed\n";
exit($fails ? 1 : 0);
