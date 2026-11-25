<?php
/**
 * HydroFilt – Application Configuration
 * File: config/config.php
 *
 * Central place for all non-credential application constants.
 * Include this file at the top of every PHP page (via bootstrap).
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// PER-SERVER SETTINGS
// Everything that differs between XAMPP and the live server lives in env.php.
// ---------------------------------------------------------------------------
if (!function_exists('hf_env')) {
    function hf_env(string $key, mixed $default = null): mixed
    {
        static $env = null;
        if ($env === null) {
            $file = __DIR__ . '/env.php';
            $env  = is_file($file) ? (array)(require $file) : [];
        }
        return $env[$key] ?? $default;
    }
}

if (!function_exists('hf_is_https')) {
    /** True when the current request reached us over HTTPS (also behind proxies/tunnels). */
    function hf_is_https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }
        return (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    }
}

if (!function_exists('hf_detect_base_url')) {
    /**
     * Work out the public URL of the project folder from the current request,
     * so the same code runs at http://localhost/capstonewebsite/,
     * a LAN IP, a tunnel, or https://yourdomain.com/ without edits.
     */
    function hf_detect_base_url(string $projectRoot): string
    {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '' || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
            $host = 'localhost';
        }
        $scheme = hf_is_https() ? 'https' : 'http';

        $basePath   = '/';
        $scriptFile = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $root       = realpath($projectRoot);

        if ($scriptFile !== false && $root !== false && $scriptName !== '') {
            $scriptFile = str_replace('\\', '/', $scriptFile);
            $root       = rtrim(str_replace('\\', '/', $root), '/');
            if (stripos($scriptFile, $root . '/') === 0) {
                $relative = substr($scriptFile, strlen($root));          // e.g. /pages/alerts.php
                if (strcasecmp(substr($scriptName, -strlen($relative)), $relative) === 0) {
                    $basePath = substr($scriptName, 0, -strlen($relative)) . '/';
                }
            }
        }

        return $scheme . '://' . $host . '/' . ltrim($basePath, '/');
    }
}

// ---------------------------------------------------------------------------
// ENVIRONMENT
// Controls error display. Set in env.php ('development' | 'production').
// ---------------------------------------------------------------------------
define('APP_ENV', hf_env('APP_ENV', 'production') === 'development' ? 'development' : 'production');

// ---------------------------------------------------------------------------
// APPLICATION
// ---------------------------------------------------------------------------
define('APP_NAME',     'HydroFilt');
define('APP_SUBTITLE', 'Water Quality Monitoring System');
define('APP_VERSION',  '1.0.0');

// Defaults used until an administrator saves monitoring thresholds.
// Keep the legacy turbidity_before_max key for ESP32/API/database compatibility.
define('MONITORING_LIMITS', [
    'ph_min'               => 6.5,
    'ph_max'               => 8.5,
    'turbidity_before_max' => 5.0,
    'temp_min'             => 15.0,
    'temp_max'             => 35.0,
]);
require_once __DIR__ . '/monitoring_thresholds.php';

// Absolute filesystem root of the project (no trailing slash).
define('ROOT_PATH', __DIR__);

// Base URL – trailing slash included. Auto-detected unless set in env.php.
$_hfBaseUrl = trim((string)hf_env('BASE_URL', ''));
define('BASE_URL', $_hfBaseUrl !== '' ? rtrim($_hfBaseUrl, '/') . '/' : hf_detect_base_url(ROOT_PATH));
unset($_hfBaseUrl);

// ---------------------------------------------------------------------------
// SESSION
// ---------------------------------------------------------------------------
define('SESSION_NAME',            'hydrofilt_session');
define('SESSION_LIFETIME',        1800);   // 30 minutes of inactivity → auto logout
define('SESSION_REGENERATE_SECS', 300);    // Regenerate session ID every 5 minutes

// ---------------------------------------------------------------------------
// SECURITY
// ---------------------------------------------------------------------------
define('BCRYPT_COST',       12);    // password_hash() work factor
define('CSRF_TOKEN_LENGTH', 32);    // bytes of randomness for CSRF tokens

// ---------------------------------------------------------------------------
// PAGINATION
// ---------------------------------------------------------------------------
define('ROWS_PER_PAGE', 20);

// ---------------------------------------------------------------------------
// ROLES (match roles.name in DB – do not change without updating seed.sql)
// ---------------------------------------------------------------------------
define('ROLE_ADMIN',    'admin');
define('ROLE_HEALTH',   'health_worker');
define('ROLE_OFFICIAL', 'barangay_official');
define('ROLE_RESIDENT', 'resident');

// ---------------------------------------------------------------------------
// ERROR DISPLAY
// Must be called before any output.
// ---------------------------------------------------------------------------
if (APP_ENV === 'development') {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    // Hide errors from visitors but still record them in the server error log.
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
}

// ---------------------------------------------------------------------------
// TIMEZONE
// ---------------------------------------------------------------------------
date_default_timezone_set('Asia/Manila');
