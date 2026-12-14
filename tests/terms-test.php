<?php
/* terms-test.php - every technical term the page shows has its explanation where it is shown (pre-posting check 25).
 * 1. Enumeration: every capitalised abbreviation in the texts the rules and the engine can display is either a glossary
 *    term or on the short list of plain words below; every risk level in rules/*.json has its own glossary label.
 * 2. Rendered-page scan, on every fixture (example servers, the collector runs, all replay cases) plus the empty,
 *    running and failed states: in each card (and once in the rest of the page) a term in the text has a button that
 *    opens its popover, the popover exists, says what kind of word it is, and links to its glossary entry.
 * 3. Control: the same scan on the page with the buttons turned back into plain words must fail.
 * Usage: php tests/terms-test.php [--negative]   (--negative alone: only the control, which must report failures) */
declare(strict_types=1);
$root = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Page.php";
$fails = 0; $n = 0;
function check(string $what, bool $ok): void { global $fails, $n; $n++; if (!$ok) { echo "FAIL $what\n"; $fails++; } }

// ---------------------------------------------------------------- 1. enumeration
// plain words and names that need no explanation (units, brands, file formats, common computer words, our ids)
const PLAIN = ['CPU', 'CPUs', 'RAM', 'USB', 'VM', 'VMs', 'SSD', 'SSDs', 'HDD', 'HDDs', 'GPU', 'OS', 'EUR', 'JSON', 'PHP',
    'HTML', 'LAN', 'WAN', 'NFS', 'SMB', 'AMD', 'NVIDIA', 'LSI', 'WD', 'WDC', 'TOSHIBA', 'APC', 'RAID', 'UUID', 'KVM', 'QEMU',
    'VPN', 'EU', 'TB', 'GB', 'MB', 'RX', 'TX', 'HW', 'ASM', 'JMB', 'ION', 'POST', 'II', 'IT', 'ID', 'OK', 'URL', 'MHz', 'GHz',
    'GbE', 'SO', 'PC', 'PM', 'HA', 'STA', 'NAN', 'APU', 'NAS', 'IEEE', 'DMTF', 'CE', 'SATA', 'I/O', 'DRAM', 'PHY', 'OEM', 'RPM',
    'MSI', 'ASUS', 'ASRock', 'BX', 'PSU1', 'NUT', 'SAN', 'AHCI', 'ATA', 'SCSI', 'NVMe', 'MTU', 'VA', 'SDM', 'NGFF',
    // names and brands written in capitals, emphasis, the bare marks (shown as [SRC]/[INF], a glossary term), CLI-only
    // headings and words in code comments that the page never shows
    'TrueNAS', 'JMicron', 'ASMedia', 'TV', 'UI', 'KiB', 'DB', 'TBS', 'EMU', 'ALL', 'INF', 'SRC', 'SUMMARY', 'PLATFORMS',
    'DRIVES', 'ONE', 'EFFORT', 'RISK', 'NOT', 'EXPLAINED', 'FIX', 'KEY', 'CHF', 'RATED', 'SCENARIOS',
    // product names in the page's one-line scope note (2026.12.14a)
    'InfluxDB'];
$glossRe = '~' . implode('|', array_map(fn($t) => '(?:' . $t[1] . ')', FluxGlossary::TERMS)) . '~u';
$texts = [];
foreach (glob("$root/rules/*.json") as $f) {
    $rules = json_decode((string)file_get_contents($f), true);
    if (!array_is_list($rules)) continue;   // psu-curves.json is data, not displayed rules
    foreach ($rules as $r) {
        foreach (['title', 'question'] as $k) $texts[] = (string)($r[$k] ?? '');
        foreach ($r['evidence'] ?? [] as $e) $texts[] = (string)$e;
        $texts[] = (string)($r['effect']['text'] ?? '');
        $texts[] = (string)($r['explanation']['reason'] ?? '');
        $texts[] = (string)($r['explanation']['example'] ?? '');
        $texts[] = (string)($r['discriminating_test'] ?? '');
        foreach ($r['fix_via'] ?? [] as $x) { $texts[] = (string)($x['tool'] ?? ''); $texts[] = (string)($x['how'] ?? ''); }
        $risk = (string)($r['risk'] ?? 'none');
        if ($risk !== 'none') check("risk level \"$risk\" ({$r['id']}) has a glossary label", isset(FluxGlossary::TERMS["risk-$risk"]));
    }
}
foreach (['Engine.php', 'Econ.php', 'Render.php', 'Page.php', 'LayoutE.php', 'HistoryView.php', 'History.php', 'Wear.php', 'DiskTalkers.php'] as $f) {
    // single-quoted strings by the PHP tokenizer: a regex over the source paired an apostrophe in a comment with the next
    // quote, so code and comments were checked as text and real strings were skipped (2026.12.11c)
    foreach (token_get_all((string)file_get_contents("$root/include/$f")) as $tk) {
        if (!is_array($tk) || $tk[0] !== T_CONSTANT_ENCAPSED_STRING || $tk[1][0] !== "'") continue;
        $s = strtr(substr($tk[1], 1, -1), ["\\'" => "'", '\\\\' => '\\']);
        if (str_contains($s, ' ')) $texts[] = $s;   // sentences, not array keys
    }
}
$unknown = [];
foreach ($texts as $t) {
    $t = preg_replace('/\{[^}]*\}/', ' ', $t);   // rule placeholders
    preg_match_all('~(?<![\w.-])[A-Z][A-Za-z]*[A-Z][A-Za-z]*(?![\w])~', $t, $m);   // two or more capitals: abbreviations
    foreach ($m[0] as $w) {
        if (in_array($w, PLAIN, true) || preg_match('/\d/', $w) || preg_match($glossRe, $w) || preg_match('/^[A-Z][a-z]+[A-Z][a-z]+/', $w) && !preg_match('/^(Lnk)/', $w)) continue;
        $unknown[$w] = true;
    }
}
check('every abbreviation the rules and engine can show is a glossary term or a plain word' . ($unknown ? ': missing ' . implode(', ', array_keys($unknown)) : ''), !$unknown);
foreach (FluxGlossary::TERMS as $id => $t) {
    check("glossary $id has kind, plain words, example and why", count($t) === 7 && min(array_map('strlen', array_slice($t, 2, 4))) > 10);
    check("glossary $id example starts with Ex.", str_starts_with($t[4], 'Ex.'));
}
foreach (['recoverable', 'data_path'] as $risk) {
    check("risk $risk shows its calm label", FluxGlossary::riskLabel($risk) === FluxGlossary::TERMS["risk-$risk"][0]);
}
check('risk none shows nothing', FluxGlossary::riskLabel('none') === null);

// ---------------------------------------------------------------- 2. rendered pages
$negative = in_array('--negative', $argv, true);
/** [id, word] of every term in a text, left to right, earliest and then longest match first */
function terms_in(string $text): array
{
    $out = []; $at = 0;
    while (true) {
        $best = null;
        foreach (FluxGlossary::TERMS as $id => $term) {
            if (preg_match('~' . $term[1] . '~u', $text, $m, PREG_OFFSET_CAPTURE, $at)
                && ($best === null || $m[0][1] < $best[2] || ($m[0][1] === $best[2] && strlen($m[0][0]) > strlen($best[1])))) {
                $best = [$id, $m[0][0], $m[0][1]];
            }
        }
        if ($best === null || $best[1] === '') return $out;
        $out[] = [$best[0], $best[1]];
        $at = $best[2] + strlen($best[1]);
    }
}
/** the scan: returns the list of terms without a button in their scope */
function scan(string $html, bool $strip): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="scan-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $xp = new DOMXPath($doc);
    $root = $doc->getElementById('scan-root');
    if ($strip) {   // the control: buttons become plain words again
        foreach (iterator_to_array($xp->query('//button[contains(@class,"fc-term")]')) as $b) $b->parentNode->replaceChild($doc->createTextNode($b->textContent), $b);
    }
    $bad = [];
    // every button opens an existing popover that says what kind of word it is and links to the glossary
    foreach ($xp->query('//button[contains(@class,"fc-term")]') as $b) {
        $id = $b->getAttribute('data-term');
        $tip = $doc->getElementById($b->getAttribute('popovertarget'));
        if (!$tip || !$tip->hasAttribute('popover') || !$xp->query('.//p[@class="fc-tip-kind"]', $tip)->length || !$xp->query('.//a[@href="#fc-g-' . $id . '"]', $tip)->length || !$doc->getElementById("fc-g-$id")) {
            $bad[] = "button $id: popover, kind or glossary link missing";
        }
    }
    $skipTag = ['a', 'button', 'summary', 'label', 'select', 'option', 'textarea', 'script', 'style', 'code', 'pre', 'progress', 'datalist'];
    $skipClass = ['fc-gloss', 'fc-tip', 'fc-cat', 'fc-noterms'];
    $scopeClass = ['fc-card', 'fc-econ', 'fc-head', 'fc-scope'];
    foreach ($xp->query('.//text()', $root) as $t) {
        $scope = $root; $skip = false;
        for ($p = $t->parentNode; $p instanceof DOMElement && $p !== $root; $p = $p->parentNode) {
            $cl = preg_split('/\s+/', trim($p->getAttribute('class')));
            if (in_array(strtolower($p->nodeName), $skipTag, true) || array_intersect($cl, $skipClass) || $p->hasAttribute('popover')) { $skip = true; break; }
            if ($scope === $root && array_intersect($cl, $scopeClass)) $scope = $p;
        }
        if ($skip) continue;
        // the words as a reader meets them: left to right, the longer term first where two start at the same place
        // ("package C-state" is one term, not "C-state" inside it)
        foreach (terms_in($t->nodeValue) as [$id, $word]) {
            $has = $xp->query('.//button[@data-term="' . $id . '"]', $scope)->length > 0;
            if (!$has) $bad[] = "\"$word\" ($id) without its button in " . ($scope === $root ? 'the page' : 'a ' . $scope->getAttribute('class'));
        }
    }
    return array_values(array_unique($bad));
}
$pages = [];
$dir = sys_get_temp_dir() . '/fc-terms-' . getmypid();
@mkdir($dir, 0700);
$render = function (string $name, ?array $facts, array $files = []) use ($root, $dir, &$pages) {
    array_map('unlink', glob("$dir/*"));
    if ($facts !== null) file_put_contents("$dir/facts.json", json_encode($facts));
    foreach ($files as $f => $c) file_put_contents("$dir/$f", $c);
    $pages[$name] = FluxPage::stackHtml($root, $dir);
};
$fx = [];
foreach (glob(__DIR__ . '/hosts/*.facts.json') as $f) $fx[basename($f)] = json_decode((string)file_get_contents($f), true);
foreach (glob(__DIR__ . '/hosts/run/*.facts.json') as $f) {
    $o = json_decode((string)@file_get_contents(str_replace('.facts.json', '.overlay.json', $f)), true) ?: [];
    unset($o['_note']);
    $fx['run/' . basename($f)] = array_replace_recursive(json_decode((string)file_get_contents($f), true), $o);
}
foreach (glob(__DIR__ . '/replay/cases/*.json') as $f) $fx['replay/' . basename($f)] = json_decode((string)file_get_contents($f), true);
foreach ($fx as $name => $facts) if (is_array($facts)) $render($name, $facts);
$render('empty (auto-start)', null);
$render('running', null, ['running' => time() . " 30 page"]);
$render('failed', null, ['facts.json.tmp' => '', 'collect.err' => 'flux-collect: test error']);
array_map('unlink', glob("$dir/*")); rmdir($dir);

$terms = 0; $ctlFailed = 0;
foreach ($pages as $name => $html) {
    if (!$negative) {
        $bad = scan($html, false);
        check("$name: every term has its explanation" . ($bad ? ': ' . implode('; ', array_slice($bad, 0, 5)) : ''), !$bad);
        $terms += substr_count($html, 'class="fc-term"');
    }
    $ctl = scan($html, true);
    if ($ctl) $ctlFailed++;
}
$withTerms = count(array_filter($pages, fn($h) => str_contains($h, 'class="fc-term"')));
check("control: with the buttons stripped the scan fails on every page that had buttons ($ctlFailed of $withTerms)", $ctlFailed === $withTerms && $withTerms > 0);
if ($negative) {
    printf("control: %d of %d pages fail without the buttons\n", $ctlFailed, $withTerms);
    exit($ctlFailed === $withTerms ? 1 : 0);   // the control run itself must end in failure
}
printf("%s: terms, %d checks over %d rendered pages (%d term buttons), %d failure(s)\n", $fails ? 'FAILED' : 'OK', $n, count($pages), $terms, $fails);
exit($fails ? 1 : 0);
