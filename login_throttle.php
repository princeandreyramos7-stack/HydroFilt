<?php
/**
 * HydroFilt – Login attempt limit
 * File: login_throttle.php  (used by login.php)
 *
 * Blocks password guessing:
 *   - 5 wrong passwords for the same username/email within 15 minutes
 *     → that account is locked for 15 minutes.
 *   - 20 wrong passwords from the same IP address within 15 minutes
 *     → that IP is locked for 15 minutes (stops guessing across many accounts).
 *
 * Only wrong username/password counts. A correct password for a pending,
 * rejected or deactivated account does not count as a failure.
 * A successful login clears the failures for that username/email.
 *
 * The login_attempts table is created automatically the first time.
 */

declare(strict_types=1);

const LOGIN_MAX_FAILS_PER_ACCOUNT = 5;
const LOGIN_MAX_FAILS_PER_IP      = 20;
const LOGIN_LOCK_MINUTES          = 15;

/** Create the login_attempts table if this database does not have it yet. */
function loginThrottleReady(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            identifier   VARCHAR(150)    NOT NULL,
            ip_address   VARCHAR(45)     NOT NULL,
            attempted_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_la_identifier (identifier, attempted_at),
            KEY idx_la_ip (ip_address, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $ready = true;
    } catch (PDOException $e) {
        error_log('[HydroFilt] login_attempts table unavailable: ' . $e->getMessage());
        $ready = false;
    }
    return $ready;
}

function loginThrottleKey(string $identifier): string
{
    return mb_substr(mb_strtolower(trim($identifier)), 0, 150);
}

/**
 * Return how many seconds the login is still locked for (0 = not locked).
 */
function loginLockedSeconds(PDO $pdo, string $identifier, string $ip): int
{
    if (!loginThrottleReady($pdo)) {
        return 0;
    }
    $window = LOGIN_LOCK_MINUTES * 60;
    $checks = [
        ['identifier', loginThrottleKey($identifier), LOGIN_MAX_FAILS_PER_ACCOUNT],
        ['ip_address', $ip, LOGIN_MAX_FAILS_PER_IP],
    ];
    $wait = 0;
    foreach ($checks as [$column, $value, $limit]) {
        if ($value === '') {
            continue;
        }
        // The lock lasts until the oldest of the last $limit failures is 15 minutes old.
        $stmt = $pdo->prepare("SELECT attempted_at FROM login_attempts
            WHERE {$column} = :value AND attempted_at > NOW() - INTERVAL {$window} SECOND
            ORDER BY attempted_at DESC LIMIT {$limit}");
        $stmt->execute([':value' => $value]);
        $times = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($times) >= $limit) {
            $oldest = $pdo->prepare('SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), :t + INTERVAL ' . $window . ' SECOND))');
            $oldest->execute([':t' => end($times)]);
            $wait = max($wait, (int)$oldest->fetchColumn());
        }
    }
    return $wait;
}

/** How many tries are left for this username/email before it locks. */
function loginAttemptsLeft(PDO $pdo, string $identifier): int
{
    if (!loginThrottleReady($pdo)) {
        return LOGIN_MAX_FAILS_PER_ACCOUNT;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts
        WHERE identifier = :id AND attempted_at > NOW() - INTERVAL ' . (LOGIN_LOCK_MINUTES * 60) . ' SECOND');
    $stmt->execute([':id' => loginThrottleKey($identifier)]);
    return max(0, LOGIN_MAX_FAILS_PER_ACCOUNT - (int)$stmt->fetchColumn());
}

function recordLoginFailure(PDO $pdo, string $identifier, string $ip): void
{
    if (!loginThrottleReady($pdo)) {
        return;
    }
    $pdo->prepare('INSERT INTO login_attempts (identifier, ip_address) VALUES (:id, :ip)')
        ->execute([':id' => loginThrottleKey($identifier), ':ip' => $ip]);

    // Keep the table small: drop records older than one day (about 1 in 50 requests).
    if (random_int(1, 50) === 1) {
        $pdo->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
    }
}

/** Clear failures after a successful login (both the typed name and the account's username/email). */
function clearLoginFailures(PDO $pdo, array $identifiers): void
{
    if (!loginThrottleReady($pdo)) {
        return;
    }
    $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE identifier = :id');
    foreach (array_unique(array_map('loginThrottleKey', $identifiers)) as $id) {
        if ($id !== '') {
            $stmt->execute([':id' => $id]);
        }
    }
}

function loginLockMessage(int $seconds): string
{
    $minutes = max(1, (int)ceil($seconds / 60));
    return 'Too many failed login attempts. Please try again in '
        . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '.';
}
