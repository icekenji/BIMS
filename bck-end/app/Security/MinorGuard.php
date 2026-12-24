<?php
declare(strict_types=1);
/**
 * MinorGuard — keeps minors unidentifiable for staff who do not hold
 * resident.view_minors (Bims\Security). People whose birth date is missing or
 * invalid are treated the same way.
 *
 * What such staff receive instead of the person: purok, sex, status, household
 * link and the birth YEAR, so that counts and reports stay right. No name,
 * exact birth date, address, contact or answers.
 *
 * They also cannot overwrite the real record with this reduced copy: see
 * SharedState, which refuses those saves, except that moving a household still
 * moves its children (keepIdentity).
 */

namespace Bims\Security;

use Bims\Core\Database;
use stdClass;

final class MinorGuard
{
    public const PERMISSION = 'resident.view_minors';
    public const NAME = 'Restricted record';
    /** Shared collections that can identify a person. */
    public const COLLECTIONS = ['records', 'requests', 'visits', 'documents', 'lifeEvents', 'households', 'audit'];

    /** What a household move may change on a hidden person's record. */
    private const MOVE_FIELDS = ['purok', 'street', 'house', 'since', 'household', 'relation', 'updated', 'updatedAt', 'updatedBy'];

    /** @param list<string> $permissions */
    public static function appliesTo(array $permissions): bool
    {
        return !in_array(self::PERMISSION, $permissions, true);
    }

    public static function isProtected(mixed $birthDate): bool
    {
        // Called for every person on every page: dates in this form compare as text.
        static $latest = null;
        $latest ??= (new \DateTimeImmutable('today -18 years'))->format('Y-m-d');
        return !is_string($birthDate) || preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $birthDate, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $birthDate > $latest;
    }

    /** Whether the item is about a protected person. */
    public static function hides(string $collection, mixed $item): bool
    {
        if (!is_object($item)) {
            return false;
        }
        return match ($collection) {
            'records'    => self::isProtected($item->dob ?? null),
            'requests'   => self::isProtected($item->values->dob ?? null) || self::isProtectedResident($item->residentId ?? ''),
            // A draft is still being written by the person who is asking the family.
            'visits'     => ($item->status ?? '') !== 'Draft' && self::anyProtected($item->members ?? []),
            'documents'  => self::anyProtected([$item->applicant ?? null, $item->subject ?? null]) || self::isProtectedResident($item->resident ?? ''),
            'lifeEvents' => self::isProtectedResident($item->resident ?? ''),
            'households' => self::isProtectedResident($item->head ?? ''),
            'audit'      => isset($item->before) || isset($item->after) || !empty($item->reason),
            default      => false,
        };
    }

    /** The item as staff without the permission may see it. */
    public static function reduce(string $collection, mixed $item): mixed
    {
        if (!self::hides($collection, $item)) {
            return $item;
        }
        $people = static fn (mixed $list): array => array_map(
            static fn (mixed $p): mixed => is_object($p) && self::isProtected($p->dob ?? null) ? self::person($p) : $p, is_array($list) ? $list : []
        );
        switch ($collection) {
            case 'records':
                return self::person($item);
            case 'requests':
                $out = self::pick($item, ['id', 'type', 'group', 'submitted', 'status', 'draftMemberId', 'residentId', 'reviewedAt', 'resubmittedAs', 'corrects']);
                $out->values = self::person($item->values);
                $out->source = self::pick($item->source, ['channel', 'collection', 'visit', 'reference', 'cycleId', 'year', 'receivedAt', 'batch']);
                return $out;
            case 'visits':
                $out = self::pick($item, ['id', 'date', 'receivedAt', 'collection', 'status', 'year', 'cycleId', 'memberIds', 'household', 'dwelling', 'housingMode']);
                $out->address = self::pick($item->address ?? new stdClass(), ['purok']);
                $out->housing = new stdClass();
                $out->members = $people($item->members);
                return $out;
            case 'documents':
                $out = self::pick($item, ['id', 'publicReference', 'barangay', 'type', 'typeId', 'configurationVersion', 'fee', 'channel', 'date', 'status',
                    'purok', 'resident', 'revision', 'ref', 'issued', 'released']);
                $out->name = self::NAME;
                $out->applicant = self::person($item->applicant ?? new stdClass());
                $out->subject = self::person($item->subject ?? new stdClass());
                $out->flags = $out->review = new stdClass();
                $out->evidence = $out->events = [];
                $out->payment = self::pick($item->payment, ['status', 'amount', 'date']);
                $out->history = array_map(static fn (stdClass $h): stdClass => self::pick($h, ['status', 'at']), $item->history ?? []);
                return $out;
            case 'lifeEvents':
                $out = self::pick($item, ['id', 'workflowVersion', 'resident', 'type', 'date', 'barangay', 'status', 'submittedAt', 'purok', 'purokAtEvent']);
                $out->name = self::NAME;
                $out->history = [];
                if (($item->type ?? '') === 'Birth') { // its date is the birth date
                    $out->date = self::birthYear($item->date ?? null);
                }
                return $out;
            case 'households':
                $out = clone $item;
                $out->headName = self::NAME;
                return $out;
            default: // audit: who did what to which record, without the content
                $out = clone $item;
                unset($out->before, $out->after, $out->reason);
                return $out;
        }
    }

    /** A residents row for the staff list. */
    public static function residentRow(array $row): array
    {
        if (!self::isProtected($row['birth_date'])) {
            return $row;
        }
        return array_merge(array_map(static fn () => null, $row), [
            'first_name' => 'Restricted', 'last_name' => 'record', 'birth_date' => self::birthYear($row['birth_date']) ?: null,
        ], array_intersect_key($row, array_flip(['resident_id', 'resident_ref', 'sex', 'purok_code', 'record_status', 'verification_status', 'revision',
            'created_at', 'updated_at'])));
    }

    /** Take only a household move from a save made with the reduced copy. */
    public static function keepIdentity(stdClass $stored, stdClass $sent): stdClass
    {
        $out = clone $stored;
        foreach (self::MOVE_FIELDS as $field) {
            if (property_exists($sent, $field)) {
                $out->{$field} = $sent->{$field};
            }
        }
        return $out;
    }

    private static function person(stdClass $p): stdClass
    {
        $out = self::pick($p, ['id', 'barangay', 'status', 'verificationStatus', 'purok', 'sex', 'household', 'mergedInto', 'lifeStatus', 'draftMemberId']);
        $out->first = 'Restricted';
        $out->last = 'record';
        $out->dob = self::birthYear($p->dob ?? null);
        return $out;
    }

    /** Last day of the birth year (or today), so the person never appears to be 18 too early. */
    private static function birthYear(mixed $birthDate): string
    {
        return is_string($birthDate) && preg_match('/^(\d{4})-\d{2}-\d{2}$/', $birthDate, $m) === 1 ? min($m[1] . '-12-31', date('Y-m-d')) : '';
    }

    private static function anyProtected(mixed $people): bool
    {
        foreach (is_array($people) ? $people : [] as $person) {
            if (is_object($person) && self::isProtected($person->dob ?? null)) {
                return true;
            }
        }
        return false;
    }

    private static function isProtectedResident(mixed $ref): bool
    {
        static $refs = null;
        $refs ??= array_fill_keys(array_column(Database::all(
            'SELECT resident_ref FROM residents WHERE birth_date IS NULL OR birth_date > CURDATE() - INTERVAL 18 YEAR'
        ), 'resident_ref'), true);
        return is_string($ref) && isset($refs[$ref]);
    }

    /** @param list<string> $fields */
    private static function pick(stdClass $from, array $fields): stdClass
    {
        return (object) array_intersect_key(get_object_vars($from), array_flip($fields));
    }
}
