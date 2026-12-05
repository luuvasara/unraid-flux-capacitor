<?php
/* score.php [--json] - the replay score: share of replayable forum cases where the engine names the thread's confirmed
 * cause (or, for "not_determinable", names no confident cause), weighted (case weight) and unweighted. Lists misses.
 * Also runs the negative fixtures (tests/replay/negative/): no cause may be named there.
 * "Named" = a limiting package blocker, or a disk / device-draw / outside finding of medium or high confidence
 * (FluxEngine::stack()['named']['primary']). A cause found only as a hidden blocker is a miss, reported separately. */
declare(strict_types=1);
$root = __DIR__ . '/../../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Engine.php";
$rules = FluxEngine::loadRules("$root/rules");
$json = in_array('--json', $argv, true);
$rows = [];
$tot = ['n' => 0, 'w' => 0.0, 'hit' => 0, 'whit' => 0.0];
$byKind = ['cause' => [0, 0], 'not_determinable' => [0, 0]];
foreach (glob(__DIR__ . '/cases/*.json') as $f) {
    $c = json_decode((string)file_get_contents($f), true);
    if (!is_array($c) || !($c['case']['replayable'] ?? false)) {
        continue;
    }
    $exp = $c['case']['expected'];
    $w = (float)($c['case']['weight'] ?? 1);
    $facts = $c['facts'] + ['schema_version' => 1];
    $st = (new FluxEngine($facts, $rules))->stack();
    $named = $st['named']['primary'];
    if ($exp === 'not_determinable') {
        $ok = $named === [];
        $kind = 'not_determinable';
    } else {
        $ok = (bool)array_intersect((array)$exp, $named);
        $kind = 'cause';
    }
    $byKind[$kind][0]++;
    $byKind[$kind][1] += $ok ? 1 : 0;
    $tot['n']++;
    $tot['w'] += $w;
    $tot['hit'] += $ok ? 1 : 0;
    $tot['whit'] += $ok ? $w : 0;
    $rows[] = ['id' => $c['case']['id'], 'ok' => $ok, 'weight' => $w, 'expected' => $exp, 'named' => $named, 'hidden' => $st['named']['hidden'],
               'note' => $c['case']['expected_note'] ?? ''];
}
$neg = [];
foreach (glob(__DIR__ . '/negative/*.json') as $f) {
    $c = json_decode((string)file_get_contents($f), true);
    $st = (new FluxEngine($c['facts'], $rules))->stack();
    $neg[] = ['id' => basename($f, '.json'), 'ok' => $st['named']['primary'] === [] && !array_filter($st['blockers'], fn($b) => $b['status'] === 'limiting'),
              'named' => $st['named']['primary']];
}
$res = ['replayable' => $tot['n'], 'unweighted' => $tot['n'] ? $tot['hit'] / $tot['n'] : 0, 'weighted' => $tot['w'] ? $tot['whit'] / $tot['w'] : 0,
        'cause_cases' => $byKind['cause'], 'not_determinable_cases' => $byKind['not_determinable'], 'negatives' => $neg, 'rows' => $rows];
if ($json) {
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}
printf("replay: %d replayable cases; unweighted %.1f %% (%d/%d), weighted %.1f %% (%.1f/%.1f)\n", $tot['n'], 100 * $res['unweighted'], $tot['hit'], $tot['n'],
    100 * $res['weighted'], $tot['whit'], $tot['w']);
foreach (['forum cases (diagnostics/cases.jsonl)' => fn($r) => !str_starts_with($r['id'], 'T-'), 'powertop-thread pairs (T-, in-sample: rules were written from the same thread)' => fn($r) => str_starts_with($r['id'], 'T-')] as $lab => $sel) {
    $g = array_values(array_filter($rows, $sel));
    $gw = array_sum(array_column($g, 'weight'));
    $gh = array_sum(array_map(fn($r) => $r['ok'] ? $r['weight'] : 0, $g));
    $gn = count(array_filter($g, fn($r) => $r['ok']));
    if ($g) {
        printf("  %s: unweighted %.1f %% (%d/%d), weighted %.1f %%\n", $lab, 100 * $gn / count($g), $gn, count($g), 100 * ($gw ? $gh / $gw : 0));
    }
}
printf("  cases with a confirmed cause: %d/%d named; not determinable: %d/%d correctly left open\n", $byKind['cause'][1], $byKind['cause'][0],
    $byKind['not_determinable'][1], $byKind['not_determinable'][0]);
printf("negative fixtures: %d/%d silent\n", count(array_filter($neg, fn($n) => $n['ok'])), count($neg));
foreach ($neg as $n) {
    if (!$n['ok']) {
        echo "  NEGATIVE FAILED {$n['id']}: named " . implode(',', $n['named']) . "\n";
    }
}
echo "misses:\n";
foreach ($rows as $r) {
    if (!$r['ok']) {
        printf("  %-6s w=%.1f expected %-22s named [%s]%s  -- %s\n", $r['id'], $r['weight'], is_array($r['expected']) ? implode(',', $r['expected']) : $r['expected'],
            implode(',', $r['named']), $r['hidden'] ? ' hidden [' . implode(',', $r['hidden']) . ']' : '', mb_substr($r['note'], 0, 90));
    }
}
