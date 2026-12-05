<?php
/* rule-test.php - every rule fires on its positive fixture (tests/rules/positive.json) and is silent on every negative
 * fixture (tests/replay/negative/*.json); every rule has the required fields; every source has url, date, quote, mark. */
declare(strict_types=1);
$root = __DIR__ . '/../../src/usr/local/emhttp/plugins/unraid-flux-capacitor';
require_once "$root/include/Engine.php";
$rules = FluxEngine::loadRules("$root/rules");
$pos = json_decode((string)file_get_contents(__DIR__ . '/positive.json'), true, 512, JSON_THROW_ON_ERROR);
$negs = [];
foreach (glob(__DIR__ . '/../replay/negative/*.json') as $f) {
    $negs[basename($f)] = json_decode((string)file_get_contents($f), true)['facts'];
}
$fails = 0;
$req = ['id', 'catalog', 'layer', 'question', 'condition', 'title', 'evidence', 'effect', 'confidence', 'explanation', 'sources', 'fix_via'];
foreach ($rules as $r) {
    foreach ($req as $k) {
        if (!array_key_exists($k, $r)) { echo "FAIL {$r['id']}: missing field $k\n"; $fails++; }
    }
    if (($r['explanation']['reason'] ?? '') === '' || ($r['explanation']['example'] ?? '') === '') { echo "FAIL {$r['id']}: explanation needs reason and example\n"; $fails++; }
    foreach ($r['sources'] ?? [] as $s) {
        if (!isset($s['url'], $s['date'], $s['quote'], $s['mark']) || !in_array($s['mark'], ['SRC', 'INF'], true)) { echo "FAIL {$r['id']}: source incomplete\n"; $fails++; }
    }
    if (!in_array($r['confidence'] ?? '', ['low', 'medium', 'high'], true)) { echo "FAIL {$r['id']}: confidence\n"; $fails++; }
    if (!isset($pos[$r['id']])) { echo "FAIL {$r['id']}: no positive fixture\n"; $fails++; continue; }
    $one = [$r];
    $hit = array_filter((new FluxEngine($pos[$r['id']], $one))->findings(), fn($f) => $f['rule'] === $r['id']);
    if (!$hit) { echo "FAIL {$r['id']}: silent on its positive fixture\n"; $fails++; }
    foreach ($negs as $n => $facts) {
        // silent = not named by the stack (a device finding the measured package state contradicts is not named)
        $st = (new FluxEngine($facts, $one))->stack();
        $named = array_merge(array_filter($st['blockers'], fn($b) => $b['status'] === 'limiting'),
            array_filter(array_merge($st['disk'], $st['box'], $st['guards'], $st['info']), fn($f) => ($f['named'] ?? true) && $f['confidence'] !== 'low'));
        if (array_filter($named, fn($f) => $f['rule'] === $r['id'])) {
            echo "FAIL {$r['id']}: fires on negative fixture $n\n"; $fails++;
        }
    }
}
// a fixture that names no rule is a stale fixture
foreach (array_keys($pos) as $id) {
    if (!in_array($id, array_column($rules, 'id'), true)) { echo "FAIL fixture $id: no such rule\n"; $fails++; }
}
// control: a rule with an impossible condition must stay silent (the harness can fail)
$ctl = [['id' => 'ctl', 'condition' => ['fact' => 'nope.nothing', 'op' => 'truthy']] + $rules[0]];
if ((new FluxEngine($pos['bios-pkg-limit'], $ctl))->findings()) { echo "FAIL control: an impossible rule fired\n"; $fails++; }
printf("%s: %d rules, %d negative fixtures, %d failure(s)\n", $fails ? 'FAILED' : 'OK', count($rules), count($negs), $fails);
exit($fails ? 1 : 0);
