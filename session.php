<?php
/**
 * HydroFilt – Session Management
 * File: includes/session.php
 *
 * Handles secure session initialisation, timeout enforcement,
 * periodic session ID regeneration, and session data helpers.
 *
 * Call initSession() once at the top of every page (via bootstrap).
 */

declare(strict_types=1);

/**
 * Initialise the session with secure settings.
 * Must be called before any output and before reading $_SESSION.
 */
function initSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return; // Already started – idempotent
    }

    // Harden the session cookie
    session_name(SESSION_NAME);

    session_set_cookie_params([
        'lifetime' => 0,            // Cookie dies when browser closes
        'path'     => '/',
        'domain'   => '',
        'secure'   => hf_is_https(), // HTTPS-only cookie automatically on the live site
        'httponly' => true,         // Block JavaScript access to cookie
        'samesite' => 'Lax',        // CSRF mitigation
    ]);

    session_start();

    // ------------------------------------------------------------------
    // Session timeout – destroy idle sessions
    // ------------------------------------------------------------------
    if (isset($_SESSION['last_activity'])) {
        $idle = time() - (int)$_SESSION['last_activity'];
        if ($idle > SESSION_LIFETIME) {
            destroySession();

            // The current request may still render a public form (notably the
            // login page). Start a clean replacement session so CSRF tokens
            // generated later in this request are persisted for its POST.
            session_id('');
            session_start();
            $_SESSION['last_activity'] = time();
            $_SESSION['last_regenerated'] = time();
            return;
        }
    }
    $_SESSION['last_activity'] = time();

    // ------------------------------------------------------------------
    // Periodic session ID regeneration (prevents session fixation)
    // ------------------------------------------------------------------
    if (!isset($_SESSION['last_regenerated'])) {
        $_SESSION['last_regenerated'] = time();
    } elseif (time() - (int)$_SESSION['last_regenerated'] > SESSION_REGENERATE_SECS) {
        regenerateSession();
    }
}

/**
 * Regenerate the session ID while keeping existing data.
 * Called periodically and always on privilege change (login/logout).
 */
function regenerateSession(): void
{
    session_regenerate_id(true); // true = delete old session file
    $_SESSION['last_regenerated'] = time();
}

/**
 * Completely destroy the session and its cookie.
 * Call this on logout or forced expiry.
 */
function destroySession(): void
{
    $_SESSION = [];

    // Delete the session cookie from the browser
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
}

/**
 * Store authenticated user data in session after successful login.
 */
function setSessionUser(array $user, array $permissions): void
{
    // Regenerate ID on privilege escalation (login)
    regenerateSession();

    $_SESSION['logged_in']    = true;
    $_SESSION['user_id']      = (int)$user['id'];
    $_SESSION['username']     = $user['username'];
    $_SESSION['full_name']    = $user['full_name'];
    $_SESSION['role_id']      = (int)$user['role_id'];
    $_SESSION['role_name']    = $user['role_name'];
    $_SESSION['permissions']  = $permissions;   // array of slug strings
    $_SESSION['last_activity']= time();
}

/**
 * Returns true if a user is currently logged in with a valid session.
 */
function isLoggedIn(): bool
{
    return !empty($_SESSION['logged_in'])
        && !empty($_SESSION['user_id'])
        && !empty($_SESSION['role_name']);
}

/**
 * Return a session value by key, or a default if not set.
 */
function sessionGet(string $key, mixed $default = null): mixed
{
    return $_SESSION[$key] ?? $default;
}

/**
 * Store a one-time flash message in session.
 * Type: 'success' | 'error' | 'warning' | 'info'
 */
function setFlash(string $type, string $message): void
{
    $_SESSION['flash'][$type][] = $message;
}

/**
 * Retrieve and clear all flash messages.
 * Returns associative array: ['success' => [...], 'error' => [...], ...]
 */
function getFlash(): array
{
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flash;
}
