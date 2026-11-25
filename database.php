<?php
/**
 * HydroFilt – Database Connection
 * File: config/database.php
 *
 * Returns a singleton PDO instance.
 * Include this file wherever a DB connection is needed.
 * Credentials are defined here only – never in frontend JS or HTML.
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// DATABASE CREDENTIALS – set per server in env.php (not here)
// ---------------------------------------------------------------------------
require_once __DIR__ . '/config.php';   // provides hf_env()

define('DB_HOST',    (string)hf_env('DB_HOST', '127.0.0.1'));
define('DB_PORT',    (string)hf_env('DB_PORT', '3306'));
define('DB_NAME',    (string)hf_env('DB_NAME', 'hydrofilt_db'));
define('DB_USER',    (string)hf_env('DB_USER', 'root'));
define('DB_PASS',    (string)hf_env('DB_PASS', ''));
define('DB_CHARSET', 'utf8mb4');

/**
 * Returns a shared PDO connection.
 * Throws a RuntimeException on failure (caught at bootstrap level).
 */
function getDB(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
        );

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            // Log raw message server-side; show generic message to browser
            error_log('[HydroFilt] DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            die('A database error occurred. Please contact the system administrator.');
        }
    }

    return $pdo;
}
