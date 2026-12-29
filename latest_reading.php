<?php
/**
 * HydroFilt – Latest Sensor Reading Endpoint
 * File: api/latest_reading.php
 *
 * METHOD:  GET
 * AUTH:    PHP session (web dashboard) OR Bearer token (ESP32 / external)
 *
 * Called by the JavaScript polling loop every N seconds.
 * Returns the most recent row from sensor_readings plus device status.
 *
 * SESSION AUTH (dashboard):
 *   The user must be logged in with view_monitoring permission.
 *
 * TOKEN AUTH (ESP32 / Postman testing):
 *   If no session is active, falls back to Bearer token auth.
 *   This makes the endpoint testable directly from the ESP32 or curl.
 *
 * SUCCESS RESPONSE:
 * {
 *   "success": true,
 *   "data": {
 *     "id": 42,
 *     "pH": 6.82,
 *     "turbidity_before": 85.0,
 *     "turbidity_after": null,
 *     "tds": 120.5,
 *     "temperature": 28.4,
 *     "filtration_status": "off",
 *     "wifi_status": 1,
 *     "gsm_status": 1,
 *     "source": "live",
 *     "recorded_at": "2026-08-28 18:30:00",
 *     "device_name": "ESP32-Unit-1",
 *     "device_online": true,
 *     "last_seen_at": "2026-08-28 18:30:01"
 *   }
 * }
 *
 * NO DATA:
 * { "success": true, "data": null, "message": "No sensor data received yet." }
 */

declare(strict_types=1);

require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/sensor_reading_storage.php';
require_once __DIR__ . '/auth_device.php';

requireMethod('GET');

$pdo = getDB();

// ── Authentication: session (dashboard JS) OR Bearer token (testing/ESP32) ──
$authenticated = false;

// Check if a PHP session is active with view_monitoring permission
// We load session helpers without the full bootstrap to avoid output
$sessionStarted = false;
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/config/config.php';
    session_name(SESSION_NAME);
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
    @session_start();
    $sessionStarted = true;
}

if (!empty($_SESSION['logged_in']) && !empty($_SESSION['permissions'])) {
    if (in_array('view_monitoring', (array)$_SESSION['permissions'], true)) {
        $authenticated = true;
    }
}

// Fallback to Bearer token if no valid session
if (!$authenticated) {
    $authHeader = '';
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') { $authHeader = $v; break; }
        }
    }
    if ($authHeader === '') $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

    if (preg_match('/^Bearer\s+(.+)$/i', trim($authHeader))) {
        // Let authenticateDevice() handle it; it exits on failure
        authenticateDevice($pdo);
        $authenticated = true;
    }
}

if (!$authenticated) {
    apiError(401, 'Authentication required. Log in to the dashboard or provide a Bearer token.');
}

// ── Load offline threshold ────────────────────────────────────────────────
$offlineThreshold = 120;
try {
    $ts = $pdo->query(
        'SELECT setting_value FROM system_settings
         WHERE setting_key = "device_offline_threshold_seconds"'
    )->fetchColumn();
    if ($ts) $offlineThreshold = (int)$ts;
} catch (PDOException) {}

// ── Fetch latest reading ──────────────────────────────────────────────────
try {
    $row = latestSensorReading($pdo);
} catch (PDOException $e) {
    apiLog('latest_reading DB error: ' . $e->getMessage());
    apiError(500, 'Could not retrieve sensor data.');
}

if (!$row) {
    echo json_encode([
        'success' => true,
        'data'    => null,
        'message' => 'No sensor data received yet.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Determine device online status ────────────────────────────────────────
$deviceOnline = false;
if (!empty($row['last_seen_at'])) {
    $deviceOnline = (time() - strtotime($row['last_seen_at'])) < $offlineThreshold;
}

// ── Build clean response (cast types for JSON) ────────────────────────────
$data = [
    'id'                => $row['id'] !== null ? (int)$row['id'] : null,
    'ph'                => $row['ph']               !== null ? round((float)$row['ph'], 2)               : null,
    'turbidity' => $row['turbidity_before'] !== null ? round((float)$row['turbidity_before'], 2) : null,
    'turbidity_before'  => $row['turbidity_before']  !== null ? round((float)$row['turbidity_before'], 2)  : null,
    'turbidity_after'   => $row['turbidity_after']   !== null ? round((float)$row['turbidity_after'], 2)   : null,
    'temperature'       => $row['temperature']       !== null ? round((float)$row['temperature'], 2)       : null,
    'filtration_status' => $row['filtration_status'],
    'normal_pump_status' => $row['normal_pump_status'] ?? 'off',
    'tds'               => $row['tds'] !== null ? round((float)$row['tds'], 2) : null,
    'wifi_status'       => (int)$row['wifi_status'],
    'gsm_status'        => (int)$row['gsm_status'],
    'source'            => $row['source'],
    'recorded_at'       => $row['recorded_at'],
    'device_name'       => $row['device_name'],
    'device_online'     => $deviceOnline,
    'last_seen_at'      => $row['last_seen_at'],
];

echo json_encode([
    'success' => true,
    'data'    => $data,
    'reading' => $data,      // alias used by monitoring.js and filtration.js
    'thresholds' => sensorReadingLimits($pdo),
    'message' => 'OK',
], JSON_UNESCAPED_UNICODE);
exit;
