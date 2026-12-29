<?php
/**
 * HydroFilt – 403 Unauthorized / Access Denied Page
 * File: unauthorized.php
 *
 * Displayed when a logged-in user tries to access a page or action
 * they do not have permission for. Called by showUnauthorized() in auth.php.
 *
 * HTTP 403 is set by the calling code before including this file.
 * This file does NOT set the status code itself to allow auth.php
 * to set it first and then include this.
 *
 * The optional global $_unauthorized_reason may contain a detail string
 * set by showUnauthorized() in auth.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

// If somehow called directly without being logged in, send to login
if (!isLoggedIn()) {
    redirect('login.php');
}

// Make sure the HTTP status code is set
if (http_response_code() !== 403) {
    http_response_code(403);
}

$reason = $GLOBALS['_unauthorized_reason'] ?? '';
$pageTitle = 'Access Denied';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>403 Access Denied – <?= e(APP_NAME) ?></title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">
    <link href="<?= asset('vendor/bootstrap-icons/font/bootstrap-icons.min.css') ?>"
          rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>" rel="stylesheet">
<link href="<?= asset('css/sjqibms-theme.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/sjqibms-theme.css') ?>" rel="stylesheet">
</head>
<body class="hf-login-body">

<div class="d-flex align-items-center justify-content-center min-vh-100 p-3">
    <div class="hf-error-card text-center">

        <!-- Icon -->
        <div class="hf-error-icon mb-3">
            <i class="bi bi-shield-lock-fill"></i>
        </div>

        <!-- Code -->
        <div class="hf-error-code">403</div>

        <!-- Heading -->
        <h1 class="hf-error-heading">Access Denied</h1>

        <!-- Message -->
        <p class="text-muted mb-2">
            You do not have permission to access this page.
        </p>

        <?php if ($reason): ?>
            <p class="text-muted small mb-4">
                <em><?= e($reason) ?></em>
            </p>
        <?php else: ?>
            <?php
            $roleName = sessionGet('role_name', '');
            $roleMsg  = match($roleName) {
                'resident'           => 'Resident accounts have limited view-only access. Contact the barangay administrator to request additional access.',
                'barangay_official'  => 'Barangay LGU Official accounts can view monitoring data and reports but cannot manage system settings or control filtration.',
                'health_worker'      => 'Barangay Health Worker accounts can access monitoring and filtration control but not system administration.',
                default              => 'If you believe this is a mistake, please contact the system administrator.',
            };
            ?>
            <p class="text-muted small mb-4">
                <?= e($roleMsg) ?>
            </p>
        <?php endif; ?>

        <!-- Logged-in user context -->
        <div class="hf-error-user-info mb-4">
            <span class="badge hf-role-badge fs-6">
                <?= e(ucwords(str_replace('_', ' ', sessionGet('role_name', '')))) ?>
            </span>
            <span class="text-muted small ms-2">
                Logged in as <strong><?= e(sessionGet('username', '')) ?></strong>
            </span>
        </div>

        <!-- Action buttons -->
        <div class="d-flex gap-2 justify-content-center flex-wrap">
            <a href="<?= url('pages/dashboard.php') ?>"
               class="btn hf-btn-primary">
                <i class="bi bi-house me-1"></i>Go to Dashboard
            </a>
            <button onclick="history.back()"
                    class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Go Back
            </button>
            <a href="<?= url('logout.php') ?>"
               class="btn btn-outline-danger">
                <i class="bi bi-box-arrow-right me-1"></i>Logout
            </a>
        </div>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc4s9bIOgUxi8T/jzmg3yWvmBm4sHEtqBqwAZpVq1fzp"
        crossorigin="anonymous"></script>
</body>
</html>
