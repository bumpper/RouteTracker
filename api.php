<?php
/**
 * RouteTracker relay.
 *
 * POST JSON: { name, lat, lng, status, address, speed, accuracy, key }
 * GET:       { ok, now, protected, updated, trucks: [ ... ] }
 *
 * Truck positions live in data/trucks.json. Create a secret.txt file next to
 * this script with a shared key to require the key on reads and writes.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-RouteTracker-Key');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

const MAX_TRAIL = 240;
const TRUCK_TTL_MS = 7 * 24 * 3600 * 1000;
const TRAIL_TTL_MS = 12 * 3600 * 1000;

$dataDir = __DIR__ . '/data';
$dataFile = $dataDir . '/trucks.json';
$secretFile = __DIR__ . '/secret.txt';

function respond(int $code, array $payload): never {
    http_response_code($code);
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function now_ms(): int {
    return (int) round(microtime(true) * 1000);
}

function read_secret(string $file): string {
    if (!is_file($file)) return '';
    $value = trim((string) file_get_contents($file));
    return $value;
}

function provided_key(): string {
    $key = $_GET['key'] ?? $_POST['key'] ?? '';
    if (!is_string($key)) $key = '';
    if ($key === '' && isset($_SERVER['HTTP_X_ROUTETRACKER_KEY'])) {
        $key = (string) $_SERVER['HTTP_X_ROUTETRACKER_KEY'];
    }
    return trim($key);
}

function ensure_data_dir(string $dir): void {
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            respond(500, ['ok' => false, 'error' => 'storage', 'message' => 'Cannot create the data folder. Give PHP write access to the routetracker folder.']);
        }
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    // is_writable() is unreliable for directories on Windows; prove it instead.
    $probe = $dir . '/.write-test';
    $fh = @fopen($probe, 'c');
    if ($fh === false) {
        respond(500, ['ok' => false, 'error' => 'storage', 'message' => 'The data folder is not writable. Set permissions so PHP can write to routetracker/data.']);
    }
    fclose($fh);
    @unlink($probe);
}

function empty_store(): array {
    return ['updated' => 0, 'trucks' => []];
}

function read_store(string $file): array {
    if (!is_file($file)) return empty_store();
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') return empty_store();
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['trucks']) || !is_array($data['trucks'])) return empty_store();
    return $data;
}

function prune_store(array $store, int $now): array {
    $kept = [];
    foreach ($store['trucks'] as $name => $truck) {
        if (!is_array($truck)) continue;
        $ts = (int) ($truck['ts'] ?? 0);
        if ($ts > 0 && $now - $ts > TRUCK_TTL_MS) continue;
        $trail = [];
        if (isset($truck['trail']) && is_array($truck['trail'])) {
            foreach ($truck['trail'] as $point) {
                if (is_array($point) && count($point) >= 3) {
                    $pts = (int) $point[2];
                    if ($now - $pts <= TRAIL_TTL_MS) $trail[] = [$point[0], $point[1], $pts];
                }
            }
        }
        $truck['trail'] = array_slice($trail, -MAX_TRAIL);
        $kept[(string) $name] = $truck;
    }
    $store['trucks'] = $kept;
    return $store;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$rawBody = '';
$body = null;
if ($method === 'POST') {
    $rawBody = (string) file_get_contents('php://input');
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) $body = $decoded;
}

$secret = read_secret($secretFile);
$protected = $secret !== '';

$key = provided_key();
if ($key === '' && is_array($body) && isset($body['key']) && is_string($body['key'])) {
    $key = trim($body['key']);
}
if ($key !== '' && $protected && !hash_equals($secret, $key)) {
    respond(401, ['ok' => false, 'error' => 'bad_key', 'protected' => true, 'message' => 'Relay key does not match secret.txt.']);
}
if ($protected && $key === '') {
    respond(401, ['ok' => false, 'error' => 'key_required', 'protected' => true, 'message' => 'This relay requires a key.']);
}

if ($method === 'GET') {
    $store = prune_store(read_store($dataFile), now_ms());
    $list = [];
    foreach ($store['trucks'] as $name => $truck) {
        $truck['name'] = $name;
        $list[] = $truck;
    }
    respond(200, [
        'ok' => true,
        'now' => now_ms(),
        'protected' => $protected,
        'updated' => (int) ($store['updated'] ?? 0),
        'trucks' => $list,
        'warning' => $protected ? null : 'Relay is unprotected. Create routetracker/secret.txt with a shared key so only your app and dispatcher can read positions.'
    ]);
}

if ($method !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'method', 'message' => 'Use GET or POST.']);
}

if (!is_array($body)) {
    respond(400, ['ok' => false, 'error' => 'json', 'message' => 'Send a JSON object.']);
}

$name = trim((string) ($body['name'] ?? 'Truck'));
$name = function_exists('mb_substr') ? mb_substr($name, 0, 64) : substr($name, 0, 64);
if ($name === '') $name = 'Truck';

$lat = $body['lat'] ?? null;
$lng = $body['lng'] ?? null;
if (!is_numeric($lat) || !is_numeric($lng)) {
    respond(400, ['ok' => false, 'error' => 'coords', 'message' => 'lat and lng are required numbers.']);
}
$lat = (float) $lat;
$lng = (float) $lng;
if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
    respond(400, ['ok' => false, 'error' => 'coords', 'message' => 'Coordinates are out of range.']);
}

$status = (string) ($body['status'] ?? 'running');
if (!in_array($status, ['running', 'paused', 'stopped'], true)) $status = 'running';

$address = trim((string) ($body['address'] ?? ''));
$address = function_exists('mb_substr') ? mb_substr($address, 0, 400) : substr($address, 0, 400);

$speed = isset($body['speed']) && is_numeric($body['speed']) ? (float) $body['speed'] : null;
$accuracy = isset($body['accuracy']) && is_numeric($body['accuracy']) ? (float) $body['accuracy'] : null;
$now = now_ms();

ensure_data_dir($dataDir);

$fh = @fopen($dataFile, 'c+');
if ($fh === false) {
    respond(500, ['ok' => false, 'error' => 'storage', 'message' => 'Cannot open data/trucks.json for writing.']);
}
if (!flock($fh, LOCK_EX)) {
    fclose($fh);
    respond(500, ['ok' => false, 'error' => 'lock', 'message' => 'Could not lock the position store.']);
}

$rawExisting = stream_get_contents($fh);
$store = empty_store();
if (is_string($rawExisting) && trim($rawExisting) !== '') {
    $parsed = json_decode($rawExisting, true);
    if (is_array($parsed) && isset($parsed['trucks']) && is_array($parsed['trucks'])) $store = $parsed;
}
$store = prune_store($store, $now);

$existing = $store['trucks'][$name] ?? null;
// A heartbeat can arrive before reverse geocoding finishes; keep the last resolved address.
if ($address === '' && is_array($existing) && isset($existing['address']) && is_string($existing['address'])) {
    $address = $existing['address'];
}
$trail = [];
if (is_array($existing) && isset($existing['trail']) && is_array($existing['trail'])) {
    $trail = $existing['trail'];
}
$last = $trail ? $trail[count($trail) - 1] : null;
$addPoint = true;
if (is_array($last) && count($last) >= 3) {
    $lastLat = (float) $last[0];
    $lastLng = (float) $last[1];
    $lastTs = (int) $last[2];
    if (abs($lastLat - $lat) < 0.00001 && abs($lastLng - $lng) < 0.00001 && ($now - $lastTs) < 2000) {
        $addPoint = false;
    }
}
if ($addPoint) $trail[] = [$lat, $lng, $now];
$trail = array_slice($trail, -MAX_TRAIL);

$store['trucks'][$name] = [
    'name' => $name,
    'lat' => $lat,
    'lng' => $lng,
    'address' => $address,
    'status' => $status,
    'speed' => $speed,
    'accuracy' => $accuracy,
    'ts' => $now,
    'trail' => $trail
];
$store['updated'] = $now;

$encoded = json_encode($store, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
rewind($fh);
ftruncate($fh, 0);
$ok = fwrite($fh, (string) $encoded) !== false;
fflush($fh);
flock($fh, LOCK_UN);
fclose($fh);

if (!$ok) {
    respond(500, ['ok' => false, 'error' => 'storage', 'message' => 'Could not write the position store.']);
}

respond(200, ['ok' => true, 'now' => $now, 'name' => $name, 'status' => $status, 'protected' => $protected]);
