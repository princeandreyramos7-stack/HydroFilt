<?php
/**
 * HydroFilt – Edit User
 * File: admin/users_edit.php
 *
 * Admin-only. Edits an existing user's profile, role, and account status.
 *
 * URL: admin/users_edit.php?id=N
 *
 * Security:
 *   - Administrator role and manage_users permission enforced server-side
 *   - CSRF token verified on POST
 *   - Prevents demoting / deactivating the last active admin
 *   - Password data is never retrieved or modified here
 *   - PDO prepared statements throughout
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requireRole(ROLE_ADMIN);
requirePermission('manage_users');

// Personal profile information is self-managed through My Account.
// This former administrator edit endpoint is intentionally disabled.
redirectWith(
    'admin/users.php',
    'error',
    'User profile details can only be changed by the account owner through My Account.'
);

$pdo        = getDB();
$targetId   = getInt('id');
$currentId  = (int)sessionGet('user_id');

// Must have a valid ?id=
if ($targetId <= 0) {
    redirectWith('admin/users.php', 'error', 'No user ID provided.');
}

// Fetch the user being edited
$uStmt = $pdo->prepare('
    SELECT u.id, u.username, u.full_name, u.email,
           u.role_id, u.is_active
    FROM   users u
    WHERE  u.id = :id
');
$uStmt->execute([':id' => $targetId]);
$editUser = $uStmt->fetch();

if (!$editUser) {
    redirectWith('admin/users.php', 'error', 'User not found.');
}

// Only roles that an Administrator may assign through User Management.
$roles = $pdo->query(
    'SELECT id, name, display_name
     FROM roles
     WHERE name IN ("admin", "health_worker", "barangay_official")
     ORDER BY id'
)->fetchAll();

function editUserRoleLabel(string $roleName, string $fallback): string
{
    return match ($roleName) {
        'admin'              => 'Administrator',
        'health_worker'      => 'Health Worker',
        'barangay_official'  => 'Barangay Official',
        default              => $fallback,
    };
}

// ── Form state (pre-fill with current values) ─────────────────────────────
$errors   = [];
$formData = [
    'full_name' => $editUser['full_name'],
    'username'  => $editUser['username'],
    'email'     => $editUser['email'],
    'role_id'   => (string)$editUser['role_id'],
    'is_active' => (string)$editUser['is_active'],
];

// ── POST – process form ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $formData['full_name'] = sanitizeString(post('full_name'));
    $formData['username']  = sanitizeString(post('username'));
    $formData['email']     = sanitizeString(post('email'));
    $formData['role_id']   = post('role_id');
    $formData['is_active'] = post('is_active', '1');

    // ── Validation ────────────────────────────────────────────────────────

    if ($formData['full_name'] === '') {
        $errors['full_name'] = 'Full name is required.';
    } elseif (strlen($formData['full_name']) > 150) {
        $errors['full_name'] = 'Full name must be 150 characters or fewer.';
    }

    if ($formData['username'] === '') {
        $errors['username'] = 'Username is required.';
    } elseif (!isValidUsername($formData['username'])) {
        $errors['username'] = 'Username must be 3–50 characters: letters, numbers, underscores only.';
    }

    if ($formData['email'] === '') {
        $errors['email'] = 'Email address is required.';
    } elseif (!isValidEmail($formData['email'])) {
        $errors['email'] = 'Please enter a valid email address.';
    }

    if ($formData['role_id'] === '') {
        $errors['role_id'] = 'Please select a role.';
    } else {
        $roleIds = array_column($roles, 'id');
        if (!in_array((int)$formData['role_id'], array_map('intval', $roleIds), true)) {
            $errors['role_id'] = 'Invalid role selected.';
        }
    }

    if (!in_array($formData['is_active'], ['0', '1'], true)) {
        $errors['is_active'] = 'Invalid account status selected.';
    }

    if ($targetId === $currentId && $formData['is_active'] === '0') {
        $errors['is_active'] = 'You cannot deactivate your own account.';
    }

    // Guard: cannot demote the last active admin to a lower role
    if ((int)$editUser['role_id'] === 1 && (int)$formData['role_id'] !== 1) {
        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM users WHERE role_id = 1 AND is_active = 1 AND id != :id'
        );
        $countStmt->execute([':id' => $targetId]);
        if ((int)$countStmt->fetchColumn() === 0) {
            $errors['role_id'] = 'Cannot change the role of the last active Administrator.';
        }
    }

    // Guard: cannot deactivate the last active admin
    if ((int)$editUser['role_id'] === 1 && $formData['is_active'] === '0') {
        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM users WHERE role_id = 1 AND is_active = 1 AND id != :id'
        );
        $countStmt->execute([':id' => $targetId]);
        if ((int)$countStmt->fetchColumn() === 0) {
            $errors['is_active'] = 'Cannot deactivate the last active Administrator.';
        }
    }

    // ── Save ──────────────────────────────────────────────────────────────
    if (empty($errors)) {
        try {
            // Build change description for activity log
            $changes = [];
            if ($formData['full_name'] !== $editUser['full_name']) $changes[] = 'full_name';
            if ($formData['username']  !== $editUser['username'])  $changes[] = 'username';
            if ($formData['email']     !== $editUser['email'])     $changes[] = 'email';
            if ($formData['role_id']   !== (string)$editUser['role_id'])   $changes[] = 'role_id';
            if ($formData['is_active'] !== (string)$editUser['is_active']) $changes[] = 'is_active';
            $stmt = $pdo->prepare('
                UPDATE users
                SET    full_name  = :full_name,
                       username   = :username,
                       email      = :email,
                       role_id    = :role_id,
                       is_active  = :is_active,
                       updated_at = NOW()
                WHERE  id = :id
            ');
            $stmt->execute([
                ':full_name' => $formData['full_name'],
                ':username'  => $formData['username'],
                ':email'     => $formData['email'],
                ':role_id'   => (int)$formData['role_id'],
                ':is_active' => (int)$formData['is_active'],
                ':id'        => $targetId,
            ]);

            // Activity log
            if (!empty($changes)) {
                logUpdateUser(
                    $currentId,
                    sessionGet('username', ''),
                    $formData['username'],
                    implode(', ', $changes)
                );
            }

            redirectWith(
                'admin/users.php',
                'success',
                "User '{$formData['username']}' updated successfully."
            );

        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                if (str_contains($e->getMessage(), 'username')) {
                    $errors['username'] = 'This username is already taken.';
                } elseif (str_contains($e->getMessage(), 'email')) {
                    $errors['email'] = 'This email address is already registered.';
                } else {
                    $errors['general'] = 'A user with those details already exists.';
                }
            } else {
                error_log('[HydroFilt] users_edit error: ' . $e->getMessage());
                $errors['general'] = 'A database error occurred. Please try again.';
            }
        }
    }
}

$pageTitle = 'Edit User';
include __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center">
<div class="col-lg-7 col-xl-6">

<div class="card hf-card">
    <div class="card-header hf-card-header d-flex justify-content-between align-items-center">
        <span>
            <i class="bi bi-pencil-square me-2"></i>
            Edit User:
            <strong><?= e($editUser['full_name']) ?></strong>
        </span>
        <a href="<?= url('admin/users.php') ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Back to Users
        </a>
    </div>
    <div class="card-body">

        <?php if (!empty($errors['general'])): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle me-2"></i><?= e($errors['general']) ?>
            </div>
        <?php endif; ?>

        <form method="POST"
              action=""
              novalidate>
            <?= csrfField() ?>

            <!-- Full Name -->
            <div class="mb-3">
                <label for="full_name" class="form-label fw-semibold">
                    Full Name <span class="text-danger">*</span>
                </label>
                <input type="text"
                       class="form-control hf-input <?= isset($errors['full_name']) ? 'is-invalid' : '' ?>"
                       id="full_name" name="full_name"
                       value="<?= e($formData['full_name']) ?>"
                       maxlength="150" required>
                <?php if (isset($errors['full_name'])): ?>
                    <div class="invalid-feedback"><?= e($errors['full_name']) ?></div>
                <?php endif; ?>
            </div>

            <!-- Username -->
            <div class="mb-3">
                <label for="username" class="form-label fw-semibold">
                    Username <span class="text-danger">*</span>
                </label>
                <div class="input-group">
                    <span class="input-group-text hf-input-icon">@</span>
                    <input type="text"
                           class="form-control hf-input <?= isset($errors['username']) ? 'is-invalid' : '' ?>"
                           id="username" name="username"
                           value="<?= e($formData['username']) ?>"
                           maxlength="50"
                           pattern="[a-zA-Z0-9_]{3,50}"
                           required>
                    <?php if (isset($errors['username'])): ?>
                        <div class="invalid-feedback"><?= e($errors['username']) ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Email -->
            <div class="mb-3">
                <label for="email" class="form-label fw-semibold">
                    Email Address <span class="text-danger">*</span>
                </label>
                <div class="input-group">
                    <span class="input-group-text hf-input-icon">
                        <i class="bi bi-envelope"></i>
                    </span>
                    <input type="email"
                           class="form-control hf-input <?= isset($errors['email']) ? 'is-invalid' : '' ?>"
                           id="email" name="email"
                           value="<?= e($formData['email']) ?>"
                           maxlength="150" required>
                    <?php if (isset($errors['email'])): ?>
                        <div class="invalid-feedback"><?= e($errors['email']) ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Role -->
            <div class="mb-3">
                <label for="role_id" class="form-label fw-semibold">
                    Role <span class="text-danger">*</span>
                </label>
                <select class="form-select hf-input <?= isset($errors['role_id']) ? 'is-invalid' : '' ?>"
                        id="role_id" name="role_id" required>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= $r['id'] ?>"
                            <?= $formData['role_id'] === (string)$r['id'] ? 'selected' : '' ?>>
                            <?= e(editUserRoleLabel($r['name'], $r['display_name'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['role_id'])): ?>
                    <div class="invalid-feedback"><?= e($errors['role_id']) ?></div>
                <?php endif; ?>
                <?php if ($targetId === $currentId): ?>
                    <div class="form-text text-warning">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        You are editing your own account. Changing your role will affect your access.
                    </div>
                <?php endif; ?>
            </div>

            <!-- Account Status -->
            <div class="mb-3">
                <label class="form-label fw-semibold">Account Status</label>
                <div class="d-flex gap-3">
                    <div class="form-check">
                        <input class="form-check-input" type="radio"
                               name="is_active" id="statusActive" value="1"
                               <?= $formData['is_active'] !== '0' ? 'checked' : '' ?>
                               <?= $targetId === $currentId ? 'disabled' : '' ?>>
                        <label class="form-check-label" for="statusActive">
                            <span class="badge bg-success">Active</span>
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio"
                               name="is_active" id="statusInactive" value="0"
                               <?= $formData['is_active'] === '0' ? 'checked' : '' ?>
                               <?= $targetId === $currentId ? 'disabled' : '' ?>>
                        <label class="form-check-label" for="statusInactive">
                            <span class="badge bg-secondary">Inactive</span>
                        </label>
                    </div>
                </div>
                <?php if (isset($errors['is_active'])): ?>
                    <div class="text-danger small mt-1"><?= e($errors['is_active']) ?></div>
                <?php endif; ?>
                <?php if ($targetId === $currentId): ?>
                    <div class="form-text text-muted">
                        You cannot change the status of your own account here.
                    </div>
                <?php endif; ?>
            </div>

            <!-- Actions -->
            <div class="d-flex gap-2">
                <button type="submit" class="btn hf-btn-primary">
                    <i class="bi bi-floppy me-1"></i>Save Changes
                </button>
                <a href="<?= url('admin/users.php') ?>" class="btn btn-outline-secondary">
                    Cancel
                </a>
            </div>

        </form>
    </div>
</div>

</div><!-- /.col -->
</div><!-- /.row -->

<?php include __DIR__ . '/includes/footer.php'; ?>
