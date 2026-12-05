<?php
/*/* export.php - GET export=NAME: one disk's access times from the background history as JSON, in the form
 * research/power-lens/spin-vs-wear/model.py load_gaps() reads: {"window_start","window_end","accesses":[epoch,...]}.
 * Reads the RAM history only; writes nothing. */
declare(strict_types=1);
require_once __DIR__ . '/History.php';
header('Content-Type: application/json');
$name = (string)($_GET['export'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', $name)) {
    http_response_code(400);
    echo json_encode(['error' => 'export=<disk name>']);
    exit;
}
$j = FluxHistory::export($name, time());
if ($j === null) {
    http_response_code(404);
    echo json_encode(['error' => 'no history for that disk']);
    exit;
}
header('Content-Disposition: attachment; filename="flux-gaps-' . $name . '.json"');
echo json_encode($j);
