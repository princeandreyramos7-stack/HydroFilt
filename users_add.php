<?php
/**
 * HydroFilt – Add User
 * File: admin/users_add.php
 *
 * Admin-only. Creates a new user account.
 *
 * Security:
 *   - requirePermission('manage_users') enforced server-side
 *   - CSRF token verified on POST
 *   - Password hashed with bcrypt via hashPassword()
 *   - All inputs validated before insert
 *   - PDO prepared statements
 *   - Unique username/email enforced at DB level (caught gracefully)
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requireRole(ROLE_ADMIN);
requirePermission('manage_users');

// New users submit their own personal details through the registration flow.
// Administrators manage approval, role assignment, and account access only.
redirectWith(
    'admin/users.php',
    'error',
    'Create accounts through the registration-code and approval workflow.'
);

$pdo = getDB();

// Direct account creation is limited to the existing operational roles.
// Administrator accounts are intentionally excluded from this normal form.
$roles = $pdo->query(
    'SELECT id, name, display_name
     FROM roles
     WHERE name IN ("health_worker", "barangay_official")
     ORDER BY id'
)->fetchAll();

// ── Form state ────────────────────────────────────────────────────────────
$errors   = [];
$formData = [
    'full_name' => '',
    'username'  => '',
    'email'     => '',
    'role_id'   => '',
];

// ── POST – process form ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    // Collect
    $formData['full_name'] = sanitizeString(post('full_name'));
    $formData['username']  = sanitizeString(post('username'));
    $formData['email']     = sanitizeString(post('email'));
    $formData['role_id']   = post('role_id');
    $password              = post('password');
    $passwordConfirm       = post('password_confirm');

    // Validate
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

    if ($password === '') {
        $errors['password'] = 'Password is required.';
    } elseif (!isStrongPassword($password)) {
        $errors['password'] = 'Password must be at least 8 characters with uppercase, lowercase, number, and symbol.';
    }

    if ($passwordConfirm === '') {
        $errors['password_confirm'] = 'Please confirm the password.';
    } elseif ($password !== $passwordConfirm) {
        $errors['password_confirm'] = 'Passwords do not match.';
    }

    // Insert if no errors
    if (empty($errors)) {
        try {
            $stmt = $pdo->prepare('
                INSERT INTO users
                    (role_id, username, email, password_hash, full_name, is_active)
                VALUES
                    (:role_id, :username, :email, :password_hash, :full_name, :is_active)
            ');
            $stmt->execute([
                ':role_id'       => (int)$formData['role_id'],
                ':username'      => $formData['username'],
                ':email'         => $formData['email'],
                ':password_hash' => hashPassword($password),
                ':full_name'     => $formData['full_name'],
                ':is_active'     => 1,
            ]);

            // Get role display name for log
            $roleName = '';
            foreach ($roles as $r) {
                if ((int)$r['id'] === (int)$formData['role_id']) {
                    $roleName = $r['display_name'];
                    break;
                }
            }

            logCreateUser(
                (int)sessionGet('user_id'),
                sessionGet('username', ''),
                $formData['username'],
                $roleName
            );

            redirectWith(
                'admin/users.php',
                'success',
                "User '{$formData['username']}' created successfully."
            );

        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                // Duplicate entry – determine which field
                if (str_contains($e->getMessage(), 'username')) {
                    $errors['username'] = 'This username is already taken.';
                } elseif (str_contains($e->getMessage(), 'email')) {
                    $errors['email'] = 'This email address is already registered.';
                } else {
                    $errors['general'] = 'A user with those details already exists.';
                }
            } else {
                error_log('[HydroFilt] users_add error: ' . $e->getMessage());
                $errors['general'] = 'A database error occurred. Please try again.';
            }
        }
    }
}

$pageTitle = 'Add User';
include __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center">
<div class="col-lg-7 col-xl-6">

<div class="card hf-card">
    <div class="card-header hf-card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-person-plus me-2"></i>Add New User</span>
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

        <form method="POST" action="<?= e(url('admin/users_add.php')) ?>" novalidate>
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
                           autocomplete="off"
                           required>
                    <?php if (isset($errors['username'])): ?>
                        <div class="invalid-feedback"><?= e($errors['username']) ?></div>
                    <?php endif; ?>
                </div>
                <div class="form-text">3–50 characters. Letters, numbers, underscores only.</div>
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
                           maxlength="150"
                           autocomplete="off"
                           required>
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
                    <option value="">— Select a role —</option>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= $r['id'] ?>"
                            <?= (string)$formData['role_id'] === (string)$r['id'] ? 'selected' : '' ?>>
                            <?= e($r['display_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['role_id'])): ?>
                    <div class="invalid-feedback"><?= e($errors['role_id']) ?></div>
                <?php endif; ?>
            </div>

            <!-- Password -->
            <div class="mb-3">
                <label for="password" class="form-label fw-semibold">
                    Password <span class="text-danger">*</span>
                </label>
                <div class="input-group">
                    <span class="input-group-text hf-input-icon">
                        <i class="bi bi-lock"></i>
                    </span>
                    <input type="password"
                           class="form-control hf-input <?= isset($errors['password']) ? 'is-invalid' : '' ?>"
                           id="password" name="password"
                           autocomplete="new-password"
                           minlength="8"
                           required>
                    <button class="btn btn-outline-secondary" type="button"
                            id="toggleAddPwd" tabindex="-1" aria-label="Show password">
                        <i class="bi bi-eye" id="toggleAddPwdIcon"></i>
                    </button>
                    <?php if (isset($errors['password'])): ?>
                        <div class="invalid-feedback"><?= e($errors['password']) ?></div>
                    <?php endif; ?>
                </div>
                <div class="form-text">Minimum 8 characters with uppercase, lowercase, number, and symbol.</div>
            </div>

            <!-- Confirm Password -->
            <div class="mb-3">
                <label for="password_confirm" class="form-label fw-semibold">
                    Confirm Password <span class="text-danger">*</span>
                </label>
                <div class="input-group">
                    <span class="input-group-text hf-input-icon">
                        <i class="bi bi-lock-fill"></i>
                    </span>
                    <input type="password"
                           class="form-control hf-input <?= isset($errors['password_confirm']) ? 'is-invalid' : '' ?>"
                           id="password_confirm" name="password_confirm"
                           autocomplete="new-password"
                           required>
                    <?php if (isset($errors['password_confirm'])): ?>
                        <div class="invalid-feedback"><?= e($errors['password_confirm']) ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Actions -->
            <div class="d-flex gap-2">
                <button type="submit" class="btn hf-btn-primary">
                    <i class="bi bi-person-plus me-1"></i>Create User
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

<script>
(function () {
    'use strict';
    var btn  = document.getElementById('toggleAddPwd');
    var inp  = document.getElementById('password');
    var icon = document.getElementById('toggleAddPwdIcon');
    if (btn && inp) {
        btn.addEventListener('click', function () {
            var show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
        });
    }
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
