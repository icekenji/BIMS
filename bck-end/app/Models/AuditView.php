<?php
declare(strict_types=1);
/**
 * AuditView — reading the protected audit log for the Audit page (Bims\Models).
 * Writing and verifying are in AuditLog.
 *
 * Reasons are free text and may name residents, so they are shown only to
 * holders of audit.view_detail, and those about residents, submissions,
 * documents or blotter only if the reader may also see minors.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\MinorGuard;
use RuntimeException;

final class AuditView
{
    public const PAGE = 500;

    /** Group shown on the page => beginnings of the action names in it. */
    private const GROUPS = [
        'access'    => ['auth.', 'access.', 'request.'],
        'accounts'  => ['staff.', 'admin.'],
        'residents' => ['resident.', 'submission.', 'registration.'],
        'documents' => ['document.'],
        'blotter'   => ['blotter.'],
        'other'     => ['shared.', 'backup.'],
    ];
    /** Record types whose reasons are never about a resident. */
    private const NOT_PERSONAL = [null, 'staff', 'backup'];

    /**
     * One page of entries, newest first.
     * @param array $staff   row from AuthManager::currentStaff()
     * @param array $filters group, staff_id, outcome, from, to, before
     * @return array{entries:list<array>, more:bool}
     */
    public static function entries(array $staff, array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($filters['group'] ?? '') !== '') {
            $starts = self::GROUPS[$filters['group']] ?? self::invalid('Choose an activity type from the list.');
            $where[] = '(' . implode(' OR ', array_fill(0, count($starts), 'a.action LIKE ?')) . ')';
            array_push($params, ...array_map(static fn (string $s): string => $s . '%', $starts));
        }
        if (($filters['staff_id'] ?? '') !== '') {
            $where[] = 'a.actor_staff_id = ?';
            $params[] = (int) $filters['staff_id'];
        }
        if (($filters['outcome'] ?? '') !== '') {
            if (!in_array($filters['outcome'], ['success', 'denied'], true)) {
                self::invalid('Choose a result from the list.');
            }
            $where[] = $filters['outcome'] === 'success' ? "a.outcome = 'success'" : "a.outcome <> 'success'";
        }
        foreach (['from' => ['>=', ''], 'to' => ['<', ' + INTERVAL 1 DAY']] as $name => [$operator, $shift]) {
            $day = $filters[$name] ?? '';
            if ($day !== '') {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
                if ($date === false || $date->format('Y-m-d') !== $day) {
                    self::invalid('Enter valid dates.');
                }
                $where[] = "a.created_at $operator CAST(? AS DATE)$shift";
                $params[] = $day;
            }
        }
        if (($filters['before'] ?? '') !== '') {
            $where[] = 'a.audit_id < ?';
            $params[] = (int) $filters['before'];
        }

        // One extra row tells whether there are older entries.
        $rows = Database::all(
            'SELECT a.audit_id, a.actor_staff_id, a.actor_label, a.action, a.record_type, a.record_id, a.decision, a.reason,
                    a.change_detail, a.outcome, a.created_at, sa.full_name, sa.username, target.full_name AS target_name,
                    typed.staff_id AS typed_account
               FROM audit_log a
               LEFT JOIN staff_accounts sa ON sa.staff_id = a.actor_staff_id
               LEFT JOIN staff_accounts target ON a.record_type = "staff" AND target.staff_id = CAST(a.record_id AS UNSIGNED)
               LEFT JOIN staff_accounts typed ON a.actor_staff_id IS NULL AND a.actor_label = CONCAT("staff:", typed.username)
              WHERE ' . implode(' AND ', $where) . ' ORDER BY a.audit_id DESC LIMIT ' . (self::PAGE + 1),
            $params
        );
        $more = count($rows) > self::PAGE;
        $detail = in_array('audit.view_detail', $staff['permissions'], true);
        $personal = $detail && !MinorGuard::appliesTo($staff['permissions']);
        return [
            'entries' => array_map(static fn (array $r): array => self::entry($r, $detail, $personal), array_slice($rows, 0, self::PAGE)),
            'more'    => $more,
        ];
    }

    /** People who appear in the log, for the filter. */
    public static function people(): array
    {
        return Database::all(
            'SELECT staff_id, full_name FROM staff_accounts sa
              WHERE EXISTS (SELECT 1 FROM audit_log a WHERE a.actor_staff_id = sa.staff_id) ORDER BY full_name'
        );
    }

    private static function entry(array $r, bool $detail, bool $personal): array
    {
        $showReason = in_array($r['record_type'], self::NOT_PERSONAL, true) ? $detail : $personal;
        return [
            'id'       => (int) $r['audit_id'],
            'at'       => $r['created_at'],
            'who'      => self::who($r),
            'username' => $r['username'] ?? '',
            'action'   => $r['action'],
            'type'     => $r['record_type'] ?? '',
            'record'   => $r['record_type'] === 'staff' ? ($r['target_name'] ?? '') : ($r['record_id'] ?? ''),
            'decision' => $r['decision'] ?? '',
            'outcome'  => $r['outcome'] === 'success' ? 'success' : 'denied',
            'reason'   => $showReason ? preg_replace('/^(FORBIDDEN|VALIDATION): /', '', (string) $r['reason']) : '',
            'withheld' => !$showReason && ($r['reason'] ?? '') !== '',
            'changes'  => $detail ? self::changes($r) : [],
        ];
    }

    private static function who(array $r): string
    {
        $label = (string) $r['actor_label'];
        return match (true) {
            $r['full_name'] !== null             => $r['full_name'],
            str_starts_with($label, 'public')    => 'Resident (online)',
            $label === 'system:backup'           => 'Automatic backup',
            str_starts_with($label, 'cli')       => 'Setup command',
            // Text typed at sign-in is shown only when it is a real username:
            // people sometimes type their password in the wrong box.
            $r['typed_account'] !== null         => substr($label, strlen('staff:')) . ' (not signed in)',
            default                              => 'Unknown username',
        };
    }

    /** @return list<array{0:string,1:string}> label and text of the recorded details */
    private static function changes(array $r): array
    {
        $data = json_decode((string) $r['change_detail'], true);
        $out = [];
        foreach (is_array($data) ? $data : [] as $name => $value) {
            if ($r['action'] === 'shared.save') {
                $keys = array_filter((array) $value, 'is_string');
                $value = count((array) $value) . ' (' . implode(', ', array_slice($keys, 0, 10)) . (count($keys) > 10 ? ', …' : '') . ')';
            } elseif (is_array($value)) {
                $value = implode(' → ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value));
            }
            $out[] = [(string) $name, (string) $value];
        }
        return $out;
    }

    private static function invalid(string $message): never
    {
        throw new RuntimeException('VALIDATION: ' . $message);
    }
}
