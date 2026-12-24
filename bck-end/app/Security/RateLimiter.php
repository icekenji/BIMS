<?php
declare(strict_types=1);
/**
 * RateLimiter — DB-backed throttling (Bims\Security).
 *
 * Covers staff login (login_attempts) and private request access
 * (access_attempts). IPs are stored hashed — raw IPs are not persisted.
 *
 * All window arithmetic is done by the database clock, so a PHP/MySQL
 * timezone mismatch cannot stretch or shrink a lockout.
 *
 * Failures are counted per (identifier, IP): someone guessing passwords is
 * throttled at their own address and cannot lock the real owner out.
 */

namespace Bims\Security;

use Bims\Config\Config;
use Bims\Core\Database;

final class RateLimiter
{
    private const IP_SALT_PREFIX = 'bims-ip';
    private const ACCESS_WINDOW_SECONDS = 600;
    /** One address may fail this many times the per-account limit in total. */
    private const IP_WIDE_FACTOR = 4;

    /** Hash an IP with a server-side secret so DB leaks don't expose it. */
    public static function hashIp(string $ip): string
    {
        return hash_hmac('sha256', $ip, Config::appKey() . self::IP_SALT_PREFIX);
    }

    public static function recordLogin(string $identifier, string $ip, bool $success): void
    {
        Database::insert(
            'INSERT INTO login_attempts (identifier, ip_hash, success) VALUES (?, ?, ?)',
            [$identifier, self::hashIp($ip), $success ? 1 : 0]
        );
    }

    public static function recordAccess(string $requestRef, string $ip, bool $success): void
    {
        Database::insert(
            'INSERT INTO access_attempts (request_ref, ip_hash, success) VALUES (?, ?, ?)',
            [$requestRef, self::hashIp($ip), $success ? 1 : 0]
        );
    }

    /**
     * Seconds until this caller may try to sign in again; 0 when allowed.
     * A successful sign-in clears that account's earlier failures from the
     * same address. Callers must not record attempts made while blocked,
     * otherwise retrying would extend the wait.
     */
    public static function loginBlocked(string $identifier, string $ip): int
    {
        $max = max(1, Config::int('AUTH_MAX_ATTEMPTS', 5));
        $window = Config::int('AUTH_LOCKOUT_MINUTES', 15) * 60;
        $ipHash = self::hashIp($ip);

        $account = self::remaining(
            'SELECT TIMESTAMPDIFF(SECOND, attempted_at, NOW()) AS age
               FROM login_attempts
              WHERE identifier = ? AND ip_hash = ? AND success = 0
                AND attempt_id > (SELECT COALESCE(MAX(ok.attempt_id), 0) FROM login_attempts ok
                                   WHERE ok.identifier = ? AND ok.ip_hash = ? AND ok.success = 1)
              ORDER BY attempt_id DESC LIMIT 1 OFFSET ?',
            [$identifier, $ipHash, $identifier, $ipHash, $max - 1],
            $window
        );
        $address = self::remaining(
            'SELECT TIMESTAMPDIFF(SECOND, attempted_at, NOW()) AS age
               FROM login_attempts
              WHERE ip_hash = ? AND success = 0
              ORDER BY attempt_id DESC LIMIT 1 OFFSET ?',
            [$ipHash, $max * self::IP_WIDE_FACTOR - 1],
            $window
        );
        return max($account, $address);
    }

    /**
     * Second step: wrong codes for one account from all addresses together. Unlike
     * loginBlocked() this cannot shut out the owner, because giving a code already
     * takes the right password.
     */
    public static function codeBlocked(string $identifier): int
    {
        return self::remaining(
            'SELECT TIMESTAMPDIFF(SECOND, attempted_at, NOW()) AS age
               FROM login_attempts
              WHERE identifier = ? AND success = 0
                AND attempt_id > (SELECT COALESCE(MAX(ok.attempt_id), 0) FROM login_attempts ok WHERE ok.identifier = ? AND ok.success = 1)
              ORDER BY attempt_id DESC LIMIT 1 OFFSET ?',
            [$identifier, $identifier, 2 * max(1, Config::int('AUTH_MAX_ATTEMPTS', 5)) - 1],
            Config::int('AUTH_LOCKOUT_MINUTES', 15) * 60
        );
    }

    /** Seconds until this address may look up the request again; 0 when allowed. */
    public static function accessBlocked(string $requestRef, string $ip): int
    {
        $max = max(1, Config::int('AUTH_MAX_ATTEMPTS', 5));
        return self::remaining(
            'SELECT TIMESTAMPDIFF(SECOND, attempted_at, NOW()) AS age
               FROM access_attempts
              WHERE request_ref = ? AND ip_hash = ? AND success = 0
              ORDER BY attempt_id DESC LIMIT 1 OFFSET ?',
            [$requestRef, self::hashIp($ip), $max - 1],
            self::ACCESS_WINDOW_SECONDS
        );
    }

    /**
     * The query returns the age of the Nth most recent failure. While that
     * failure is inside the window, N failures are too: wait for it to leave.
     */
    private static function remaining(string $sql, array $params, int $window): int
    {
        $row = Database::one($sql, $params);
        return $row === null ? 0 : max(0, $window - max(0, (int) $row['age']));
    }
}
