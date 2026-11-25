<?php
/**
 * HydroFilt – General Utility Functions
 * File: includes/functions.php
 *
 * Shared helpers for output escaping, redirects, input sanitisation,
 * pagination, and formatting. No business logic here.
 */

declare(strict_types=1);

// ===========================================================================
// OUTPUT & ESCAPING
// ===========================================================================

/**
 * HTML-escape a string for safe output inside HTML content or attributes.
 * Always use this when echoing user-supplied or database-retrieved data.
 */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Echo an HTML-escaped string directly.
 */
function esc(string $value): void
{
    echo e($value);
}

// ===========================================================================
// REDIRECTS
// ===========================================================================

/**
 * Redirect to a URL (relative to BASE_URL or absolute) and stop execution.
 *
 * Examples:
 *   redirect('login.php');
 *   redirect('pages/dashboard.php');
 *   redirect('https://example.com');
 */
function redirect(string $path): never
{
    // If the path is already absolute (http/https or starts with /), use as-is
    if (str_starts_with($path, 'http') || str_starts_with($path, '/')) {
        $url = $path;
    } else {
        $url = BASE_URL . $path;
    }
    header('Location: ' . $url);
    exit;
}

/**
 * Redirect with a flash message.
 */
function redirectWith(string $path, string $flashType, string $message): never
{
    setFlash($flashType, $message);
    redirect($path);
}

// ===========================================================================
// INPUT SANITISATION
// ===========================================================================

/**
 * Trim and sanitise a string input. Returns empty string if not set.
 * Use for non-numeric text fields (names, usernames, etc.).
 * Always use prepared statements for DB values; this is a display-level clean.
 */
function sanitizeString(string $value): string
{
    return trim(strip_tags($value));
}

/**
 * Return a trimmed POST value, or empty string if not set.
 */
function post(string $key, string $default = ''): string
{
    return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default;
}

/**
 * Return a trimmed GET value, or empty string if not set.
 */
function get(string $key, string $default = ''): string
{
    return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default;
}

/**
 * Return a cast integer from GET, or default.
 */
function getInt(string $key, int $default = 0): int
{
    return isset($_GET[$key]) ? (int)$_GET[$key] : $default;
}

// ===========================================================================
// VALIDATION HELPERS
// ===========================================================================

/**
 * Returns true if $email is a syntactically valid email address.
 */
function isValidEmail(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Returns true if $username matches allowed pattern: 3–50 alphanumeric + underscore.
 */
function isValidUsername(string $username): bool
{
    return (bool)preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username);
}

/**
 * Returns true if the password meets HydroFilt password requirements.
 */
function isStrongPassword(string $password): bool
{
    return strlen($password) >= 8
        && preg_match('/[A-Z]/', $password) === 1
        && preg_match('/[a-z]/', $password) === 1
        && preg_match('/[0-9]/', $password) === 1
        && preg_match('/[^A-Za-z0-9]/', $password) === 1;
}

// ===========================================================================
// PAGINATION
// ===========================================================================

/**
 * Calculate offset for SQL LIMIT/OFFSET queries.
 * Returns ['page' => int, 'offset' => int, 'limit' => int].
 */
function paginate(int $totalRows, ?int $page = null, int $limit = ROWS_PER_PAGE): array
{
    $page   = max(1, $page ?? getInt('page', 1));
    $total  = max(1, (int)ceil($totalRows / $limit));
    $page   = min($page, $total);
    $offset = ($page - 1) * $limit;

    return [
        'page'       => $page,
        'offset'     => $offset,
        'limit'      => $limit,
        'total_pages'=> $total,
        'total_rows' => $totalRows,
    ];
}

// ===========================================================================
// FORMATTING
// ===========================================================================

/**
 * Format a MySQL TIMESTAMP or datetime string for display.
 * Returns '—' for null/empty values.
 */
function formatDate(string|null $datetime, string $format = 'M d, Y h:i A'): string
{
    if (empty($datetime)) {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($datetime, new DateTimeZone(date_default_timezone_get()));
        return $dt->format($format);
    } catch (Exception) {
        return '—';
    }
}

/**
 * Return a Bootstrap badge class for an alert severity.
 */
function severityBadge(string $severity): string
{
    return match ($severity) {
        'critical' => 'danger',
        'warning'  => 'warning',
        'info'     => 'info',
        default    => 'secondary',
    };
}

/**
 * Return a Bootstrap badge class for an alert/record status.
 */
function statusBadge(string $status): string
{
    return match ($status) {
        'active'       => 'danger',
        'acknowledged' => 'warning',
        'resolved'     => 'success',
        'running'      => 'primary',
        'completed'    => 'success',
        'pending'      => 'warning',
        'delivered'    => 'success',
        default        => 'secondary',
    };
}

/**
 * Returns 'within-range' or 'out-of-range' class based on a value vs threshold pair.
 * Used by sensor display cards.
 */
function rangeClass(float|null $value, float $min, float $max): string
{
    if ($value === null) {
        return 'sensor-unknown';
    }
    return ($value >= $min && $value <= $max) ? 'sensor-normal' : 'sensor-alert';
}

/**
 * Mask all but the last 4 characters of a sensitive string (e.g. token hash).
 */
function maskSensitive(string $value, int $visible = 4): string
{
    $len = strlen($value);
    if ($len <= $visible) {
        return str_repeat('*', $len);
    }
    return str_repeat('*', $len - $visible) . substr($value, -$visible);
}

/**
 * Return the client IP address.
 * Checks common proxy headers; falls back to REMOTE_ADDR.
 */
function getClientIp(): string
{
    $keys = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];
    foreach ($keys as $key) {
        if (!empty($_SERVER[$key])) {
            // X_FORWARDED_FOR may be a comma-separated list; take the first
            $ip = trim(explode(',', $_SERVER[$key])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    return 'unknown';
}

// ===========================================================================
// ASSET HELPERS
// ===========================================================================

/**
 * Return the full URL to an asset file.
 * Example: asset('css/app.css') → http://localhost/capstonewebsite/assets/css/app.css
 */
function asset(string $path): string
{
    return BASE_URL . 'assets/' . ltrim($path, '/');
}

/**
 * Return the full URL to a page.
 * Example: url('pages/dashboard.php') → http://localhost/capstonewebsite/pages/dashboard.php
 */
function url(string $path): string
{
    return BASE_URL . ltrim($path, '/');
}
