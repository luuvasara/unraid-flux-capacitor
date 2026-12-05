<?php
/* page-test.php - the page's handling of untrusted or odd input: source links only for http(s) addresses, every text
 * escaped, the PSU form's input check (what action.php refuses before it writes the settings file), and a stale
 * "running" marker that must not lock the page. Controls: an https link is kept, a valid PSU input passes. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fails++; }

$finding = fn(array $src, string $title = 'A title') => [
    'confidence' => 'medium', 'catalog' => ['X1'], 'title' => $title, 'question' => 'Q?', 'evidence' => ['e1'],
    'effect' => ['text' => 't', 'cap' => null], 'explanation' => ['reason' => 'r', 'example' => ''], 'fix_via' => [],
    'sources' => $src, 'risk' => 'none',
];
$s = fn(string $url) => ['mark' => 'SRC', 'url' => $url, 'date' => '2026-01-01', 'quote' => 'q'];

$h = FluxPage::card($finding([$s('https://forums.unraid.net/topic/1/')]), 'T', 'c');
check('control: an https source becomes a link', str_contains($h, '<a href="https://forums.unraid.net/topic/1/"'));
foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,<b>x</b>', '//evil.example/x', ' https://a.example/'] as $bad) {
    $h = FluxPage::card($finding([$s($bad)]), 'T', 'c');
    check("no link for a source address \"$bad\"", !str_contains($h, '<a ') && !str_contains($h, 'href='));
}
$h = FluxPage::card($finding([$s('https://a.example/"onmouseover="x')]), 'T', 'c');
check('a quote in an https address cannot leave the attribute', !str_contains($h, '"onmouseover="'));
$h = FluxPage::card($finding([$s('https://a.example/')], '<img src=x onerror=alert(1)>'), 'T', 'c');
check('a title with markup is escaped', str_contains($h, '&lt;img src=x onerror=alert(1)&gt;') && !str_contains($h, '<img'));

// the PSU form: valid inputs pass (control), anything that could end the quoted cfg value or reach a shell is refused
check('control: a model from the list passes', FluxPage::psuInputError('Fractal Design Ion+ 2 Platinum 860W (FD-P-IA2P-860-EU)', '') === null);
check('control: a table passes', FluxPage::psuInputError('', '20:0.62, 40:0.80, 80:0.88') === null);
check('control: both empty pass (the refinement is optional)', FluxPage::psuInputError('', '') === null);
foreach (['a"b', 'a$(id)', 'a`id`', "a\nPSU_CURVE=x", "abc\n", 'a\\b', 'a;b', str_repeat('a', 81)] as $bad) {
    check('model refused: ' . json_encode($bad), FluxPage::psuInputError($bad, '') !== null);
}
foreach (['20:0.6"', "20:0.6\n", '20:x', str_repeat('1', 201)] as $bad) {
    check('table refused: ' . json_encode($bad), FluxPage::psuInputError('', $bad) !== null);
}

// the running marker: fresh = running, older than 700 s = left over from a killed check, missing = not running
$dir = sys_get_temp_dir() . '/fc-page-test-' . getmypid();
@mkdir($dir, 0700);
check('no marker: not running', FluxPage::running($dir) === false);
touch("$dir/running");
check('fresh marker: running', FluxPage::running($dir) === true);
touch("$dir/running", time() - 701);
check('marker older than 700 s: not running (the button is not locked forever)', FluxPage::running($dir) === false);
$html = FluxPage::stackHtml($root, $dir);
check('stale marker: the Run button is enabled', str_contains($html, 'id="fc-run">') && !str_contains($html, 'id="fc-run" disabled'));
unlink("$dir/running");
// a check that gave no result (the empty facts.json.tmp stays) is reported, with its error output escaped
$html = FluxPage::stackHtml($root, $dir);
check('control: no leftover output, no failure line', !str_contains($html, 'ended without a result'));
file_put_contents("$dir/facts.json.tmp", '');
file_put_contents("$dir/collect.err", "flux-collect: <b>boom</b>\n");
$html = FluxPage::stackHtml($root, $dir);
check('a failed check is reported with its error, escaped', str_contains($html, 'ended without a result') && str_contains($html, '&lt;b&gt;boom&lt;/b&gt;') && !str_contains($html, '<b>boom'));
touch("$dir/running");
check('no failure line while a check runs', !str_contains(FluxPage::stackHtml($root, $dir), 'ended without a result'));
array_map('unlink', glob("$dir/*"));
// the first result arrives by itself: no result + nothing running = the page starts a 30 s check (data-auto); a failed
// check does not start another one by itself (no loop); a running check shows its progress with the time it has run
$html = FluxPage::stackHtml($root, $dir);
check('no result, nothing running: auto-start block', str_contains($html, 'id="fc-progress"') && str_contains($html, 'data-auto="1"') && str_contains($html, 'data-window="30"'));
check('auto-start says what it samples and that nothing changes', str_contains($html, 'Sampling this server for 30 s') && str_contains($html, 'Nothing is changed'));
check('auto-start: the Run button stays (re-runs)', str_contains($html, 'id="fc-run"'));
file_put_contents("$dir/facts.json.tmp", '');
check('control: after a failed check no auto-start', !str_contains(FluxPage::stackHtml($root, $dir), 'data-auto="1"'));
unlink("$dir/facts.json.tmp");
file_put_contents("$dir/running", (time() - 12) . " 60 page\n");
$html = FluxPage::stackHtml($root, $dir);
check('running: progress with its own window and elapsed time', str_contains($html, 'data-window="60"') && preg_match('/data-elapsed="1[2-4]"/', $html) && !str_contains($html, 'data-auto'));
unlink("$dir/running");
// the "taken" line: when, how, sample length
$facts = json_decode((string)file_get_contents(__DIR__ . '/hosts/example-a.facts.json'), true);
$facts['collected_at'] = date('c', time() - 240);
file_put_contents("$dir/facts.json", json_encode($facts));
$m = filemtime("$dir/facts.json");
file_put_contents("$dir/last-run", "epoch=$m\nreason=started\nwindow=30\ndelay_h=3\npostponed_s=5400\nwaited=a parity check\n");
$t = FluxPage::takenLine($dir, $facts);
check('taken: how long ago', str_contains($t, 'Checked 4 min ago'));
check('taken: automatic after the array started, with the delay', str_contains($t, 'automatic check 3 h after the array started'));
check('taken: what it waited for', str_contains($t, 'postponed 1 h 30 min while a parity check ran'));
check('taken: sample length', str_contains($t, '60 s sample') || str_contains($t, ' s sample'));
file_put_contents("$dir/last-run", "epoch=" . ($m - 3600) . "\nreason=page\n");
check('control: a last-run record of another result is not used', !str_contains(FluxPage::takenLine($dir, $facts), 'page opened'));
file_put_contents("$dir/last-run", "epoch=$m\nreason=page\nwindow=30\n");
check('taken: started by the page', str_contains(FluxPage::takenLine($dir, $facts), 'started automatically when this page opened'));
file_put_contents("$dir/scheduled", "123 " . (time() + 7200) . "\n");
unlink("$dir/facts.json");
check('a planned automatic check is announced', str_contains(FluxPage::stackHtml($root, $dir), 'An automatic check is planned in 1 h 59 min') || str_contains(FluxPage::stackHtml($root, $dir), 'An automatic check is planned in 2 h'));
array_map('unlink', glob("$dir/*"));
rmdir($dir);

printf("%s: page, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
