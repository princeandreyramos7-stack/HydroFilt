<?php
/**
 * HydroFilt public account-request page.
 * New accounts remain inactive and pending until an Administrator assigns an
 * operational role and approves them in User Management.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (isLoggedIn()) {
    redirect('pages/dashboard.php');
}

// The public registration experience lives in the landing-page modal. Keep
// embedded requests here for the modal and POST requests here for processing.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && get('embedded') !== '1') {
    redirect('index.php?register=1');
}

$pdo = getDB();
$errors = [];
$success = false;
$embedded = get('embedded') === '1';
$formData = [
    'full_name' => '',
    'username' => '',
    'email' => '',
    'contact_number' => '',
    'designation' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $formData['full_name'] = sanitizeString(post('full_name'));
    $formData['username'] = sanitizeString(post('username'));
    $formData['email'] = sanitizeString(post('email'));
    $formData['contact_number'] = sanitizeString(post('contact_number'));
    $formData['designation'] = sanitizeString(post('designation'));
    $registrationCode = trim(post('registration_code'));
    $password = post('password');
    $passwordConfirm = post('password_confirm');

    if ($formData['full_name'] === '') {
        $errors['full_name'] = 'Full name is required.';
    } elseif (strlen($formData['full_name']) > 150) {
        $errors['full_name'] = 'Full name must be 150 characters or fewer.';
    } elseif (!preg_match("/^\\p{L}[\\p{L}\\s.'\\-]*$/u", $formData['full_name'])) {
        $errors['full_name'] = 'Full name may only contain letters, spaces, periods, hyphens, and apostrophes.';
    }

    if ($formData['username'] === '') {
        $errors['username'] = 'Username is required.';
    } elseif (!isValidUsername($formData['username'])) {
        $errors['username'] = 'Username must be 3–50 characters using letters, numbers, and underscores only.';
    }

    if ($formData['email'] === '') {
        $errors['email'] = 'Email address is required.';
    } elseif (!isValidEmail($formData['email'])) {
        $errors['email'] = 'Please enter a valid email address.';
    }

    if ($formData['contact_number'] === '') {
        $errors['contact_number'] = 'Contact number is required.';
    } elseif (!preg_match('/^[0-9]{11}$/', $formData['contact_number'])) {
        $errors['contact_number'] = 'Contact number must contain exactly 11 digits.';
    }

    if ($formData['designation'] === '') {
        $errors['designation'] = 'Position or designation is required.';
    } elseif (strlen($formData['designation']) > 100) {
        $errors['designation'] = 'Position or designation must be 100 characters or fewer.';
    }

    if ($registrationCode === '') {
        $errors['registration_code'] = 'Invalid or expired registration code.';
    }

    if ($password === '') {
        $errors['password'] = 'Password is required.';
    } elseif (!isStrongPassword($password)) {
        $errors['password'] = 'Password must be at least 8 characters with uppercase, lowercase, number, and symbol.';
    }

    if ($passwordConfirm === '') {
        $errors['password_confirm'] = 'Please confirm your password.';
    } elseif ($password !== $passwordConfirm) {
        $errors['password_confirm'] = 'Passwords do not match.';
    }

    if (!$errors) {
        try {
            $contactStmt = $pdo->prepare(
                'SELECT 1 FROM users WHERE contact_number = :contact_number LIMIT 1'
            );
            $contactStmt->execute([':contact_number' => $formData['contact_number']]);
            if ($contactStmt->fetchColumn()) {
                $errors['contact_number'] = 'This contact number is already registered.';
                throw new DomainException('Duplicate contact number.');
            }

            $pdo->beginTransaction();

            // Lock the matching code row until its use counter and the new
            // pending account are committed together. Only the hash is stored.
            $codeStmt = $pdo->prepare(
                'SELECT id, status, max_uses, use_count, expires_at
                 FROM user_invitations
                 WHERE token_hash = :token_hash
                 LIMIT 1 FOR UPDATE'
            );
            $codeStmt->execute([':token_hash' => hash('sha256', $registrationCode)]);
            $code = $codeStmt->fetch();
            if (!$code
                || $code['status'] !== 'pending'
                || strtotime((string)$code['expires_at']) <= time()
                || (int)$code['use_count'] >= (int)$code['max_uses']) {
                $pdo->rollBack();
                $errors['registration_code'] = 'Invalid or expired registration code.';
                throw new DomainException('Registration code rejected.');
            }

            // users.role_id is non-null in the existing schema. Use the
            // least-privileged operational role provisionally; it cannot be
            // used while the account is pending and approval overwrites it.
            $provisionalRoleStmt = $pdo->prepare(
                'SELECT id FROM roles WHERE name = "barangay_official" LIMIT 1'
            );
            $provisionalRoleStmt->execute();
            $provisionalRoleId = (int)$provisionalRoleStmt->fetchColumn();
            if ($provisionalRoleId <= 0) {
                throw new RuntimeException('The registration role configuration is unavailable.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO users
                    (role_id, username, email, password_hash, full_name,
                     contact_number, designation, is_active, account_status)
                 VALUES
                    (:role_id, :username, :email, :password_hash, :full_name,
                     :contact_number, :designation, 0, "pending")'
            );
            $stmt->execute([
                ':role_id' => $provisionalRoleId,
                ':username' => $formData['username'],
                ':email' => $formData['email'],
                ':password_hash' => hashPassword($password),
                ':full_name' => $formData['full_name'],
                ':contact_number' => $formData['contact_number'],
                ':designation' => $formData['designation'],
            ]);

            $newUserId = (int)$pdo->lastInsertId();
            $newUseCount = (int)$code['use_count'] + 1;
            $newCodeStatus = $newUseCount >= (int)$code['max_uses'] ? 'used' : 'pending';
            $pdo->prepare(
                'UPDATE user_invitations
                 SET use_count = :use_count, status = :status,
                     used_by = :used_by, used_at = CURRENT_TIMESTAMP
                 WHERE id = :id'
            )->execute([
                ':use_count' => $newUseCount,
                ':status' => $newCodeStatus,
                ':used_by' => $newUserId,
                ':id' => (int)$code['id'],
            ]);

            logActivity(
                $newUserId,
                'REGISTER_REQUEST',
                "'{$formData['username']}' submitted a public account request. Pending administrator approval."
            );
            $pdo->commit();
            $success = true;
        } catch (DomainException) {
            // The public message is intentionally generic.
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'username')) {
                $errors['username'] = 'This username is already taken. Please choose another.';
            } elseif ($e->getCode() === '23000' && str_contains($e->getMessage(), 'email')) {
                $errors['email'] = 'This email address is already registered.';
            } else {
                error_log('[HydroFilt] public registration error: ' . $e->getMessage());
                $errors['general'] = 'Registration could not be submitted. Please try again.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[HydroFilt] public registration configuration error: ' . $e->getMessage());
            $errors['general'] = 'Registration is temporarily unavailable. Please contact the administrator.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request an Account – <?= e(APP_NAME) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="<?= asset('vendor/bootstrap-icons/font/bootstrap-icons.min.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= asset('css/sjqibms-theme.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/sjqibms-theme.css') ?>" rel="stylesheet">
</head>
<body class="hf-login-body hf-register-body<?= $embedded ? ' hf-register-embedded' : '' ?><?= $success ? ' hf-register-success' : '' ?>">
<main class="hf-register-page">
    <div class="hf-register-landing">
        <section class="hf-register-landing-content">

            <?php if ($success): ?>
                <div class="text-center py-3">
                    <i class="bi bi-check-circle-fill text-success fs-1 d-block mb-3"></i>
                    <h2 class="hf-login-heading">Registration Submitted</h2>
                    <p class="text-muted">Registration submitted. Please wait for administrator approval. You can sign in after an Administrator approves the request and assigns your role.</p>
                    <a href="<?= e(url('login.php')) ?>" class="btn hf-btn-primary mt-2">Go to Login</a>
                </div>
        </section>
    </div>
</main>
            <?php else: ?>
                <div class="hf-register-intro text-center">
                    <div class="hf-register-page-logo"><i class="bi bi-droplet-fill"></i> <?= e(APP_NAME) ?></div>
                    <h2 class="hf-login-heading">Create an Account Request</h2>
                    <p class="text-muted">Submit a registration request to access HydroFilt. Your account must be approved by the Administrator before you can sign in.</p>
                    <div class="hf-register-intro-actions">
                        <button type="button" class="btn hf-btn-primary" id="openRegistration">Register</button>
                        <a href="<?= e(url('login.php')) ?>" class="btn btn-outline-secondary">Back to Login</a>
                    </div>
                </div>
        </section>
    </div>
</main>

                <div class="hf-register-modal" id="registrationModal" role="dialog" aria-modal="true"
                     aria-labelledby="registrationModalTitle" aria-hidden="true" data-auto-open="<?= ($embedded || $errors) ? 'true' : 'false' ?>">
                    <div class="hf-register-modal-backdrop" data-close-registration></div>
                    <div class="hf-register-dialog" role="document">
                        <div class="hf-register-modal-header">
                            <div>
                                <button type="button" class="hf-login-back hf-register-back" data-close-registration aria-label="Back to homepage">
                                    <i class="bi bi-arrow-left" aria-hidden="true"></i>
                                    <span>Back</span>
                                </button>
                                <h2 id="registrationModalTitle">Registration Form</h2>
                                <p>All fields are required. Your account will be activated once approved by the Administrator.</p>
                            </div>
                        </div>
                        <div class="hf-register-modal-body">
                            <?php if (isset($errors['general'])): ?>
                                <div class="alert alert-danger"><?= e($errors['general']) ?></div>
                            <?php endif; ?>

                <form method="POST" action="<?= e(url($embedded ? 'register.php?embedded=1' : 'register.php')) ?>" novalidate id="regForm" class="hf-register-form">
                    <?= csrfField() ?>

                    <h3 class="hf-register-section">Personal Information</h3>

                    <div>
                        <label for="full_name" class="form-label fw-semibold">Full Name</label>
                        <input type="text" class="form-control hf-input <?= isset($errors['full_name']) ? 'is-invalid' : '' ?>"
                               id="full_name" name="full_name" value="<?= e($formData['full_name']) ?>"
                               placeholder="e.g., Juan Dela Cruz" maxlength="150" required>
                        <?php if (isset($errors['full_name'])): ?><div class="invalid-feedback"><?= e($errors['full_name']) ?></div><?php endif; ?>
                    </div>

                    <div>
                        <label for="contact_number" class="form-label fw-semibold">Contact Number</label>
                        <input type="text" class="form-control hf-input <?= isset($errors['contact_number']) ? 'is-invalid' : '' ?>"
                               id="contact_number" name="contact_number" value="<?= e($formData['contact_number']) ?>"
                               placeholder="e.g., 09171234567" minlength="11" maxlength="11"
                               inputmode="numeric" pattern="[0-9]{11}" autocomplete="tel" required>
                        <div class="invalid-feedback" id="contactNumberFeedback"><?= isset($errors['contact_number']) ? e($errors['contact_number']) : 'Enter exactly 11 digits.' ?></div>
                    </div>

                    <div>
                        <label for="email" class="form-label fw-semibold">Email Address</label>
                        <input type="email" class="form-control hf-input <?= isset($errors['email']) ? 'is-invalid' : '' ?>"
                               id="email" name="email" value="<?= e($formData['email']) ?>"
                               placeholder="e.g., juan@email.com" maxlength="150" autocomplete="email" required>
                        <?php if (isset($errors['email'])): ?><div class="invalid-feedback"><?= e($errors['email']) ?></div><?php endif; ?>
                    </div>

                    <div>
                        <label for="designation" class="form-label fw-semibold">Position / Designation</label>
                        <input type="text" class="form-control hf-input <?= isset($errors['designation']) ? 'is-invalid' : '' ?>"
                               id="designation" name="designation" value="<?= e($formData['designation']) ?>"
                               placeholder="e.g., Barangay Kagawad"
                               maxlength="100" required>
                        <?php if (isset($errors['designation'])): ?><div class="invalid-feedback"><?= e($errors['designation']) ?></div><?php endif; ?>
                    </div>

                    <h3 class="hf-register-section">Account Details</h3>

                    <div>
                        <label for="username" class="form-label fw-semibold">Username</label>
                        <input type="text" class="form-control hf-input <?= isset($errors['username']) ? 'is-invalid' : '' ?>"
                               id="username" name="username" value="<?= e($formData['username']) ?>"
                               placeholder="e.g., juan_delacruz" maxlength="50"
                               pattern="[a-zA-Z0-9_]{3,50}" autocomplete="username" required>
                        <?php if (isset($errors['username'])): ?><div class="invalid-feedback"><?= e($errors['username']) ?></div><?php endif; ?>
                    </div>

                    <div>
                        <label for="registration_code" class="form-label fw-semibold">Registration Code</label>
                        <input type="text" class="form-control hf-input <?= isset($errors['registration_code']) ? 'is-invalid' : '' ?>"
                               id="registration_code" name="registration_code" maxlength="128"
                               placeholder="Code from the Administrator" autocomplete="off" spellcheck="false" required>
                        <?php if (isset($errors['registration_code'])): ?><div class="invalid-feedback"><?= e($errors['registration_code']) ?></div><?php endif; ?>
                    </div>

                    <div>
                        <label for="password" class="form-label fw-semibold">Password</label>
                        <div class="input-group">
                            <input type="password" class="form-control hf-input <?= isset($errors['password']) ? 'is-invalid' : '' ?>"
                                   id="password" name="password" placeholder="Enter password"
                                   minlength="8" autocomplete="new-password" required>
                            <button type="button" class="btn btn-outline-secondary" id="togglePwd" aria-label="Show or hide password"><i class="bi bi-eye" id="togglePwdIcon"></i></button>
                            <?php if (isset($errors['password'])): ?><div class="invalid-feedback"><?= e($errors['password']) ?></div><?php endif; ?>
                        </div>
                    </div>

                    <div>
                        <label for="password_confirm" class="form-label fw-semibold">Confirm Password</label>
                        <input type="password" class="form-control hf-input <?= isset($errors['password_confirm']) ? 'is-invalid' : '' ?>"
                               id="password_confirm" name="password_confirm" placeholder="Re-enter password" autocomplete="new-password" required>
                        <?php if (isset($errors['password_confirm'])): ?><div class="invalid-feedback"><?= e($errors['password_confirm']) ?></div><?php endif; ?>
                    </div>

                    <p class="hf-register-hint"><i class="bi bi-info-circle" aria-hidden="true"></i> Password must be at least 8 characters with uppercase, lowercase, number, and symbol.</p>

                    <div class="hf-register-form-actions">
                        <button type="submit" class="btn hf-btn-primary" id="regBtn"><i class="bi bi-send me-2"></i>Submit Account Request</button>
                    </div>
                </form>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

<script>
(function () {
    'use strict';
    var modal = document.getElementById('registrationModal');
    var openButton = document.getElementById('openRegistration');
    var lastFocused = null;
    function openModal() {
        if (!modal) return;
        lastFocused = document.activeElement;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('hf-modal-open');
        var target = modal.querySelector('.is-invalid') || modal.querySelector('input:not([type="hidden"])');
        if (target) target.focus();
    }
    function closeModal() {
        if (!modal) return;
        if (document.body.classList.contains('hf-register-embedded') && window.parent !== window) {
            window.parent.postMessage('close-hydrofilt-registration', window.location.origin);
            return;
        }
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('hf-modal-open');
        if (lastFocused && typeof lastFocused.focus === 'function') lastFocused.focus();
    }
    if (openButton) openButton.addEventListener('click', openModal);
    document.querySelectorAll('[data-close-registration]').forEach(function (control) {
        control.addEventListener('click', closeModal);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal && modal.classList.contains('is-open')) closeModal();
    });
    if (modal && modal.dataset.autoOpen === 'true') openModal();

    // Remove characters that are not allowed as the user types or pastes,
    // keeping the cursor in place.
    function keepOnly(input, disallowed, maxLength) {
        var before = input.value;
        var cursor = input.selectionStart;
        var cleaned = before.replace(disallowed, '');
        if (maxLength) cleaned = cleaned.slice(0, maxLength);
        if (cleaned === before) return;
        var removedBeforeCursor = before.slice(0, cursor).length - before.slice(0, cursor).replace(disallowed, '').length;
        input.value = cleaned;
        var pos = Math.min(Math.max(cursor - removedBeforeCursor, 0), cleaned.length);
        try { input.setSelectionRange(pos, pos); } catch (e) {}
    }

    // Full Name: letters (including ñ and accents), spaces, period, hyphen, apostrophe only.
    var fullName = document.getElementById('full_name');
    if (fullName) {
        fullName.addEventListener('input', function () {
            keepOnly(fullName, /[^\p{L}\s.'\-]/gu);
            if (fullName.value.trim() !== '') fullName.classList.remove('is-invalid');
        });
    }

    // Contact Number: digits only, maximum of 11.
    var contact = document.getElementById('contact_number');
    var contactFeedback = document.getElementById('contactNumberFeedback');
    if (contact) {
        function checkContact(showError) {
            var isValid = /^[0-9]{11}$/.test(contact.value);
            var hasValue = contact.value.length > 0;
            var invalid = showError && hasValue && !isValid;
            contact.classList.toggle('is-invalid', invalid);
            contact.classList.toggle('is-valid', isValid);
            contact.setAttribute('aria-invalid', invalid ? 'true' : 'false');
            if (contactFeedback && invalid) contactFeedback.textContent = 'Enter exactly 11 digits.';
        }
        contact.addEventListener('input', function () {
            keepOnly(contact, /[^0-9]/g, 11);
            checkContact(contact.classList.contains('is-invalid'));
        });
        contact.addEventListener('blur', function () { checkContact(true); });
    }

    var button = document.getElementById('togglePwd');
    var password = document.getElementById('password');
    var icon = document.getElementById('togglePwdIcon');
    if (button && password) {
        button.addEventListener('click', function () {
            var show = password.type === 'password';
            password.type = show ? 'text' : 'password';
            if (icon) icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
        });
    }
    var form = document.getElementById('regForm');
    var submit = document.getElementById('regBtn');
    if (form && submit) {
        form.addEventListener('submit', function () {
            submit.disabled = true;
            submit.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Submitting…';
        });
    }
})();
</script>
</body>
</html>
