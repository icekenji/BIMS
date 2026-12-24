<?php
declare(strict_types=1);
/**
 * BlotterCase — incident and mediation records (Bims\Models).
 *
 * An administrative record of what was reported and how it was handled. It is
 * not proof of wrongdoing, is never shown on a resident's profile, and never
 * affects a clearance.
 *
 *   Recorded → Under Review → For Mediation ⇄ Mediation Scheduled → Resolved
 *   Any open case may instead be Referred or Closed; either can be reopened.
 *
 * Who sees what:
 *   blotter.record        record cases; sees those recorded by or assigned to them
 *   blotter.view          sees all ordinary cases
 *   blotter.manage        takes decisions on the cases they can see
 *   blotter.confidential  also sees confidential cases
 * A case that may not be seen is reported as not found. Opening a case is
 * written to the audit log.
 *
 * Confidential: cases of violence against women or children, child protection
 * cases, and any case that involves a minor. The first two are never mediated
 * at the barangay (RA 9262, sec. 33); they can only be referred or closed.
 *
 * Names, contacts, statements and notes are encrypted with FieldVault. Events
 * are only ever added.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\FieldVault;
use Bims\Security\FileGuard;
use RuntimeException;

final class BlotterCase
{
    public const CATEGORIES = ['Noise complaint', 'Boundary dispute', 'Unpaid debt', 'Neighbor dispute', 'Stray animals', 'Property damage',
        'Verbal altercation', 'Physical altercation', 'Theft or loss', 'Threat or harassment', 'Illegal parking', 'Other',
        self::VIOLENCE, self::CHILD];
    private const VIOLENCE = 'Violence against women or children';
    private const CHILD = 'Child protection concern';
    /** Never brought to mediation. */
    public const NO_MEDIATION = [self::VIOLENCE, self::CHILD];
    public const CLOSE_REASONS = ['Withdrawn by the complainant', 'Outside the barangay’s authority', 'Parties did not appear', 'Duplicate record', 'Other'];
    private const ROLES = ['complainant', 'respondent', 'witness'];
    private const OPEN = ['Recorded', 'Under Review', 'For Mediation', 'Mediation Scheduled'];
    private const MAX_PARTIES = 20;
    private const MAX_FILES = 10;
    private const SEQUENCE_KEY = 'blotter.sequence';

    /** action => [permission, allowed statuses, new status (null: unchanged)] */
    private const ACTIONS = [
        'note'     => ['blotter.record', [...self::OPEN, 'Resolved', 'Referred', 'Closed'], null],
        'correct'  => ['blotter.record', self::OPEN, null],
        'assign'   => ['blotter.manage', self::OPEN, null],
        'review'   => ['blotter.manage', ['Recorded'], 'Under Review'],
        'mediate'  => ['blotter.manage', ['Under Review'], 'For Mediation'],
        'schedule' => ['blotter.manage', ['For Mediation', 'Mediation Scheduled'], 'Mediation Scheduled'],
        'session'  => ['blotter.manage', ['Mediation Scheduled'], null], // status depends on the result
        'refer'    => ['blotter.manage', self::OPEN, 'Referred'],
        'close'    => ['blotter.manage', self::OPEN, 'Closed'],
        'reopen'   => ['blotter.manage', ['Resolved', 'Referred', 'Closed'], 'Under Review'],
    ];

    /** Cases this account may see, newest first. Confidential ones show no names. */
    public static function all(array $staff): array
    {
        [$where, $params] = self::visible($staff);
        $rows = Database::all(
            "SELECT c.*, a.full_name AS assigned_name FROM blotter_cases c
               LEFT JOIN staff_accounts a ON a.staff_id = c.assigned_to
              WHERE $where ORDER BY c.case_id DESC",
            $params
        );
        $parties = [];
        if ($rows !== []) {
            foreach (Database::all(
                "SELECT p.case_id, p.party_role, p.sealed FROM blotter_parties p JOIN blotter_cases c ON c.case_id = p.case_id
                  WHERE $where AND c.is_confidential = 0 AND p.party_role <> 'witness' ORDER BY p.party_id",
                $params
            ) as $p) {
                $parties[$p['case_id']][$p['party_role']][] = self::open('party', $p['sealed'])['name'];
            }
        }
        return array_map(static function (array $row) use ($parties): array {
            $names = $parties[$row['case_id']] ?? [];
            return self::summary($row) + [
                'complainants' => $row['is_confidential'] ? ['Confidential'] : ($names['complainant'] ?? []),
                'respondents'  => $row['is_confidential'] ? ['Confidential'] : ($names['respondent'] ?? []),
            ];
        }, $rows);
    }

    /** One case in full. The caller records that it was opened. */
    public static function find(array $staff, int $caseId): array
    {
        $row = self::row($staff, $caseId);
        $details = self::open('case', $row['sealed']);
        $out = self::summary($row) + ['location' => $details['location'], 'narrative' => $details['narrative'], 'recorded_by' => $row['recorded_name']];
        $out['parties'] = array_map(
            static fn (array $p): array => ['role' => $p['party_role'], 'resident' => $p['resident_ref'], 'is_minor' => (bool) $p['is_minor']]
                + self::open('party', $p['sealed']),
            Database::all('SELECT p.*, r.resident_ref FROM blotter_parties p LEFT JOIN residents r ON r.resident_id = p.resident_id
                            WHERE p.case_id = ? ORDER BY p.party_id', [$caseId])
        );
        $out['events'] = array_map(
            static fn (array $e): array => ['action' => $e['action'], 'to_status' => $e['to_status'], 'at' => $e['created_at'], 'by' => $e['full_name'],
                'detail' => self::open('event', $e['sealed'])],
            Database::all('SELECT e.*, sa.full_name FROM blotter_events e JOIN staff_accounts sa ON sa.staff_id = e.staff_id
                            WHERE e.case_id = ? ORDER BY e.event_id', [$caseId])
        );
        $out['files'] = Database::all(
            'SELECT evidence_id, evidence_type AS label, original_name, mime_type, size_bytes, uploaded_at FROM evidence_files
              WHERE owner_type = "blotter_case" AND owner_id = ? ORDER BY evidence_id',
            [$caseId]
        );
        $out['actions'] = array_values(array_filter(array_keys(self::ACTIONS), static fn (string $a): bool => self::available($staff, $row, $a)));
        return $out;
    }

    /** Record a new case. @return array{case_id:int, case_no:string} */
    public static function create(array $staff, array $in): array
    {
        self::need($staff, 'blotter.record');
        $category = $in['category'] ?? null;
        if (!in_array($category, self::CATEGORIES, true)) {
            self::invalid('Choose a category.');
        }
        $details = self::incident($in);
        $parties = self::parties($in['parties'] ?? null);
        $confidential = ($in['confidential'] ?? false) === true || self::mustBeConfidential($category, $parties);

        return Database::transaction(static function () use ($staff, $category, $details, $parties, $confidential): array {
            $number = self::nextNumber();
            $id = Database::insert(
                'INSERT INTO blotter_cases (case_no, category, incident_date, incident_time, purok_code, sealed, is_confidential, status, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, "Recorded", ?)',
                [$number, $category, $details['date'], $details['time'], $details['purok'],
                 self::seal('case', ['location' => $details['location'], 'narrative' => $details['narrative']]), $confidential ? 1 : 0, $staff['staff_id']]
            );
            self::saveParties($id, $parties);
            self::event($staff, $id, $number, 'record', 'Recorded', []);
            return ['case_id' => $id, 'case_no' => $number];
        });
    }

    /** Take one action on a case; returns the new revision. */
    public static function act(array $staff, int $caseId, string $action, int $expectRevision, array $in): int
    {
        return Database::transaction(static function () use ($staff, $caseId, $action, $expectRevision, $in): int {
            Database::one('SELECT case_id FROM blotter_cases WHERE case_id = ? FOR UPDATE', [$caseId]);
            $row = self::row($staff, $caseId);
            if (!isset(self::ACTIONS[$action])) {
                self::invalid('Unknown action.');
            }
            self::need($staff, self::ACTIONS[$action][0]);
            if ((int) $row['revision'] !== $expectRevision) {
                throw new RuntimeException('CONFLICT: Someone else updated this case. Reopen it and try again.');
            }
            if (!self::available($staff, $row, $action)) {
                self::invalid(in_array($action, ['mediate', 'schedule'], true) && in_array($row['category'], self::NO_MEDIATION, true)
                    ? 'This kind of case cannot be mediated at the barangay. Refer it to the proper office.'
                    : 'This action is not available while the case is "' . $row['status'] . '".');
            }

            $to = self::ACTIONS[$action][2] ?? $row['status'];
            $set = [];
            switch ($action) {
                case 'note':
                    $detail = ['note' => self::text($in, 'note', 2000, 'Write the note.')];
                    break;
                case 'correct':
                    [$set, $detail] = self::correction($caseId, $row, $in);
                    break;
                case 'assign':
                    $officer = self::officer((int) ($in['staff_id'] ?? 0), (bool) $row['is_confidential']);
                    $set['assigned_to'] = $officer['staff_id'];
                    $detail = ['assigned' => $officer['full_name']];
                    break;
                case 'schedule':
                    $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', ($in['date'] ?? '') . ' ' . ($in['time'] ?? ''));
                    if ($at === false || $at->format('Y-m-d H:i') !== $in['date'] . ' ' . $in['time'] || $at <= new \DateTimeImmutable()) {
                        self::invalid('Choose a mediation date and time that is still to come.');
                    }
                    $set['session_at'] = $at->format('Y-m-d H:i:s');
                    $detail = ['session_at' => $at->format('Y-m-d H:i'), 'venue' => self::text($in, 'venue', 160, 'Enter where the mediation will be held.'),
                        'mediator' => self::text($in, 'mediator', 160, 'Enter who will mediate.')];
                    break;
                case 'session':
                    if (substr((string) $row['session_at'], 0, 10) > date('Y-m-d')) {
                        self::invalid('The scheduled mediation has not taken place yet.');
                    }
                    $result = $in['result'] ?? null;
                    if (!in_array($result, ['settled', 'not_settled', 'postponed'], true)) {
                        self::invalid('Choose the result of the session.');
                    }
                    $detail = ['held_at' => substr((string) $row['session_at'], 0, 16), 'result' => $result,
                        'complainant_present' => ($in['complainant_present'] ?? false) === true, 'respondent_present' => ($in['respondent_present'] ?? false) === true,
                        'notes' => self::text($in, 'notes', 2000, $result === 'settled' ? 'Record what the parties agreed on.' : 'Record what happened.')];
                    if ($result !== 'postponed' && $row['first_session_at'] === null) {
                        $set['first_session_at'] = $row['session_at'];
                    }
                    if ($result === 'settled' && (!$detail['complainant_present'] || !$detail['respondent_present'])) {
                        self::invalid('Both parties must be present to record a settlement.');
                    }
                    $set['session_at'] = null;
                    $to = $result === 'settled' ? 'Resolved' : 'For Mediation';
                    break;
                case 'refer':
                    $detail = ['agency' => self::text($in, 'agency', 160, 'Enter the office the case is referred to.'), 'reason' => self::reason($in)];
                    break;
                case 'close':
                    if (!in_array($in['close_reason'] ?? null, self::CLOSE_REASONS, true)) {
                        self::invalid('Choose why the case is closed.');
                    }
                    $detail = ['close_reason' => $in['close_reason'], 'reason' => self::reason($in)];
                    break;
                default: // review, mediate, reopen
                    $detail = $action === 'reopen' ? ['reason' => self::reason($in)] : [];
            }
            if (in_array($action, ['refer', 'close'], true)) {
                $set['session_at'] = null;
            }
            $set += ['status' => $to, 'revision' => $expectRevision + 1];
            Database::run(
                'UPDATE blotter_cases SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($set))) . ' WHERE case_id = ?',
                [...array_values($set), $caseId]
            );
            self::event($staff, $caseId, $row['case_no'], $action, $to, $detail);
            return $expectRevision + 1;
        });
    }

    /** Attach a private file (PDF or image). */
    public static function attach(array $staff, int $caseId, array $in): int
    {
        $stored = null;
        try {
            return Database::transaction(static function () use ($staff, $caseId, $in, &$stored): int {
                Database::one('SELECT case_id FROM blotter_cases WHERE case_id = ? FOR UPDATE', [$caseId]);
                $row = self::row($staff, $caseId);
                self::need($staff, 'blotter.record');
                $label = self::text($in, 'label', 60, 'Describe the file.');
                $count = Database::one('SELECT COUNT(*) AS n FROM evidence_files WHERE owner_type = "blotter_case" AND owner_id = ?', [$caseId]);
                if ((int) $count['n'] >= self::MAX_FILES) {
                    self::invalid('This case already has the maximum number of files.');
                }
                try {
                    $stored = FileGuard::storeBytes(['name' => $in['name'] ?? '', 'content' => $in['content'] ?? ''], 'blotter');
                } catch (RuntimeException $e) {
                    self::invalid($e->getMessage());
                }
                $id = Database::insert(
                    'INSERT INTO evidence_files (owner_type, owner_id, purpose, evidence_type, availability, stored_path, original_name, mime_type, size_bytes, sha256)
                     VALUES ("blotter_case", ?, "blotter", ?, "attached", ?, ?, ?, ?, ?)',
                    [$caseId, $label, $stored['stored_path'], basename((string) $in['name']), $stored['mime_type'], $stored['size_bytes'], $stored['sha256']]
                );
                self::event($staff, $caseId, $row['case_no'], 'file', $row['status'], ['label' => $label]);
                return $id;
            });
        } catch (\Throwable $e) {
            $path = $stored === null ? null : FileGuard::resolve($stored['stored_path']);
            if ($path !== null) {
                @unlink($path);
            }
            throw $e;
        }
    }

    /** A file of a case this account may see. */
    public static function file(array $staff, int $caseId, int $fileId): array
    {
        self::row($staff, $caseId);
        return Database::one(
            'SELECT * FROM evidence_files WHERE evidence_id = ? AND owner_type = "blotter_case" AND owner_id = ? AND retention_state = "active"',
            [$fileId, $caseId]
        ) ?? throw new RuntimeException('NOT_FOUND: File not found.');
    }

    /** Staff who can be assigned; for people who may assign. */
    public static function officers(): array
    {
        return Database::all(
            "SELECT DISTINCT sa.staff_id, sa.full_name FROM staff_accounts sa
               JOIN staff_roles sr ON sr.staff_id = sa.staff_id
               JOIN role_permissions rp ON rp.role_id = sr.role_id
               JOIN permissions p ON p.permission_id = rp.permission_id AND p.perm_code = 'blotter.record'
              WHERE sa.account_status = 'active' ORDER BY sa.full_name"
        );
    }

    // ---- Access -------------------------------------------------------

    /** @return array{0:string,1:list<int>} condition on blotter_cases c */
    private static function visible(array $staff): array
    {
        if (!self::can($staff, 'blotter.record') && !self::can($staff, 'blotter.view')) {
            throw new RuntimeException('FORBIDDEN: Your account cannot open the blotter.');
        }
        $where = self::can($staff, 'blotter.confidential') ? '1 = 1' : 'c.is_confidential = 0';
        return self::can($staff, 'blotter.view') ? [$where, []]
            : [$where . ' AND (c.recorded_by = ? OR c.assigned_to = ?)', [(int) $staff['staff_id'], (int) $staff['staff_id']]];
    }

    private static function row(array $staff, int $caseId): array
    {
        [$where, $params] = self::visible($staff);
        return Database::one(
            "SELECT c.*, a.full_name AS assigned_name, r.full_name AS recorded_name FROM blotter_cases c
               JOIN staff_accounts r ON r.staff_id = c.recorded_by
               LEFT JOIN staff_accounts a ON a.staff_id = c.assigned_to
              WHERE c.case_id = ? AND $where",
            [$caseId, ...$params]
        ) ?? throw new RuntimeException('NOT_FOUND: Case not found.');
    }

    private static function available(array $staff, array $row, string $action): bool
    {
        [$permission, $from] = self::ACTIONS[$action];
        return self::can($staff, $permission) && in_array($row['status'], $from, true)
            && !(in_array($action, ['mediate', 'schedule', 'session'], true) && in_array($row['category'], self::NO_MEDIATION, true));
    }

    private static function officer(int $staffId, bool $confidential): array
    {
        foreach (self::officers() as $officer) {
            if ((int) $officer['staff_id'] === $staffId) {
                if ($confidential && !in_array('blotter.confidential', \Bims\Security\RBAC::permissionsForStaff($staffId), true)) {
                    self::invalid('This person may not see confidential cases.');
                }
                return $officer;
            }
        }
        self::invalid('Choose an active staff member who works with the blotter.');
    }

    private static function can(array $staff, string $permission): bool
    {
        return in_array($permission, $staff['permissions'], true);
    }

    private static function need(array $staff, string $permission): void
    {
        if (!self::can($staff, $permission)) {
            throw new RuntimeException('FORBIDDEN: Your account is not allowed to take this action (' . $permission . ').');
        }
    }

    // ---- Content ------------------------------------------------------

    private static function summary(array $row): array
    {
        return [
            'case_id' => (int) $row['case_id'], 'case_no' => $row['case_no'], 'category' => $row['category'], 'date' => $row['incident_date'],
            'time' => $row['incident_time'] === null ? '' : substr($row['incident_time'], 0, 5), 'purok' => $row['purok_code'] ?? '',
            'status' => $row['status'], 'confidential' => (bool) $row['is_confidential'], 'assigned' => $row['assigned_name'] ?? '',
            'session_at' => $row['session_at'] === null ? '' : substr($row['session_at'], 0, 16),
            'first_session' => $row['first_session_at'] === null ? '' : substr($row['first_session_at'], 0, 10),
            'recorded_at' => $row['created_at'], 'revision' => (int) $row['revision'],
        ];
    }

    /** Correct the record while it is open; the earlier values stay in the event. @return array{0:array,1:array} */
    private static function correction(int $caseId, array $row, array $in): array
    {
        $category = $in['category'] ?? null;
        if (!in_array($category, self::CATEGORIES, true)) {
            self::invalid('Choose a category.');
        }
        if (in_array($category, self::NO_MEDIATION, true) && in_array($row['status'], ['For Mediation', 'Mediation Scheduled'], true)) {
            self::invalid('A case in mediation cannot be changed to this category. Refer it instead.');
        }
        $details = self::incident($in);
        $parties = self::parties($in['parties'] ?? null);
        $old = self::open('case', $row['sealed']);
        $detail = ['reason' => self::reason($in), 'before' => [
            'category' => $row['category'], 'date' => $row['incident_date'], 'time' => $row['incident_time'], 'purok' => $row['purok_code'],
            'location' => $old['location'], 'narrative' => $old['narrative'],
            'parties' => array_map(static fn (array $p): array => ['role' => $p['party_role']] + self::open('party', $p['sealed']),
                Database::all('SELECT party_role, sealed FROM blotter_parties WHERE case_id = ? ORDER BY party_id', [$caseId])),
        ]];
        Database::run('DELETE FROM blotter_parties WHERE case_id = ?', [$caseId]);
        self::saveParties($caseId, $parties);
        return [[
            'category' => $category, 'incident_date' => $details['date'], 'incident_time' => $details['time'], 'purok_code' => $details['purok'],
            'sealed' => self::seal('case', ['location' => $details['location'], 'narrative' => $details['narrative']]),
            // Confidentiality can be added by a correction, never removed.
            'is_confidential' => $row['is_confidential'] || self::mustBeConfidential($category, $parties) ? 1 : 0,
        ], $detail];
    }

    private static function mustBeConfidential(string $category, array $parties): bool
    {
        return in_array($category, self::NO_MEDIATION, true) || in_array(true, array_column($parties, 'is_minor'), true);
    }

    private static function incident(array $in): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($in['date'] ?? ''));
        if ($date === false || $date->format('Y-m-d') !== $in['date'] || $in['date'] > date('Y-m-d')) {
            self::invalid('Enter the incident date, today or earlier.');
        }
        $time = (string) ($in['time'] ?? '');
        if ($time !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            self::invalid('Enter a valid time.');
        }
        $purok = (string) ($in['purok'] ?? '');
        if ($purok !== '' && Database::one('SELECT 1 FROM puroks WHERE purok_code = ?', [$purok]) === null) {
            self::invalid('Choose a purok from the list.');
        }
        return ['date' => $in['date'], 'time' => $time === '' ? null : $time, 'purok' => $purok === '' ? null : $purok,
            'location' => self::text($in, 'location', 200, 'Enter where it happened.'),
            'narrative' => self::text($in, 'narrative', 5000, 'Describe what was reported.')];
    }

    /** @return list<array{role:string, resident_id:?int, is_minor:bool, name:string, contact:string, address:string}> */
    private static function parties(mixed $in): array
    {
        if (!is_array($in) || count($in) > self::MAX_PARTIES) {
            self::invalid('Add the people involved.');
        }
        $out = [];
        foreach ($in as $p) {
            if (!is_array($p) || !in_array($p['role'] ?? null, self::ROLES, true)) {
                self::invalid('Choose the role of each person.');
            }
            $resident = null;
            $minor = ($p['is_minor'] ?? false) === true;
            if (($p['resident'] ?? '') !== '') {
                $resident = Resident::findRow((string) $p['resident']);
                if ($resident === null || $resident['is_deleted']) {
                    self::invalid('Choose the resident again.');
                }
                $minor = $minor || ($resident['birth_date'] !== null && $resident['birth_date'] > date('Y-m-d', strtotime('-18 years')));
            }
            $out[] = ['role' => $p['role'], 'resident_id' => $resident['resident_id'] ?? null, 'is_minor' => $minor,
                'name' => self::text($p, 'name', 160, 'Enter the name of each person, or "Unknown".'),
                'contact' => self::text($p, 'contact', 60), 'address' => self::text($p, 'address', 200)];
        }
        foreach (['complainant', 'respondent'] as $role) {
            if (!in_array($role, array_column($out, 'role'), true)) {
                self::invalid('Add at least one ' . $role . '.');
            }
        }
        return $out;
    }

    private static function saveParties(int $caseId, array $parties): void
    {
        foreach ($parties as $p) {
            Database::run(
                'INSERT INTO blotter_parties (case_id, party_role, resident_id, is_minor, sealed) VALUES (?, ?, ?, ?, ?)',
                [$caseId, $p['role'], $p['resident_id'], $p['is_minor'] ? 1 : 0,
                 self::seal('party', ['name' => $p['name'], 'contact' => $p['contact'], 'address' => $p['address']])]
            );
        }
    }

    /** Add to the case history and, without its content, to the audit log. */
    private static function event(array $staff, int $caseId, string $number, string $action, string $status, array $detail): void
    {
        Database::run(
            'INSERT INTO blotter_events (case_id, action, to_status, sealed, staff_id) VALUES (?, ?, ?, ?, ?)',
            [$caseId, $action, $status, self::seal('event', $detail), $staff['staff_id']]
        );
        AuditLog::record([
            'action' => 'blotter.' . $action, 'record_type' => 'blotter', 'record_id' => $number, 'decision' => $status,
        ], (int) $staff['staff_id'], $staff['username']);
    }

    /** BLT-SD-2026-0001; the locked settings row gives each number once. */
    private static function nextNumber(): string
    {
        $row = Database::one('SELECT setting_value FROM settings WHERE setting_key = ? FOR UPDATE', [self::SEQUENCE_KEY]);
        if ($row === null) {
            throw new RuntimeException('Blotter is not set up; apply database/migrations/1.5.0.sql.');
        }
        [$year, $last] = array_pad(explode(':', $row['setting_value']), 2, '0');
        $next = $year === date('Y') ? (int) $last + 1 : 1;
        Database::run('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [date('Y') . ':' . $next, self::SEQUENCE_KEY]);
        $code = Database::one("SELECT setting_value FROM settings WHERE setting_key = 'barangay.code'")['setting_value'];
        return 'BLT-' . $code . '-' . date('Y') . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private static function seal(string $kind, array $value): string
    {
        return FieldVault::lock('blotter.' . $kind, SharedState::encode((object) $value));
    }

    private static function open(string $kind, string $sealed): array
    {
        return json_decode(FieldVault::unlock('blotter.' . $kind, $sealed), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function reason(array $in): string
    {
        return self::text($in, 'reason', 500, 'Enter the reason.');
    }

    /** Trimmed text; required when a message is given. */
    private static function text(array $in, string $field, int $max, ?string $required = null): string
    {
        $value = is_string($in[$field] ?? null) ? trim($in[$field]) : '';
        if ($value === '' && $required !== null) {
            self::invalid($required);
        }
        if (mb_strlen($value) > $max) {
            self::invalid('Shorten the text to ' . $max . ' characters.');
        }
        return $value;
    }

    private static function invalid(string $message): never
    {
        throw new RuntimeException('VALIDATION: ' . $message);
    }
}
