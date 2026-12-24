<?php
declare(strict_types=1);
/**
 * SharedState — the one set of working records all staff share (Bims\Models).
 *
 * The staff pages work on named collections (submissions, visits, resident
 * records, households, documents ...). Each item is one shared_records row.
 *
 * Saving: the caller sends only the items it changed, with the revision it
 * started from. If anyone saved in between, the save is refused (CONFLICT) and
 * the page repeats its action on the newest data, so nothing is overwritten.
 * The settings('shared.revision') row is locked for the whole save.
 *
 * Every write is checked here against the account's permissions; the checks in
 * the browser are only for convenience. RecordRules then checks the rules
 * between records, and RecordTables copies households, life events and Census into
 * their own tables, where the database checks the links. Restricted answers are sealed by FieldVault, minors are kept
 * unidentifiable by MinorGuard, and accounts that only read reports get no names
 * (NameGuard). A saved resident record also updates the residents table in the
 * same transaction.
 *
 * JSON is decoded to objects, never arrays, so {} and [] stay distinct.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\FieldVault;
use Bims\Security\MinorGuard;
use Bims\Security\NameGuard;
use Bims\Security\PasswordHasher;
use RuntimeException;
use stdClass;

final class SharedState
{
    public const REVISION_KEY = 'shared.revision';

    /**
     * kind: list (array of items with an ID), map (object by ID) or append
     * (array that only grows). read/write: any one of these permissions.
     */
    private const COLLECTIONS = [
        'requests'               => ['list', ['submission.review'], ['submission.review']],
        'visits'                 => ['list', ['submission.review'], ['submission.review']],
        'requestAccess'          => ['map', ['submission.review', 'document.request.view'], ['submission.review', 'document.request.view']],
        'batches'                => ['list', ['migration.stage'], ['migration.stage']],
        'records'                => ['map', ['resident.view'], ['resident.update']],
        'aliases'                => ['map', ['resident.view'], ['submission.decide']],
        'identityMerges'         => ['append', ['submission.decide'], ['submission.decide']],
        'households'             => ['map', ['resident.view'], ['household.manage', 'submission.decide']],
        'membershipHistory'      => ['append', ['resident.view'], ['household.manage', 'submission.decide']],
        'families'               => ['map', ['resident.view'], ['family.manage', 'submission.decide']],
        'dwellings'              => ['map', ['resident.view'], ['property.manage', 'submission.decide']],
        'occupancies'            => ['list', ['resident.view'], ['property.manage', 'submission.decide']],
        'businesses'             => ['map', ['resident.view'], ['business.manage', 'submission.decide']],
        'lifeEvents'             => ['map', ['resident.view'], ['lifeevent.manage', 'submission.decide']],
        'documents'              => ['map', ['document.request.view'], ['document.request.view']],
        'documentConfigurations' => ['map', ['document.request.view'], ['document.request.view']],
        'users'                  => ['map', ['resident.view'], ['user.manage']],
        'censusYears'            => ['list', ['resident.view'], ['census.manage']],
        'censusLedger'           => ['append', ['resident.view'], ['census.manage']],
        // Reading the trail needs audit.view; every account may add its own actions.
        'audit'                  => ['append', ['audit.view'], ['resident.view', 'report.view']],
    ];

    /** Fields of a submission only a deciding reviewer may change. */
    private const DECISION_FIELDS = ['status', 'residentId', 'reviewedResidentId', 'verificationTargetId', 'reviewChecks',
        'supportingDocument', 'additionalSupportingDocuments', 'fieldDecisions', 'authorityVerification', 'revisions', 'correctionRequests', 'rejections',
        'history', 'referrals', 'resubmittedAs', 'corrects'];
    private const MAX_CHANGES = 2000;

    /** Items stored differently from what was sent. @var array<string,array<string,mixed>> */
    private static array $adjusted = [];
    /** Changes of this save, for RecordRules: collection, key, before, after. @var list<array{0:string,1:string,2:mixed,3:mixed}> */
    private static array $log = [];

    public static function revision(): int
    {
        $row = Database::one('SELECT setting_value FROM settings WHERE setting_key = ?', [self::REVISION_KEY]);
        if ($row === null) {
            throw new RuntimeException('Shared data is not set up; apply database/migrations/1.2.0.sql.');
        }
        return (int) $row['setting_value'];
    }

    /**
     * The collections this account may read, as ready-made JSON text.
     * @param array $staff row from AuthManager::currentStaff()
     * @return array{revision:int, state:string}
     */
    public static function load(array $staff): array
    {
        $permissions = $staff['permissions'];
        $visible = array_keys(array_filter(self::COLLECTIONS, static fn (array $c): bool => array_intersect($c[1], $permissions) !== []));
        $guarded = MinorGuard::appliesTo($permissions) ? MinorGuard::COLLECTIONS : [];
        $nameless = NameGuard::appliesTo($permissions);
        return Database::transaction(static function () use ($visible, $permissions, $guarded, $nameless): array {
            $revision = self::revision();
            $parts = [];
            if ($visible !== []) {
                $rows = Database::run(
                    'SELECT collection, record_key, record_json FROM shared_records
                      WHERE collection IN (' . rtrim(str_repeat('?,', count($visible)), ',') . ')
                      ORDER BY collection, sort_no',
                    $visible
                );
                foreach ($rows as $row) {
                    $isMap = self::COLLECTIONS[$row['collection']][0] === 'map';
                    $guard = in_array($row['collection'], $guarded, true);
                    $hideNames = $nameless && NameGuard::covers($row['collection']);
                    if ($guard || $hideNames) {
                        $item = json_decode($row['record_json'], false, 512, JSON_THROW_ON_ERROR);
                        $minor = $guard && MinorGuard::hides($row['collection'], $item);
                        $item = $minor ? MinorGuard::reduce($row['collection'], $item) : $item;
                        // A minor's record already holds less than NameGuard leaves.
                        $hideNames = $hideNames && !($minor && $row['collection'] === 'records');
                        if ($minor || $hideNames) {
                            $row['record_json'] = self::encode($hideNames ? NameGuard::reduce($row['collection'], $item) : $item);
                        }
                    }
                    $parts[$row['collection']][] = ($isMap ? self::encode($row['record_key']) . ':' : '')
                        . FieldVault::reveal($row['record_json'], $permissions);
                }
            }
            $json = [];
            foreach ($parts as $collection => $items) {
                [$open, $close] = self::COLLECTIONS[$collection][0] === 'map' ? ['{', '}'] : ['[', ']'];
                $json[] = '"' . $collection . '":' . $open . implode(',', $items) . $close;
            }
            return ['revision' => $revision, 'state' => '{' . implode(',', $json) . '}'];
        });
    }

    /** @return list<stdClass> items of a list collection, still sealed */
    public static function items(string $collection): array
    {
        return array_map(
            static fn (array $r): stdClass => json_decode($r['record_json'], false, 512, JSON_THROW_ON_ERROR),
            Database::all('SELECT record_json FROM shared_records WHERE collection = ? ORDER BY sort_no', [$collection])
        );
    }

    public static function find(string $collection, string $key): mixed
    {
        $row = Database::one('SELECT record_json FROM shared_records WHERE collection = ? AND record_key = ?', [$collection, $key]);
        return $row === null ? null : json_decode($row['record_json'], false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Save a staff member's changes.
     * @param list<stdClass> $changes each {c: collection, k: key, v: value, at?: "first"|"last"}
     * @return array{revision:int, saved:stdClass} with the items stored differently from what was sent
     */
    public static function apply(array $staff, int $baseRevision, array $changes): array
    {
        if ($changes === [] || count($changes) > self::MAX_CHANGES) {
            throw new RuntimeException('VALIDATION: Too many changes in one save.');
        }
        self::$adjusted = self::$log = [];
        $revision = self::write($baseRevision, static function () use ($staff, $changes): void {
            $touched = [];
            foreach ($changes as $change) {
                [$collection, $key] = self::applyOne($staff, $change);
                if ($collection !== 'audit') {
                    $touched[$collection][] = $key;
                }
            }
            RecordRules::check($staff, self::$log);
            RecordTables::store($staff, self::$log);
            if ($touched !== []) {
                AuditLog::record([
                    'action'        => 'shared.save',
                    'record_type'   => 'shared_records',
                    'change_detail' => array_map(static fn (array $keys): array => array_slice($keys, 0, 50), $touched),
                ], (int) $staff['staff_id'], $staff['username']);
            }
        });
        return ['revision' => $revision, 'saved' => (object) self::$adjusted];
    }

    /**
     * Run a change to the shared data. A null base revision means the change
     * does not depend on what the caller saw (public intake).
     */
    public static function write(?int $baseRevision, callable $work): int
    {
        try {
            $revision = self::writeOnce($baseRevision, $work);
        } catch (\Throwable $e) {
            EvidenceFile::finish(false);
            throw $e;
        }
        EvidenceFile::finish(true);
        return $revision;
    }

    private static function writeOnce(?int $baseRevision, callable $work): int
    {
        return Database::transaction(static function () use ($baseRevision, $work): int {
            $row = Database::one('SELECT setting_value FROM settings WHERE setting_key = ? FOR UPDATE', [self::REVISION_KEY]);
            if ($row === null) {
                throw new RuntimeException('Shared data is not set up; apply database/migrations/1.2.0.sql.');
            }
            $revision = (int) $row['setting_value'];
            if ($baseRevision !== null && $baseRevision !== $revision) {
                throw new RuntimeException('CONFLICT: Other staff saved changes; the newest data is needed.');
            }
            $work();
            Database::run('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [(string) ($revision + 1), self::REVISION_KEY]);
            return $revision + 1;
        });
    }

    /** Insert or replace one item. New items go first or last in their collection. */
    public static function put(string $collection, string $key, mixed $value, bool $first = false, ?string $secretHash = null): void
    {
        $json = self::encode($value);
        $exists = Database::one('SELECT 1 FROM shared_records WHERE collection = ? AND record_key = ?', [$collection, $key]);
        if ($exists !== null) {
            Database::run(
                'UPDATE shared_records SET record_json = ?, secret_hash = COALESCE(?, secret_hash) WHERE collection = ? AND record_key = ?',
                [$json, $secretHash, $collection, $key]
            );
            return;
        }
        $edge = Database::one(
            'SELECT ' . ($first ? 'MIN(sort_no) - 1' : 'MAX(sort_no) + 1') . ' AS n FROM shared_records WHERE collection = ?',
            [$collection]
        );
        Database::run(
            'INSERT INTO shared_records (collection, record_key, sort_no, record_json, secret_hash) VALUES (?, ?, ?, ?, ?)',
            [$collection, $key, (int) ($edge['n'] ?? 0), $json, $secretHash]
        );
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array{0:string,1:string} collection and key */
    private static function applyOne(array $staff, mixed $change): array
    {
        $collection = is_object($change) ? (string) ($change->c ?? '') : '';
        $definition = self::COLLECTIONS[$collection] ?? null;
        if ($definition === null || !property_exists($change, 'v') || $change->v === null) {
            throw new RuntimeException('VALIDATION: Unsupported change.');
        }
        [$kind, , $write] = $definition;
        self::requireAny($staff, $write);
        $value = FieldVault::seal($change->v);

        if ($kind === 'append') {
            if (!is_object($value)) {
                throw new RuntimeException('VALIDATION: Unsupported change.');
            }
            if ($collection === 'audit') {
                $value->user = $staff['full_name'];
                $value->staffId = 'STAFF-' . $staff['staff_id'];
            }
            self::put($collection, bin2hex(random_bytes(12)), $value, ($change->at ?? '') === 'first');
            self::$log[] = [$collection, '', null, $value];
            return [$collection, ''];
        }

        $key = $change->k ?? null;
        if (!is_string($key) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,79}$/', $key) !== 1) {
            throw new RuntimeException('VALIDATION: A record has an unsupported ID.');
        }
        if ($kind === 'list') {
            $id = $collection === 'censusYears' ? ($value->year ?? null) : ($value->id ?? null);
            if (!is_object($value) || (string) $id !== $key) {
                throw new RuntimeException('VALIDATION: A record does not match its ID.');
            }
        }

        $secret = null;
        $before = self::find($collection, $key);
        if ($collection !== 'records' && MinorGuard::appliesTo($staff['permissions']) && MinorGuard::hides($collection, $before)) {
            if ($collection !== 'households') {
                throw new RuntimeException('FORBIDDEN: This record is about a minor or a person of unknown age. Ask the Secretary to continue.');
            }
            if (($value->headName ?? null) === MinorGuard::NAME) {
                $value->headName = $before->headName;
            }
        }
        if (in_array($collection, ['requests', 'visits'], true) && !EvidenceFile::sameFiles($before, $value)) {
            throw new RuntimeException('VALIDATION: Files sent by a resident cannot be added, replaced or removed here.');
        }
        switch ($collection) {
            case 'requests':
                self::checkRequest($staff, $before, $value);
                EvidenceFile::syncReview($before, $value, (int) $staff['staff_id']);
                break;
            case 'visits':
                if (!self::can($staff, 'submission.decide')
                    && (($before !== null && ($before->status ?? '') !== 'Draft') || !in_array($value->status ?? '', ['Draft', 'Pending Review'], true))) {
                    self::deny('submission.decide');
                }
                EvidenceFile::syncReview($before, $value, (int) $staff['staff_id']);
                break;
            case 'lifeEvents':
                if (($value->status ?? '') === 'Approved' && ($before->status ?? '') !== 'Approved') {
                    self::requireAny($staff, ['submission.decide']);
                }
                break;
            case 'documents':
                if (!is_object($value) || ($value->id ?? null) !== $key) {
                    throw new RuntimeException('VALIDATION: A record does not match its ID.');
                }
                if ($before === null) {
                    $value = DocumentRecord::create($value, $staff);
                    DocumentRecord::sync($value, (int) $staff['staff_id'], 'receive');
                    DocumentRecord::storeFiles($value);
                    self::$adjusted['documents'][$key] = $value;
                } else {
                    $action = DocumentRecord::checkAction($staff, $before, $value);
                    DocumentRecord::sync($value, (int) $staff['staff_id'], $action);
                }
                break;
            case 'documentConfigurations':
                self::requireAny($staff, ['document.requirements.manage']);
                DocumentRecord::checkConfiguration($before, $value);
                break;
            case 'requestAccess':
                [$value, $secret] = self::accessCredential($staff, $before, $value);
                break;
            case 'records':
                $row = $before === null ? Resident::findRow($key) : null;
                $value = self::residentRecord($staff, $key, $before, $value);
                $before ??= $row === null ? null : Resident::asRecord($row);
                break;
        }
        if ($collection !== 'aliases' && $collection !== 'documentConfigurations' && !is_object($value)) {
            throw new RuntimeException('VALIDATION: Unsupported change.');
        }
        self::put($collection, $key, $value, ($change->at ?? '') === 'first', $secret);
        self::$log[] = [$collection, $key, $before, $value];
        return [$collection, $key];
    }

    private static function checkRequest(array $staff, ?stdClass $before, stdClass $value): void
    {
        $status = (string) ($value->status ?? '');
        if (!self::can($staff, 'submission.decide')) {
            $decided = $before === null
                ? $status !== 'Pending Review' || !empty($value->residentId)
                : array_filter(self::DECISION_FIELDS, static fn (string $f): bool => self::comparable($before->{$f} ?? null) !== self::comparable($value->{$f} ?? null)) !== [];
            if ($decided) {
                self::deny('submission.decide');
            }
            return;
        }
        $previous = (string) ($before->status ?? '');
        if ($status !== $previous && in_array($status, ['Approved', 'Partially Approved'], true)
            && ($before->source->operatorId ?? null) === 'STAFF-' . $staff['staff_id']) {
            throw new RuntimeException('FORBIDDEN: A different authorized account must review this staff entry.');
        }
        if ($before !== null && $status !== $previous) {
            AuditLog::record([
                'action'      => 'submission.decide',
                'record_type' => 'submission',
                'record_id'   => (string) $value->id,
                'decision'    => $previous . ' → ' . $status,
                'reason'      => is_string($value->reason ?? null) ? $value->reason : null,
            ], (int) $staff['staff_id'], $staff['username']);
        }
    }

    /** Compare two values by content; a re-sealed answer counts as unchanged only when identical. */
    private static function comparable(mixed $value): string
    {
        return $value === null ? 'null' : self::encode($value);
    }

    /** PINs are kept only as a hash. @return array{0:stdClass,1:?string} */
    private static function accessCredential(array $staff, ?stdClass $before, mixed $value): array
    {
        $version = $value->version ?? null;
        $pin = $value->pin ?? null;
        if (!is_int($version) || $version < 1) {
            throw new RuntimeException('VALIDATION: Unsupported private access change.');
        }
        if ($before !== null && !self::can($staff, 'submission.decide') && !self::can($staff, 'document.approve')) {
            self::deny('submission.decide');
        }
        if ($pin === null && $before !== null && $before->version === $version) {
            return [$before, null];
        }
        if (!is_string($pin) || preg_match('/^\d{6}$/', $pin) !== 1) {
            throw new RuntimeException('VALIDATION: Unsupported private access change.');
        }
        return [(object) ['version' => $version], PasswordHasher::make($pin)];
    }

    /** Check a resident record and mirror it into the residents table. */
    private static function residentRecord(array $staff, string $ref, ?stdClass $before, mixed $value): stdClass
    {
        if (!is_object($value) || ($value->id ?? null) !== $ref) {
            throw new RuntimeException('VALIDATION: A record does not match its ID.');
        }
        unset($value->backendId, $value->backendRevision);
        $row = Resident::findRow($ref);
        $stored = $before ?? ($row === null ? null : Resident::asRecord($row));
        if ($stored !== null && MinorGuard::appliesTo($staff['permissions']) && MinorGuard::hides('records', $stored)) {
            $value = MinorGuard::keepIdentity($stored, $value);
        }
        // Staff who cannot read a restricted answer cannot change it either.
        foreach (array_unique([...array_keys(get_object_vars($before ?? new stdClass())), ...array_keys(get_object_vars($value))]) as $field) {
            $permission = FieldVault::permissionFor((string) $field);
            if ($permission === null || self::can($staff, $permission)) {
                continue;
            }
            if (isset($before->{$field})) {
                $value->{$field} = $before->{$field};
            } else {
                unset($value->{$field});
            }
        }
        $status = $before->status ?? ($row === null ? null : Resident::statusLabel($row));
        if ($row === null || ($value->status ?? null) !== $status
            || ($before !== null && ($value->verificationStatus ?? null) !== ($before->verificationStatus ?? null))) {
            self::requireAny($staff, ['submission.decide']);
        }
        Resident::syncRecord($ref, $value, $row, (int) $staff['staff_id']);
        return $value;
    }

    private static function can(array $staff, string $permission): bool
    {
        return in_array($permission, $staff['permissions'], true);
    }

    /** @param list<string> $permissions */
    private static function requireAny(array $staff, array $permissions): void
    {
        if (array_intersect($permissions, $staff['permissions']) === []) {
            self::deny($permissions[0]);
        }
    }

    private static function deny(string $permission): never
    {
        throw new RuntimeException('FORBIDDEN: Your account is not allowed to make this change (' . $permission . ').');
    }
}
