<?php
/* text-lint-test.php - rules for the words on the page, each with a control that shows the check can fail:
 *  1. every Unraid page path a rule or the page names ("Settings > ...", "Tools > ...", "Main > ...") has a link target
 *     (FluxGlossary::PATHS), and on the rendered pages each such path is a link;
 *  2. no comparison sentence mixes units (W, %, kWh, EUR) unless each side gives both forms ("9-15 W (6-10 %)");
 *  3. every command fix ("apply") has the command, a check with its expected output, an undo and what it gains, and once
 *     filled with a fixture's values no command holds a placeholder (<...>, {...}) or "unknown";
 *  4. every finding whose title shows a number without an obvious scale (a rate, watts, a percentage) has a verdict
 *     ("High/Typical/Low ..." or "No comparison yet: ...");
 *  5. the words "honest"/"honestly" appear nowhere in the plugin. */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok, string $got = ''): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $got === '' ? '' : " (got: $got)") . "\n"; if (!$ok) $fails++; }

$rules = [];
foreach (glob("$root/rules/*.json") as $f) { $r = json_decode((string)file_get_contents($f), true); if (array_is_list($r)) $rules = array_merge($rules, $r); }
$texts = function (array $r): array {
    $t = [$r['title'] ?? '', $r['question'] ?? '', $r['effect']['text'] ?? '', $r['explanation']['reason'] ?? '', $r['explanation']['example'] ?? '', $r['discriminating_test'] ?? '', $r['verdict'] ?? ''];
    foreach ($r['evidence'] ?? [] as $e) $t[] = $e;
    foreach ($r['fix_via'] ?? [] as $x) { $t[] = $x['tool'] ?? ''; $t[] = $x['how'] ?? ''; }
    return array_map('strval', $t);
};
// 1. UI paths
function uncovered(string $s): array
{
    $bad = [];
    if (preg_match_all('/\b(Settings|Tools|Main) > [A-Z][\w ]*/', $s, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [$w, $at]) {
            $hit = false;
            foreach (array_keys(FluxGlossary::PATHS) as $p) if (substr($s, $at, strlen($p)) === $p) $hit = true;
            if (!$hit) $bad[] = $w;
        }
    }
    return $bad;
}
$miss = [];
foreach ($rules as $r) foreach ($texts($r) as $s) $miss = array_merge($miss, uncovered($s));
foreach (['Page.php', 'Engine.php', 'Glossary.php'] as $f) {
    $src = (string)file_get_contents("$root/include/$f");
    $src = preg_replace('/public const PATHS = \[.*?\];/s', '', $src);
    $miss = array_merge($miss, uncovered($src));
}
check('every named Unraid page has a link target' . ($miss ? ': ' . implode('; ', array_unique($miss)) : ''), !$miss);
// the flash drive's page moved in Unraid 7.3 (Glossary::url); a test host has no /etc/unraid-version: the 7.3+ form
check('flash page address: ' . FluxGlossary::url('Main > Flash'), FluxGlossary::url('Main > Flash') === (is_readable('/etc/unraid-version') ? FluxGlossary::url('Main > Flash') : '/Main/Boot?name=flash'));
check('control: an unknown path is caught', uncovered('open Settings > Imaginary Page') === ['Settings > Imaginary Page']);
// rendered: no path left as plain text
$pages = [];
foreach (glob(__DIR__ . '/hosts/*.facts.json') as $f) $pages[] = json_decode((string)file_get_contents($f), true);
foreach (glob(__DIR__ . '/hosts/run/*.facts.json') as $f) {
    $o = json_decode((string)@file_get_contents(str_replace('.facts.json', '.overlay.json', $f)), true) ?: []; unset($o['_note']);
    $pages[] = array_replace_recursive(json_decode((string)file_get_contents($f), true), $o);
}
foreach (glob(__DIR__ . '/replay/cases/*.json') as $f) $pages[] = json_decode((string)file_get_contents($f), true);
$dir = sys_get_temp_dir() . '/fc-lint-' . getmypid(); @mkdir($dir, 0700);
$plain = 0; $linked = 0; $html1 = '';
foreach ($pages as $i => $facts) {
    if (!is_array($facts)) continue;
    file_put_contents("$dir/facts.json", json_encode($facts));
    $html = FluxPage::stackHtml($root, $dir);
    if ($i === 0) $html1 = $html;
    $doc = new DOMDocument(); libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD); libxml_clear_errors();
    foreach ((new DOMXPath($doc))->query('//text()[not(ancestor::a) and not(ancestor::script) and not(ancestor::*[@popover]) and not(ancestor::details[contains(@class,"fc-src")])]') as $t) {
        foreach (array_keys(FluxGlossary::PATHS) as $p) if (str_contains($t->nodeValue, $p)) { $plain++; echo "  plain: $p\n"; }
    }
    $linked += substr_count($html, 'class="fc-ui"');
}
array_map('unlink', glob("$dir/*")); rmdir($dir);
check("rendered pages: every named Unraid page is a link ($linked links)", $plain === 0 && $linked > 0, "$plain plain");
check('links are relative and open in the same tab', !preg_match('/<a href="https?:[^"]*" class="fc-ui"/', $html1) && !preg_match('/class="fc-ui"[^>]*target=/', $html1));

// 2. mixed units in a comparison
function mixed(string $sent): bool
{
    $u = ['W' => '/\d\s?W\b/', '%' => '/\d\s?%|\bpercent\b/', 'kWh' => '/kWh/', 'EUR' => '/\bEUR\b/'];
    $has = array_keys(array_filter($u, fn($p) => preg_match($p, $sent)));
    if (count($has) < 2 || !preg_match('/\b(more|less|than|vs|instead|compared|against|while)\b|->/', $sent)) return false;
    // allowed: each W figure followed by its share in brackets ("9-15 W (6-10 %)"), or kWh with EUR ("72 kWh, 21 EUR")
    $s = preg_replace(['/[\d.,-]+\s?W\s?\([\d.,-]+\s?%\)/', '/[\d.,-]+\s?kWh\/?\w*,\s?[\d.,-]+\s?EUR(\/\w+)?/'], ' ', $sent);
    return count(array_filter($u, fn($p) => preg_match($p, $s))) >= 2;
}
$mix = [];
foreach ($rules as $r) foreach ($texts($r) as $s) foreach (preg_split('/(?<=[.;])\s+/', $s) as $sent) if (mixed($sent)) $mix[] = "{$r['id']}: $sent";
check('no comparison mixes units' . ($mix ? ': ' . implode(' | ', $mix) : ''), !$mix);
check('control: the old UPS sentence is caught', mixed('a line-interactive desktop UPS draws about 3-14 W itself; a double-conversion unit loses several percent of the load more'));
check('control: both forms given passes', !mixed('line-interactive: 3-14 W; double-conversion at your 150 W load: about 9-15 W (6-10 %) more'));

// 3. command fixes
$applies = 0;
foreach ($rules as $r) foreach ($r['fix_via'] ?? [] as $x) {
    if (!isset($x['apply'])) {
        check("{$r['id']}: no bare command placeholder in a fix", !preg_match('/<[a-z]+>/', ($x['how'] ?? '') . ($x['tool'] ?? '')), $x['how'] ?? '');
        continue;
    }
    $applies++;
    foreach (['cmd', 'verify', 'expect', 'undo', 'gain'] as $k) check("{$r['id']}: apply has $k", trim((string)($x['apply'][$k] ?? '')) !== '');
}
check("command fixes found ($applies)", $applies >= 4);
$filled = 0;
foreach ($pages as $facts) {
    if (!is_array($facts)) continue;
    foreach ((new FluxEngine($facts, FluxEngine::loadRules("$root/rules")))->findings() as $f) foreach ($f['fix_via'] as $x) {
        if (!isset($x['apply'])) continue;
        $filled++;
        foreach (['cmd', 'verify', 'undo'] as $k) {
            $c = (string)$x['apply'][$k];
            check("{$f['rule']}: $k filled ($c)", !preg_match('/<[^>]*>|\{[^}]*\}|\bunknown\b/', $c));
        }
    }
}
check("filled command fixes on the fixtures ($filled)", $filled > 0);

// 4. verdicts on numbers without an obvious scale
foreach ($rules as $r) {
    if (preg_match('/\{[^}]*(per_s|_w|watts|load_pct|core_deep_pct|psu_loss_w)\}/', ($r['title'] ?? '') . ' ' . implode(' ', $r['evidence'] ?? []))) {
        check("{$r['id']}: a number without a scale carries a verdict", trim((string)($r['verdict'] ?? '')) !== '');
    }
}
// 5. the word
$hits = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->isFile() && preg_match('/\bhonest(ly)?\b/i', (string)file_get_contents((string)$f))) $hits[] = (string)$f;
}
check('no "honest" in the plugin' . ($hits ? ': ' . implode(', ', $hits) : ''), !$hits);
printf("%s: text lint, %d checks, %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, $fails);
exit($fails ? 1 : 0);
