<?php
/**
 * HydroFilt – CSRF Protection
 * File: includes/csrf.php
 *
 * Provides a per-session CSRF token for all state-changing HTML forms.
 * API endpoints (ESP32) skip CSRF and use the API token header instead.
 *
 * Usage in a form:
 *   <?= csrfField() ?>
 *
 * Usage in a POST handler:
 *   verifyCsrf();   // aborts with 403 if token missing or invalid
 */

declare(strict_types=1);

/**
 * Return the current CSRF token, generating one if it doesn't exist yet.
 * The token is bound to the session and rotated on every successful verify.
 */
function getCsrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(CSRF_TOKEN_LENGTH));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Render a hidden input field containing the CSRF token.
 * Drop this inside every <form> that modifies data.
 */
function csrfField(): string
{
    $token = htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="_csrf_token" value="' . $token . '">';
}

/**
 * Validate the CSRF token submitted with a POST request.
 * Aborts with HTTP 403 if the token is missing or does not match.
 *
 * NOTE: Token is NOT rotated after verification so that pages with
 * multiple independent forms (e.g. User Management) continue to work
 * after the first form submission without a page reload.
 * The token is bound to the session and regenerated on session creation.
 */
function verifyCsrf(): void
{
    $submitted = $_POST['_csrf_token'] ?? '';
    $expected  = $_SESSION['csrf_token'] ?? '';

    // hash_equals prevents timing attacks
    if (empty($submitted) || empty($expected) || !hash_equals($expected, $submitted)) {
        http_response_code(403);
        die('<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body>'
            . '<h2>403 – Invalid or missing security token.</h2>'
            . '<p>Please go back and try again. If the problem persists, '
            . 'clear your browser cookies and log in again.</p>'
            . '</body></html>');
    }
    // Token is kept in session (not rotated) to support multiple-form pages.
    // It will be regenerated when the session is regenerated (login/logout).
}
