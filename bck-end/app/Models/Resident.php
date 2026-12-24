<?php
declare(strict_types=1);
/**
 * Resident — the residents table (Bims\Models).
 *
 * The full record is kept in the shared "records" collection; this table has
 * its main columns, for lists and for links from other tables. It is written
 * only by syncRecord(), when SharedState saves a record.
 */

namespace Bims\Models;

use Bims\Core\Database;
use RuntimeException;

final class Resident
{
    /** The row for a public ID, including archived ones. */
    public static function findRow(string $ref): ?array
    {
        return Database::one('SELECT * FROM residents WHERE resident_ref = ? LIMIT 1', [$ref]);
    }

    /** Status wording used by the pages for a residents row. */
    public static function statusLabel(array $row): string
    {
        return match (true) {
            (bool) $row['is_deleted']               => 'Archived',
            $row['record_status'] === 'transferred' => 'Transferred',
            $row['record_status'] === 'deceased'    => 'Deceased',
            $row['verification_status'] === 'verified' => 'Verified',
            default                                 => 'Pending Verification',
        };
    }

    /** The main columns as a shared record, for residents that do not have one yet. */
    public static function asRecord(array $row): \stdClass
    {
        return (object) [
            'id' => $row['resident_ref'], 'first' => $row['first_name'], 'middle' => $row['middle_name'] ?? '', 'last' => $row['last_name'],
            'suffix' => $row['name_suffix'] ?? '', 'dob' => $row['birth_date'] ?? '', 'pob' => $row['birth_place'] ?? '',
            'sex' => ['male' => 'Male', 'female' => 'Female', 'other' => 'Intersex'][$row['sex']] ?? '', 'civil' => ucfirst($row['civil_status'] ?? ''),
            'citizenship' => $row['citizenship'], 'purok' => $row['purok_code'] ?? '', 'street' => $row['street'] ?? '', 'house' => $row['house_no'] ?? '',
            'contact' => $row['mobile_number'] ?? '', 'email' => $row['email'] ?? '', 'status' => self::statusLabel($row), 'household' => '',
            'barangay' => (string) (Database::one("SELECT setting_value FROM settings WHERE setting_key = 'barangay.name'")['setting_value'] ?? ''),
        ];
    }

    /**
     * Mirror a shared resident record into the residents table. The shared
     * record keeps the full answers; this table holds the main columns used
     * for lists, documents and other tables' links.
     * @param array|null $existing the current row, if any
     */
    public static function syncRecord(string $ref, \stdClass $r, ?array $existing, int $staffId): void
    {
        $text = static function (string $field, int $max) use ($r): ?string {
            $value = $r->{$field} ?? null;
            $value = is_scalar($value) ? trim((string) $value) : '';
            return $value === '' ? null : mb_substr($value, 0, $max);
        };
        $birth = $text('dob', 10);
        $parsed = $birth === null ? false : \DateTime::createFromFormat('!Y-m-d', $birth);
        $purok = $text('purok', 8);
        $civil = strtolower((string) $text('civil', 20));
        $status = $text('status', 40);
        $row = [
            'last_name'           => $text('last', 80),
            'first_name'          => $text('first', 80),
            'middle_name'         => $text('middle', 80),
            'name_suffix'         => $text('suffix', 16),
            'birth_date'          => $parsed !== false && $parsed->format('Y-m-d') === $birth ? $birth : null,
            'birth_place'         => $text('pob', 160),
            'sex'                 => ['male' => 'male', 'female' => 'female', 'intersex' => 'other'][strtolower((string) $text('sex', 20))] ?? null,
            'civil_status'        => in_array($civil, ['single', 'married', 'widowed', 'separated', 'annulled', 'other'], true) ? $civil : null,
            'citizenship'         => $text('citizenship', 60) ?? 'Filipino',
            'house_no'            => $text('house', 40),
            'street'              => $text('street', 120),
            'purok_code'          => $purok !== null && Database::one('SELECT 1 FROM puroks WHERE purok_code = ?', [$purok]) !== null ? $purok : null,
            'mobile_number'       => $text('contact', 24),
            'email'               => $text('email', 190),
            'verification_status' => $status === 'Verified' || ($r->verificationStatus ?? '') === 'Verified' ? 'verified' : 'pending',
            'record_status'       => ['Transferred' => 'transferred', 'Deceased' => 'deceased'][$status] ?? 'active',
            'is_deleted'          => $status === 'Archived' ? 1 : 0,
        ];
        if ($row['last_name'] === null || $row['first_name'] === null) {
            throw new RuntimeException('VALIDATION: A resident record needs a first and last name.');
        }
        if ($existing === null) {
            $row += ['resident_ref' => $ref, 'created_by' => $staffId];
            Database::run(
                'INSERT INTO residents (' . implode(', ', array_keys($row)) . ') VALUES (' . rtrim(str_repeat('?, ', count($row)), ', ') . ')',
                array_values($row)
            );
        } else {
            Database::run(
                'UPDATE residents SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($row)))
                    . ', revision = revision + 1 WHERE resident_id = ?',
                [...array_values($row), $existing['resident_id']]
            );
        }
        AuditLog::record([
            'action'      => $existing === null ? 'resident.create' : 'resident.update',
            'record_type' => 'resident',
            'record_id'   => $ref,
            'decision'    => $status,
        ], $staffId);
    }
}
