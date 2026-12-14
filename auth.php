<?php
/**
 * HydroFilt – Authentication Middleware
 * File: includes/auth.php
 *
 * Provides functions that every protected page calls at the top:
 *
 *   requireLogin();                      → redirect to login if not authenticated
 *   requirePermission('view_dashboard'); → 403 if user lacks the permission
 *   requireRole('admin');                → 403 if user is not that role
 *
 * Also provides the login/logout logic used by login.php and logout.php.
 *
 * Dependencies (must be included before this file):
 *   config/config.php, config/database.php,
 *   includes/session.php, includes/functions.php,
 *   includes/activity_log.php
 */

declare(strict_types=1);

// ===========================================================================
// BOOTSTRAP GUARD
// ===========================================================================
// Ensure the session is running before any auth check is attempted.
// initSession() is idempotent – safe to call multiple times.
if (session_status() !== PHP_SESSION_ACTIVE) {
    initSession();
}


// ===========================================================================
// ACCESS CONTROL HELPERS
// ===========================================================================

/**
 * Ensure the visitor is logged in.
 * If not, store the intended URL in session and redirect to login.
 */
function requireLogin(): void
{
    if (!isLoggedIn()) {
        // Remember where the user was trying to go
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? '';
        redirect('login.php');
    }
}

/**
 * Require a specific permission slug.
 * Calls requireLogin() first, then checks the permission array in session.
 * Sends HTTP 403 and shows the unauthorized page on failure.
 *
 * @param string $permission  A slug from the permissions table, e.g. 'view_dashboard'
 */
function requirePermission(string $permission): void
{
    requireLogin();

    $userPermissions = sessionGet('permissions', []);

    if (!in_array($permission, $userPermissions, true)) {
        showUnauthorized(
            "Your account does not have the '{$permission}' permission required to access this page."
        );
    }
}

/**
 * Require a specific role name (slug).
 * Calls requireLogin() first.
 *
 * @param string $role  e.g. 'admin', 'health_worker', 'barangay_official'
 */
function requireRole(string $role): void
{
    requireLogin();

    if (sessionGet('role_name') !== $role) {
        showUnauthorized(
            "This page requires the '{$role}' role."
        );
    }
}

/**
 * Check if the current user has a permission without aborting.
 * Useful for conditionally rendering UI elements.
 */
function hasPermission(string $permission): bool
{
    if (!isLoggedIn()) {
        return false;
    }
    return in_array($permission, sessionGet('permissions', []), true);
}

/**
 * Check if the current user has a specific role without aborting.
 */
function hasRole(string $role): bool
{
    return isLoggedIn() && sessionGet('role_name') === $role;
}

/**
 * Terminate the request with a 403 page.
 * Includes the full unauthorized view if possible, otherwise sends a minimal response.
 */
function showUnauthorized(string $reason = ''): never
{
    http_response_code(403);
    // In the flat layout, __DIR__ is the project root (capstonewebsite/)
    $unauthorizedPage = __DIR__ . '/unauthorized.php';
    if (file_exists($unauthorizedPage)) {
        // Pass reason as a global so unauthorized.php can display it
        $GLOBALS['_unauthorized_reason'] = $reason;
        include $unauthorizedPage;
    } else {
        echo '<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body>'
            . '<h2>403 – Access Denied</h2>'
            . '<p>You do not have permission to access this page.</p>'
            . '</body></html>';
    }
    exit;
}


// ===========================================================================
// LOGIN LOGIC
// ===========================================================================

/**
 * Attempt to log in a user with the given credentials.
 *
 * Returns an associative array:
 *   ['success' => true,  'user' => [...]]
 *   ['success' => false, 'error' => 'Generic message']
 *
 * Intentionally uses a generic error message to avoid username enumeration.
 */
function attemptLogin(string $identifier, string $password): array
{
    $genericError = 'Invalid username/email or password.';

    if (empty($identifier) || empty($password)) {
        return ['success' => false, 'error' => $genericError, 'bad_credentials' => true];
    }

    $pdo = getDB();

    // Fetch user with role name in one query
    $stmt = $pdo->prepare('
        SELECT u.id,
               u.username,
               u.full_name,
               u.email,
               u.password_hash,
               u.is_active,
               u.role_id,
               r.name  AS role_name,
               r.display_name AS role_display
        FROM   users u
        JOIN   roles r ON u.role_id = r.id
        WHERE  u.username = :username_identifier
           OR  LOWER(u.email) = LOWER(:email_identifier)
        LIMIT  1
    ');
    $stmt->execute([
        ':username_identifier' => $identifier,
        ':email_identifier'    => $identifier,
    ]);
    $user = $stmt->fetch();

    // User not found – return generic error (same message as wrong password)
    if (!$user) {
        return ['success' => false, 'error' => $genericError, 'bad_credentials' => true];
    }

    // Verify password
    if (!password_verify($password, $user['password_hash'])) {
        return ['success' => false, 'error' => $genericError, 'bad_credentials' => true];
    }

    // Check account_status if the column exists (added by migration_invitations.sql).
    // Gracefully skipped if migration has not been run yet.
    try {
        $statusStmt = $pdo->prepare(
            'SELECT account_status FROM users WHERE id = :id LIMIT 1'
        );
        $statusStmt->execute([':id' => $user['id']]);
        $statusRow = $statusStmt->fetch();
        $accountStatus = $statusRow['account_status'] ?? 'active';

        if ($accountStatus === 'pending') {
            return ['success' => false, 'error' => 'Your account is awaiting administrator approval.'];
        }
        if ($accountStatus === 'rejected') {
            return ['success' => false, 'error' => 'Your registration was not approved. Please contact the barangay administrator for assistance.'];
        }
    } catch (PDOException) {
        // Column does not exist yet — migration_invitations.sql not yet run.
        // Login proceeds normally; run the migration to enable approval workflow.
    }

    // Ordinary deactivated accounts remain blocked after registration status
    // has been checked, so pending users receive the correct approval message.
    if (!(bool)$user['is_active']) {
        return ['success' => false, 'error' => 'Your account has been deactivated. Please contact the administrator.'];
    }

    // Pending approval — registered via invitation, not yet approved
    if (isset($user['account_status']) && $user['account_status'] === 'pending') {
        return ['success' => false, 'error' => 'Your account is awaiting administrator approval.'];
    }

    // Rejected application
    if (isset($user['account_status']) && $user['account_status'] === 'rejected') {
        return ['success' => false, 'error' => 'Your registration was not approved. Please contact the barangay administrator for assistance.'];
    }

    // Load this user's permissions from role_permissions
    $permissions = loadPermissionsForRole((int)$user['role_id']);

    // Update last_login_at
    $upd = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
    $upd->execute([':id' => $user['id']]);

    return [
        'success'     => true,
        'user'        => $user,
        'permissions' => $permissions,
    ];
}

/**
 * Load all permission slugs for a given role_id.
 * Returns a plain array of strings: ['view_dashboard', 'view_realtime', ...]
 */
function loadPermissionsForRole(int $roleId): array
{
    $pdo  = getDB();
    $stmt = $pdo->prepare('
        SELECT p.slug
        FROM   role_permissions rp
        JOIN   permissions p ON rp.permission_id = p.id
        WHERE  rp.role_id = :role_id
    ');
    $stmt->execute([':role_id' => $roleId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Reload permissions for the current session user from the database.
 * Call this after an admin changes a user's role.
 */
function refreshSessionPermissions(): void
{
    if (!isLoggedIn()) {
        return;
    }
    $permissions = loadPermissionsForRole((int)sessionGet('role_id'));
    $_SESSION['permissions'] = $permissions;
}


// ===========================================================================
// LOGOUT LOGIC
// ===========================================================================

/**
 * Log out the current user.
 *   1. Records LOGOUT in activity_logs
 *   2. Destroys the session
 *   3. Redirects to login.php
 */
function performLogout(): never
{
    if (isLoggedIn()) {
        logActivity(
            (int)sessionGet('user_id'),
            'LOGOUT',
            sessionGet('username', '') . ' logged out.'
        );
    }

    destroySession();
    redirect('login.php');
}


// ===========================================================================
// PASSWORD UTILITIES
// ===========================================================================

/**
 * Hash a plaintext password using bcrypt.
 * Always use this instead of calling password_hash() directly.
 */
function hashPassword(string $plaintext): string
{
    return password_hash($plaintext, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
}

/**
 * Verify a plaintext password against a stored hash.
 * Returns true on match.
 */
function verifyPassword(string $plaintext, string $hash): bool
{
    return password_verify($plaintext, $hash);
}

// ===========================================================================
// LIVE ACCOUNT CHECK (every request)
// ===========================================================================

/**
 * Re-check the logged-in account against the database on every request, so
 * changes made by an Administrator apply immediately instead of at next login:
 *   - deactivated, archived, deleted, pending or rejected → signed out now
 *   - role or permissions changed → new access applies on the next page
 *   - name/username changed → shown immediately
 */
function revalidateSessionUser(): void
{
    if (empty($_SESSION['logged_in']) || empty($_SESSION['user_id'])) {
        return;
    }

    try {
        $pdo = getDB();
        $user = null;
        // Newest schema first; fall back if optional columns are missing.
        $queries = [
            'SELECT u.id, u.username, u.full_name, u.role_id, u.is_active, u.account_status,
                    u.archived_at, r.name AS role_name
             FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id LIMIT 1',
            'SELECT u.id, u.username, u.full_name, u.role_id, u.is_active, u.account_status,
                    NULL AS archived_at, r.name AS role_name
             FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id LIMIT 1',
            'SELECT u.id, u.username, u.full_name, u.role_id, u.is_active, "active" AS account_status,
                    NULL AS archived_at, r.name AS role_name
             FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id LIMIT 1',
        ];
        foreach ($queries as $sql) {
            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':id' => (int)$_SESSION['user_id']]);
                $user = $stmt->fetch() ?: false;
                break;
            } catch (PDOException $e) {
                if ($e->getCode() !== '42S22') throw $e; // only "unknown column" falls through
            }
        }
    } catch (Throwable $e) {
        // Database unreachable: keep the session; pages will show their own DB error.
        error_log('[HydroFilt] Session revalidation skipped: ' . $e->getMessage());
        return;
    }

    $allowed = $user
        && (bool)$user['is_active']
        && ($user['account_status'] ?? 'active') === 'active'
        && $user['archived_at'] === null;

    if (!$allowed) {
        destroySession();
        // Fresh session so the login page can show why and keep a CSRF token.
        session_id('');
        session_start();
        $_SESSION['last_activity'] = time();
        $_SESSION['last_regenerated'] = time();
        $_SESSION['login_notice'] = 'Your account access has been changed by the administrator. Please contact the administrator if you need help.';
        return;
    }

    $roleChanged = (int)$user['role_id'] !== (int)($_SESSION['role_id'] ?? 0);
    $_SESSION['username']    = $user['username'];
    $_SESSION['full_name']   = $user['full_name'];
    $_SESSION['role_id']     = (int)$user['role_id'];
    $_SESSION['role_name']   = $user['role_name'];
    $_SESSION['permissions'] = loadPermissionsForRole((int)$user['role_id']);
    if ($roleChanged) {
        regenerateSession(); // privilege change
    }
}

revalidateSessionUser();
