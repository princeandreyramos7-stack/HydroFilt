<?php
/**
 * HydroFilt – API Shared Helpers
 * File: api/api_helpers.php
 *
 * Bootstraps the API: loads config/database, sets JSON headers,
 * and provides apiError() / apiSuccess() response helpers.
 *
 * Include this file at the top of every API endpoint BEFORE any output.
 */

declare(strict_types=1);

// This file must be included, not executed directly.
if (basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__)) {
    http_response_code(403);
    exit(json_encode(['success' => false, 'message' => 'Forbidden']));
}

// ── Load application base (config + DB only; no session/CSRF needed for API) ──
$apiRoot = __DIR__;
require_once $apiRoot . '/config/config.php';
require_once $apiRoot . '/config/database.php';

// ── Set JSON response headers ─────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

// ── Reject non-HTTPS in production (configurable) ─────────────────────────
// Uncomment the block below when deploying to a server with HTTPS.
// For local XAMPP development, HTTPS is typically not available.
/*
if (APP_ENV === 'production' && empty($_SERVER['HTTPS'])) {
    apiError(400, 'HTTPS is required.');
}
*/

// ── CORS: API is only for the local ESP32 — block browser cross-origin ────
// Uncomment and adjust if the ESP32 needs specific origin headers.
// header('Access-Control-Allow-Origin: *');

// ── Helpers ───────────────────────────────────────────────────────────────

/**
 * Terminate the request with a JSON error response.
 */
function apiError(int $statusCode, string $message): never
{
    http_response_code($statusCode);
    echo json_encode([
        'success' => false,
        'message' => $message,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Send a successful JSON response.
 */
function apiSuccess(array $data = [], string $message = 'OK'): never
{
    http_response_code(200);
    echo json_encode(array_merge(
        ['success' => true, 'message' => $message],
        $data
    ), JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Read and decode the request JSON body.
 * Calls apiError(400) if body is missing or not valid JSON.
 *
 * @return array  Decoded JSON as associative array.
 */
function requireJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        apiError(400, 'Empty request body. Expected JSON.');
    }

    $data = json_decode($raw, true);
    if ($data === null || !is_array($data)) {
        apiError(400, 'Invalid JSON body: ' . json_last_error_msg());
    }

    return $data;
}

/**
 * Require a specific HTTP method. Calls apiError(405) otherwise.
 */
function requireMethod(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== strtoupper($method)) {
        header('Allow: ' . strtoupper($method));
        apiError(405, 'Method not allowed. Use ' . strtoupper($method) . '.');
    }
}

/**
 * Log an API event to PHP error_log (server-side only, never exposed to client).
 */
function apiLog(string $message): void
{
    error_log('[HydroFilt API] ' . $message);
}
