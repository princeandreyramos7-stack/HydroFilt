<?php
/**
 * HydroFilt – User Management
 * File: users.php  (accessed via admin/users.php stub)
 *
 * Admin-only user administration with public-registration approval.
 *
 * POST actions handled here:
 *   activate, deactivate   — toggle is_active on existing users
 *   approve, reject        — process pending registrations
 *   invite                 — generate a new invitation token
 *   revoke_invite          — mark an invitation as revoked
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requireRole(ROLE_ADMIN);
requirePermission('manage_users');

$pdo       = getDB();
$currentId = (int)sessionGet('user_id');
$adminName = (string)sessionGet('username', '');
$registrationUrl = url('register.php');
$generatedInvite = null; // Legacy invitation UI is disabled below.
$generatedCode = $_SESSION['generated_registration_code'] ?? null;
unset($_SESSION['generated_registration_code']);
$inviteModalError = '';
$approvalRoles = $pdo->query(
    'SELECT id, name, display_name
     FROM roles
     WHERE name IN ("health_worker", "barangay_official")
     ORDER BY id'
)->fetchAll();

// -- Archive support: add users.archived_at automatically if this database
// does not have it yet (e.g. the live server's copy of the database).
$hasArchive = false;
try {
    $pdo->query('SELECT archived_at FROM users LIMIT 0');
    $hasArchive = true;
} catch (PDOException $e) {
    if ($e->getCode() !== '42S22') {
        throw $e;
    }
    try {
        $pdo->exec('ALTER TABLE users
            ADD COLUMN archived_at TIMESTAMP NULL DEFAULT NULL AFTER account_status,
            ADD KEY idx_users_archived_at (archived_at)');
        $hasArchive = true;
    } catch (PDOException) {
        // No ALTER privilege: archive actions stay hidden; everything else works.
    }
}

function userRoleLabel(string $roleName, string $fallback): string
{
    return match ($roleName) {
        'admin'              => 'Administrator',
        'health_worker'      => 'Health Worker',
        'barangay_official'  => 'Barangay Official',
        default              => $fallback,
    };
}

// ============================================================
// POST HANDLER
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = post('action');

    if ($action === 'generate_registration_code') {
        $expiryHours = (int)post('expiry_hours', '72');
        $maxUses = (int)post('max_uses', '1');
        $allowedExpiries = [24, 48, 72, 168, 336, 720];

        if (!in_array($expiryHours, $allowedExpiries, true) || $maxUses < 1 || $maxUses > 100) {
            setFlash('error', 'Select a valid expiration period and use limit.');
            redirect('admin/users.php');
        }

        $rawCode = strtoupper(bin2hex(random_bytes(16)));
        $expiresAt = date('Y-m-d H:i:s', time() + ($expiryHours * 3600));
        $stmt = $pdo->prepare(
            'INSERT INTO user_invitations
                (token_hash, role_id, invited_by, email_hint, status, max_uses, use_count, expires_at)
             VALUES (:token_hash, NULL, :invited_by, NULL, "pending", :max_uses, 0, :expires_at)'
        );
        $stmt->execute([
            ':token_hash' => hash('sha256', $rawCode),
            ':invited_by' => $currentId,
            ':max_uses' => $maxUses,
            ':expires_at' => $expiresAt,
        ]);
        $codeId = (int)$pdo->lastInsertId();
        logActivity($currentId, 'REGISTRATION_CODE_CREATE', "{$adminName} generated registration code #{$codeId}.");
        $_SESSION['generated_registration_code'] = [
            'code' => $rawCode,
            'expires_at' => $expiresAt,
            'max_uses' => $maxUses,
        ];
        redirect('admin/users.php');
    }

    if ($action === 'revoke_registration_code') {
        $codeId = (int)post('code_id');
        $stmt = $pdo->prepare(
            'UPDATE user_invitations SET status = "revoked"
             WHERE id = :id AND role_id IS NULL AND status = "pending"'
        );
        $stmt->execute([':id' => $codeId]);
        if ($stmt->rowCount() === 1) {
            logActivity($currentId, 'REGISTRATION_CODE_REVOKE', "{$adminName} revoked registration code #{$codeId}.");
            setFlash('success', "Registration code #{$codeId} revoked.");
        } else {
            setFlash('error', 'Registration code is unavailable or no longer active.');
        }
        redirect('admin/users.php');
    }

    if (in_array($action, ['invite', 'revoke_invite'], true)) {
        setFlash('error', 'The legacy role-specific invitation workflow is no longer available.');
        redirect('admin/users.php');
    }

    // ── Activate / Deactivate ─────────────────────────────────────────────
    if (in_array($action, ['activate', 'deactivate'], true)) {
        $targetId = (int)post('target_user_id');

        if ($targetId <= 0) {
            setFlash('error', 'Invalid user ID.'); redirect('admin/users.php');
        }

        $uRow = $pdo->prepare('SELECT id, username, is_active, role_id FROM users WHERE id = :id');
        $uRow->execute([':id' => $targetId]);
        $targetUser = $uRow->fetch();

        if (!$targetUser) {
            setFlash('error', 'User not found.'); redirect('admin/users.php');
        }

        if ($action === 'deactivate') {
            if ($targetId === $currentId) {
                setFlash('error', 'You cannot deactivate your own account.'); redirect('admin/users.php');
            }
            if ((int)$targetUser['role_id'] === 1) {
                $cnt = $pdo->query('SELECT COUNT(*) FROM users WHERE role_id=1 AND is_active=1')->fetchColumn();
                if ((int)$cnt <= 1) {
                    setFlash('error', 'Cannot deactivate the last active Administrator.'); redirect('admin/users.php');
                }
            }
            $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :id')->execute([':id' => $targetId]);
            logDeactivateUser($currentId, $adminName, $targetUser['username']);
            setFlash('success', "'{$targetUser['username']}' deactivated.");
        } else {
            $activateSql = 'UPDATE users SET is_active = 1 WHERE id = :id'
                . ($hasArchive ? ' AND archived_at IS NULL' : '');
            $activate = $pdo->prepare($activateSql);
            $activate->execute([':id' => $targetId]);
            if ($activate->rowCount() === 0) {
                setFlash('error', "'{$targetUser['username']}' is archived. Restore the account first.");
                redirect('admin/users.php');
            }
            logActivateUser($currentId, $adminName, $targetUser['username']);
            setFlash('success', "'{$targetUser['username']}' re-activated.");
        }
        redirect('admin/users.php');
    }

    // ── Archive / Restore / Delete ────────────────────────────────────────
    if (in_array($action, ['archive', 'restore', 'delete'], true)) {
        $targetId = (int)post('target_user_id');
        $returnStatus = in_array(post('return_status'), ['all', 'active', 'inactive', 'archived'], true)
            ? post('return_status') : 'all';
        $returnTo = 'admin/users.php' . ($returnStatus !== 'all' ? '?status=' . $returnStatus : '');

        if (!$hasArchive && $action !== 'delete') {
            setFlash('error', 'Archiving is not available on this database.'); redirect($returnTo);
        }
        if ($targetId <= 0) {
            setFlash('error', 'Invalid user ID.'); redirect($returnTo);
        }
        if ($targetId === $currentId) {
            setFlash('error', 'You cannot ' . $action . ' your own account.'); redirect($returnTo);
        }

        $uRow = $pdo->prepare('SELECT id, username, full_name, is_active, role_id'
            . ($hasArchive ? ', archived_at' : ', NULL AS archived_at')
            . ' FROM users WHERE id = :id');
        $uRow->execute([':id' => $targetId]);
        $targetUser = $uRow->fetch();
        if (!$targetUser) {
            setFlash('error', 'User not found.'); redirect($returnTo);
        }
        $username = $targetUser['username'];

        // Never remove the last active Administrator.
        if ($action !== 'restore' && (int)$targetUser['role_id'] === 1 && (bool)$targetUser['is_active']) {
            $cnt = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE role_id = 1 AND is_active = 1')->fetchColumn();
            if ($cnt <= 1) {
                setFlash('error', 'Cannot ' . $action . ' the last active Administrator.'); redirect($returnTo);
            }
        }

        if ($action === 'archive') {
            if ($targetUser['archived_at'] !== null) {
                setFlash('error', "'{$username}' is already archived."); redirect($returnTo);
            }
            $pdo->prepare('UPDATE users SET is_active = 0, archived_at = NOW() WHERE id = :id')
                ->execute([':id' => $targetId]);
            logActivity($currentId, 'ARCHIVE_USER', "{$adminName} archived user '{$username}'.");
            setFlash('success', "'{$username}' archived. The account can no longer sign in. View it under Status → Archived.");
            redirect($returnTo);
        }

        if ($action === 'restore') {
            $pdo->prepare('UPDATE users SET archived_at = NULL WHERE id = :id')
                ->execute([':id' => $targetId]);
            logActivity($currentId, 'RESTORE_USER', "{$adminName} restored archived user '{$username}'.");
            setFlash('success', "'{$username}' restored as Inactive. Click Activate to let them sign in again.");
            redirect($returnTo);
        }

        // Delete permanently. Records this user created (logs, commands, alerts)
        // are kept; their user link becomes empty (ON DELETE SET NULL).
        try {
            $pdo->beginTransaction();
            // Registration codes block deletion (ON DELETE RESTRICT): hand them to the acting admin.
            $pdo->prepare('UPDATE user_invitations SET invited_by = :me WHERE invited_by = :id')
                ->execute([':me' => $currentId, ':id' => $targetId]);
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $targetId]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('User delete failed: ' . $e->getMessage());
            setFlash('error', "'{$username}' could not be deleted. Archive the account instead.");
            redirect($returnTo);
        }
        logActivity($currentId, 'DELETE_USER', "{$adminName} permanently deleted user '{$username}' ({$targetUser['full_name']}).");
        setFlash('success', "'{$username}' permanently deleted.");
        redirect($returnTo);
    }

    // ── Approve pending registration ──────────────────────────────────────
    if ($action === 'approve') {
        $targetId = (int)post('target_user_id');
        $roleId = (int)post('role_id');
        $allowedRoleIds = array_map('intval', array_column($approvalRoles, 'id'));

        if (!in_array($roleId, $allowedRoleIds, true)) {
            setFlash('error', 'Select a valid Health Worker or Barangay Official role.');
            redirect('admin/users.php');
        }

        $uRow = $pdo->prepare('SELECT id, username, account_status FROM users WHERE id = :id');
        $uRow->execute([':id' => $targetId]);
        $u = $uRow->fetch();

        if (!$u || $u['account_status'] !== 'pending') {
            setFlash('error', 'Invalid or already-processed user.'); redirect('admin/users.php');
        }

        $pdo->prepare(
            'UPDATE users
             SET role_id = :role_id, is_active = 1, account_status = "active"
             WHERE id = :id AND account_status = "pending"'
        )->execute([':role_id' => $roleId, ':id' => $targetId]);

        logApproveUser($currentId, $adminName, $targetId, $u['username']);
        setFlash('success', "Registration for '{$u['username']}' approved. They can now log in.");
        redirect('admin/users.php');
    }

    // ── Reject pending registration ───────────────────────────────────────
    if ($action === 'reject') {
        $targetId = (int)post('target_user_id');
        $uRow = $pdo->prepare('SELECT id, username, account_status FROM users WHERE id = :id');
        $uRow->execute([':id' => $targetId]);
        $u = $uRow->fetch();

        if (!$u || $u['account_status'] !== 'pending') {
            setFlash('error', 'Invalid or already-processed user.'); redirect('admin/users.php');
        }

        $pdo->prepare(
            'UPDATE users SET is_active = 0, account_status = "rejected" WHERE id = :id'
        )->execute([':id' => $targetId]);

        logRejectUser($currentId, $adminName, $targetId, $u['username']);
        setFlash('success', "Registration for '{$u['username']}' rejected.");
        redirect('admin/users.php');
    }

    // ── Generate invitation ───────────────────────────────────────────────
    if ($action === 'invite') {
        $invRoleId   = (int)post('inv_role_id');
        $invEmail    = sanitizeString(post('inv_email'));
        $invMethod   = post('inv_method', 'shared');
        $invExpiry   = (int)post('inv_expiry_hours', '72'); // default 72 h
        $invMaxUses  = (int)post('inv_max_uses', '5');

        // Only allow roles currently defined by HydroFilt.
        if (!in_array($invRoleId, [1, 2, 3], true)) {
            setFlash('error', 'Invalid invitation role.');
            redirect('admin/users.php');
        }

        if (!in_array($invMethod, ['email', 'shared'], true)) {
            setFlash('error', 'Invalid invitation method.');
            redirect('admin/users.php');
        }

        if ($invMethod === 'email') {
            if ($invEmail === '' || !isValidEmail($invEmail)) {
                setFlash('error', 'A valid email address is required to send an invitation by email.');
            } else {
                setFlash('error', 'Email delivery is not configured. Use Generate Link, or configure a project email delivery service first.');
            }
            redirect('admin/users.php');
        }

        if ($invExpiry < 1 || $invExpiry > 720) $invExpiry = 72;
        if ($invMaxUses < 1 || $invMaxUses > 100) {
            $inviteModalError = 'Maximum Registrations must be between 1 and 100.';
        }

        // Generate a cryptographically secure 32-byte raw token
        $rawToken  = bin2hex(random_bytes(32));       // 64-char hex
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + $invExpiry * 3600);

        $emailHint = null;

        try {
            if ($inviteModalError !== '') {
                throw new InvalidArgumentException($inviteModalError);
            }
            $pdo->prepare('
                INSERT INTO user_invitations
                    (token_hash, role_id, invited_by, email_hint, max_uses, use_count, expires_at)
                VALUES
                    (:hash, :role_id, :inv_by, :email, :max_uses, 0, :expires)
            ')->execute([
                ':hash'    => $tokenHash,
                ':role_id' => $invRoleId,
                ':inv_by'  => $currentId,
                ':email'   => $emailHint,
                ':max_uses'=> $invMaxUses,
                ':expires' => $expiresAt,
            ]);

            // Get role display name for the success message
            $roleRow = $pdo->prepare('SELECT name, display_name FROM roles WHERE id = :id');
            $roleRow->execute([':id' => $invRoleId]);
            $invitedRole = $roleRow->fetch();
            $roleName = $invitedRole
                ? userRoleLabel($invitedRole['name'], $invitedRole['display_name'])
                : 'Unknown';

            logInviteUser($currentId, $adminName, $roleName, $invEmail);

            $generatedInvite = [
                'url'       => BASE_URL . 'register.php?token=' . $rawToken,
                'role'      => $roleName,
                'expires_at'=> $expiresAt,
                'max_uses'  => $invMaxUses,
                'use_count' => 0,
            ];

        } catch (Throwable $e) {
            error_log('[HydroFilt] invite create: ' . $e->getMessage());
            if ($inviteModalError === '') {
                $inviteModalError = 'Failed to create invitation. Please try again.';
            }
        }
    }

    // ── Revoke invitation ─────────────────────────────────────────────────
    if ($action === 'revoke_invite') {
        $invId = (int)post('invite_id');
        $pdo->prepare(
            'UPDATE user_invitations SET status = "revoked" WHERE id = :id AND status = "pending"'
        )->execute([':id' => $invId]);
        logRevokeInvitation($currentId, $adminName, $invId);
        setFlash('success', "Invitation #{$invId} revoked.");
        redirect('admin/users.php');
    }
}

// ============================================================
// READ DATA
// ============================================================

// Auto-expire old invitations (only if table exists)
try {
    $tblExists = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_invitations'"
    )->fetchColumn() > 0;

    if ($tblExists) {
        $pdo->prepare(
            'UPDATE user_invitations SET status = "expired"
             WHERE status = "pending" AND expires_at < NOW()'
        )->execute();
    }
} catch (PDOException) {}

// -- Check whether account_status exists (added by migration_invitations.sql).
// Probe the column directly instead of reading information_schema.COLUMNS.
// MariaDB 10.4.32 on this installation crashes inside its column-grant code
// while evaluating the information_schema query, terminating the server.
$hasAccountStatus = false;
try {
    $pdo->query('SELECT account_status FROM users LIMIT 0');
    $hasAccountStatus = true;
} catch (PDOException $e) {
    // A missing optional migration column is the only expected failure.
    // Surface connection, corruption, permission, and all other DB errors.
    if ($e->getCode() !== '42S22') {
        throw $e;
    }
}

// -- Pending registrations (only when column exists)
$pendingUsers = [];
if ($hasAccountStatus) {
    try {
        $pendingUsers = $pdo->query(
            'SELECT u.id, u.full_name, u.email, u.username, u.contact_number,
                    u.designation, u.created_at, u.account_status
             FROM   users u
             WHERE  u.account_status = "pending"
             ORDER  BY u.created_at ASC'
        )->fetchAll();
    } catch (PDOException) {}
}

// -- Active/inactive users
$search       = sanitizeString(get('search'));
$filterRole   = (int)get('role', '0');
$filterStatus = get('status', 'all');

// Exclude pending accounts from the main list only if the column exists
$where  = $hasAccountStatus ? ["u.account_status != 'pending'"] : ['1=1'];
$params = [];

if ($search !== '') {
    $searchValue = '%' . $search . '%';
    $where[] = '(u.username LIKE :search_username
                 OR u.full_name LIKE :search_name
                 OR u.email LIKE :search_email)';
    $params[':search_username'] = $searchValue;
    $params[':search_name']     = $searchValue;
    $params[':search_email']    = $searchValue;
}
if ($filterRole > 0) {
    $where[]             = 'u.role_id = :role_id';
    $params[':role_id'] = $filterRole;
}
if (!in_array($filterStatus, ['all', 'active', 'inactive', 'archived'], true)) {
    $filterStatus = 'all';
}
if ($filterStatus === 'archived') {
    $where[] = $hasArchive ? 'u.archived_at IS NOT NULL' : '0=1';
} else {
    // Archived accounts only appear under Status → Archived.
    if ($hasArchive) $where[] = 'u.archived_at IS NULL';
    if ($filterStatus === 'active') {
        $where[] = 'u.is_active = 1';
    } elseif ($filterStatus === 'inactive') {
        $where[] = 'u.is_active = 0';
    }
}
$archivedCount = $hasArchive
    ? (int)$pdo->query('SELECT COUNT(*) FROM users WHERE archived_at IS NOT NULL')->fetchColumn()
    : 0;

$whereSql  = implode(' AND ', $where);
$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE {$whereSql}");
$cntStmt->execute($params);
$totalRows = (int)$cntStmt->fetchColumn();

$pg     = paginate($totalRows);
$offset = $pg['offset'];

$listStmt = $pdo->prepare("
    SELECT u.id, u.username, u.full_name, u.email,
           u.is_active,
           " . ($hasAccountStatus ? 'u.account_status,' : '"active" AS account_status,') . "
           u.last_login_at, u.created_at,
           " . ($hasArchive ? 'u.archived_at,' : 'NULL AS archived_at,') . "
           r.display_name AS role_display, r.name AS role_name
    FROM   users u
    JOIN   roles r ON u.role_id = r.id
    WHERE  {$whereSql}
    ORDER  BY u.id ASC
    LIMIT  :lim OFFSET :off
");
foreach ($params as $k => $v) { $listStmt->bindValue($k, $v); }
$listStmt->bindValue(':lim', $pg['limit'],  PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset,       PDO::PARAM_INT);
$listStmt->execute();
$users = $listStmt->fetchAll();

// -- Roles for dropdowns
$roles = $pdo->query('SELECT id, name, display_name FROM roles ORDER BY id')->fetchAll();

// -- Recent invitations (last 20, only if table exists)
$invitations = [];
$registrationCodes = [];
try {
    // Check table exists before querying
    $tblCheck = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'user_invitations'"
    );
    if ((int)$tblCheck->fetchColumn() > 0) {
        $registrationCodes = $pdo->query('
            SELECT i.id, i.status, i.expires_at, i.created_at,
                   i.max_uses, i.use_count, u.username AS created_by
            FROM user_invitations i
            JOIN users u ON u.id = i.invited_by
            WHERE i.role_id IS NULL
            ORDER BY i.created_at DESC
            LIMIT 20
        ')->fetchAll();
        $invitations = $pdo->query('
            SELECT i.id, i.status, i.expires_at, i.created_at,
                   i.email_hint, i.token_hash, i.max_uses, i.use_count,
                   r.display_name AS role_display, r.name AS role_name,
                   u.username AS invited_by_name,
                   ub.username AS used_by_name
            FROM   user_invitations i
            JOIN   roles r ON r.id = i.role_id
            JOIN   users  u ON u.id = i.invited_by
            LEFT   JOIN users ub ON ub.id = i.used_by
            ORDER  BY i.created_at DESC
            LIMIT  20
        ')->fetchAll();
    }
} catch (PDOException) {}

$pageTitle = 'User Management';
include __DIR__ . '/includes/header.php';
?>

<?php if (!empty($pendingUsers)): ?>
<section class="card hf-card mb-4" aria-labelledby="pendingRegistrationsTitle">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex align-items-start justify-content-between gap-3 mb-3">
            <div>
                <h2 class="h5 fw-bold text-primary mb-1" id="pendingRegistrationsTitle">Pending Registrations</h2>
                <p class="small text-muted mb-0">Review applicants before allowing them to access HydroFilt.</p>
            </div>
            <span class="badge bg-warning text-dark rounded-pill"><?= count($pendingUsers) ?></span>
        </div>

        <div class="table-responsive">
            <table class="table hf-table align-middle mb-0">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Position / Designation</th>
                        <th>Date Registered</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pendingUsers as $pu): ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($pu['full_name']) ?></div>
                            <div class="small text-muted">@<?= e($pu['username']) ?></div>
                        </td>
                        <td class="small"><?= e($pu['email']) ?></td>
                        <td class="small">
                            <div><?= e($pu['designation'] ?: 'Not specified') ?></div>
                        </td>
                        <td class="small text-muted text-nowrap"><?= e(formatDate($pu['created_at'], 'M d, Y')) ?></td>
                        <td class="text-end text-nowrap">
                            <button type="button" class="btn btn-sm btn-success"
                                    data-bs-toggle="modal" data-bs-target="#approveUserModal"
                                    data-user-id="<?= (int)$pu['id'] ?>"
                                    data-user-name="<?= e($pu['full_name']) ?>">
                                Approve
                            </button>
                            <form method="POST" action="<?= e(url('admin/users.php')) ?>" class="d-inline ms-1"
                                  onsubmit="return confirm('Reject registration for <?= e($pu['full_name']) ?>? This account will not be allowed to log in.')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="reject">
                                <input type="hidden" name="target_user_id" value="<?= (int)$pu['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="card hf-card mb-4">
    <div class="card-body p-3 p-md-4 border-bottom">
        <form method="GET" action="<?= e(url('admin/users.php')) ?>" class="row g-2 align-items-end">
            <div class="col-12 col-lg">
                <label for="userSearch" class="form-label small fw-semibold mb-1">Search</label>
                <input type="search" name="search" id="userSearch" class="form-control hf-input"
                       placeholder="Search name, username, or email..." value="<?= e($search) ?>">
            </div>
            <div class="col-6 col-md-4 col-lg-auto">
                <label for="userRoleFilter" class="form-label small fw-semibold mb-1">Role</label>
                <select name="role" id="userRoleFilter" class="form-select hf-input">
                    <option value="0">All roles</option>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= (int)$r['id'] ?>" <?= $filterRole === (int)$r['id'] ? 'selected' : '' ?>>
                            <?= e(userRoleLabel($r['name'], $r['display_name'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-auto">
                <label for="userStatusFilter" class="form-label small fw-semibold mb-1">Status</label>
                <select name="status" id="userStatusFilter" class="form-select hf-input">
                    <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>All statuses</option>
                    <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    <?php if ($hasArchive): ?>
                        <option value="archived" <?= $filterStatus === 'archived' ? 'selected' : '' ?>>Archived (<?= $archivedCount ?>)</option>
                    <?php endif; ?>
                </select>
            </div>
            <div class="col-12 col-md-auto d-flex gap-2">
                <button type="submit" class="btn hf-btn-primary">Filter</button>
                <button type="button" class="btn btn-outline-secondary text-nowrap"
                        data-bs-toggle="modal" data-bs-target="#registrationCodeModal">
                    <i class="bi bi-key me-1"></i>Registration Code
                </button>
                <?php if ($search !== '' || $filterRole > 0 || $filterStatus !== 'all'): ?>
                    <a href="<?= e(url('admin/users.php')) ?>" class="btn btn-outline-secondary">Clear</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover hf-table align-middle mb-0">
            <thead>
                <tr>
                    <th>User</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Last Login</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($users)): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No users found.</td></tr>
            <?php else: ?>
                <?php foreach ($users as $u): ?>
                    <tr class="<?= !(bool)$u['is_active'] ? 'table-light text-muted' : '' ?>">
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <span class="hf-avatar hf-avatar--sm"><?= strtoupper(substr($u['full_name'], 0, 1)) ?></span>
                                <div class="min-w-0">
                                    <div class="fw-semibold"><?= e($u['full_name']) ?></div>
                                    <div class="small text-muted text-break">@<?= e($u['username']) ?> · <?= e($u['email']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td><span class="badge hf-role-badge"><?= e(userRoleLabel($u['role_name'], $u['role_display'])) ?></span></td>
                        <td>
                            <?php if ($u['archived_at'] !== null): ?>
                                <span class="badge bg-dark" title="Archived <?= e(formatDate($u['archived_at'], 'M d, Y')) ?>">Archived</span>
                            <?php elseif ((bool)$u['is_active']): ?>
                                <span class="badge bg-success">Active</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-muted text-nowrap"><?= e(formatDate($u['last_login_at'], 'M d, Y')) ?></td>
                        <td class="text-end">
                            <?php if ((int)$u['id'] === $currentId): ?>
                                <span class="small text-muted">Current account</span>
                            <?php else:
                                $uName = e($u['username']);
                                $isArchived = $u['archived_at'] !== null;
                            ?>
                                <div class="hf-user-actions">
                                    <?php if (!$isArchived): ?>
                                        <form method="POST" action="<?= e(url('admin/users.php')) ?>"
                                              onsubmit="return confirm('<?= (bool)$u['is_active'] ? 'Deactivate' : 'Activate' ?> this user\'s access to HydroFilt?')">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">
                                            <?php if ((bool)$u['is_active']): ?>
                                                <input type="hidden" name="action" value="deactivate">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Deactivate</button>
                                            <?php else: ?>
                                                <input type="hidden" name="action" value="activate">
                                                <button type="submit" class="btn btn-sm btn-outline-success">Activate</button>
                                            <?php endif; ?>
                                        </form>
                                        <?php if ($hasArchive): ?>
                                            <form method="POST" action="<?= e(url('admin/users.php')) ?>"
                                                  onsubmit="return confirm('Archive @<?= $uName ?>?\n\nThe account will be hidden from the list and will not be able to sign in. You can restore it later under Status → Archived.')">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">
                                                <input type="hidden" name="return_status" value="<?= e($filterStatus) ?>">
                                                <input type="hidden" name="action" value="archive">
                                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Archive" aria-label="Archive @<?= $uName ?>">
                                                    <i class="bi bi-archive"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <form method="POST" action="<?= e(url('admin/users.php')) ?>"
                                              onsubmit="return confirm('Restore @<?= $uName ?>?\n\nThe account will return to the list as Inactive.')">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">
                                            <input type="hidden" name="return_status" value="<?= e($filterStatus) ?>">
                                            <input type="hidden" name="action" value="restore">
                                            <button type="submit" class="btn btn-sm btn-outline-success">
                                                <i class="bi bi-arrow-counterclockwise me-1"></i>Restore
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" action="<?= e(url('admin/users.php')) ?>"
                                          onsubmit="return confirm('PERMANENTLY DELETE @<?= $uName ?>?\n\nThis cannot be undone. Their past activity logs and records will remain but will no longer show their name.\n\nTip: use Archive instead if you may need this account again.')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">
                                        <input type="hidden" name="return_status" value="<?= e($filterStatus) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <button type="submit" class="btn btn-sm btn-danger" title="Delete permanently" aria-label="Delete @<?= $uName ?> permanently">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white border-top d-flex justify-content-between align-items-center gap-2 small text-muted">
        <span>Showing <?= count($users) ?> of <?= $totalRows ?> users</span>
        <?php if ($pg['total_pages'] > 1): ?>
            <nav aria-label="System users pagination">
                <ul class="pagination pagination-sm mb-0">
                    <?php for ($p = 1; $p <= $pg['total_pages']; $p++): ?>
                        <li class="page-item <?= $p === $pg['page'] ? 'active' : '' ?>">
                            <a class="page-link" href="?<?= e(http_build_query(['page' => $p, 'search' => $search, 'role' => $filterRole, 'status' => $filterStatus])) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        <?php endif; ?>
    </div>
</section>

<div class="modal fade" id="registrationCodeModal" tabindex="-1" aria-labelledby="registrationCodeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content hf-card">
            <div class="modal-header hf-card-header">
                <h2 class="modal-title fs-6" id="registrationCodeModalLabel"><i class="bi bi-key me-2"></i>Registration Code</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <?php if ($generatedCode): ?>
                    <div class="alert alert-success p-3" id="generatedCodeResult">
                        <div class="fw-semibold small mb-2" id="registrationCopyStatus" role="status" aria-live="polite">Ready to copy</div>
                        <div class="input-group input-group-sm">
                            <input type="text" id="newRegistrationCode" class="form-control font-monospace" value="<?= e($generatedCode['code']) ?>" readonly>
                            <button type="button" class="btn btn-outline-success" onclick="copyGeneratedCode(this)">Copy</button>
                        </div>
                        <div class="small mt-2">Expires <?= e(formatDate($generatedCode['expires_at'], 'M d, Y h:i A')) ?></div>
                    </div>
                <?php endif; ?>

                <form method="POST" action="<?= e(url('admin/users.php')) ?>" id="registrationCodeForm"<?= $generatedCode ? ' class="d-none"' : '' ?>>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="generate_registration_code">
                    <div class="mb-3">
                        <label for="codeExpiry" class="form-label fw-semibold">Valid For</label>
                        <select name="expiry_hours" id="codeExpiry" class="form-select hf-input" required>
                            <option value="24">24 hours</option>
                            <option value="72" selected>3 days</option>
                            <option value="168">7 days</option>
                        </select>
                        <div class="form-text">Choose how long the code can be used.</div>
                    </div>
                    <div class="mb-3">
                        <label for="codeMaxUses" class="form-label fw-semibold">Maximum Uses</label>
                        <input type="number" name="max_uses" id="codeMaxUses" class="form-control hf-input" value="1" min="1" max="100" required>
                        <div class="form-text">Choose how many applicants can use this code.</div>
                    </div>
                    <button type="submit" class="btn hf-btn-primary w-100">Generate Code</button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="approveUserModal" tabindex="-1" aria-labelledby="approveUserModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content hf-card">
            <div class="modal-header hf-card-header">
                <h2 class="modal-title fs-6" id="approveUserModalLabel"><i class="bi bi-person-check me-2"></i>Approve Registration</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="<?= e(url('admin/users.php')) ?>">
                <div class="modal-body p-4">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="approve">
                    <input type="hidden" name="target_user_id" id="approveTargetUserId">
                    <p class="small mb-3">Assign the system role for <strong id="approveTargetUserName"></strong>.</p>
                    <label for="approveRoleId" class="form-label fw-semibold">System Role</label>
                    <select name="role_id" id="approveRoleId" class="form-select hf-input" required>
                        <option value="">Select a role</option>
                        <?php foreach ($approvalRoles as $approvalRole): ?>
                            <option value="<?= (int)$approvalRole['id'] ?>"><?= e(userRoleLabel($approvalRole['name'], $approvalRole['display_name'])) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">The applicant cannot choose or change this role.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">Approve</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if (false): // Previous interface retained without rendering; backend actions remain available. ?>

<p class="text-muted mb-3">Manage HydroFilt user accounts, registration requests, roles, and status.</p>

<!-- Admin-only registration code management (page is protected by manage_users). -->
<div class="card hf-card mb-4 border-primary">
    <div class="card-header hf-card-header d-flex align-items-center gap-2">
        <i class="bi bi-key"></i> Registration Codes
    </div>
    <div class="card-body">
        <p class="text-muted small">Applicants need a valid code before submitting the public registration form. Codes do not assign roles or activate accounts.</p>

        <?php if ($generatedCode): ?>
            <div class="alert alert-success">
                <div class="fw-semibold mb-2">Copy this new code now. For security, it will not be shown again.</div>
                <div class="input-group">
                    <input type="text" id="newRegistrationCode" class="form-control font-monospace" value="<?= e($generatedCode['code']) ?>" readonly>
                    <button type="button" class="btn btn-outline-success" onclick="copyGeneratedCode(this)"><i class="bi bi-clipboard me-1"></i>Copy Code</button>
                </div>
                <div class="small mt-2">Expires <?= e(formatDate($generatedCode['expires_at'], 'M d, Y h:i A')) ?> · Maximum uses: <?= (int)$generatedCode['max_uses'] ?></div>
            </div>
        <?php endif; ?>

        <form method="POST" action="<?= e(url('admin/users.php')) ?>" class="row g-3 align-items-end mb-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="generate_registration_code">
            <div class="col-md-4">
                <label for="codeExpiry" class="form-label fw-semibold">Expires In</label>
                <select name="expiry_hours" id="codeExpiry" class="form-select hf-input" required>
                    <option value="24">24 hours</option><option value="48">48 hours</option>
                    <option value="72" selected>72 hours (3 days)</option><option value="168">7 days</option>
                    <option value="336">14 days</option><option value="720">30 days</option>
                </select>
            </div>
            <div class="col-md-4">
                <label for="codeMaxUses" class="form-label fw-semibold">Maximum Uses</label>
                <input type="number" name="max_uses" id="codeMaxUses" class="form-control hf-input" value="1" min="1" max="100" required>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn hf-btn-primary w-100"><i class="bi bi-key me-1"></i>Generate Code</button>
            </div>
        </form>

        <div class="table-responsive">
            <table class="table hf-table mb-0">
                <thead><tr><th>#</th><th>Created</th><th>Expires</th><th>Uses</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                <tbody>
                <?php if (empty($registrationCodes)): ?>
                    <tr><td colspan="6" class="text-center text-muted py-3">No registration codes generated yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($registrationCodes as $code): ?>
                        <?php
                        $codeStatus = $code['status'];
                        if ($codeStatus === 'pending' && strtotime($code['expires_at']) <= time()) $codeStatus = 'expired';
                        if ($codeStatus === 'pending' && (int)$code['use_count'] >= (int)$code['max_uses']) $codeStatus = 'used';
                        $codeStatusClass = match ($codeStatus) {
                            'pending' => 'bg-success', 'used' => 'bg-primary',
                            'expired' => 'bg-secondary', 'revoked' => 'bg-danger',
                            default => 'bg-secondary',
                        };
                        $codeStatusLabel = $codeStatus === 'pending' ? 'Active' : ucfirst($codeStatus);
                        ?>
                        <tr>
                            <td><?= (int)$code['id'] ?></td>
                            <td class="small text-nowrap"><?= e(formatDate($code['created_at'], 'M d, Y h:i A')) ?></td>
                            <td class="small text-nowrap"><?= e(formatDate($code['expires_at'], 'M d, Y h:i A')) ?></td>
                            <td><?= (int)$code['use_count'] ?> / <?= (int)$code['max_uses'] ?></td>
                            <td><span class="badge <?= $codeStatusClass ?>"><?= e($codeStatusLabel) ?></span></td>
                            <td class="text-end">
                                <?php if ($codeStatus === 'pending'): ?>
                                    <form method="POST" action="<?= e(url('admin/users.php')) ?>" class="d-inline" onsubmit="return confirm('Revoke this registration code?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="revoke_registration_code">
                                        <input type="hidden" name="code_id" value="<?= (int)$code['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Revoke</button>
                                    </form>
                                <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════
     SECTION 1 — PENDING APPROVALS
     ══════════════════════════════════════════════════════════ -->
<?php if (!empty($pendingUsers)): ?>
<div class="card hf-card mb-4 border-warning">
    <div class="card-header hf-card-header d-flex align-items-center gap-2"
         style="background:linear-gradient(135deg,#E65100,#FF8F00)">
        <i class="bi bi-person-exclamation"></i>
        Pending Registrations
        <span class="badge bg-light text-dark ms-1"><?= count($pendingUsers) ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table hf-table mb-0">
                <thead>
                    <tr>
                        <th>Full Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Contact Number</th>
                        <th>Claimed Position / Designation</th>
                        <th class="text-nowrap">Date Registered</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pendingUsers as $pu): ?>
                <tr class="table-warning">
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <span class="hf-avatar hf-avatar--sm bg-warning text-dark">
                                <?= strtoupper(substr($pu['full_name'], 0, 1)) ?>
                            </span>
                            <span class="fw-semibold"><?= e($pu['full_name']) ?></span>
                        </div>
                    </td>
                    <td class="small text-muted">@<?= e($pu['username']) ?></td>
                    <td class="small"><?= e($pu['email']) ?></td>
                    <td class="small text-nowrap"><?= e($pu['contact_number']) ?></td>
                    <td class="small"><?= e($pu['designation']) ?></td>
                    <td class="small text-muted text-nowrap">
                        <?= e(formatDate($pu['created_at'], 'M d, Y h:i A')) ?>
                    </td>
                    <td><span class="badge bg-warning text-dark">Pending</span></td>
                    <td class="text-end text-nowrap">
                        <!-- Approve and assign role -->
                        <button type="button" class="btn btn-sm btn-success"
                                data-bs-toggle="modal" data-bs-target="#approveUserModal"
                                data-user-id="<?= (int)$pu['id'] ?>"
                                data-user-name="<?= e($pu['full_name']) ?>">
                            <i class="bi bi-check-circle me-1"></i>Approve
                        </button>
                        <!-- Reject -->
                        <form method="POST" action="<?= url('admin/users.php') ?>" class="d-inline ms-1"
                              onsubmit="return confirm('Reject registration for <?= e($pu['full_name']) ?>? This cannot be undone.')">
                            <?= csrfField() ?>
                            <input type="hidden" name="action"         value="reject">
                            <input type="hidden" name="target_user_id" value="<?= $pu['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                <i class="bi bi-x-circle me-1"></i>Reject
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════
     SECTION 2 — USER LIST TOOLBAR
     ══════════════════════════════════════════════════════════ -->
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">

    <!-- Left: direct creation and invitation actions -->
    <div class="d-flex flex-wrap gap-2">
        <button class="btn hf-btn-primary"
                type="button"
                data-bs-toggle="modal"
                data-bs-target="#registrationLinkModal">
            <i class="bi bi-link-45deg me-1"></i>Registration Link
        </button>
    </div>

    <!-- Right: Search & filters -->
    <form method="GET" action=""
          class="d-flex flex-wrap flex-lg-nowrap gap-2 align-items-center flex-grow-1 justify-content-end">
        <div class="input-group flex-nowrap flex-grow-1" style="min-width:260px">
            <div class="position-relative flex-grow-1">
            <input type="text" name="search"
               class="form-control hf-input w-100 rounded-end-0 <?= $search !== '' ? 'pe-5' : '' ?>"
               placeholder="Search name, username, email…"
               value="<?= e($search) ?>">
            <?php if ($search !== ''): ?>
                <a href="<?= url('admin/users.php') ?>?role=<?= $filterRole ?>&amp;status=<?= urlencode($filterStatus) ?>"
                   class="position-absolute top-50 end-0 translate-middle-y me-2 text-muted text-decoration-none"
                   style="z-index:5" title="Clear search" aria-label="Clear search">
                    <i class="bi bi-x-lg"></i>
                </a>
            <?php endif; ?>
            </div>
            <button type="submit" class="btn btn-outline-primary text-nowrap">
                <i class="bi bi-search me-1"></i>Search
            </button>
        </div>
        <select name="role" class="form-select hf-input flex-shrink-0" style="width:170px">
            <option value="0">All Roles</option>
            <?php foreach ($roles as $r): ?>
                <option value="<?= $r['id'] ?>" <?= $filterRole === (int)$r['id'] ? 'selected' : '' ?>>
                    <?= e(userRoleLabel($r['name'], $r['display_name'])) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select name="status" class="form-select hf-input flex-shrink-0" style="width:170px">
            <option value="all"      <?= $filterStatus === 'all'      ? 'selected' : '' ?>>All Statuses</option>
            <option value="active"   <?= $filterStatus === 'active'   ? 'selected' : '' ?>>Active</option>
            <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>
        <a href="<?= url('admin/users.php') ?>"
           class="btn btn-link btn-sm text-primary text-decoration-none text-nowrap flex-shrink-0 px-1">
            <i class="bi bi-arrow-clockwise me-1"></i>Reset
        </a>
    </form>
</div>

<!-- Shared public registration link -->
<div class="modal fade" id="registrationLinkModal" tabindex="-1"
     aria-labelledby="registrationLinkModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content hf-card border-primary">
            <div class="modal-header hf-card-header">
                <span id="registrationLinkModalLabel"><i class="bi bi-link-45deg me-2"></i>Shared Registration Link</span>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <p class="text-muted small">Share this link with anyone who needs to request a HydroFilt account. The Administrator assigns their role during approval.</p>
                <label for="registrationLinkBox" class="form-label fw-semibold">Registration Link</label>
                <input type="text" class="form-control hf-input font-monospace mb-3"
                       id="registrationLinkBox" value="<?= e($registrationUrl) ?>" readonly>
                <div class="text-end">
                    <button type="button" class="btn hf-btn-primary" onclick="copyRegistrationLink()">
                        <i class="bi bi-clipboard me-1"></i>Copy Link
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Approval requires an Administrator-selected operational role. -->
<div class="modal fade" id="approveUserModal" tabindex="-1"
     aria-labelledby="approveUserModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content hf-card border-success">
            <div class="modal-header hf-card-header">
                <span id="approveUserModalLabel"><i class="bi bi-person-check me-2"></i>Approve Registration</span>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="<?= e(url('admin/users.php')) ?>">
                <div class="modal-body p-4">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="approve">
                    <input type="hidden" name="target_user_id" id="approveTargetUserId" value="">
                    <p>Approve <strong id="approveTargetUserName"></strong> and assign a role:</p>
                    <label for="approveRoleId" class="form-label fw-semibold">Role</label>
                    <select name="role_id" id="approveRoleId" class="form-select hf-input" required>
                        <option value="">— Select role —</option>
                        <?php foreach ($approvalRoles as $approvalRole): ?>
                            <option value="<?= (int)$approvalRole['id'] ?>"><?= e($approvalRole['display_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="bi bi-check-circle me-1"></i>Approve Account</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if (false): // Legacy role-specific invitation UI retained only as non-rendered history code. ?>
<!-- ══════════════════════════════════════════════════════════
     LEGACY INVITE PANEL
     ══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="inviteUserModal" tabindex="-1"
     aria-labelledby="inviteUserModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content hf-card border-primary">
        <div class="modal-header hf-card-header">
            <span id="inviteUserModalLabel"><i class="bi bi-envelope-plus me-2"></i>Invite User</span>
            <button type="button" class="btn-close btn-close-white float-end"
                    data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="card-body p-4">
            <?php if ($generatedInvite): ?>
                <div class="text-center text-success mb-4">
                    <i class="bi bi-check-circle-fill fs-1 d-block mb-2"></i>
                    <div class="fw-semibold fs-5">Link created successfully</div>
                </div>

                <div class="mb-4">
                    <div class="small fw-semibold text-muted mb-1">Role</div>
                    <div class="fw-semibold"><?= e($generatedInvite['role']) ?></div>
                </div>

                <div class="mb-4">
                    <label for="inviteLinkBox" class="small fw-semibold text-muted mb-2">Registration Link</label>
                    <input type="text" class="form-control hf-input font-monospace text-truncate mb-2"
                           id="inviteLinkBox" value="<?= e($generatedInvite['url']) ?>" readonly
                           title="<?= e($generatedInvite['url']) ?>">
                    <div class="text-end">
                        <button class="btn btn-outline-success btn-sm" type="button" id="copyInviteBtn"
                                onclick="copyInviteLink()">
                        <i class="bi bi-clipboard me-1"></i>Copy Link
                        </button>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="small fw-semibold text-muted mb-1">Expires</div>
                    <div><?= e(formatDate($generatedInvite['expires_at'], 'M d, Y')) ?></div>
                </div>

                <div class="mb-4">
                    <div class="small fw-semibold text-muted mb-1">Usage</div>
                    <div><?= (int)$generatedInvite['use_count'] ?> of <?= (int)$generatedInvite['max_uses'] ?> registrations</div>
                </div>

                <div class="text-end">
                    <a href="<?= e(url('admin/users.php') . '?' . http_build_query([
                        'search' => $search,
                        'role' => $filterRole,
                        'status' => $filterStatus,
                    ])) ?>" class="btn hf-btn-primary">Done</a>
                </div>
            <?php else: ?>
            <p class="text-muted small mb-3">
                The invited person creates their own password. The role is assigned here and
                cannot be changed during registration.
            </p>
            <?php if ($inviteModalError !== ''): ?>
                <div class="alert alert-danger py-2 small"><?= e($inviteModalError) ?></div>
            <?php endif; ?>
            <form method="POST" action="<?= url('admin/users.php') ?>" class="row g-3 align-items-end">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="invite">

                <!-- Role selection -->
                <div class="col-12">
                    <label class="form-label fw-semibold">
                        Role <span class="text-danger">*</span>
                    </label>
                    <select name="inv_role_id" class="form-select hf-input" required>
                        <option value="">— Select role to invite —</option>
                        <option value="1">Administrator</option>
                        <option value="2">Health Worker</option>
                        <option value="3">LGU Official</option>
                    </select>
                </div>

                <div class="col-12">
                    <label class="form-label fw-semibold d-block">
                        Invitation Method <span class="text-danger">*</span>
                    </label>
                    <div class="btn-group w-100" role="group" aria-label="Invitation method">
                        <input type="radio" class="btn-check" name="inv_method"
                               id="inviteMethodEmail" value="email">
                        <label class="btn btn-outline-primary" for="inviteMethodEmail">
                            <i class="bi bi-envelope me-1"></i>Send via Email
                        </label>
                        <input type="radio" class="btn-check" name="inv_method"
                               id="inviteMethodLink" value="shared" checked>
                        <label class="btn btn-outline-primary" for="inviteMethodLink">
                            <i class="bi bi-link-45deg me-1"></i>Generate Shared Link
                        </label>
                    </div>
                </div>

                <div class="col-12 d-none" id="inviteEmailGroup">
                    <label class="form-label fw-semibold">
                        Email Address <span class="text-danger">*</span>
                    </label>
                    <input type="email" name="inv_email" id="inviteEmail"
                           class="form-control hf-input"
                           placeholder="person@example.com"
                           maxlength="150">
                </div>

                <div class="col-12" id="inviteMaxUsesGroup">
                    <label for="inviteMaxUses" class="form-label fw-semibold">
                        Maximum Registrations <span class="text-danger">*</span>
                    </label>
                    <input type="number" name="inv_max_uses" id="inviteMaxUses"
                           class="form-control hf-input" value="5" min="1" max="100" required>
                </div>

                <!-- Expiry -->
                <div class="col-12">
                    <label class="form-label fw-semibold">Expires in</label>
                    <select name="inv_expiry_hours" class="form-select hf-input">
                        <option value="24">24 hours</option>
                        <option value="48">48 hours</option>
                        <option value="72" selected>72 hours (3 days)</option>
                        <option value="168">7 days</option>
                    </select>
                </div>

                <div class="col-12 d-flex justify-content-end">
                    <button type="button" class="btn btn-outline-secondary me-1" data-bs-dismiss="modal">
                        Cancel
                    </button>
                    <button type="submit" class="btn hf-btn-primary">
                        <i class="bi bi-link-45deg me-1" id="inviteSubmitIcon"></i>
                        <span id="inviteSubmitText">Generate Link</span>
                    </button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════
     SECTION 2 — USER TABLE
     ══════════════════════════════════════════════════════════ -->
<p class="text-muted small mb-2">
    Showing <?= count($users) ?> of <?= $totalRows ?> user<?= $totalRows !== 1 ? 's' : '' ?>
    <?= $search ? ' matching "' . e($search) . '"' : '' ?>
</p>

<div class="card hf-card mb-4">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover hf-table mb-0">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>User</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Last Login</th>
                        <th>Created</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($users)): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No users found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($users as $u): ?>
                    <tr class="<?= !(bool)$u['is_active'] ? 'table-secondary text-muted' : '' ?>">
                        <td class="text-muted small"><?= (int)$u['id'] ?></td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <span class="hf-avatar hf-avatar--sm">
                                    <?= strtoupper(substr($u['full_name'], 0, 1)) ?>
                                </span>
                                <div>
                                    <div class="fw-semibold"><?= e($u['full_name']) ?></div>
                                    <div class="small text-muted">
                                        @<?= e($u['username']) ?> &nbsp;·&nbsp; <?= e($u['email']) ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td><span class="badge hf-role-badge"><?= e(userRoleLabel($u['role_name'], $u['role_display'])) ?></span></td>
                        <td>
                            <?php if ($u['account_status'] === 'rejected'): ?>
                                <span class="badge bg-danger">Rejected</span>
                            <?php elseif ((bool)$u['is_active']): ?>
                                <span class="badge bg-success">Active</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">Inactive</span>
                            <?php endif; ?>
                            <?php if ((int)$u['id'] === $currentId): ?>
                                <span class="badge bg-info ms-1">You</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-muted text-nowrap">
                            <?= e(formatDate($u['last_login_at'], 'M d, Y')) ?>
                        </td>
                        <td class="small text-muted text-nowrap">
                            <?= e(formatDate($u['created_at'], 'M d, Y')) ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ((int)$u['id'] !== $currentId): ?>
                                <form method="POST" action="<?= url('admin/users.php') ?>" class="d-inline"
                                      onsubmit="return confirmToggle(this,'<?= e($u['username']) ?>',<?= (int)$u['is_active'] ?>)">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                    <?php if ((bool)$u['is_active']): ?>
                                        <input type="hidden" name="action" value="deactivate">
                                        <button type="submit" class="btn btn-sm btn-outline-warning" title="Deactivate">
                                            <i class="bi bi-person-dash"></i>
                                        </button>
                                    <?php else: ?>
                                        <input type="hidden" name="action" value="activate">
                                        <button type="submit" class="btn btn-sm btn-outline-success" title="Activate">
                                            <i class="bi bi-person-check"></i>
                                        </button>
                                    <?php endif; ?>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Pagination -->
<?php if ($pg['total_pages'] > 1): ?>
<nav class="mb-4" aria-label="User list pagination">
    <ul class="pagination pagination-sm justify-content-center">
        <?php for ($p = 1; $p <= $pg['total_pages']; $p++): ?>
            <li class="page-item <?= $p === $pg['page'] ? 'active' : '' ?>">
                <a class="page-link"
                   href="?page=<?= $p ?>&search=<?= urlencode($search) ?>&role=<?= $filterRole ?>&status=<?= urlencode($filterStatus) ?>">
                    <?= $p ?>
                </a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════
     SECTION 3 — INVITATIONS LOG
     ══════════════════════════════════════════════════════════ -->
<?php if (false): // Preserve legacy invitation records in the database without exposing the old workflow. ?>
<div class="card hf-card">
    <div class="card-header hf-card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-envelope-open me-2"></i>Recent Invitations</span>
        <span class="small text-white opacity-75">Last 20</span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($invitations)): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                No invitations created yet.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table hf-table mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Role</th>
                            <th>Intended For</th>
                            <th>Created By</th>
                            <th>Created</th>
                            <th>Expires</th>
                            <th>Status</th>
                            <th>Uses</th>
                            <th>Used By</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($invitations as $inv): ?>
                    <tr class="<?= $inv['status'] !== 'pending' ? 'text-muted' : '' ?>">
                        <td class="small"><?= (int)$inv['id'] ?></td>
                        <td><span class="badge hf-role-badge"><?= e(userRoleLabel($inv['role_name'], $inv['role_display'])) ?></span></td>
                        <td class="small"><?= $inv['email_hint'] ? e($inv['email_hint']) : '<span class="text-muted">Shared link</span>' ?></td>
                        <td class="small">@<?= e($inv['invited_by_name']) ?></td>
                        <td class="small text-nowrap">
                            <?= e(formatDate($inv['created_at'], 'M d, Y h:i A')) ?>
                        </td>
                        <td class="small text-nowrap <?= strtotime($inv['expires_at']) < time() && $inv['status'] === 'pending' ? 'text-danger' : '' ?>">
                            <?= e(formatDate($inv['expires_at'], 'M d, Y h:i A')) ?>
                        </td>
                        <td>
                            <?php
                            $statusMap = [
                                'pending' => 'bg-warning text-dark',
                                'used'    => 'bg-success',
                                'expired' => 'bg-secondary',
                                'revoked' => 'bg-danger',
                            ];
                            $sc = $statusMap[$inv['status']] ?? 'bg-secondary';
                            ?>
                            <span class="badge <?= $sc ?>"><?= e(ucfirst($inv['status'])) ?></span>
                        </td>
                        <td class="small text-nowrap">
                            <?= (int)$inv['use_count'] ?> / <?= (int)$inv['max_uses'] ?>
                        </td>
                        <td class="small">
                            <?= $inv['used_by_name'] ? e('@' . $inv['used_by_name']) : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td class="text-end">
                            <?php if ($inv['status'] === 'pending'): ?>
                                <form method="POST" action="<?= url('admin/users.php') ?>" class="d-inline"
                                      onsubmit="return confirm('Revoke this invitation? The link will immediately stop working.')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action"    value="revoke_invite">
                                    <input type="hidden" name="invite_id" value="<?= $inv['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">
                                        <i class="bi bi-x-lg me-1"></i>Revoke
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="text-muted small">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php endif; ?>

<script>
async function copyGeneratedCode(button) {
    var box = button.parentElement.querySelector('input');
    var status = document.getElementById('registrationCopyStatus');
    if (!box || !box.value) return;
    var copied = false;
    button.disabled = true;
    try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(box.value);
            copied = true;
        }
    } catch (error) {
        // Local HTTP or browser permissions may require the selection fallback.
    }
    if (!copied) {
        try {
            box.focus();
            box.select();
            copied = document.execCommand('copy');
        } catch (error) {
            copied = false;
        }
    }
    button.disabled = false;
    button.innerHTML = copied ? '<i class="bi bi-check-lg me-1" aria-hidden="true"></i>Copied!' : 'Try again';
    button.classList.toggle('btn-success', copied);
    button.classList.toggle('btn-outline-success', !copied);
    if (status) status.textContent = copied ? 'Copied to clipboard!' : 'Could not copy. Select the code and copy it manually.';
}

<?php if ($generatedCode): ?>
window.addEventListener('load', function () {
    var modalElement = document.getElementById('registrationCodeModal');
    if (modalElement && window.bootstrap) {
        bootstrap.Modal.getOrCreateInstance(modalElement).show();
    }
});
<?php endif; ?>

var registrationCodeModal = document.getElementById('registrationCodeModal');
if (registrationCodeModal) {
    registrationCodeModal.addEventListener('hidden.bs.modal', function () {
        var result = document.getElementById('generatedCodeResult');
        var codeBox = document.getElementById('newRegistrationCode');
        var form = document.getElementById('registrationCodeForm');
        if (codeBox) codeBox.value = '';
        if (result) result.remove();
        if (form) form.classList.remove('d-none');
    });
}

var approveUserModal = document.getElementById('approveUserModal');
if (approveUserModal) {
    approveUserModal.addEventListener('show.bs.modal', function (event) {
        var button = event.relatedTarget;
        document.getElementById('approveTargetUserId').value = button.getAttribute('data-user-id') || '';
        document.getElementById('approveTargetUserName').textContent = button.getAttribute('data-user-name') || 'this user';
        document.getElementById('approveRoleId').value = '';
    });
}

function copyRegistrationLink() {
    var box = document.getElementById('registrationLinkBox');
    if (!box) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(box.value);
        return;
    }
    box.select();
    document.execCommand('copy');
}

function confirmToggle(form, username, isActive) {
    var action = isActive ? 'deactivate' : 'activate';
    return confirm('Are you sure you want to ' + action + ' user "' + username + '"?');
}

function updateInvitationMethod() {
    var emailMethod = document.getElementById('inviteMethodEmail');
    var emailGroup = document.getElementById('inviteEmailGroup');
    var emailInput = document.getElementById('inviteEmail');
    var maxUsesGroup = document.getElementById('inviteMaxUsesGroup');
    var maxUsesInput = document.getElementById('inviteMaxUses');
    var submitIcon = document.getElementById('inviteSubmitIcon');
    var submitText = document.getElementById('inviteSubmitText');
    if (!emailMethod || !emailGroup || !emailInput || !maxUsesGroup || !maxUsesInput) return;

    var useEmail = emailMethod.checked;
    emailGroup.classList.toggle('d-none', !useEmail);
    emailInput.required = useEmail;
    maxUsesGroup.classList.toggle('d-none', useEmail);
    maxUsesInput.required = !useEmail;
    if (submitText) submitText.textContent = useEmail ? 'Send Invitation' : 'Generate Link';
    if (submitIcon) submitIcon.className = useEmail ? 'bi bi-send me-1' : 'bi bi-link-45deg me-1';
}

document.querySelectorAll('input[name="inv_method"]').forEach(function (input) {
    input.addEventListener('change', updateInvitationMethod);
});
updateInvitationMethod();

<?php if ($generatedInvite || $inviteModalError !== ''): ?>
window.addEventListener('load', function () {
    var modalElement = document.getElementById('inviteUserModal');
    if (modalElement && window.bootstrap) {
        var inviteModal = bootstrap.Modal.getOrCreateInstance(modalElement);
        inviteModal.show();
        <?php if ($generatedInvite): ?>
        modalElement.addEventListener('hidden.bs.modal', function () {
            window.location.href = <?= json_encode(url('admin/users.php') . '?' . http_build_query([
                'search' => $search,
                'role' => $filterRole,
                'status' => $filterStatus,
            ]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        }, { once: true });
        <?php endif; ?>
    }
});
<?php endif; ?>

function copyInviteLink() {
    var box = document.getElementById('inviteLinkBox');
    var btn = document.getElementById('copyInviteBtn');
    if (!box) return;
    try {
        navigator.clipboard.writeText(box.value).then(function () {
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Copied!';
            btn.className = btn.className.replace('btn-outline-success', 'btn-outline-secondary');
            setTimeout(function () {
                btn.innerHTML = '<i class="bi bi-clipboard me-1"></i>Copy Link';
                btn.className = btn.className.replace('btn-outline-secondary', 'btn-outline-success');
            }, 3000);
        });
    } catch (e) {
        box.select();
        document.execCommand('copy');
    }
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
