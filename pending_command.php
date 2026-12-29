<?php
/**
 * HydroFilt – Pending Command Endpoint (ESP32 polling)
 * File:   pending_command.php
 *
 * METHOD: GET
 * AUTH:   Authorization: Bearer <device_token>
 *
 * The ESP32 calls this every N seconds (pump_command_poll_seconds setting).
 * Returns the oldest PENDING command for this device, or null if none.
 *
 * ── POLLING FLOW ─────────────────────────────────────────────────────────
 *  ESP32  →  GET pending_command.php  (Bearer token)
 *         ←  { "success": true, "command": null }              (nothing pending)
 *         ←  { "success": true, "command": "pump_on",
 *               "command_id": 42,
 *               "max_runtime_secs": 1800,
 *               "warn_runtime_secs": 1500 }                    (command ready)
 *
 * After receiving a non-null command the ESP32:
 *   1. Executes it locally (or simulates in TEST MODE).
 *   2. Reports the result via command_result.php.
 *
 * ── WHAT THIS ENDPOINT DOES ──────────────────────────────────────────────
 *   1. Verify device Bearer token.
 *   2. Update device heartbeat (last_seen_at).
 *   3. Load safety settings from system_settings.
 *   4. Auto-cancel stale PENDING commands older than pump_command_expiry_seconds.
 *   5. Fetch oldest PENDING command for this device.
 *   6. Mark it SENT in filtration_commands + pending_commands (prevents double-fetch).
 *   7. Return command payload to ESP32.
 *
 * RESPONSES:
 *   Nothing pending:
 *     { "success": true, "command": null, "command_id": null,
 *       "message": "No pending command." }
 *
 *   Command ready:
 *     { "success": true, "command": "pump_on", "command_id": 42,
 *       "max_runtime_secs": 1800, "warn_runtime_secs": 1500,
 *       "message": "Command ready." }
 *
 * SECURITY:
 *   Only the authenticated device's commands are returned.
 *   A device cannot read commands belonging to a different device.
 *   Prepared statements throughout; no raw input echoed.
 *
 * NOTE: Lives flat at capstonewebsite/ root.  Paths use __DIR__ directly.
 */

declare(strict_types=1);

// ── Load config + DB first (flat layout) ──────────────────────────────────
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

// ── JSON response headers ──────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

// ── Load device auth helper ────────────────────────────────────────────────
require_once __DIR__ . '/auth_device.php';

// ── Inline API helpers (apiError, apiSuccess, requireMethod) ──────────────
if (!function_exists('apiError')) {
    function apiError(int $code, string $msg): never {
        http_response_code($code);
        echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
if (!function_exists('apiSuccess')) {
    function apiSuccess(array $data = [], string $msg = 'OK'): never {
        http_response_code(200);
        echo json_encode(array_merge(['success' => true, 'message' => $msg], $data), JSON_UNESCAPED_UNICODE);
        exit;
    }
}
if (!function_exists('requireMethod')) {
    function requireMethod(string $method): void {
        if ($_SERVER['REQUEST_METHOD'] !== strtoupper($method)) {
            header('Allow: ' . strtoupper($method));
            apiError(405, 'Method not allowed. Use ' . strtoupper($method) . '.');
        }
    }
}
if (!function_exists('apiLog')) {
    function apiLog(string $msg): void { error_log('[HydroFilt API] ' . $msg); }
}

// ── Method guard ───────────────────────────────────────────────────────────
requireMethod('GET');

$pdo = getDB();

// ── Authenticate device ────────────────────────────────────────────────────
$device   = authenticateDevice($pdo);
$deviceId = (int)$device['id'];

// ── Update heartbeat ───────────────────────────────────────────────────────
touchDevice($pdo, $deviceId);

// ── Load safety settings ───────────────────────────────────────────────────
$maxRuntime    = 1800;   // seconds (30 min default)
$warnRuntime   = 1500;   // seconds (25 min default)
$expirySeconds = 60;     // seconds (1 min default)

try {
    $settingsRows = $pdo->query(
        'SELECT setting_key, setting_value
         FROM   system_settings
         WHERE  setting_key IN (
             "pump_max_runtime_seconds",
             "pump_warn_runtime_seconds",
             "pump_command_expiry_seconds"
         )'
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    if (!empty($settingsRows['pump_max_runtime_seconds'])) {
        $maxRuntime = max(60, (int)$settingsRows['pump_max_runtime_seconds']);
    }
    if (!empty($settingsRows['pump_warn_runtime_seconds'])) {
        $warnRuntime = max(30, (int)$settingsRows['pump_warn_runtime_seconds']);
    }
    if (!empty($settingsRows['pump_command_expiry_seconds'])) {
        $expirySeconds = max(10, (int)$settingsRows['pump_command_expiry_seconds']);
    }
} catch (PDOException $e) {
    apiLog('pending_command settings load: ' . $e->getMessage());
    // Non-fatal — continue with defaults
}

// ── Auto-cancel stale PENDING commands ────────────────────────────────────
// Prevents a delayed ESP32 reconnect from executing a very old command.
try {
    $pdo->prepare(
        'UPDATE filtration_commands
         SET    status = "cancelled"
         WHERE  device_id    = :did
           AND  status       = "pending"
           AND  requested_at < DATE_SUB(NOW(), INTERVAL :exp SECOND)'
    )->execute([':did' => $deviceId, ':exp' => $expirySeconds]);

    $pdo->prepare(
        'UPDATE pending_commands
         SET    status = "expired"
         WHERE  device_id = :did
           AND  status    = "pending"
           AND  issued_at < DATE_SUB(NOW(), INTERVAL :exp SECOND)'
    )->execute([':did' => $deviceId, ':exp' => $expirySeconds]);
} catch (PDOException $e) {
    apiLog('pending_command expiry cleanup: ' . $e->getMessage());
}

// ── Fetch oldest pending command for this device ───────────────────────────
try {
    $cmdStmt = $pdo->prepare(
        'SELECT fc.id   AS command_id,
                fc.command,
                pc.id   AS queue_id
         FROM   filtration_commands fc
         JOIN   pending_commands    pc ON pc.filtration_command_id = fc.id
         WHERE  fc.device_id = :did
           AND  fc.status    = "pending"
           AND  pc.status    = "pending"
         ORDER  BY fc.requested_at ASC
         LIMIT  1'
    );
    $cmdStmt->execute([':did' => $deviceId]);
    $cmd = $cmdStmt->fetch();
} catch (PDOException $e) {
    apiLog('pending_command fetch: ' . $e->getMessage());
    apiError(500, 'Database error fetching pending command.');
}

// ── Nothing pending ────────────────────────────────────────────────────────
if (!$cmd) {
    apiSuccess(['command' => null, 'command_id' => null], 'No pending command.');
}

// ── Mark command as SENT (prevents double-fetch on concurrent polls) ───────
try {
    $pdo->beginTransaction();

    $pdo->prepare(
        'UPDATE filtration_commands
         SET    status  = "sent",
                sent_at = NOW()
         WHERE  id = :id AND status = "pending"'
    )->execute([':id' => $cmd['command_id']]);

    $pdo->prepare(
        'UPDATE pending_commands
 SET    status = "delivered",
        delivered_at = NOW()
 WHERE  id = :id AND status = "pending"'
    )->execute([':id' => $cmd['queue_id']]);

    $pdo->commit();

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    apiLog('pending_command mark-sent: ' . $e->getMessage());
    apiError(500, 'Failed to mark command as sent.');
}

// ── Return command to ESP32 ────────────────────────────────────────────────
apiSuccess([
    'command'           => $cmd['command'],          // "pump_on" | "pump_off"
    'command_id'        => (int)$cmd['command_id'],
    'max_runtime_secs'  => $maxRuntime,
    'warn_runtime_secs' => $warnRuntime,
], 'Command ready.');
