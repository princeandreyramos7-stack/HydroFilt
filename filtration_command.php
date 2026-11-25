<?php
/**
 * HydroFilt – Filtration Command API
 * File:   filtration_command.php
 *
 * METHOD: POST
 * AUTH:   Session cookie (browser user — NOT ESP32 device token)
 *
 * Creates a new pump_on / pump_off command on behalf of an authenticated,
 * authorised web user.  The ESP32 picks it up by polling pending_command.php.
 *
 * ── SECURITY CHAIN ──────────────────────────────────────────────────────────
 *  Browser JS
 *    → PHP session check          (must be logged in)
 *    → RBAC permission check      (must have control_filtration)
 *    → CSRF token check           (browser-facing, state-changing)
 *    → Input validation           (action, device_id, note)
 *    → Device existence check     (device must be active)
 *    → Duplicate-state guard      (reject start-if-running, stop-if-stopped)
 *    → Transaction:
 *        INSERT filtration_commands  (authoritative lifecycle record, status=PENDING)
 *        INSERT pending_commands     (delivery queue for ESP32)
 *        INSERT filtration_logs      (audit trail)
 *    → Activity log
 *    → JSON 200 response
 *
 * REQUEST (POST, Content-Type: application/json):
 * {
 *   "action":      "start" | "stop",  // required
 *   "device_id":   1,                 // required, positive integer
 *   "note":        "optional text",   // optional, max 255 chars
 *   "_csrf_token": "..."              // required (CSRF protection)
 * }
 *
 * SUCCESS (HTTP 200):
 * { "success": true, "message": "...", "command_id": 42, "status": "pending" }
 *
 * ERROR:
 * { "success": false, "message": "..." }
 *
 * NOTE: This file lives flat at the capstonewebsite/ root alongside all other
 * PHP files.  The intended layout was api/filtration_command.php but the
 * project was deployed flat — all require_once paths use __DIR__ accordingly.
 */

declare(strict_types=1);

// ── Path constant for this flat layout ───────────────────────────────────
// All sibling files are in the same directory as this file.
define('HF_ROOT', __DIR__);

// ── api_helpers.php: sets JSON headers, provides apiError()/apiSuccess() ─
// api_helpers.php itself uses dirname(__DIR__) for config — correct only when
// api_helpers.php lives in api/ subdir.  Since it's flat, we must load config
// and database BEFORE including api_helpers (which would double-load them, but
// require_once is safe).  Simpler: we just include api_helpers and accept that
// its dirname(__DIR__) path for config/config.php resolves to htdocs/config/ —
// which doesn't exist.  So we pre-load config.php and database.php directly.
require_once HF_ROOT . '/config.php';        // defines ROOT_PATH, APP_ENV, BASE_URL …
require_once HF_ROOT . '/database.php';      // defines getDB()

// Set JSON headers manually (api_helpers.php would do this, but its config
// pre-load path is broken in the flat layout — we've already loaded config above)
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

// ── Load session/auth stack ────────────────────────────────────────────────
require_once HF_ROOT . '/functions.php';
require_once HF_ROOT . '/session.php';
require_once HF_ROOT . '/csrf.php';
require_once HF_ROOT . '/activity_log.php';
require_once HF_ROOT . '/auth.php';

// ── Helpers used by API endpoints (apiError, apiSuccess, requireMethod, etc.) ─
// Define inline since api_helpers.php has broken paths in flat layout.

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
        if ($raw === false || trim($raw) === '') {
            apiError(400, 'Empty request body. Expected JSON.');
        }
        $data = json_decode($raw, true);
        if ($data === null || !is_array($data)) {
            apiError(400, 'Invalid JSON: ' . json_last_error_msg());
        }
        return $data;
    }
}
if (!function_exists('apiLog')) {
    function apiLog(string $msg): void {
        error_log('[HydroFilt API] ' . $msg);
    }
}

// ── Method guard ──────────────────────────────────────────────────────────
requireMethod('POST');

// ── Session / login check ─────────────────────────────────────────────────
initSession();
if (!isLoggedIn()) {
    apiError(401, 'You must be logged in to issue filtration commands.');
}

// ── RBAC: only roles with control_filtration may proceed ─────────────────
if (!hasPermission('control_filtration')) {
    // Log the unauthorised attempt as a security alert
    try {
        $pdo = getDB();
        $pdo->prepare(
            'INSERT INTO alerts
                 (device_id, alert_type, severity, message, status, created_at)
             VALUES
                 (1, "unauthorized_filtration_attempt", "warning",
                  :msg, "active", NOW())'
        )->execute([
            ':msg' => sprintf(
                'Unauthorized filtration command attempt — user_id=%d (%s) lacks control_filtration permission.',
                (int)sessionGet('user_id'),
                (string)sessionGet('username', 'unknown')
            ),
        ]);
    } catch (PDOException) {}

    apiError(403, 'Access denied. Your role does not have the control_filtration permission.');
}

// ── Read JSON body ────────────────────────────────────────────────────────
$body = requireJsonBody();

// ── CSRF validation ───────────────────────────────────────────────────────
$csrfSubmitted = trim((string)($body['_csrf_token'] ?? ''));
$csrfExpected  = $_SESSION['csrf_token'] ?? '';

if (
    empty($csrfSubmitted) ||
    empty($csrfExpected)  ||
    !hash_equals($csrfExpected, $csrfSubmitted)
) {
    apiError(403, 'Invalid or missing CSRF token. Reload the page and try again.');
}
// CSRF token is kept in session (not rotated) — consistent with csrf.php verifyCsrf().
// It is regenerated on login/logout via session regeneration.

// ── Input validation ──────────────────────────────────────────────────────
$rawAction   = strtolower(trim((string)($body['action']    ?? '')));
$rawDeviceId = (int)($body['device_id'] ?? 0);
$rawNote     = trim((string)($body['note'] ?? ''));

if (!in_array($rawAction, [
    'start',
    'stop',
    'start_normal_pump',
    'stop_normal_pump'
], true)) {
    apiError(
        422,
        'Invalid action. Must be "start", "stop", "start_normal_pump", or "stop_normal_pump".'
    );
}

if ($rawDeviceId <= 0) {
    apiError(422, 'Invalid device_id. Must be a positive integer.');
}

$note = mb_substr(strip_tags($rawNote), 0, 255);

$command = '';

switch ($rawAction) {
    case 'start':
        $command = 'pump_on';
        break;

    case 'stop':
        $command = 'pump_off';
        break;

    case 'start_normal_pump':
        $command = 'normal_pump_on';
        break;

    case 'stop_normal_pump':
        $command = 'normal_pump_off';
        break;
}

// ── Verify device exists and is active ───────────────────────────────────
$pdo = getDB();

try {
    $devStmt = $pdo->prepare(
        'SELECT id, device_name, status FROM devices WHERE id = :id LIMIT 1'
    );
    $devStmt->execute([':id' => $rawDeviceId]);
    $device = $devStmt->fetch();
} catch (PDOException $e) {
    apiLog('filtration_command device lookup: ' . $e->getMessage());
    apiError(500, 'Database error while looking up device.');
}

if (!$device) {
    apiError(422, 'Device not found.');
}
if ($device['status'] !== 'active') {
    apiError(422, 'Device is not active. Cannot issue commands to an inactive device.');
}

$deviceId = (int)$device['id'];
$userId   = (int)sessionGet('user_id');
$username = (string)sessionGet('username', '');

// ── Duplicate-state guard ─────────────────────────────────────────────────
// Let the ESP32 check actual relay/FSM state. Historical sensor rows can lag
// acknowledgements and must not reject an immediate Stop after Start.

// ── Transactional command creation ────────────────────────────────────────
$commandId = 0;
try {
    $pdo->beginTransaction();

    // 1. Cancel any outstanding PENDING commands for this device
    $pdo->prepare(
        'UPDATE filtration_commands
         SET    status = "cancelled"
         WHERE  device_id = :did AND status = "pending"'
    )->execute([':did' => $deviceId]);

    $pdo->prepare(
        'UPDATE pending_commands
         SET    status = "expired"
         WHERE  device_id = :did AND status = "pending"'
    )->execute([':did' => $deviceId]);

    // 2. Insert authoritative filtration_commands record
    $fcStmt = $pdo->prepare(
        'INSERT INTO filtration_commands
             (device_id, command, requested_by, status, requested_at)
         VALUES (:did, :cmd, :uid, "pending", NOW())'
    );
    $fcStmt->execute([':did' => $deviceId, ':cmd' => $command, ':uid' => $userId]);
    $commandId = (int)$pdo->lastInsertId();

    // 3. Insert pending_commands delivery queue row, linked to filtration_commands
    $pcStmt = $pdo->prepare(
        'INSERT INTO pending_commands
             (device_id, command, issued_by, status, issued_at, filtration_command_id)
         VALUES (:did, :cmd, :uid, "pending", NOW(), :fcid)'
    );
    $pcStmt->execute([
        ':did'  => $deviceId,
        ':cmd'  => $command,
        ':uid'  => $userId,
        ':fcid' => $commandId,
    ]);

// 4. Insert filtration_logs audit record
// Only filtration start/stop commands belong in filtration_logs.
if (in_array($rawAction, ['start', 'stop'], true)) {

    $logAction = ($rawAction === 'start') ? 'started' : 'stopped';
    $logStatus = ($rawAction === 'start') ? 'running' : 'completed';
    $startedAt = ($rawAction === 'start') ? 'NOW()' : 'NULL';
    $stoppedAt = ($rawAction === 'stop') ? 'NOW()' : 'NULL';

    $pdo->prepare(
        "INSERT INTO filtration_logs
             (device_id, user_id, action, trigger_type,
              started_at, stopped_at, status, note)
         VALUES
             (:did, :uid, :act, 'manual',
              {$startedAt}, {$stoppedAt},
              :status, :note)"
    )->execute([
        ':did'    => $deviceId,
        ':uid'    => $userId,
        ':act'    => $logAction,
        ':status' => $logStatus,
        ':note'   => $note ?: null,
    ]);
}

    $pdo->commit();

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    apiLog('filtration_command transaction: ' . $e->getMessage());
    apiError(500, 'Failed to create filtration command. Please try again.');
}

// ── Activity log ──────────────────────────────────────────────────────────
if ($rawAction === 'start') {
    logStartFiltration($userId, $username, 'manual');

} else if ($rawAction === 'stop') {
    logStopFiltration($userId, $username, 'manual');
}

// ── Success ───────────────────────────────────────────────────────────────
switch ($rawAction) {
    case 'start':
        $msg = 'Start filtration command queued.';
        break;

    case 'stop':
        $msg = 'Stop filtration command queued.';
        break;

    case 'start_normal_pump':
        $msg = 'Start normal pump command queued.';
        break;

    case 'stop_normal_pump':
        $msg = 'Stop normal pump command queued.';
        break;

    default:
        $msg = 'Command queued.';
        break;
}

apiSuccess([
    'command_id' => $commandId,
    'command'    => $command,
    'device_id'  => $deviceId,
    'status'     => 'pending',
], $msg);
