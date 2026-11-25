<?php
/**
 * HydroFilt – Activity Logging
 * File: includes/activity_log.php
 *
 * Single function to insert an audit record into activity_logs.
 * Called from auth.php (login/logout), user management pages,
 * filtration control, settings pages, etc.
 *
 * Dependencies: config/database.php, includes/functions.php
 */

declare(strict_types=1);

/**
 * Insert one row into activity_logs.
 *
 * @param int|null $userId      The user who performed the action (null = system)
 * @param string   $action      Uppercase action slug, e.g. 'LOGIN', 'CREATE_USER'
 * @param string   $description Human-readable detail (max ~65 535 chars, stored as TEXT)
 * @param string|null $ip       Client IP address. If null, auto-detected via getClientIp()
 */
function logActivity(
    ?int    $userId,
    string  $action,
    string  $description = '',
    ?string $ip = null
): void {
    try {
        $pdo  = getDB();
        $stmt = $pdo->prepare('
            INSERT INTO activity_logs (user_id, action, description, ip_address, created_at)
            VALUES (:user_id, :action, :description, :ip, NOW())
        ');
        $stmt->execute([
            ':user_id'     => $userId,
            ':action'      => strtoupper(trim($action)),
            ':description' => trim($description),
            ':ip'          => $ip ?? getClientIp(),
        ]);
    } catch (PDOException $e) {
        // Logging must never crash the application.
        // Record the failure to the PHP error log only.
        error_log('[HydroFilt] Failed to write activity log: ' . $e->getMessage());
    }
}

// ===========================================================================
// PREDEFINED LOG HELPERS
// ===========================================================================
// These are thin wrappers that standardise the action slug and description
// so every call site produces consistent records.
// ===========================================================================

function logLogin(int $userId, string $username): void
{
    logActivity($userId, 'LOGIN', "{$username} logged in successfully.");
}

function logLogout(int $userId, string $username): void
{
    logActivity($userId, 'LOGOUT', "{$username} logged out.");
}

function logCreateUser(int $actorId, string $actorName, string $newUsername, string $roleName): void
{
    logActivity($actorId, 'CREATE_USER',
        "{$actorName} created user '{$newUsername}' with role '{$roleName}'.");
}

function logUpdateUser(int $actorId, string $actorName, string $targetUsername, string $changes): void
{
    logActivity($actorId, 'UPDATE_USER',
        "{$actorName} updated user '{$targetUsername}'. Changes: {$changes}");
}

function logDeactivateUser(int $actorId, string $actorName, string $targetUsername): void
{
    logActivity($actorId, 'DEACTIVATE_USER',
        "{$actorName} deactivated user '{$targetUsername}'.");
}

function logActivateUser(int $actorId, string $actorName, string $targetUsername): void
{
    logActivity($actorId, 'ACTIVATE_USER',
        "{$actorName} re-activated user '{$targetUsername}'.");
}

function logChangePassword(int $userId, string $username, bool $selfChange = true): void
{
    $who = $selfChange ? "{$username} changed their own password." : "Admin changed password for '{$username}'.";
    logActivity($userId, 'CHANGE_PASSWORD', $who);
}

function logUpdateSettings(int $userId, string $username, string $settingKey, string $oldVal, string $newVal): void
{
    logActivity($userId, 'CHANGE_SETTINGS',
        "{$username} changed setting '{$settingKey}' from '{$oldVal}' to '{$newVal}'.");
}

function logStartFiltration(int $userId, string $username, string $triggerType = 'manual'): void
{
    logActivity($userId, 'START_FILTRATION',
        "{$username} started the water pump ({$triggerType}).");
}

function logStopFiltration(int $userId, string $username, string $triggerType = 'manual'): void
{
    logActivity($userId, 'STOP_FILTRATION',
        "{$username} stopped the water pump ({$triggerType}).");
}

function logAcknowledgeAlert(int $userId, string $username, int $alertId, string $alertType): void
{
    logActivity($userId, 'ACKNOWLEDGE_ALERT',
        "{$username} acknowledged alert #{$alertId} ({$alertType}).");
}

function logExportReport(int $userId, string $username, string $reportType, string $dateRange = ''): void
{
    $detail = $dateRange ? " for {$dateRange}" : '';
    logActivity($userId, 'EXPORT_REPORT',
        "{$username} exported {$reportType} report{$detail}.");
}

function logInviteUser(int $adminId, string $adminName, string $roleName, string $emailHint = ''): void
{
    $hint = $emailHint ? " (for {$emailHint})" : '';
    logActivity($adminId, 'INVITE_USER',
        "{$adminName} created an invitation for role '{$roleName}'{$hint}.");
}

function logRevokeInvitation(int $adminId, string $adminName, int $inviteId): void
{
    logActivity($adminId, 'REVOKE_INVITATION',
        "{$adminName} revoked invitation #{$inviteId}.");
}

function logRegisterViaInvite(int $userId, string $username, string $roleName): void
{
    logActivity($userId, 'REGISTER_INVITE',
        "'{$username}' registered via invitation (role: {$roleName}). Pending admin approval.");
}

function logApproveUser(int $adminId, string $adminName, int $targetUserId, string $targetUsername): void
{
    logActivity($adminId, 'APPROVE_USER',
        "{$adminName} approved registration of user '{$targetUsername}' (id={$targetUserId}).");
}

function logRejectUser(int $adminId, string $adminName, int $targetUserId, string $targetUsername): void
{
    logActivity($adminId, 'REJECT_USER',
        "{$adminName} rejected registration of user '{$targetUsername}' (id={$targetUserId}).");
}
