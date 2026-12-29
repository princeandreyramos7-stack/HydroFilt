<?php
/**
 * HydroFilt – My Account
 * File: pages/account.php
 *
 * Available to all authenticated roles.
 * Allows the user to:
 *   1. View their profile (username, full name, email, role)
 *   2. Update their full name, username, and email
 *   3. Change their password (requires current password verification)
 *
 * Security:
 *   - requirePermission('manage_account') enforced server-side
 *   - CSRF tokens on both forms
 *   - password_verify() for current password check
 *   - password_hash() / hashPassword() for new password storage
 *   - PDO prepared statements
 *   - Unique email enforced at DB level, caught gracefully
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

requireLogin();
requirePermission('manage_account');

$pdo       = getDB();
$userId    = (int)sessionGet('user_id');

// Fetch current user record
$stmt = $pdo->prepare('
    SELECT u.id, u.username, u.full_name, u.email,
           u.last_login_at, u.created_at,
           r.display_name AS role_display, r.name AS role_name
    FROM   users u
    JOIN   roles r ON u.role_id = r.id
    WHERE  u.id = :id
');
$stmt->execute([':id' => $userId]);
$user = $stmt->fetch();

if (!$user) {
    // Should never happen for a logged-in user, but handle gracefully
    destroySession();
    redirect('login.php');
}

// ── Form state ────────────────────────────────────────────────────────────
$profileErrors  = [];
$passwordErrors = [];

$profileData = [
    'full_name' => $user['full_name'],
    'username'  => $user['username'],
    'email'     => $user['email'],
];

// ── POST – Profile Update ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('form_type') === 'profile') {
    verifyCsrf();

    $profileData['full_name'] = sanitizeString(post('full_name'));
    $profileData['username']  = sanitizeString(post('username'));
    $profileData['email']     = sanitizeString(post('email'));

    // Validate
    if ($profileData['full_name'] === '') {
        $profileErrors['full_name'] = 'Full name is required.';
    } elseif (strlen($profileData['full_name']) > 150) {
        $profileErrors['full_name'] = 'Full name must be 150 characters or fewer.';
    }

    if ($profileData['username'] === '') {
        $profileErrors['username'] = 'Username is required.';
    } elseif (!isValidUsername($profileData['username'])) {
        $profileErrors['username'] = 'Username must be 3–50 characters using letters, numbers, or underscores.';
    }

    if ($profileData['email'] === '') {
        $profileErrors['email'] = 'Email address is required.';
    } elseif (!isValidEmail($profileData['email'])) {
        $profileErrors['email'] = 'Please enter a valid email address.';
    }

    if (empty($profileErrors)) {
        try {
            $upd = $pdo->prepare('
                UPDATE users
                SET    full_name  = :full_name,
                       username   = :username,
                       email      = :email,
                       updated_at = NOW()
                WHERE  id = :id
            ');
            $upd->execute([
                ':full_name' => $profileData['full_name'],
                ':username'  => $profileData['username'],
                ':email'     => $profileData['email'],
                ':id'        => $userId,
            ]);

            // Keep identity displayed by the current session in sync.
            $_SESSION['full_name'] = $profileData['full_name'];
            $_SESSION['username'] = $profileData['username'];

            logActivity($userId, 'UPDATE_USER',
                $profileData['username'] . ' updated their own profile (full_name, username, email).'
            );

            // Re-fetch user to reflect changes
            $stmt->execute([':id' => $userId]);
            $user = $stmt->fetch();

            setFlash('success', 'Profile updated successfully.');
            redirect('pages/account.php');

        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                if (str_contains($e->getMessage(), 'username')) {
                    $profileErrors['username'] = 'This username is already used by another account.';
                } elseif (str_contains($e->getMessage(), 'email')) {
                    $profileErrors['email'] = 'This email address is already used by another account.';
                } else {
                    $profileErrors['general'] = 'That username or email is already in use.';
                }
            } else {
                error_log('[HydroFilt] account profile update error: ' . $e->getMessage());
                $profileErrors['general'] = 'A database error occurred. Please try again.';
            }
        }
    }
}

// ── POST – Password Change ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('form_type') === 'password') {
    verifyCsrf();

    $currentPassword    = post('current_password');
    $newPassword        = post('new_password');
    $newPasswordConfirm = post('new_password_confirm');

    // Validate current password
    if ($currentPassword === '') {
        $passwordErrors['current_password'] = 'Please enter your current password.';
    } else {
        // Fetch hash fresh from DB (not from session)
        $hashStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
        $hashStmt->execute([':id' => $userId]);
        $currentHash = $hashStmt->fetchColumn();

        if (!verifyPassword($currentPassword, $currentHash)) {
            $passwordErrors['current_password'] = 'Current password is incorrect.';
        }
    }

    if ($newPassword === '') {
        $passwordErrors['new_password'] = 'New password is required.';
    } elseif (!isStrongPassword($newPassword)) {
        $passwordErrors['new_password'] = 'Password must be at least 8 characters with uppercase, lowercase, number, and symbol.';
    } elseif ($newPassword === $currentPassword) {
        $passwordErrors['new_password'] = 'New password must be different from your current password.';
    }

    if ($newPasswordConfirm === '') {
        $passwordErrors['new_password_confirm'] = 'Please confirm your new password.';
    } elseif ($newPassword !== $newPasswordConfirm) {
        $passwordErrors['new_password_confirm'] = 'Passwords do not match.';
    }

    if (empty($passwordErrors)) {
        $upd = $pdo->prepare('
            UPDATE users
            SET    password_hash = :hash,
                   updated_at    = NOW()
            WHERE  id = :id
        ');
        $upd->execute([
            ':hash' => hashPassword($newPassword),
            ':id'   => $userId,
        ]);

        logChangePassword($userId, sessionGet('username', ''), true);

        setFlash('success', 'Password changed successfully. Please log in again with your new password.');
        // Force re-login after password change for security
        performLogout();
    }
}

$pageTitle = 'My Account';
include __DIR__ . '/includes/header.php';
?>

<p class="text-muted mb-3">Manage your account information and security settings.</p>

<div class="card hf-card mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="row g-4 align-items-center">
            <div class="col-12 col-lg-5">
                <div class="d-flex align-items-center gap-3">
                    <div class="hf-avatar hf-avatar--lg flex-shrink-0">
                        <?= strtoupper(substr($user['full_name'], 0, 1)) ?>
                    </div>
                    <div class="text-break">
                        <h5 class="fw-bold mb-1"><?= e($user['full_name']) ?></h5>
                        <p class="text-muted mb-2">@<?= e($user['username']) ?></p>
                        <span class="badge hf-role-badge"><?= e($user['role_display']) ?></span>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-7">
                <div class="row g-3 small">
                    <div class="col-12 col-sm-6">
                        <div class="text-muted mb-1"><i class="bi bi-envelope me-1"></i>Email</div>
                        <div class="fw-semibold text-break"><?= e($user['email']) ?></div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="text-muted mb-1"><i class="bi bi-clock-history me-1"></i>Last Login</div>
                        <div class="fw-semibold"><?= e(formatDate($user['last_login_at'], 'M d, Y')) ?></div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="text-muted mb-1"><i class="bi bi-calendar-plus me-1"></i>Member Since</div>
                        <div class="fw-semibold"><?= e(formatDate($user['created_at'], 'M d, Y')) ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <!-- Profile Update Form -->
        <div class="card hf-card">
            <div class="card-header hf-card-header">
                <i class="bi bi-person-lines-fill me-2"></i>Edit Profile
            </div>
            <div class="card-body">

                <?php if (!empty($profileErrors['general'])): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        <?= e($profileErrors['general']) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" novalidate>
                    <?= csrfField() ?>
                    <input type="hidden" name="form_type" value="profile">

                    <!-- Username -->
                    <div class="mb-3">
                        <label for="username" class="form-label fw-semibold">
                            Username <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text hf-input-icon">@</span>
                            <input type="text"
                                   class="form-control hf-input <?= isset($profileErrors['username']) ? 'is-invalid' : '' ?>"
                                   id="username" name="username"
                                   value="<?= e($profileData['username']) ?>"
                                   maxlength="50" pattern="[a-zA-Z0-9_]{3,50}" required>
                            <?php if (isset($profileErrors['username'])): ?>
                                <div class="invalid-feedback"><?= e($profileErrors['username']) ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="form-text">Use 3–50 letters, numbers, or underscores.</div>
                    </div>

                    <!-- Role (read-only) -->
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Role</label>
                        <input type="text"
                               class="form-control hf-input bg-light"
                               value="<?= e($user['role_display']) ?>"
                               readonly disabled>
                    </div>

                    <!-- Full Name -->
                    <div class="mb-3">
                        <label for="full_name" class="form-label fw-semibold">
                            Full Name <span class="text-danger">*</span>
                        </label>
                        <input type="text"
                               class="form-control hf-input
                                      <?= isset($profileErrors['full_name']) ? 'is-invalid' : '' ?>"
                               id="full_name" name="full_name"
                               value="<?= e($profileData['full_name']) ?>"
                               maxlength="150" required>
                        <?php if (isset($profileErrors['full_name'])): ?>
                            <div class="invalid-feedback">
                                <?= e($profileErrors['full_name']) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Email -->
                    <div class="mb-4">
                        <label for="email" class="form-label fw-semibold">
                            Email Address <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text hf-input-icon">
                                <i class="bi bi-envelope"></i>
                            </span>
                            <input type="email"
                                   class="form-control hf-input
                                          <?= isset($profileErrors['email']) ? 'is-invalid' : '' ?>"
                                   id="email" name="email"
                                   value="<?= e($profileData['email']) ?>"
                                   maxlength="150" required>
                            <?php if (isset($profileErrors['email'])): ?>
                                <div class="invalid-feedback">
                                    <?= e($profileErrors['email']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <button type="submit" class="btn hf-btn-primary">
                        <i class="bi bi-floppy me-1"></i>Save Profile
                    </button>
                </form>
            </div>
        </div>

    </div>
    <div class="col-lg-6">
        <!-- Password Change Form -->
        <div class="card hf-card">
            <div class="card-header hf-card-header">
                <i class="bi bi-key me-2"></i>Change Password
            </div>
            <div class="card-body">

                <div class="alert alert-info small mb-3">
                    <i class="bi bi-info-circle me-1"></i>
                    After changing your password you will be logged out and must sign in again.
                </div>

                <form method="POST" action="" novalidate
                      id="passwordForm">
                    <?= csrfField() ?>
                    <input type="hidden" name="form_type" value="password">

                    <!-- Current Password -->
                    <div class="mb-3">
                        <label for="current_password" class="form-label fw-semibold">
                            Current Password <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text hf-input-icon">
                                <i class="bi bi-lock-fill"></i>
                            </span>
                            <input type="password"
                                   class="form-control hf-input
                                          <?= isset($passwordErrors['current_password']) ? 'is-invalid' : '' ?>"
                                   id="current_password" name="current_password"
                                   autocomplete="current-password"
                                   required>
                            <button class="btn btn-outline-secondary"
                                    type="button" id="toggleCurrPwd" tabindex="-1"
                                    aria-label="Show current password">
                                <i class="bi bi-eye" id="toggleCurrPwdIcon"></i>
                            </button>
                            <?php if (isset($passwordErrors['current_password'])): ?>
                                <div class="invalid-feedback">
                                    <?= e($passwordErrors['current_password']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- New Password -->
                    <div class="mb-3">
                        <label for="new_password" class="form-label fw-semibold">
                            New Password <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text hf-input-icon">
                                <i class="bi bi-lock"></i>
                            </span>
                            <input type="password"
                                   class="form-control hf-input
                                          <?= isset($passwordErrors['new_password']) ? 'is-invalid' : '' ?>"
                                   id="new_password" name="new_password"
                                   autocomplete="new-password"
                                   minlength="8"
                                   required>
                            <button class="btn btn-outline-secondary"
                                    type="button" id="toggleNewPwd" tabindex="-1"
                                    aria-label="Show new password">
                                <i class="bi bi-eye" id="toggleNewPwdIcon"></i>
                            </button>
                            <?php if (isset($passwordErrors['new_password'])): ?>
                                <div class="invalid-feedback">
                                    <?= e($passwordErrors['new_password']) ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Strength bar -->
                        <div class="mt-2">
                            <div class="progress" style="height:4px">
                                <div class="progress-bar" id="pwdStrengthBar"
                                     role="progressbar" style="width:0%"></div>
                            </div>
                            <div class="form-text" id="pwdStrengthLabel"></div>
                        </div>
                        <div class="form-text">At least 8 characters with uppercase, lowercase, number, and symbol.</div>
                    </div>

                    <!-- Confirm New Password -->
                    <div class="mb-4">
                        <label for="new_password_confirm" class="form-label fw-semibold">
                            Confirm New Password <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text hf-input-icon">
                                <i class="bi bi-lock-fill"></i>
                            </span>
                            <input type="password"
                                   class="form-control hf-input
                                          <?= isset($passwordErrors['new_password_confirm']) ? 'is-invalid' : '' ?>"
                                   id="new_password_confirm" name="new_password_confirm"
                                   autocomplete="new-password"
                                   required>
                            <?php if (isset($passwordErrors['new_password_confirm'])): ?>
                                <div class="invalid-feedback">
                                    <?= e($passwordErrors['new_password_confirm']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-warning fw-semibold">
                        <i class="bi bi-key me-1"></i>Change Password
                    </button>
                </form>

            </div>
        </div>

    </div><!-- /.password column -->

</div><!-- /.row -->

<script>
(function () {
    'use strict';

    // ── Password show/hide toggles ──────────────────────────────────────
    function makeToggle(btnId, inputId, iconId) {
        var btn  = document.getElementById(btnId);
        var inp  = document.getElementById(inputId);
        var icon = document.getElementById(iconId);
        if (btn && inp) {
            btn.addEventListener('click', function () {
                var show = inp.type === 'password';
                inp.type = show ? 'text' : 'password';
                icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
            });
        }
    }
    makeToggle('toggleCurrPwd', 'current_password', 'toggleCurrPwdIcon');
    makeToggle('toggleNewPwd',  'new_password',      'toggleNewPwdIcon');

    // ── Password strength indicator ─────────────────────────────────────
    var newPwdInput  = document.getElementById('new_password');
    var strengthBar  = document.getElementById('pwdStrengthBar');
    var strengthLbl  = document.getElementById('pwdStrengthLabel');

    if (newPwdInput && strengthBar) {
        newPwdInput.addEventListener('input', function () {
            var pwd    = this.value;
            var score  = 0;
            var labels = ['', 'Weak', 'Fair', 'Good', 'Strong'];
            var colors = ['', 'bg-danger', 'bg-warning', 'bg-info', 'bg-success'];

            if (pwd.length >= 8)                       score++;
            if (pwd.length >= 12)                      score++;
            if (/[A-Z]/.test(pwd) && /[a-z]/.test(pwd)) score++;
            if (/[0-9]/.test(pwd))                     score++;
            if (/[^A-Za-z0-9]/.test(pwd))              score = Math.min(score + 1, 4);

            score = Math.min(score, 4);

            strengthBar.style.width    = (score * 25) + '%';
            strengthBar.className      = 'progress-bar ' + (colors[score] || '');
            strengthLbl.textContent    = pwd.length === 0 ? '' : (labels[score] || '');
        });
    }

    // ── Confirm match indicator ─────────────────────────────────────────
    var confirmInput = document.getElementById('new_password_confirm');
    if (confirmInput && newPwdInput) {
        confirmInput.addEventListener('input', function () {
            if (this.value === '') return;
            if (this.value === newPwdInput.value) {
                this.classList.remove('is-invalid');
                this.classList.add('is-valid');
            } else {
                this.classList.remove('is-valid');
                this.classList.add('is-invalid');
            }
        });
    }
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
