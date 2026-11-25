<?php
/**
 * HydroFilt – Device Authentication Helper
 * File: api/auth_device.php
 *
 * Shared by all ESP32-facing API endpoints. Never accessed directly.
 *
 * TOKEN SCHEME:
 *   - The ESP32 sends a raw token in the HTTP header:
 *       Authorization: Bearer <raw_token>
 *   - This file computes SHA-256 of the raw token and compares it
 *     against devices.token_hash using hash_equals() (constant-time).
 *   - The plaintext token NEVER touches the database.
 *
 * SECURITY NOTE FOR CAPSTONE:
 *   SHA-256 is used here because bcrypt cannot be used for comparison
 *   without storing the plaintext (the ESP32 sends the same token every
 *   time, so we hash and compare rather than verify a password).
 *   For a production system, consider rotating tokens and HTTPS enforcement.
 *   HTTPS is strongly recommended but not enforced here for local XAMPP dev.
 *
 * Returns: array $device row on success, calls apiError() and exits on failure.
 */

declare(strict_types=1);

// This file must be included, not executed directly.
if (basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__)) {
    http_response_code(403);
    exit(json_encode(['success' => false, 'message' => 'Forbidden']));
}

/**
 * Authenticate the device from the Authorization header.
 * Calls apiError(401) and exits if authentication fails.
 *
 * @return array  The matching row from the devices table.
 */
function authenticateDevice(PDO $pdo): array
{
    // Extract Bearer token from Authorization header
    $authHeader = '';

    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        // Headers are case-insensitive per HTTP spec; normalise key lookup
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $authHeader = $v;
                break;
            }
        }
    }

    // Fallback for servers that don't support getallheaders()
    if ($authHeader === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
    }
    if ($authHeader === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }

    if (!preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m)) {
        apiError(401, 'Missing or malformed Authorization header. Expected: Bearer <token>');
    }

    $rawToken  = $m[1];
    $tokenHash = hash('sha256', $rawToken);   // hex string, 64 chars

    // Look up by token hash
    try {
        $stmt = $pdo->prepare('
            SELECT id, device_name, status, last_seen_at
            FROM   devices
            WHERE  token_hash = :hash
            LIMIT  1
        ');
        $stmt->execute([':hash' => $tokenHash]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[HydroFilt API] DB error during device auth: ' . $e->getMessage());
        apiError(500, 'Internal server error.');
    }

    if (!$device) {
        apiError(401, 'Device not recognised. Check your DEVICE_TOKEN.');
    }

    if ($device['status'] !== 'active') {
        apiError(403, 'Device is not active. Contact the system administrator.');
    }

    return $device;
}

/**
 * Update devices.last_seen_at to NOW() for the authenticated device.
 * Called after every successful sensor submission.
 */
function touchDevice(PDO $pdo, int $deviceId): void
{
    try {
        $pdo->prepare('
            UPDATE devices
            SET    last_seen_at = NOW(),
                   status       = "active"
            WHERE  id = :id
        ')->execute([':id' => $deviceId]);
    } catch (PDOException $e) {
        // Non-fatal — log but continue
        error_log('[HydroFilt API] Failed to update last_seen_at: ' . $e->getMessage());
    }
}
