<?php
/* action.php - POST action=run [window=10..120] [reason=page]: start one read-only check in the background (scripts/flux-run); POST action=status:
 * whether a check runs; POST action=psu model=.. curve=..: save the optional PSU refinement; POST action=sampler on=0|1:
 * switch the background history (scripts/flux-sampler) off or on (SAMPLER in the cfg; the history in RAM is kept);
 * POST action=prices kwh=.. per_tb=.. currency=..: save the money settings (empty = the default); POST action=other
 * name[]=.. watts[]=..: save "Other devices on the UPS" (empty rows skipped, no rows = none). Unraid's request prologue
 * checks the csrf token before this runs. Writes only the plugin's own files: the check's results in
 * /var/run/unraid-flux-capacitor (RAM) and, for psu, prices, other and sampler, its settings file on the flash drive. */
declare(strict_types=1);
require_once __DIR__ . '/Page.php';
require_once __DIR__ . '/History.php';
header('Content-Type: application/json');
$dir = '/var/run/unraid-flux-capacitor';
$root = dirname(__DIR__);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST only']);
    exit;
}
@mkdir($dir, 0755, true);
$running = FluxPage::running($dir);
$act = (string)($_POST['action'] ?? '');
if ($act === 'status') {
    echo json_encode(['running' => $running, 'last' => is_file("$dir/facts.json") ? (int)filemtime("$dir/facts.json") : null]);
    exit;
}
if ($act === 'psu') {   // the optional refinement: the plugin's own cfg on the flash; nothing else is written
    $model = trim((string)($_POST['model'] ?? ''));
    $curve = trim((string)($_POST['curve'] ?? ''));
    $err = FluxPage::psuInputError($model, $curve);
    if ($err !== null) {
        http_response_code(400);
        echo json_encode(['error' => $err]);
        exit;
    }
    $ok = FluxHistory::cfgSet('PSU_MODEL', $model) && FluxHistory::cfgSet('PSU_CURVE', $curve);   // other keys (SAMPLER) kept
    echo json_encode(['saved' => $ok, 'note' => 'applies from the next check', 'source' => FluxEngine::psuSource($model, $curve, FluxEngine::loadPsuModels("$root/rules"), FluxEngine::loadPsuClasses("$root/rules"))]);
    exit;
}
if ($act === 'prices') {   // the money settings: the plugin's own cfg on the flash; empty = the default
    $in = ['PRICE_KWH' => ['kwh', 'kwh'], 'PRICE_PER_TB' => ['per_tb', 'per_tb'], 'CURRENCY' => ['currency', 'currency']];
    $vals = [];
    foreach ($in as $key => [$post, $field]) {
        $vals[$key] = trim((string)($_POST[$post] ?? ''));
        $err = FluxHistory::moneyError($field, $vals[$key]);
        if ($err !== null) {
            http_response_code(400);
            echo json_encode(['error' => $err]);
            exit;
        }
    }
    $ok = true;
    foreach ($vals as $key => $x) $ok = FluxHistory::cfgSet($key, $x) && $ok;   // other keys kept
    echo json_encode(['saved' => $ok]);
    exit;
}
if ($act === 'other') {   // Other devices on the UPS: the plugin's own cfg; the engine's parser checks what is saved
    $names = is_array($_POST['name'] ?? null) ? array_values($_POST['name']) : [];
    $watts = is_array($_POST['watts'] ?? null) ? array_values($_POST['watts']) : [];
    $j = FluxEngine::joinOtherDevices($names, $watts);
    if ($j['error'] !== null) {
        http_response_code(400);
        echo json_encode(['error' => $j['error']]);
        exit;
    }
    echo json_encode(['saved' => FluxHistory::cfgSet('UPS_OTHER', $j['value'])]);   // other keys kept
    exit;
}
if ($act === 'sampler') {
    // saved, on, applied (the sampler really started or stopped) and the error: the page says when it did not
    echo json_encode(FluxHistory::samplerSwitch(($_POST['on'] ?? '') === '1', "$root/scripts/flux-sampler"));
    exit;
}
if ($act !== 'run') {
    http_response_code(400);
    echo json_encode(['error' => 'unknown action']);
    exit;
}
if ($running) {
    echo json_encode(['started' => false, 'running' => true]);
    exit;
}
$w = (int)($_POST['window'] ?? 30);
if ($w < 10 || $w > 120) {
    http_response_code(400);
    echo json_encode(['error' => 'window is 10-120 seconds']);
    exit;
}
// "page" = started by the page itself because no result was there; anything else is the "Run a check" button
$reason = ($_POST['reason'] ?? '') === 'page' ? 'page' : 'manual';
touch("$dir/running");   // at once, so the page's first status poll already sees the check; flux-run rewrites it
exec(sprintf('nohup setsid %s --window %d --reason %s >/dev/null 2>&1 </dev/null &', escapeshellarg("$root/scripts/flux-run"), $w, $reason));
echo json_encode(['started' => true, 'window' => $w]);
