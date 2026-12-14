<?php
/**
 * HydroFilt – Shared Page Header & Sidebar
 * File: includes/header.php
 *
 * Included at the top of every protected page AFTER the page's guard calls.
 * Expects the calling page to set $pageTitle before including this file.
 *
 * Dependencies: bootstrap.php must already be included.
 */

declare(strict_types=1);
require_once __DIR__ . '/alert_lifecycle.php';
require_once __DIR__ . '/system_status.php';
$systemStatus = sharedSystemStatus(getDB());

if (!isset($pageTitle)) {
    $pageTitle = APP_NAME;
}

$flashMessages = getFlash();
$navItems      = getSidebarNav();

// Determine current page script relative to root (for active-link highlight)
$currentScript = str_replace('\\', '/', $_SERVER['SCRIPT_FILENAME']);
$rootScript    = str_replace('\\', '/', ROOT_PATH) . '/';
$currentRel    = ltrim(str_replace($rootScript, '', $currentScript), '/');

// Helper: is this nav item active?
function isNavActive(string $itemUrl): bool
{
    global $currentRel;
    $rootScript = str_replace('\\', '/', ROOT_PATH) . '/';
    $itemRel    = ltrim(str_replace(BASE_URL, '', $itemUrl), '/');
    return $currentRel === $itemRel;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> – <?= e(APP_NAME) ?></title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">
    <link href="<?= asset('vendor/bootstrap-icons/font/bootstrap-icons.min.css') ?>"
          rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= asset('css/sjqibms-theme.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/sjqibms-theme.css') ?>" rel="stylesheet">
</head>
<body>

<!-- =========================================================
     TOP NAVBAR
     ========================================================= -->
<nav class="navbar hf-navbar fixed-top">
    <div class="container-fluid px-3">

        <!-- Sidebar toggle + brand -->
        <div class="d-flex align-items-center gap-2">
            <button class="btn btn-link text-white p-1 me-1 border-0"
                    type="button" id="sidebarToggle" aria-label="Toggle sidebar" aria-controls="hfSidebar">
                <i class="bi bi-list fs-4"></i>
            </button>
            <a class="d-flex align-items-center gap-2 text-decoration-none"
               href="<?= url('pages/dashboard.php') ?>">
                <span class="hf-brand-icon"><i class="bi bi-droplet-fill"></i></span>
                <span class="hf-brand-name"><?= e(APP_NAME) ?></span>
            </a>
        </div>

        <!-- Right: status dots + user dropdown -->
        <div class="d-flex align-items-center gap-3 ms-auto">

            <!-- Compact system status (hidden on xs) -->
            <div class="<?= $pageTitle === 'System Overview' ? 'd-none' : 'd-none d-md-flex' ?> align-items-center gap-3" id="navStatusBar">
                <span class="hf-status-pill" title="Device status">
                    <span class="hf-dot hf-dot--<?= systemStatusColor($systemStatus['device']) ?>" data-system-dot="device" id="navDotDevice"></span>
                    <span class="text-white-50 small d-none d-lg-inline">Device</span>
                </span>
                <span class="hf-status-pill" title="Wi-Fi status">
                    <span class="hf-dot hf-dot--<?= systemStatusColor($systemStatus['wifi']) ?>" data-system-dot="wifi" id="navDotWifi"></span>
                    <span class="text-white-50 small d-none d-lg-inline">Wi-Fi</span>
                </span>
                <span class="hf-status-pill" title="GSM status">
                    <span class="hf-dot hf-dot--<?= systemStatusColor($systemStatus['gsm']) ?>" data-system-dot="gsm" id="navDotGsm"></span>
                    <span class="text-white-50 small d-none d-lg-inline">GSM</span>
                </span>
            </div>

            <!-- User dropdown -->
            <div class="dropdown">
                <button class="btn btn-link text-white text-decoration-none dropdown-toggle
                               d-flex align-items-center gap-2 p-0"
                        type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="hf-avatar hf-avatar--sm">
                        <?= strtoupper(substr((string)sessionGet('full_name', 'U'), 0, 1)) ?>
                    </span>
                    <span class="d-none d-xl-inline small fw-semibold text-white">
                        <?= e((string)sessionGet('full_name', 'User')) ?>
                    </span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0 mt-2">
                    <li>
                        <div class="px-3 py-2 border-bottom">
                            <div class="fw-semibold text-dark lh-1 mb-1">
                                <?= e((string)sessionGet('full_name', '')) ?>
                            </div>
                            <div class="small text-muted">
                                @<?= e((string)sessionGet('username', '')) ?>
                            </div>
                            <span class="badge hf-role-badge mt-1">
                                <?= e(ucwords(str_replace('_', ' ', (string)sessionGet('role_name', '')))) ?>
                            </span>
                        </div>
                    </li>
                    <li>
                        <a class="dropdown-item py-2" href="<?= url('pages/account.php') ?>">
                            <i class="bi bi-person-circle me-2 text-primary"></i>My Account
                        </a>
                    </li>
                    <li><hr class="dropdown-divider my-1"></li>
                    <li>
                        <a class="dropdown-item py-2 text-danger" href="<?= url('logout.php') ?>">
                            <i class="bi bi-box-arrow-right me-2"></i>Logout
                        </a>
                    </li>
                </ul>
            </div>

        </div>
    </div>
</nav>

<!-- =========================================================
     LAYOUT WRAPPER
     ========================================================= -->
<div class="hf-wrapper">

<!-- =========================================================
     SIDEBAR
     ========================================================= -->
<aside class="hf-sidebar" id="hfSidebar">
    <div class="hf-sidebar-inner">

        <!-- User block -->
        <div class="hf-sidebar-user">
            <div class="d-flex align-items-center gap-2">
                <span class="hf-avatar hf-avatar--sm">
                    <?= strtoupper(substr((string)sessionGet('full_name', 'U'), 0, 1)) ?>
                </span>
                <div style="min-width:0">
                    <div class="hf-sidebar-user-name">
                        <?= e((string)sessionGet('full_name', '')) ?>
                    </div>
                    <div class="hf-sidebar-user-role">
                        <?= e(ucwords(str_replace('_', ' ', (string)sessionGet('role_name', '')))) ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Navigation list -->
        <ul class="hf-nav-list" id="sidebarNavList">

            <!-- Dashboard -->
            <?php if (hasPermission('view_dashboard')): ?>
            <li>
                <a href="<?= url('pages/dashboard.php') ?>"
                   class="hf-nav-link <?= $currentRel === 'pages/dashboard.php' ? 'active' : '' ?>">
                    <i class="bi bi-speedometer2 hf-nav-icon"></i>
                    <span>System Overview</span>
                </a>
            </li>
            <?php endif; ?>

            <!-- Real-Time Monitoring -->
            <?php if (hasPermission('view_monitoring')): ?>
            <li>
                <a href="<?= url('pages/monitoring.php') ?>"
                   class="hf-nav-link <?= $currentRel === 'pages/monitoring.php' ? 'active' : '' ?>">
                    <i class="bi bi-activity hf-nav-icon"></i>
                    <span>Live Monitoring</span>
                </a>
            </li>
            <?php endif; ?>

            <!-- Monitoring History -->
            <?php if (hasPermission('view_history')): ?>
            <li>
                <a href="<?= url('pages/history.php') ?>"
                   class="hf-nav-link <?= $currentRel === 'pages/history.php' ? 'active' : '' ?>">
                    <i class="bi bi-clock-history hf-nav-icon"></i>
                    <span>Reading History</span>
                </a>
            </li>
            <?php endif; ?>

            <!-- Alerts -->
            <?php if (hasPermission('view_alerts')): ?>
            <li>
                <a href="<?= url('pages/alerts.php') ?>"
                   class="hf-nav-link <?= $currentRel === 'pages/alerts.php' ? 'active' : '' ?>">
                    <i class="bi bi-bell hf-nav-icon"></i>
                    <span>Alerts &amp; Notifications</span>
                    <?php
                    // Show unread badge (fetched once)
                    try {
                        $pdo = getDB();
                        $ac = countActiveAlertConditions($pdo);
                        if ($ac > 0) {
                            echo '<span class="badge bg-danger rounded-pill ms-auto">'
                                 . (int)$ac . '</span>';
                        }
                    } catch (PDOException) { /* non-fatal */ }
                    ?>
                </a>
            </li>
            <?php endif; ?>

            <!-- Water Control -->
            <?php if (hasPermission('control_filtration')): ?>
            <li>
                <a href="<?= url('pages/filtration.php') ?>"
                   class="hf-nav-link <?= $currentRel === 'pages/filtration.php' ? 'active' : '' ?>">
                    <i class="bi bi-filter-circle hf-nav-icon"></i>
                    <span>Water Control</span>
                </a>
            </li>
            <?php endif; ?>

            <!-- Reports -->
            <?php if (hasRole(ROLE_ADMIN) && hasPermission('view_reports')): ?>
            <li>
                <a href="<?= url('pages/reports.php') ?>"
                   class="hf-nav-link <?= $currentRel === 'pages/reports.php' ? 'active' : '' ?>">
                    <i class="bi bi-file-earmark-bar-graph hf-nav-icon"></i>
                    <span>Reports</span>
                </a>
            </li>
            <?php endif; ?>

            <!-- ── Administration section ─────────────────────────── -->
            <?php if (hasRole(ROLE_ADMIN) && (hasPermission('manage_users') || hasPermission('manage_settings') || hasPermission('view_activity_logs'))): ?>
            <li class="hf-nav-section-label">Administration</li>
            <?php endif; ?>

            <!-- User Management -->
            <?php if (hasRole(ROLE_ADMIN) && hasPermission('manage_users')): ?>
            <li>
                <a href="<?= url('admin/users.php') ?>"
                   class="hf-nav-link <?= str_starts_with($currentRel, 'admin/users') ? 'active' : '' ?>">
                    <i class="bi bi-people hf-nav-icon"></i>
                    <span>User Management</span>
                </a>
            </li>
            <?php endif; ?>

            <?php if (hasRole(ROLE_ADMIN) && hasPermission('manage_settings')): ?>
            <li>
                <a href="<?= url('admin/settings.php') ?>" class="hf-nav-link <?= $currentRel === 'admin/settings.php' ? 'active' : '' ?>">
                    <i class="bi bi-gear hf-nav-icon"></i><span>Water Monitoring Settings</span>
                </a>
            </li>
            <?php endif; ?>

            <!-- Activity Logs -->
            <?php if (hasRole(ROLE_ADMIN) && hasPermission('view_activity_logs')): ?>
            <li>
                <a href="<?= url('admin/activity_logs.php') ?>"
                   class="hf-nav-link <?= $currentRel === 'admin/activity_logs.php' ? 'active' : '' ?>">
                    <i class="bi bi-journal-text hf-nav-icon"></i>
                    <span>Activity Logs</span>
                </a>
            </li>
            <?php endif; ?>

            <?php if (hasRole(ROLE_RESIDENT)): ?>
            <!-- Resident info notice in sidebar -->
            <li>
                <div style="padding:.75rem 1.25rem; margin:.25rem 0">
                    <div style="background:rgba(0,172,193,.12);border:1px solid rgba(0,172,193,.3);
                                border-radius:6px;padding:.6rem .85rem;font-size:.78rem;
                                color:rgba(176,196,222,.9);line-height:1.5">
                        <i class="bi bi-info-circle me-1" style="color:#00ACC1"></i>
                        You have <strong>Resident</strong> access.
                        Contact the barangay administrator for additional access.
                    </div>
                </div>
            </li>
            <?php endif; ?>

        </ul><!-- /.hf-nav-list -->

        <div class="hf-sidebar-footer hf-sidebar-branding">
            <svg class="hf-sidebar-wave" viewBox="0 0 260 90" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                <path d="M0 40 Q65 0 130 40 T260 40 V90 H0Z" fill="currentColor" opacity=".08" />
                <path d="M0 60 Q65 20 130 60 T260 60 V90 H0Z" fill="currentColor" opacity=".06" />
            </svg>
            <p class="hf-sidebar-motto">Healthy People<br>Stronger Communities</p>
            <div class="hf-sidebar-location">Barangay San Jose<br>Quirino, Isabela</div>
        </div>

    </div><!-- /.hf-sidebar-inner -->
</aside><!-- /.hf-sidebar -->

<!-- =========================================================
     MAIN CONTENT AREA
     ========================================================= -->
<main class="hf-main" id="hfMain">
    <div class="hf-content-inner">

        <!-- Page heading -->
        <div class="hf-page-header">
            <div>
                <h1 class="hf-page-title"><?= e($pageTitle) ?></h1>
            </div>
        </div>

        <!-- Flash messages -->
        <?php foreach ($flashMessages as $type => $messages): ?>
            <?php
            $alertClass = match ($type) {
                'success' => 'alert-success',
                'error'   => 'alert-danger',
                'warning' => 'alert-warning',
                default   => 'alert-info',
            };
            ?>
            <?php foreach ($messages as $msg): ?>
                <div class="alert <?= $alertClass ?> alert-dismissible fade show" role="alert">
                    <?= e($msg) ?>
                    <button type="button" class="btn-close"
                            data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <!-- ═══ PAGE CONTENT STARTS ═══ -->
