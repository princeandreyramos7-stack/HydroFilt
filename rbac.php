<?php
/**
 * HydroFilt – RBAC Route Map & Convenience Wrappers
 * File: includes/rbac.php
 *
 * Centralises the mapping of every application page to its required permission.
 * Also provides the page-level guard function used at the top of each page.
 *
 * Using a central map means permission requirements can be changed in ONE place
 * rather than hunting through individual page files.
 *
 * Dependencies: includes/auth.php (which already includes session + functions)
 */

declare(strict_types=1);

// ===========================================================================
// ROUTE → PERMISSION MAP
// ===========================================================================
// Keys are the script path relative to ROOT_PATH (normalised with forward slashes).
// Values are the permission slug that must be present in the user's session.
// A value of null means "login required but no specific permission check".
// ===========================================================================

const ROUTE_PERMISSIONS = [
    // --- General pages (all authenticated roles) ---
    'pages/dashboard.php'       => 'view_dashboard',
    'pages/monitoring.php'      => 'view_monitoring',
    'pages/history.php'         => 'view_history',
    'pages/alerts.php'          => 'view_alerts',
    'pages/filtration.php'      => 'control_filtration',
    'pages/reports.php'         => 'view_reports',
    'pages/account.php'         => 'manage_account',

    // --- Admin-only pages ---
    'admin/users.php'           => 'manage_users',
    'admin/users_add.php'       => 'manage_users',
    'admin/users_edit.php'      => 'manage_users',
    'admin/roles.php'           => 'manage_roles',
    'admin/settings.php'        => 'manage_settings',
    'admin/activity_logs.php'   => 'view_activity_logs',
];

// NOTE: Permission slugs must exactly match seed.sql:
//   view_dashboard, view_monitoring, view_history, view_alerts,
//   view_reports, export_reports, manage_account,
//   control_filtration, acknowledge_alerts,
//   manage_users, manage_roles, manage_settings, manage_sensors,
//   manage_notifications, view_activity_logs
//
// ROLE PERMISSION SUMMARY (4 roles):
//   admin              (Administrator / Barangay Captain)  — ALL 15 permissions
//   health_worker      (Barangay Health Worker)            — dashboard, monitoring, history, alerts, filtration, own account
//   barangay_official  (Barangay Official)                 — same operational access as Health Worker
//   resident           (Resident)                          — view_dashboard + view_monitoring + view_history + manage_account

// ===========================================================================
// ACTION → PERMISSION MAP
// ===========================================================================
// Used by POST handlers to guard individual actions within a page.
// Example: guardAction('export_reports') before generating a CSV.
// ===========================================================================

const ACTION_PERMISSIONS = [
    'export_report'        => 'export_reports',
    'start_filtration'     => 'control_filtration',
    'stop_filtration'      => 'control_filtration',
    'acknowledge_alert'    => 'acknowledge_alerts',
    'deactivate_user'      => 'manage_users',
    'activate_user'        => 'manage_users',
    'update_settings'      => 'manage_settings',
    'update_thresholds'    => 'manage_sensors',
    'update_notifications' => 'manage_notifications',
];

// ===========================================================================
// PAGE GUARD
// ===========================================================================

/**
 * Automatically guard the current page based on the ROUTE_PERMISSIONS map.
 *
 * Place this call near the top of any page that uses the central map:
 *   guardPage();
 *
 * If the page is not in the map, only login is required.
 * This is a convenience wrapper; you can also call requirePermission() directly.
 */
function guardPage(): void
{
    requireLogin();

    // Normalise the current script path relative to ROOT_PATH
    $scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_FILENAME']);
    $rootPath   = str_replace('\\', '/', ROOT_PATH);
    $relative   = ltrim(str_replace($rootPath . '/', '', $scriptPath), '/');

    if (isset(ROUTE_PERMISSIONS[$relative])) {
        $requiredPermission = ROUTE_PERMISSIONS[$relative];
        if ($requiredPermission !== null) {
            requirePermission($requiredPermission);
        }
    }
    // If not in map: login is sufficient (no specific permission required)
}

/**
 * Guard a specific action (e.g. a POST handler) using the ACTION_PERMISSIONS map.
 * Aborts with 403 if the user lacks the mapped permission.
 *
 * @param string $action  Key from ACTION_PERMISSIONS
 */
function guardAction(string $action): void
{
    requireLogin();

    if (!isset(ACTION_PERMISSIONS[$action])) {
        // Action not in map – only login needed
        return;
    }

    requirePermission(ACTION_PERMISSIONS[$action]);
}

// ===========================================================================
// SIDEBAR NAVIGATION BUILDER
// ===========================================================================
// The sidebar is now built directly in includes/header.php using hasPermission()
// for full control over grouping and sub-menus.
//
// getSidebarNav() is kept as a compatibility stub in case any older code
// calls it. It returns an empty array — header.php ignores it entirely.
// ===========================================================================

/** @deprecated  Use hasPermission() directly in header.php instead. */
function getSidebarNav(): array
{
    return [];
}
