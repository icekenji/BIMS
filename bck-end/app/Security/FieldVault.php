<?php
declare(strict_types=1);
/**
 * FieldVault — encryption of restricted answers inside shared records
 * (Bims\Security).
 *
 * Restricted answers are stored as "enc1:<base64>" strings (AES-256-GCM, key
 * derived from APP_KEY). Reading opens a value only for staff who hold its
 * permission. Everyone else receives the sealed string, which shows that an
 * answer exists without revealing it, and which can be saved back unchanged.
 *
 * A sealed value is bound to its field name, so it cannot be opened by moving
 * it into an unrestricted field. OpenSSL is used because XAMPP ships it
 * enabled, unlike sodium.
 *
 * Losing APP_KEY makes these answers permanently unreadable.
 */

namespace Bims\Security;

use Bims\Config\Config;
use RuntimeException;

final class FieldVault
{
    private const PREFIX = 'enc1:';

    private const SENSITIVE = [
        'fourPs', 'fourPsNumber', 'fourPsException', 'ips', 'ipsNumber', 'ipsException',
        'householdIncome', 'individualIncome', 'landlord', 'religion', 'religionOther',
        'ip', 'tribe', 'tribeOther', 'pwdStatus', 'pwd', 'pwdClass', 'pwdClassOther', 'pwdNumber',
        'seniorNumber', 'gender', 'genderOther', 'genderIdentity', 'orientation', 'orientationOther',
        'sexualOrientation', 'lgbtq', 'lgbtqIdentity', 'lgbtqSelfIdentification',
        'pcn', 'psn', 'philsysNumber', 'philsysCardNumber', 'nationalIdNumber',
    ];
    private const HEALTH = [
        'familyPlanning', 'personFamilyPlanning', 'philhealth', 'philhealthStatus',
        'yakap', 'yakapType', 'healthCondition', 'healthStatus',
    ];

    /** Permission needed to read the field, or null when it is unrestricted. */
    public static function permissionFor(string $field): ?string
    {
        static $map = null;
        $map ??= array_fill_keys(self::SENSITIVE, 'resident.view_sensitive')
            + array_fill_keys(self::HEALTH, 'resident.view_health');
        return $map[$field] ?? null;
    }

    /**
     * Seal every restricted answer in the value, at any depth.
     * @throws RuntimeException VALIDATION when a sealed string was altered or moved
     */
    public static function seal(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map([self::class, 'seal'], $value);
        }
        if (!is_object($value)) {
            // A sealed string is only valid directly under its own field.
            if (is_string($value) && str_starts_with($value, self::PREFIX)) {
                throw new RuntimeException('VALIDATION: A protected answer was changed. Reload the page and try again.');
            }
            return $value;
        }
        $out = new \stdClass();
        foreach (get_object_vars($value) as $field => $item) {
            $field = (string) $field;
            if (self::permissionFor($field) === null || $item === null || $item === '' || $item === []) {
                $out->{$field} = self::seal($item);
            } elseif (is_string($item) && str_starts_with($item, self::PREFIX)) {
                self::open($field, $item);
                $out->{$field} = $item;
            } else {
                $out->{$field} = self::encrypt($field, json_encode($item, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
        }
        return $out;
    }

    public static function isSealed(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    /**
     * Open the answers these permissions allow, working on stored JSON text
     * (which must be written with JSON_UNESCAPED_SLASHES, as SharedState does).
     * A sealed "pwd" flag is dropped instead of returned: pages treat any
     * non-empty flag as "yes".
     * @param list<string> $permissions
     */
    public static function reveal(string $json, array $permissions): string
    {
        if (!str_contains($json, '":"enc1:')) {
            return $json; // most records
        }
        // Inside a JSON string the quotes would be escaped, so this matches real fields only.
        return (string) preg_replace_callback(
            '/"([A-Za-z]+)":"(enc1:[A-Za-z0-9+\/=]+)"/',
            static function (array $m) use ($permissions): string {
                if (in_array(self::permissionFor($m[1]), $permissions, true)) {
                    return '"' . $m[1] . '":' . self::open($m[1], $m[2]);
                }
                return $m[1] === 'pwd' ? '"pwd":null' : $m[0];
            },
            $json
        );
    }

    /** Encrypt a whole text, bound to what it is for (blotter records). */
    public static function lock(string $purpose, string $plain): string
    {
        return self::encrypt($purpose, $plain);
    }

    public static function unlock(string $purpose, string $sealed): string
    {
        return self::open($purpose, $sealed);
    }

    private static function key(): string
    {
        static $key = null;
        return $key ??= hash_hmac('sha256', 'bims-field-vault-v1', Config::appKey(), true);
    }

    private static function encrypt(string $field, string $plain): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, $field);
        if ($cipher === false) {
            throw new RuntimeException('Encryption is unavailable.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /** @return string the answer as JSON text */
    private static function open(string $field, string $sealed): string
    {
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        $plain = $raw === false || strlen($raw) < 29 ? false : openssl_decrypt(
            substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $field
        );
        if ($plain === false) {
            throw new RuntimeException('VALIDATION: A protected answer was changed. Reload the page and try again.');
        }
        return $plain;
    }
}
