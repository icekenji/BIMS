<?php
declare(strict_types=1);
/**
 * PasswordHasher — credential verifiers (Bims\Security).
 *
 * Argon2id when available (PHP 7.3+ build), bcrypt fallback — both are
 * salted, slow, and produced by password_hash(). Verification is timing-
 * safe and includes transparent rehash-on-login when parameters upgrade.
 */

namespace Bims\Security;

final class PasswordHasher
{
    /** Why a chosen password is not acceptable, or null when it is. */
    public static function problem(string $plain): ?string
    {
        return match (true) {
            strlen($plain) < 12   => 'Use at least 12 characters.',
            strlen($plain) > 128  => 'Use at most 128 characters.',
            !preg_match('/[A-Z]/', $plain) || !preg_match('/[a-z]/', $plain) || !preg_match('/\d/', $plain)
                                  => 'Include an uppercase letter, a lowercase letter and a number.',
            default               => null,
        };
    }

    /** A random password that is easy to read out: no look-alike characters. */
    public static function temporary(): string
    {
        $pick = static fn (string $from): string => $from[random_int(0, strlen($from) - 1)];
        $groups = [];
        for ($i = 0; $i < 4; $i++) {
            $groups[] = $pick('ABCDEFGHJKMNPQRSTUVWXYZ') . $pick('abcdefghjkmnpqrstuvwxyz') . $pick('abcdefghjkmnpqrstuvwxyz') . $pick('23456789');
        }
        return implode('-', $groups);
    }

    public static function make(string $plain): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($plain, $algo);
    }

    public static function verify(string $plain, string $hash): bool
    {
        $info = password_get_info($hash);
        if (($info['algo'] ?? null) === null || $info['algo'] === 0) {
            return false; // malformed/unknown verifier — never compare
        }
        return password_verify($plain, $hash);
    }

    /** True when the verifier should be upgraded (cost changed / wrong algo). */
    public static function needsRehash(string $hash): bool
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_needs_rehash($hash, $algo);
    }
}
