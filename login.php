<?php
/**
 * HydroFilt – Login Page
 * File: login.php
 *
 * Handles both GET (show form) and POST (process credentials).
 * Security measures applied:
 *   - PDO prepared statements (via attemptLogin in auth.php)
 *   - password_verify() (via attemptLogin)
 *   - Generic error message (no username enumeration)
 *   - CSRF token on the form
 *   - Session regeneration on successful login
 *   - Active-account check
 *   - Activity logging (LOGIN event)
 *   - Already-logged-in redirect
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/login_throttle.php';

// Do not allow authenticated form state to be restored from the browser cache.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// If already logged in, send straight to dashboard
if (isLoggedIn()) {
    redirect('pages/dashboard.php');
}

$error = '';

// -------------------------------------------------------------------------
// POST – process login form
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. Verify CSRF token first
    verifyCsrf();

    // 2. Read and lightly sanitise inputs
    $username = sanitizeString(post('username'));
    $password = post('password');   // Do NOT sanitise password – verify raw value

    // 3. Stop password guessing: refuse while this account or IP is locked
    $throttlePdo = getDB();
    $clientIp    = getClientIp();
    $lockedFor   = $username !== '' ? loginLockedSeconds($throttlePdo, $username, $clientIp) : 0;

    if ($lockedFor > 0) {
        $result = ['success' => false, 'error' => loginLockMessage($lockedFor)];
    } else {
        // 4. Attempt authentication
        $result = attemptLogin($username, $password);

        if (!$result['success'] && !empty($result['bad_credentials']) && $username !== '' && $password !== '') {
            recordLoginFailure($throttlePdo, $username, $clientIp);
            $lockedFor = loginLockedSeconds($throttlePdo, $username, $clientIp);
            if ($lockedFor > 0) {
                logActivity(null, 'LOGIN_LOCKED',
                    'Login locked for ' . LOGIN_LOCK_MINUTES . ' minutes after repeated failed attempts for "'
                    . loginThrottleKey($username) . '".', $clientIp);
                $result['error'] = loginLockMessage($lockedFor);
            } else {
                $left = loginAttemptsLeft($throttlePdo, $username);
                if ($left <= 2) {
                    $result['error'] .= ' You have ' . $left . ' attempt' . ($left === 1 ? '' : 's')
                        . ' left before login is locked for ' . LOGIN_LOCK_MINUTES . ' minutes.';
                }
            }
        } elseif ($result['success']) {
            clearLoginFailures($throttlePdo, [$username, $result['user']['username'], $result['user']['email']]);
        }
    }

    if ($result['success']) {
        // 4. Store user data in session (regenerates session ID inside)
        setSessionUser($result['user'], $result['permissions']);

        // 5. Log the login event
        logLogin((int)$result['user']['id'], $result['user']['username']);

        // 6. Redirect to intended page or dashboard
        $intended = $_SESSION['redirect_after_login'] ?? '';
        unset($_SESSION['redirect_after_login']);

        if (!empty($intended) && str_starts_with($intended, '/')) {
            // Only redirect to relative paths on this server
            header('Location: ' . $intended);
            exit;
        }

        redirect('pages/dashboard.php');

    } else {
        $error = $result['error'];
    }
}

// -------------------------------------------------------------------------
// Check for timeout/logout reason in query string
// -------------------------------------------------------------------------
$reason = get('reason');
$infoMessage = match ($reason) {
    'timeout' => 'Your session expired due to inactivity. Please log in again.',
    'logout'  => 'You have been logged out successfully.',
    default   => '',
};
// Set when an Administrator deactivated, archived or deleted this account mid-session.
if (!empty($_SESSION['login_notice'])) {
    $infoMessage = (string)$_SESSION['login_notice'];
    unset($_SESSION['login_notice']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login – <?= e(APP_NAME) ?></title>

    <!-- Bootstrap 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">

    <!-- Bootstrap Icons -->
    <link href="<?= asset('vendor/bootstrap-icons/font/bootstrap-icons.min.css') ?>"
          rel="stylesheet">

    <!-- HydroFilt styles -->
    <link href="<?= asset('css/app.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= asset('css/sjqibms-theme.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/sjqibms-theme.css') ?>" rel="stylesheet">
</head>
<body class="hf-login-body hf-login-page">

<div class="hf-login-wrapper">

    <!-- Left panel – branding -->
    <header class="hf-login-header">
        <a href="<?= e(url('index.php')) ?>" class="hf-login-header-brand" aria-label="HydroFilt home">
            <i class="bi bi-droplet-fill" aria-hidden="true"></i>
            <span><?= e(APP_NAME) ?></span>
        </a>
    </header>

    <!-- Right panel – login form -->
    <div class="hf-login-form-panel">
        <div class="hf-login-form-inner">

            <!-- Back to homepage -->
            <a href="<?= e(url('index.php')) ?>" class="hf-login-back" aria-label="Back to homepage">
                <i class="bi bi-arrow-left" aria-hidden="true"></i>
                <span>Back</span>
            </a>

            <!-- Mobile logo (shown only on small screens) -->
            <div class="hf-login-card-logo" aria-hidden="true">
                <i class="bi bi-droplet-fill"></i>
            </div>

            <h2 class="hf-login-heading">Login</h2>
            <p class="text-muted mb-4">Sign in to your account</p>

            <!-- Info message (timeout / logout) -->
            <?php if ($infoMessage): ?>
                <div class="alert alert-info alert-dismissible fade show" role="alert">
                    <i class="bi bi-info-circle me-2"></i><?= e($infoMessage) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <!-- Error message -->
            <?php if ($error): ?>
                <div class="alert alert-danger d-flex align-items-center gap-2" role="alert">
                    <i class="bi bi-exclamation-triangle-fill flex-shrink-0"></i>
                    <span><?= e($error) ?></span>
                </div>
            <?php endif; ?>

            <!-- Login form -->
            <form method="POST" action="<?= e(url('login.php')) ?>" novalidate
                  id="loginForm" autocomplete="off">
                <?= csrfField() ?>

                <!-- Username or email -->
                <div class="mb-3">
                    <label for="username" class="form-label fw-semibold">
                        Username or Email
                    </label>
                    <div class="input-group">
                        <span class="input-group-text hf-input-icon">
                            <i class="bi bi-person"></i>
                        </span>
                        <input type="text"
                               class="form-control hf-input <?= $error ? 'is-invalid' : '' ?>"
                               id="username"
                               name="username"
                               placeholder="Enter username or email"
                               autocomplete="off"
                               autofocus
                               required
                               maxlength="150">
                    </div>
                </div>

                <!-- Password -->
                <div class="mb-4">
                    <label for="password" class="form-label fw-semibold">
                        Password
                    </label>
                    <div class="input-group">
                        <span class="input-group-text hf-input-icon">
                            <i class="bi bi-lock"></i>
                        </span>
                        <input type="password"
                               class="form-control hf-input <?= $error ? 'is-invalid' : '' ?>"
                               id="password"
                               name="password"
                               placeholder="Enter your password"
                               autocomplete="off"
                               required>
                        <button class="btn btn-outline-secondary hf-password-toggle"
                                type="button"
                                id="togglePassword"
                                aria-label="Show/hide password"
                                tabindex="-1">
                            <i class="bi bi-eye" id="togglePasswordIcon"></i>
                        </button>
                    </div>
                </div>

                <!-- Submit -->
                <div class="d-grid">
                    <button type="submit"
                            class="btn hf-btn-primary btn-lg"
                            id="loginBtn">
                        <i class="bi bi-box-arrow-in-right me-2"></i>
                        Login
                    </button>
                </div>

                <div class="text-center mt-3">
                    Don't have an account?
                    <a href="<?= e(url('index.php?register=1')) ?>" class="text-decoration-none">Register here</a>
                </div>
            </form>

        </div>
    </div>

    <footer class="hf-login-footer">
        <?= e(APP_NAME) ?> &copy; 2026 <span aria-hidden="true">|</span> Barangay San Jose, Quirino, Isabela
    </footer>

</div><!-- /.hf-login-wrapper -->

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz"
        crossorigin="anonymous"></script>

<script>
(function () {
    'use strict';

    // Show/hide password toggle
    var toggleBtn  = document.getElementById('togglePassword');
    var passwordEl = document.getElementById('password');
    var iconEl     = document.getElementById('togglePasswordIcon');

    if (toggleBtn && passwordEl) {
        toggleBtn.addEventListener('click', function () {
            var isText = passwordEl.type === 'text';
            passwordEl.type = isText ? 'password' : 'text';
            iconEl.className = isText ? 'bi bi-eye' : 'bi bi-eye-slash';
            toggleBtn.setAttribute('aria-label', isText ? 'Show password' : 'Hide password');
        });
    }

    // Disable submit button while form is submitting (prevents double submit)
    var form     = document.getElementById('loginForm');
    var loginBtn = document.getElementById('loginBtn');

    if (form && loginBtn) {
        form.addEventListener('submit', function () {
            loginBtn.disabled = true;
            loginBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Signing in…';
        });
    }
})();
</script>

</body>
</html>
