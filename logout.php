<?php
/**
 * HydroFilt – Logout
 * File: logout.php
 *
 * Handles logout from both a direct link and the session-timeout redirect.
 *
 * Process:
 *   1. Bootstrap (session + auth helpers loaded)
 *   2. Log the LOGOUT event in activity_logs (if user was logged in)
 *   3. Destroy the session completely
 *   4. Redirect to login.php with an appropriate message
 *
 * This file has no HTML output. It is a pure action script.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

// Determine the redirect reason for the login page info message
$reason = get('reason'); // 'timeout' | '' (normal logout)

if (isLoggedIn()) {
    // Record logout before destroying session data
    logLogout((int)sessionGet('user_id'), sessionGet('username', 'unknown'));
}

// Destroy session completely (clears cookie, destroys server-side data)
destroySession();

// Redirect to login with appropriate reason parameter
$redirectTo = 'login.php?reason=' . ($reason === 'timeout' ? 'timeout' : 'logout');
redirect($redirectTo);
