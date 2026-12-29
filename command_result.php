<?php
/**
 * HydroFilt – Command Result Endpoint (ESP32 reports execution)
 * File:   command_result.php
 *
 * METHOD: POST
 * AUTH:   Authorization: Bearer <device_token>
 *
 * After the ESP32 executes (or fails to execute) a pump command it received
 * from pending_command.php, it calls this endpoint to report the outcome.
 *
 * ── REPORT FLOW ───────────────────────────────────────────────────────────
 *  ESP32 executes pump command
 *    → POST command_result.php  { command_id, status, pump_state, result_note }
 *    ← { "success": true, "message": "Result recorded." }
 *
 * ── WHAT THIS ENDPOINT DOES ──────────────────────────────────────────────
 *   1. Verify device Bearer token.
 *   2. Validate input (command_id, status).
 *   3. Verify command belongs to THIS device and is in SENT state.
 *   4. Update filtration_commands: status = executed | failed.
 *   5. Update matching pending_commands row.
 *   6. Patch the latest sensor_readings row so the dashboard reflects the
 *      new pump state immediately (without waiting for next sensor upload).
 *   7. If FAILED: insert a pump_control_failure critical alert.
 *   8. If executed + pump_off: close any open filtration_logs running record.
 *   9. Touch device heartbeat.
 *
 * REQUEST (POST, Content-Type: application/json):
 * {
 *   "command_id":        42,           // required — from pending_command.php response
 *   "status":            "executed",   // required — "executed" | "failed"
 *   "result_note":       "OK",         // optional — free text, max 255 chars
 *   "pump_state":        "on",         // optional — "on" | "off", actual relay state
 *   "filtration_status": "running"     // optional — firmware state string
 * }
 *
 * RESPONSES:
 *   { "success": true, "command_id": 42, "recorded_status": "executed",
 *     "filtration_status": "on", "message": "Result recorded." }
 *
 * SECURITY:
 *   A device can only report results for its own commands (device_id check).
 *   If status is "failed" the pump is treated as OFF (fail-safe default).
 *   Prepared statements throughout; no raw input echoed.
 *
 * NOTE: Lives flat at capstonewebsite/ root.  Paths use __DIR__ directly.
 */

declare(strict_types=1);

// ── Load config + DB (flat layout) ────────────────────────────────────────
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

// ── JSON response headers ──────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

// ── Device auth helper ─────────────────────────────────────────────────────
require_once __DIR__ . '/auth_device.php';
require_once __DIR__ . '/sensor_reading_storage.php';

// ── Inline API helpers ─────────────────────────────────────────────────────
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
if (!function_exists('requireJsonBody')) {
    function requireJsonBody(): array {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') { apiError(400, 'Empty request body. Expected JSON.'); }
        $data = json_decode($raw, true);
        if ($data === null || !is_array($data)) { apiError(400, 'Invalid JSON: ' . json_last_error_msg()); }
        return $data;
    }
}
if (!function_exists('apiLog')) {
    function apiLog(string $msg): void { error_log('[HydroFilt API] ' . $msg); }
}

// ── Method guard ───────────────────────────────────────────────────────────
requireMethod('POST');

$pdo = getDB();

// ── Authenticate device ────────────────────────────────────────────────────
$device   = authenticateDevice($pdo);
$deviceId = (int)$device['id'];

// ── Parse and validate request body ───────────────────────────────────────
$body = requireJsonBody();

$commandId  = isset($body['command_id'])  ? (int)$body['command_id']              : 0;
$rawStatus  = strtolower(trim((string)($body['status']             ?? '')));
$resultNote = mb_substr(strip_tags(trim((string)($body['result_note'] ?? ''))), 0, 255);
$pumpState  = strtolower(trim((string)($body['pump_state']         ?? '')));

if ($commandId <= 0) {
    apiError(422, '"command_id" is required and must be a positive integer.');
}
if (!in_array($rawStatus, ['executed', 'failed'], true)) {
    apiError(422, '"status" must be "executed" or "failed".');
}

// ── Verify command belongs to this device ─────────────────────────────────
try {
    $fcStmt = $pdo->prepare(
        'SELECT fc.id, fc.command, fc.device_id, fc.status,
                pc.id AS queue_id
         FROM   filtration_commands fc
         LEFT   JOIN pending_commands pc ON pc.filtration_command_id = fc.id
         WHERE  fc.id        = :cid
           AND  fc.device_id = :did
         LIMIT  1'
    );
    $fcStmt->execute([':cid' => $commandId, ':did' => $deviceId]);
    $fc = $fcStmt->fetch();
} catch (PDOException $e) {
    apiLog('command_result lookup: ' . $e->getMessage());
    apiError(500, 'Database error looking up command.');
}

if (!$fc) {
    apiError(404, 'Command not found for this device.');
}

// Accept SENT (normal) or EXECUTED (ESP32 retry / duplicate report) —
// reject any other current status.
if (!in_array($fc['status'], ['sent', 'executed'], true)) {
    apiError(409, sprintf(
        'Command #%d has status "%s" and cannot accept a result report.',
        $commandId, $fc['status']
    ));
}

// ── Determine new filtration_status for sensor_readings patch ────────────
// Fail-safe: default to 'off'. Only set 'on' when executed + pump_on command.
$newFiltStatus = 'off';
if ($rawStatus === 'executed' && ($pumpState === 'on' || $fc['command'] === 'pump_on')) {
    $newFiltStatus = 'on';
}

// ── Transaction: record result ────────────────────────────────────────────
try {
    $pdo->beginTransaction();
    // Serialize against sensor uploads before patching the live snapshot.
    $deviceLock = $pdo->prepare('SELECT id FROM devices WHERE id = ? FOR UPDATE');
    $deviceLock->execute([$deviceId]);

    // 1. Update filtration_commands
    $pdo->prepare(
        'UPDATE filtration_commands
         SET    status      = :status,
                executed_at = NOW(),
                result_note = :note
         WHERE  id          = :id'
    )->execute([':status' => $rawStatus, ':note' => $resultNote ?: null, ':id' => $commandId]);

    // 2. Update pending_commands
    if ($fc['queue_id']) {
        $pcStatus = 'delivered';
        $pdo->prepare(
            'UPDATE pending_commands SET status = :status WHERE id = :id'
        )->execute([':status' => $pcStatus, ':id' => $fc['queue_id']]);
    }

    // Update the same live snapshot used by the controls, immediately on acknowledgement.
    // Do not change sensor timestamps: this is a pump-state report, not a new sample.
    $snapshot = sensorState($pdo, 'sensor_live_' . $deviceId);
    if ($snapshot !== null) {
        if (in_array($pumpState, ['on', 'off'], true)) {
            $snapshot['filtration_status'] = $pumpState;
        } elseif ($rawStatus === 'executed' && in_array($fc['command'], ['pump_on', 'pump_off'], true)) {
            $snapshot['filtration_status'] = $fc['command'] === 'pump_on' ? 'on' : 'off';
        }
        $normalState = $body['normal_pump_status'] ?? null;
        if (in_array($normalState, ['on', 'off'], true)) {
            $snapshot['normal_pump_status'] = $normalState;
        } elseif ($rawStatus === 'executed') {
            if ($fc['command'] === 'normal_pump_on') $snapshot['normal_pump_status'] = 'on';
            if (in_array($fc['command'], ['normal_pump_off', 'pump_on'], true)) $snapshot['normal_pump_status'] = 'off';
        }
        saveSensorState($pdo, 'sensor_live_' . $deviceId, $snapshot);
    }

    // 4. Critical alert on hardware failure
    if ($rawStatus === 'failed') {
        $pdo->prepare(
            'INSERT INTO alerts
                 (device_id, alert_type, severity, message, status, created_at)
             VALUES
                 (:did, "pump_control_failure", "critical", :msg, "active", NOW())'
        )->execute([
            ':did' => $deviceId,
            ':msg' => sprintf(
                'Pump control command #%d (%s) FAILED. ESP32 note: %s',
                $commandId,
                strtoupper($fc['command']),
                $resultNote ?: 'no details provided'
            ),
        ]);
    }

    // 5. Close open filtration_logs record when pump stops successfully
    if ($rawStatus === 'executed' && $fc['command'] === 'pump_off') {
        $pdo->prepare(
            'UPDATE filtration_logs
             SET    stopped_at = NOW(),
                    status     = "completed"
             WHERE  device_id  = :did
               AND  status     = "running"
               AND  stopped_at IS NULL
             ORDER  BY started_at DESC
             LIMIT  1'
        )->execute([':did' => $deviceId]);
    }

    $pdo->commit();

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    apiLog('command_result transaction: ' . $e->getMessage());
    apiError(500, 'Failed to record command result.');
}

// ── Touch heartbeat ────────────────────────────────────────────────────────
touchDevice($pdo, $deviceId);

apiLog(sprintf(
    'command_result: device=%d cmd_id=%d cmd=%s status=%s note="%s"',
    $deviceId, $commandId, $fc['command'], $rawStatus, $resultNote
));

// ── Response ───────────────────────────────────────────────────────────────
apiSuccess([
    'command_id'        => $commandId,
    'command'           => $fc['command'],
    'recorded_status'   => $rawStatus,
    'filtration_status' => $newFiltStatus,
], 'Result recorded.');
