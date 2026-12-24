<?php
declare(strict_types=1);
/**
 * NameGuard — accounts that only read reports, such as Officials, get what the
 * reports count but not who the people are (Bims\Security).
 *
 * These are the accounts that may view residents but not update them. They
 * receive no name, contact, address, birth date or free text. The birth date is
 * replaced by one that gives the same age today, so age groups stay right.
 * Minors are reduced further by MinorGuard, which runs first.
 */

namespace Bims\Security;

use stdClass;

final class NameGuard
{
    /** Shared collections that name a person. */
    private const COLLECTIONS = ['records', 'households', 'families', 'businesses', 'lifeEvents'];
    /** What the dashboard and reports count. */
    private const COUNTED = ['id', 'barangay', 'status', 'verificationStatus', 'purok', 'sex', 'civil', 'citizenship', 'household', 'relation', 'since',
        'temporaryAbsence', 'education', 'employment', 'occupation', 'additionalOccupations', 'farmingTypes', 'farmingRole', 'cropProducts', 'livestockProducts',
        'poultryProducts', 'aquacultureProducts', 'fishingType', 'senior', 'seniorStatus', 'seniorRegistration', 'solo', 'soloStatus', 'pwd', 'pwdStatus',
        'voter', 'voterVerified', 'mergedInto'];
    private const ROW = ['resident_id', 'resident_ref', 'sex', 'civil_status', 'citizenship', 'purok_code', 'record_status', 'verification_status',
        'revision', 'created_at', 'updated_at'];

    /** @param list<string> $permissions */
    public static function appliesTo(array $permissions): bool
    {
        return in_array('resident.view', $permissions, true) && !in_array('resident.update', $permissions, true);
    }

    public static function covers(string $collection): bool
    {
        return in_array($collection, self::COLLECTIONS, true);
    }

    public static function reduce(string $collection, mixed $item): mixed
    {
        if (!is_object($item)) {
            return $item;
        }
        if ($collection === 'records') {
            $out = (object) array_intersect_key(get_object_vars($item), array_flip(self::COUNTED));
            $out->first = 'Restricted';
            $out->last = 'record';
            $out->dob = self::sameAge($item->dob ?? null);
            return $out;
        }
        $out = clone $item;
        foreach (['households' => ['headName', 'house', 'street', 'headHistory'], 'families' => ['name', 'history'], 'businesses' => ['ownerName'],
                  'lifeEvents' => ['name', 'docs', 'rem', 'street', 'reason', 'reviewer', 'submittedBy', 'history', 'effects']][$collection] as $field) {
            if (isset($out->{$field})) {
                $out->{$field} = is_array($out->{$field}) ? [] : (is_object($out->{$field}) ? new stdClass() : MinorGuard::NAME);
            }
        }
        return $out;
    }

    /** A residents row for the staff list. */
    public static function residentRow(array $row): array
    {
        return array_merge(array_map(static fn () => null, $row), array_intersect_key($row, array_flip(self::ROW)),
            ['first_name' => 'Restricted', 'last_name' => 'record', 'birth_date' => self::sameAge($row['birth_date']) ?: null]);
    }

    private static function sameAge(mixed $birthDate): string
    {
        static $known = [];
        return is_string($birthDate) ? $known[$birthDate] ??= self::ageDate($birthDate) : '';
    }

    private static function ageDate(string $birthDate): string
    {
        $born = \DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
        $today = new \DateTimeImmutable('today');
        if ($born === false || $born->format('Y-m-d') !== $birthDate || $born > $today) {
            return '';
        }
        // First day of the month keeps 29 February out of the calculation.
        return ((int) $today->format('Y') - $born->diff($today)->y) . $today->format('-m-') . '01';
    }
}
