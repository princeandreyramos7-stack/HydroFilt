<?php
/**
 * HydroFilt – Device Status Endpoint
 * File: api/device_status.php
 *
 * METHOD:  GET
 * AUTH:    PHP session (dashboard) OR Bearer token
 *
 * Returns the online/offline status for all registered devices,
 * derived from devices.last_seen_at compared against the configured
 * offline threshold. Does NOT create or modify any data.
 *
 * Used by the dashboard navbar status dots and the status bar
 * at the top of the monitoring page.
 *
 * SUCCESS RESPONSE:
 * {
 *   "success": true,
 *   "devices": [
 *     {
 *       "id": 1,
 *       "device_name": "ESP32-Unit-1",
 *       "status": "online",             // "online" | "offline" | "no_data"
 *       "last_seen_at": "2026-08-28 18:30:01",
 *       "seconds_since_seen": 18,
 *       "offline_threshold_seconds": 120
 *     }
 *   ],
 *   "offline_threshold_seconds": 120
 * }
 */

declare(strict_types=1);

require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/auth_device.php';

requireMethod('GET');

$pdo = getDB();

// ── Authentication (same dual-mode as latest_reading.php) ─────────────────
$authenticated = false;

if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/config.php';
    session_name(SESSION_NAME);
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
    @session_start();
}

if (!empty($_SESSION['logged_in']) && !empty($_SESSION['permissions'])) {
    if (in_array('view_dashboard', (array)$_SESSION['permissions'], true)
     || in_array('view_monitoring', (array)$_SESSION['permissions'], true)) {
        $authenticated = true;
    }
}

if (!$authenticated) {
    $authHeader = '';
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') { $authHeader = $v; break; }
        }
    }
    if ($authHeader === '') $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', trim($authHeader))) {
        authenticateDevice($pdo);
        $authenticated = true;
    }
}

if (!$authenticated) {
    apiError(401, 'Authentication required.');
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

// ── Fetch all active devices ──────────────────────────────────────────────
try {
    $devices = $pdo->query(
        'SELECT id, device_name, status AS db_status, last_seen_at, location
         FROM   devices
         WHERE  status != "inactive"
         ORDER  BY id'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    apiLog('device_status DB error: ' . $e->getMessage());
    apiError(500, 'Could not retrieve device data.');
}

// ── Build response ────────────────────────────────────────────────────────
$now    = time();
$output = [];

foreach ($devices as $d) {
    if (empty($d['last_seen_at'])) {
        $derivedStatus    = 'no_data';
        $secondsSinceSeen = null;
    } else {
        $secondsSinceSeen = $now - strtotime($d['last_seen_at']);
        $derivedStatus    = ($secondsSinceSeen < $offlineThreshold) ? 'online' : 'offline';
    }

    $output[] = [
        'id'                        => (int)$d['id'],
        'device_name'               => $d['device_name'],
        'location'                  => $d['location'] ?? null,
        'status'                    => $derivedStatus,
        'last_seen_at'              => $d['last_seen_at'],
        'seconds_since_seen'        => $secondsSinceSeen,
        'offline_threshold_seconds' => $offlineThreshold,
    ];
}

echo json_encode([
    'success'                   => true,
    'devices'                   => $output,
    'offline_threshold_seconds' => $offlineThreshold,
    'server_time'               => date('Y-m-d H:i:s'),
], JSON_UNESCAPED_UNICODE);
exit;
