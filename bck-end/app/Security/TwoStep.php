<?php
declare(strict_types=1);
/**
 * TwoStep — the second step of signing in: a code from an authenticator app
 * (Bims\Security). RFC 6238: SHA-1, 6 digits, 30 seconds, as those apps expect.
 *
 * A session starts without this step and can then open nothing (AuthManager). A
 * right code completes it and makes this browser trusted for TWO_STEP_HOURS, so
 * signing in again that day needs only the password. The secret is encrypted in
 * the database; backup codes and trusted browsers are stored only as hashes.
 */

namespace Bims\Security;

use Bims\Config\Config;
use Bims\Core\Database;
use RuntimeException;

final class TwoStep
{
    private const COOKIE = 'BIMSTB';
    private const PURPOSE = 'two-step-secret';
    private const STEP = 30;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    /** Without letters and numbers that look alike. */
    private const BACKUP_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const BACKUP_CODES = 10;

    public static function required(): bool
    {
        return Config::bool('TWO_STEP_REQUIRED', true);
    }

    public static function hours(): int
    {
        return max(1, Config::int('TWO_STEP_HOURS', 12));
    }

    public static function enrolled(int $staffId): bool
    {
        return Database::one('SELECT 1 FROM staff_two_step WHERE staff_id = ? AND confirmed_at IS NOT NULL', [$staffId]) !== null;
    }

    /** When this browser gave a right code for this account, if that still counts. */
    public static function trustedSince(int $staffId): ?string
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        $row = !is_string($token) || $token === '' ? null : Database::one(
            'SELECT d.verified_at FROM staff_trusted_browsers d JOIN staff_two_step t ON t.staff_id = d.staff_id AND t.confirmed_at IS NOT NULL
              WHERE d.token_hash = ? AND d.staff_id = ? AND d.revoked_at IS NULL AND d.verified_at > NOW() - INTERVAL ? HOUR',
            [hash('sha256', $token), $staffId, self::hours()]
        );
        return $row['verified_at'] ?? null;
    }

    /**
     * Start connecting an app. Only while none is connected: replacing one needs a
     * reset by an administrator.
     * @return array{secret:string, qr:string}
     */
    public static function begin(array $staff): array
    {
        $id = (int) $staff['staff_id'];
        if (self::enrolled($id)) {
            throw new RuntimeException('CONFLICT: An authenticator app is already connected to this account.');
        }
        $secret = '';
        foreach (str_split(random_bytes(32)) as $byte) {
            $secret .= self::ALPHABET[ord($byte) & 31];
        }
        Database::run('INSERT INTO staff_two_step (staff_id, secret_sealed) VALUES (?, ?) ON DUPLICATE KEY UPDATE secret_sealed = VALUES(secret_sealed), last_step = 0',
            [$id, FieldVault::lock(self::PURPOSE, $secret)]);
        $issuer = 'BIMS ' . (string) (Database::one("SELECT setting_value FROM settings WHERE setting_key = 'barangay.name'")['setting_value'] ?? '');
        $uri = 'otpauth://totp/' . rawurlencode(trim($issuer)) . ':' . rawurlencode((string) $staff['username']) . "?secret=$secret&issuer=" . rawurlencode(trim($issuer));
        return ['secret' => trim(chunk_split($secret, 4, ' ')), 'qr' => QrCode::svg($uri)];
    }

    /**
     * Finish connecting the app with its first code.
     * @return list<string> backup codes, shown only now
     */
    public static function confirm(array $staff, string $code, string $ip): array
    {
        self::attempt($staff, $ip, static fn (): bool => self::app((int) $staff['staff_id'], $code, false));
        return Database::transaction(static function () use ($staff): array {
            $id = (int) $staff['staff_id'];
            Database::run('UPDATE staff_two_step SET confirmed_at = NOW() WHERE staff_id = ?', [$id]);
            return self::newBackupCodes($id);
        });
    }

    /**
     * Replace the backup codes; the earlier ones stop working.
     * @return list<string> shown only now
     */
    public static function newBackupCodes(int $id): array
    {
        return Database::transaction(static function () use ($id): array {
            Database::run('UPDATE staff_backup_codes SET used_at = NOW() WHERE staff_id = ? AND used_at IS NULL', [$id]);
            $codes = [];
            while (count($codes) < self::BACKUP_CODES) {
                $text = '';
                for ($i = 0; $i < 8; $i++) {
                    $text .= self::BACKUP_ALPHABET[random_int(0, strlen(self::BACKUP_ALPHABET) - 1)];
                }
                Database::run('INSERT INTO staff_backup_codes (staff_id, code_hash) VALUES (?, ?)', [$id, self::hash($id, $text)]);
                $codes[] = substr($text, 0, 4) . '-' . substr($text, 4);
            }
            return $codes;
        });
    }

    /** A code from the app, or one of the backup codes. @return string 'app' or 'backup' */
    public static function verify(array $staff, string $code, string $ip): string
    {
        $id = (int) $staff['staff_id'];
        $plain = strtoupper((string) preg_replace('/[\s-]/', '', $code));
        $app = preg_match('/^\d{6}$/', $plain) === 1;
        self::attempt($staff, $ip, static fn (): bool => $app ? self::app($id, $plain, true)
            : Database::run('UPDATE staff_backup_codes SET used_at = NOW() WHERE staff_id = ? AND code_hash = ? AND used_at IS NULL', [$id, self::hash($id, $plain)])->rowCount() === 1);
        return $app ? 'app' : 'backup';
    }

    /** Unused backup codes left. */
    public static function backupCodesLeft(int $staffId): int
    {
        return (int) Database::one('SELECT COUNT(*) AS n FROM staff_backup_codes WHERE staff_id = ? AND used_at IS NULL', [$staffId])['n'];
    }

    /** Complete this session, and trust this browser from now on. */
    public static function complete(int $staffId, string $sessionId): void
    {
        $token = bin2hex(random_bytes(32));
        Database::run('INSERT INTO staff_trusted_browsers (token_hash, staff_id, user_agent) VALUES (?, ?, ?)',
            [hash('sha256', $token), $staffId, mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
        Database::run('UPDATE staff_sessions SET two_step_at = NOW() WHERE session_id = ?', [$sessionId]);
        setcookie(self::COOKIE, $token, ['expires' => time() + self::hours() * 3600, 'path' => '/', 'secure' => Config::bool('SESSION_SECURE_COOKIES', false), 'httponly' => true, 'samesite' => 'Lax']);
    }

    /** Ask every browser of this account for a code again, except possibly this one. */
    public static function forgetBrowsers(int $staffId, bool $keepThisOne = false): void
    {
        $token = $keepThisOne && is_string($_COOKIE[self::COOKIE] ?? null) ? $_COOKIE[self::COOKIE] : '';
        Database::run('UPDATE staff_trusted_browsers SET revoked_at = NOW() WHERE staff_id = ? AND revoked_at IS NULL AND token_hash <> ?', [$staffId, hash('sha256', $token)]);
    }

    /** Lost phone: the account connects a new app at the next sign-in. */
    public static function reset(int $staffId): void
    {
        Database::run('UPDATE staff_two_step SET confirmed_at = NULL, last_step = 0 WHERE staff_id = ?', [$staffId]);
        Database::run('UPDATE staff_backup_codes SET used_at = NOW() WHERE staff_id = ? AND used_at IS NULL', [$staffId]);
        self::forgetBrowsers($staffId);
    }

    /** The code of an app at a given time. Public for tests. */
    public static function code(string $secret, int $step): string
    {
        $bits = '';
        foreach (str_split($secret) as $letter) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $letter)), 5, '0', STR_PAD_LEFT);
        }
        $key = implode('', array_map(static fn (string $b): string => chr((int) bindec($b)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $value = unpack('N', substr($hash, ord($hash[19]) & 15, 4))[1] & 0x7FFFFFFF;
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Whether the code is right now, or one step off for a slow clock. Each code works once. */
    private static function app(int $staffId, string $code, bool $confirmed): bool
    {
        return Database::transaction(static function () use ($staffId, $code, $confirmed): bool {
            $row = Database::one('SELECT * FROM staff_two_step WHERE staff_id = ? FOR UPDATE', [$staffId]);
            if ($row === null || ($row['confirmed_at'] !== null) !== $confirmed) {
                return false;
            }
            $secret = FieldVault::unlock(self::PURPOSE, $row['secret_sealed']);
            $now = intdiv(time(), self::STEP);
            foreach ([$now, $now - 1, $now + 1] as $step) {
                if ($step > (int) $row['last_step'] && hash_equals(self::code($secret, $step), (string) preg_replace('/\s/', '', $code))) {
                    Database::run('UPDATE staff_two_step SET last_step = ? WHERE staff_id = ?', [$step, $staffId]);
                    return true;
                }
            }
            return false;
        });
    }

    /** Wrong codes are limited per address and per account; the right password is needed to get here at all. */
    private static function attempt(array $staff, string $ip, callable $check): void
    {
        $name = '2step:' . $staff['staff_id'];
        // One at a time per account, so that guesses sent together are all counted.
        if ((int) Database::one('SELECT GET_LOCK(?, 5) AS ok', ["bims.$name"])['ok'] !== 1) {
            throw new RuntimeException('VALIDATION: Too many codes at the same time. Try again.');
        }
        try {
            $wait = max(RateLimiter::loginBlocked($name, $ip), RateLimiter::codeBlocked($name));
            if ($wait > 0) {
                throw new RuntimeException('VALIDATION: Too many wrong codes. Wait ' . max(1, (int) ceil($wait / 60)) . ' minutes and try again.');
            }
            $right = $check();
            RateLimiter::recordLogin($name, $ip, $right);
        } finally {
            Database::run('SELECT RELEASE_LOCK(?)', ["bims.$name"]);
        }
        if (!$right) {
            throw new RuntimeException('VALIDATION: That code is not right, or was already used. Wait for the next code in your app and try again.');
        }
    }

    private static function hash(int $staffId, string $code): string
    {
        return hash_hmac('sha256', "$staffId:$code", hash_hmac('sha256', 'bims-backup-codes-v1', Config::appKey(), true));
    }
}
