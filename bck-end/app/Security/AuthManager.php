<?php
declare(strict_types=1);
/**
 * AuthManager — staff authentication (Bims\Security).
 *
 * Login flow (doc 07):
 *  1. Rate-limit check BEFORE touching credentials (uniform failure).
 *  2. Look up active account by username; verify Argon2id/bcrypt hash.
 *  3. Rehash transparently when algorithm/cost upgraded.
 *  4. Open a server-side session record (staff_sessions) with an
 *     unguessable 128-bit token; the DB stores only its SHA-256.
 *  5. Enforce must_rotate: accounts that must rotate their password get
 *     a restricted session (change-password only).
 *
 *  6. Second step (TwoStep): until this session gave a code, or this browser
 *     gave one within TWO_STEP_HOURS, it has no permissions at all.
 *
 * Sessions are revocable server-side (logout revokes; an admin can revoke
 * any session via staff_sessions.revoked_at).
 */

namespace Bims\Security;

use Bims\Config\Config;
use Bims\Core\Database;
use Bims\Core\Response;
use Bims\Models\AuditLog;
use RuntimeException;

final class AuthManager
{
    /** The same for every failed sign-in: it must not tell which part was wrong. */
    public const FAILED = 'The username, password or role is not correct.';
    /** Role names on the sign-in page. */
    private const PAGE_ROLES = ['super_admin' => 'super', 'system_admin' => 'super', 'barangay_admin' => 'admin', 'secretary' => 'secretary', 'official' => 'official'];

    /**
     * Attempt staff login. Returns the staff record + permissions on success.
     * A role that is not the account's fails like a wrong password.
     * @throws RuntimeException prefixed with the error code
     *   AUTH_LOCKED (429) or AUTH_FAILED (401).
     */
    public static function login(string $username, string $password, string $ip, ?string $role = null): array
    {
        $blocked = RateLimiter::loginBlocked($username, $ip);
        if ($blocked > 0) {
            // Not recorded as a failure: retrying must not extend the wait.
            // Seconds are embedded directly after the code so the
            // controller can pass an int to Response::tooManyAttempts.
            throw new RuntimeException('AUTH_LOCKED: ' . $blocked);
        }

        $row = Database::one(
            'SELECT * FROM staff_accounts WHERE username = ? LIMIT 1',
            [$username]
        );

        // Uniform failure whether or not the username exists (no enumeration).
        $valid = $row !== null
            && $row['account_status'] === 'active'
            && PasswordHasher::verify($password, (string) $row['password_hash']);
        if ($row === null || $row['account_status'] !== 'active') {
            PasswordHasher::make($password); // takes as long as checking one, so the time tells nothing either
        }
        $wrongRole = $valid && $role !== null && $role !== (self::PAGE_ROLES[RBAC::rolesForStaff((int) $row['staff_id'])[0] ?? ''] ?? 'staff');

        if (!$valid || $wrongRole) {
            RateLimiter::recordLogin($username, $ip, false);
            // Guessing is throttled at the caller's address. The account itself is
            // never locked here: that would let anyone shut out its owner.
            throw new RuntimeException('AUTH_FAILED: ' . ($wrongRole ? 'role' : 'password'));
        }

        RateLimiter::recordLogin($username, $ip, true);

        // Transparent rehash when parameters upgraded.
        if (PasswordHasher::needsRehash((string) $row['password_hash'])) {
            Database::run(
                'UPDATE staff_accounts SET password_hash = ?, password_set_at = NOW() WHERE staff_id = ?',
                [PasswordHasher::make($password), (int) $row['staff_id']]
            );
        }

        $sessionId = self::openSession((int) $row['staff_id'], $ip);
        $since = TwoStep::required() ? TwoStep::trustedSince((int) $row['staff_id']) : null;
        if ($since !== null) {
            Database::run('UPDATE staff_sessions SET two_step_at = ? WHERE session_id = ?', [$since, $sessionId]);
        }
        $row['two_step'] = self::secondStep((int) $row['staff_id'], $since);

        $row['permissions'] = $row['two_step'] === 'ok' ? RBAC::permissionsForStaff((int) $row['staff_id']) : [];
        // must_rotate: restrict the working session to password rotation only
        // (server-side, not just client-side).
        if ((int) ($row['must_rotate'] ?? 0) === 1 && $row['two_step'] !== 'code') {
            $row['permissions'] = ['staff.password.rotate'];
        }
        return $row;
    }

    /** 'ok', 'code' (give one) or 'setup' (connect an app first). */
    private static function secondStep(int $staffId, ?string $givenAt): string
    {
        return !TwoStep::required() || $givenAt !== null ? 'ok' : (TwoStep::enrolled($staffId) ? 'code' : 'setup');
    }

    /** This session gave a right code. */
    public static function completeSecondStep(int $staffId): void
    {
        TwoStep::complete($staffId, (string) SessionManager::get('auth')['session']);
        SessionManager::regenerate();
    }

    /** Create a new staff session row with an unguessable token. @return string its ID */
    private static function openSession(int $staffId, string $ip): string
    {
        $lifetime = Config::int('SESSION_LIFETIME_MINUTES', 60) * 60;
        $token = bin2hex(random_bytes(32)); // 256-bit, carried in the session
        $sessionId = hash('sha256', $token); // DB stores the hash, not the token
        Database::insert(
            'INSERT INTO staff_sessions (session_id, staff_id, issued_at, expires_at, ip_hash, user_agent)
             VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), ?, ?)',
            [
                $sessionId,
                $staffId,
                $lifetime,
                RateLimiter::hashIp($ip),
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]
        );
        SessionManager::regenerate();
        SessionManager::set('auth', [
            'staff_id' => $staffId,
            'session'  => $sessionId,
            'started'  => time(),
        ]);
        return $sessionId;
    }

    /**
     * Validate the current request's session against the server-side
     * registry. Returns staff row (with permissions) or null when the
     * session is missing/revoked/expired.
     */
    public static function currentStaff(): ?array
    {
        $auth = SessionManager::get('auth');
        if (!is_array($auth) || empty($auth['staff_id']) || empty($auth['session'])) {
            return null;
        }
        $row = Database::one(
            "SELECT sa.*, ss.two_step_at, ss.two_step_at <= NOW() - INTERVAL ? HOUR AS two_step_over FROM staff_sessions ss
               JOIN staff_accounts sa ON sa.staff_id = ss.staff_id
              WHERE ss.session_id = ? AND ss.revoked_at IS NULL
                AND ss.expires_at > NOW()
              LIMIT 1",
            [TwoStep::hours(), (string) $auth['session']]
        );
        // After TWO_STEP_HOURS the person signs in again, with a new code.
        if ($row === null || $row['account_status'] !== 'active' || (TwoStep::required() && (int) $row['two_step_over'] === 1)) {
            SessionManager::destroy();
            return null;
        }
        // Active use extends the session (in steps, not on every request), up
        // to 12 hours after sign-in.
        $lifetime = Config::int('SESSION_LIFETIME_MINUTES', 60) * 60;
        Database::run(
            'UPDATE staff_sessions
                SET expires_at = LEAST(NOW() + INTERVAL ? SECOND, issued_at + INTERVAL 12 HOUR), issued_at = issued_at
              WHERE session_id = ? AND expires_at < NOW() + INTERVAL ? SECOND',
            [$lifetime, (string) $auth['session'], intdiv($lifetime, 2)]
        );
        $row['two_step'] = self::secondStep((int) $row['staff_id'], $row['two_step_at']);
        $row['permissions'] = $row['two_step'] === 'ok' ? RBAC::permissionsForStaff((int) $row['staff_id']) : [];
        if ((int) ($row['must_rotate'] ?? 0) === 1 && $row['two_step'] !== 'code') {
            $row['permissions'] = ['staff.password.rotate'];
        }
        return $row;
    }

    /** Staff row holding the permission, or a 401/403 response. */
    public static function requirePermission(string $permCode): array
    {
        $staff = self::currentStaff();
        if ($staff === null) {
            Response::unauthorized('Not authenticated.');
        }
        try {
            RBAC::require($staff, $permCode);
        } catch (RuntimeException $e) {
            AuditLog::record([
                'action'   => 'access.denied',
                'decision' => $permCode,
                'outcome'  => 'denied',
                'ip_hash'  => RateLimiter::hashIp($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            ], (int) $staff['staff_id'], $staff['username']);
            Response::forbidden(substr($e->getMessage(), strlen('FORBIDDEN: ')));
        }
        return $staff;
    }

    public static function logout(): void
    {
        $auth = SessionManager::get('auth');
        if (is_array($auth) && !empty($auth['session'])) {
            Database::run(
                'UPDATE staff_sessions SET revoked_at = NOW() WHERE session_id = ? AND revoked_at IS NULL',
                [(string) $auth['session']]
            );
        }
        SessionManager::destroy();
    }

    /** Ask for the password again before something important; wrong guesses are throttled like sign-in. */
    public static function confirmPassword(array $staff, string $current, string $ip): void
    {
        $username = (string) $staff['username'];
        if (RateLimiter::loginBlocked($username, $ip) > 0) {
            throw new RuntimeException('VALIDATION: Too many wrong passwords. Wait a few minutes and try again.');
        }
        if (!PasswordHasher::verify($current, (string) $staff['password_hash'])) {
            RateLimiter::recordLogin($username, $ip, false);
            throw new RuntimeException('VALIDATION: The current password is not correct.');
        }
    }

    /**
     * Change one's own password. The current one is always required, and
     * wrong guesses are throttled like sign-in. Other sessions are ended.
     */
    public static function changePassword(array $staff, string $current, string $new, string $ip): void
    {
        self::confirmPassword($staff, $current, $ip);
        $problem = PasswordHasher::problem($new) ?? ($new === $current ? 'Choose a password different from the current one.' : null);
        if ($problem !== null) {
            throw new RuntimeException('VALIDATION: ' . $problem);
        }
        Database::run(
            'UPDATE staff_accounts SET password_hash = ?, must_rotate = 0, password_set_at = NOW() WHERE staff_id = ?',
            [PasswordHasher::make($new), (int) $staff['staff_id']]
        );
        Database::run(
            'UPDATE staff_sessions SET revoked_at = NOW() WHERE staff_id = ? AND session_id <> ? AND revoked_at IS NULL',
            [(int) $staff['staff_id'], (string) SessionManager::get('auth')['session']]
        );
        TwoStep::forgetBrowsers((int) $staff['staff_id'], true);
        SessionManager::regenerate();
    }
}
