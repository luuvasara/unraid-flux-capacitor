<?php
/* coverage.php - catalog coverage: share of the catalog's causes (tests/replay/catalog-causes.tsv, copied from
 * research/power-lens/toolchain/score/causes-table.md: id, thread count, question) that have a detector which NAMES the
 * cause on a positive fixture (its rule's tests/rules/positive.json entry, or a replay case) and which no negative fixture
 * names. Weighted by thread count and unweighted. */
declare(strict_types=1);
$root = __DIR__ . '/../../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Engine.php";
$rules = FluxEngine::loadRules("$root/rules");
$pos = json_decode((string)file_get_contents(__DIR__ . '/../rules/positive.json'), true);
$causes = [];
foreach (array_slice(file(__DIR__ . '/catalog-causes.tsv', FILE_IGNORE_NEW_LINES), 1) as $l) {
    [$id, $thr, $q] = explode("\t", $l) + [2 => ''];
    $causes[$id] = ['threads' => (int)$thr, 'q' => $q];
}
$named = fn(array $facts, array $rs) => (new FluxEngine($facts, $rs))->stack()['named']['primary'];
$fires = [];   // cause => [how]
foreach ($rules as $r) {
    if (!isset($pos[$r['id']])) {
        continue;
    }
    foreach ($named($pos[$r['id']], [$r]) as $c) {
        $fires[$c][] = 'rule ' . $r['id'];
    }
}
foreach (glob(__DIR__ . '/cases/*.json') as $f) {
    $c = json_decode((string)file_get_contents($f), true);
    if (!($c['case']['replayable'] ?? false) || $c['case']['expected'] === 'not_determinable') {
        continue;
    }
    foreach (array_intersect((array)$c['case']['expected'], $named($c['facts'] + ['schema_version' => 1], $rules)) as $id) {
        $fires[$id][] = 'case ' . $c['case']['id'];
    }
}
$negNamed = [];
foreach (glob(__DIR__ . '/negative/*.json') as $f) {
    foreach ($named(json_decode((string)file_get_contents($f), true)['facts'], $rules) as $c) {
        $negNamed[$c] = basename($f);
    }
}
$tot = 0; $cov = 0; $wt = 0; $wc = 0; $miss = [];
foreach ($causes as $id => $c) {
    $ok = isset($fires[$id]) && !isset($negNamed[$id]);
    $tot++; $wt += $c['threads'];
    if ($ok) { $cov++; $wc += $c['threads']; } else { $miss[] = sprintf('%-5s thr=%d %s%s', $id, $c['threads'], $c['q'], isset($negNamed[$id]) ? ' (named on negative ' . $negNamed[$id] . ')' : ''); }
}
printf("catalog coverage: %d/%d causes (%.1f %%), thread-weighted %d/%d (%.1f %%)\n", $cov, $tot, 100 * $cov / $tot, $wc, $wt, 100 * $wc / $wt);
echo "not covered:\n  " . implode("\n  ", $miss) . "\n";
