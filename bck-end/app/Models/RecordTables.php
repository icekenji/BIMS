<?php
declare(strict_types=1);
/**
 * RecordTables — keeps households, families, dwellings, occupancy, merges, life
 * events and the Census in their own tables (Bims\Models).
 *
 * The pages still read and save the shared records. This runs in the same save,
 * after RecordRules, and copies each change into the tables. The database then
 * checks the links itself; anything it refuses cancels the whole save. Members,
 * stays, decisions and Census entries become dated rows, so history is kept.
 *
 * differences() compares both copies; see scripts/check_record_tables.php.
 */

namespace Bims\Models;

use Bims\Core\Database;
use PDOException;
use RuntimeException;
use stdClass;

final class RecordTables
{
    private const EVENT_TYPES = ['Birth' => 'birth', 'Marriage' => 'marriage', 'Death' => 'death', 'Transfer of Residency' => 'transfer',
        'Temporary Absence' => 'absence', 'Return from Temporary Absence' => 'absence_return', 'Return after Permanent Departure' => 'permanent_return',
        'Change of Address' => 'address_change', 'Address Correction' => 'address_correction', 'Change of Civil Status' => 'civil_status',
        'Separation' => 'separation', 'Other' => 'other'];
    private const CYCLE_STATUS = ['Planning' => 'draft', 'Draft' => 'draft', 'Ongoing' => 'open', 'Open' => 'open', 'Under Review' => 'under_review',
        'Completed' => 'finalized', 'Closed / Finalized' => 'finalized', 'Archived' => 'archived'];
    private const PROGRAMS = ['fourPs', 'fourPsNumber', 'fourPsException', 'ips', 'ipsNumber', 'ipsException', 'householdIncome'];
    /** The order in which rows can refer to each other. */
    private const ORDER = ['identityMerges', 'dwellings', 'households', 'lifeEvents', 'families', 'occupancies', 'censusYears', 'censusLedger'];

    private int $staffId;

    /** @param list<array{0:string,1:string,2:mixed,3:mixed}> $log collection, key, before, after */
    private function __construct(array $staff, private array $log)
    {
        $this->staffId = (int) $staff['staff_id'];
    }

    /** @param list<array{0:string,1:string,2:mixed,3:mixed}> $log */
    public static function store(array $staff, array $log): void
    {
        try {
            (new self($staff, $log))->run();
        } catch (PDOException $e) {
            // 23000: a link, a duplicate or a date the database does not accept. 22001, 22007, 1366: a value that does not fit.
            if (in_array((string) $e->getCode(), ['23000', '22001', '22003', '22007', '01000', 'HY000'], true) && !in_array($e->errorInfo[1] ?? 0, [1205, 1213], true)) {
                \Bims\Core\ErrorLog::write($e);
                throw new RuntimeException('VALIDATION: The database refused this change because the records do not fit together. Reload the page and check the names, dates and links.', 0, $e);
            }
            throw $e;
        }
    }

    private function run(): void
    {
        foreach (self::ORDER as $collection) {
            foreach ($this->changes($collection) as [, $key, $before, $after]) {
                match ($collection) {
                    'identityMerges' => $this->merge($after),
                    'dwellings'      => $this->dwelling($key, $after),
                    'households'     => $this->household($key, $before, $after),
                    'lifeEvents'     => $this->event($key, $before, $after),
                    'families'       => $this->family($key, $before, $after),
                    'occupancies'    => $this->occupancy($key, $before, $after),
                    'censusYears'    => $this->cycle($before, $after),
                    'censusLedger'   => $this->entry($after),
                };
            }
        }
        // These name rows written above.
        $this->members();
        foreach ($this->changes('lifeEvents') as [, $key, $before, $after]) {
            $this->decisions($key, $before, $after);
        }
        foreach ($this->changes('censusYears') as [, , $before, $after]) {
            $this->versions($before, $after);
        }
    }

    // ---- Merges ----------------------------------------------------------

    private function merge(stdClass $entry): void
    {
        $kept = $this->resident($entry->primary);
        $archived = $this->resident($entry->archive);
        Database::run('INSERT INTO resident_merges (archived_resident_id, kept_resident_id, reason, merged_by) VALUES (?, ?, ?, ?)',
            [$archived, $kept, self::text($entry, 'reason', 500), $this->staffId]);
        Database::run('UPDATE households SET head_resident_id = ? WHERE head_resident_id = ?', [$kept, $archived]);
        // The surviving record takes the place of the other one where it is not listed itself.
        Database::run("UPDATE household_members SET ended_on = GREATEST(CURDATE(), COALESCE(started_on, CURDATE())), end_reason = 'Merged duplicate' WHERE resident_id = ? AND ended_on IS NULL", [$archived]);
        foreach (Database::all('SELECT * FROM family_members WHERE resident_id = ? AND ended_on IS NULL', [$archived]) as $row) {
            Database::run('UPDATE family_members SET ended_on = GREATEST(CURDATE(), COALESCE(started_on, CURDATE())) WHERE family_member_id = ?', [$row['family_member_id']]);
            if (Database::one('SELECT 1 FROM family_members WHERE family_id = ? AND resident_id = ? AND ended_on IS NULL', [$row['family_id'], $kept]) === null) {
                $this->addRow('family_members', ['family_id' => $row['family_id'], 'resident_id' => $kept, 'relationship' => $row['relationship'],
                    'is_reference' => $row['is_reference'], 'is_primary' => $row['is_primary'], 'started_on' => date('Y-m-d'), 'recorded_by' => $this->staffId]);
            }
        }
    }

    // ---- Households and dwellings ------------------------------------------

    private function dwelling(string $ref, stdClass $d): void
    {
        $this->saveRow('dwellings', 'dwelling_ref', $ref, [
            'building_ref' => self::text($d, 'buildingId', 80), 'purok_code' => self::text($d, 'purok', 8), 'label' => self::text($d, 'house', 40),
            'street' => self::text($d, 'street', 120), 'unit' => self::text($d, 'unit', 40),
            'address_key' => hash('sha256', self::key($d->house ?? '') . '|' . self::key($d->street ?? '') . '|' . self::key($d->unit ?? '')),
            'construction' => self::text($d, 'construction', 60), 'construction_other' => self::text($d, 'constructionOther', 120),
            'physical_condition' => self::text($d, 'condition', 60),
        ]);
    }

    private function household(string $ref, ?stdClass $before, stdClass $h): void
    {
        $programs = array_filter(array_intersect_key(get_object_vars($h), array_flip(self::PROGRAMS)), static fn (mixed $v): bool => $v !== null && $v !== '');
        $this->saveRow('households', 'household_ref', $ref, [
            'purok_code' => self::text($h, 'purok', 8), 'label' => self::text($h, 'house', 40), 'label_key' => self::key($h->house ?? ''),
            'street' => self::text($h, 'street', 120), 'head_resident_id' => ($h->head ?? '') === '' ? null : $this->resident($h->head),
            'needs_new_head' => empty($h->headReassignmentRequired) ? 0 : 1, 'garbage' => self::text($h, 'garbage', 60), 'toilet' => self::text($h, 'toilet', 60),
            'water' => self::text($h, 'water', 60), 'drainage' => self::text($h, 'drainage', 60),
            'programs_sealed' => $programs === [] ? null : SharedState::encode($programs), 'registered_on' => self::day($h->registered ?? null),
        ]);
        foreach (array_slice($h->headHistory ?? [], count($before->headHistory ?? [])) as $change) {
            $this->addRow('household_head_changes', ['household_id' => $this->household_id($ref), 'from_resident_id' => ($change->from ?? '') === '' ? null : $this->resident($change->from),
                'to_resident_id' => $this->resident($change->to ?? ''), 'reason' => self::text($change, 'reason', 500), 'changed_on' => self::day($change->date ?? null) ?? date('Y-m-d'),
                'changed_by' => $this->staffId]);
        }
    }

    /** Membership rows, from the difference between the member lists. All ends come first: a transfer ends one row and starts another. */
    private function members(): void
    {
        $ended = $started = [];
        foreach ($this->changes('households') as [, $ref, $before, $after]) {
            [$was, $now] = [$this->canonicalAll($before->members ?? []), $this->canonicalAll($after->members)];
            foreach (array_diff($was, $now) as $resident) {
                $ended[] = [$ref, $resident];
            }
            foreach (array_diff($now, $was) as $resident) {
                $started[] = [$ref, $resident];
            }
        }
        foreach ($ended as [$ref, $resident]) {
            $note = $this->movement($resident, 'from', $ref);
            Database::run('UPDATE household_members SET ended_on = ?, end_reason = ?, ended_by_event = ? WHERE household_id = ? AND resident_id = ? AND ended_on IS NULL',
                [self::day($note->date ?? null) ?? date('Y-m-d'), self::text($note, 'reason', 500), $this->event_id($note->event ?? $this->endingEvent($resident)), $this->household_id($ref), $this->resident($resident)]);
        }
        foreach ($started as [$ref, $resident]) {
            $note = $this->movement($resident, 'to', $ref);
            $this->addRow('household_members', ['household_id' => $this->household_id($ref), 'resident_id' => $this->resident($resident),
                'relationship' => self::text(SharedState::find('records', $resident), 'relation', 40) ?? 'Not recorded', 'started_on' => self::day($note->date ?? null),
                'start_reason' => self::text($note, 'reason', 500), 'recorded_by' => $this->staffId]);
        }
        foreach ($this->changes('records') as [, $ref, $before, $after]) {
            if (($before->relation ?? '') !== ($after->relation ?? '') && self::text($after, 'relation', 40) !== null) {
                Database::run('UPDATE household_members SET relationship = ? WHERE resident_id = ? AND ended_on IS NULL', [self::text($after, 'relation', 40), $this->resident($ref)]);
            }
        }
    }

    /** The death or transfer approved in this save, if that is why the person left. */
    private function endingEvent(string $resident): string
    {
        foreach ($this->changes('lifeEvents') as [, $ref, , $event]) {
            if ($event->resident === $resident && $event->status === 'Approved' && in_array($event->type, ['Death', 'Transfer of Residency'], true)) {
                return $ref;
            }
        }
        return '';
    }

    /** What the save says about this person joining or leaving the household. */
    private function movement(string $resident, string $side, string $household): ?stdClass
    {
        foreach ($this->changes('membershipHistory') as [, , , $entry]) {
            if ($this->canonical($entry->resident ?? '') === $resident && ($entry->{$side} ?? '') === $household) {
                return $entry;
            }
        }
        return null;
    }

    private function family(string $ref, ?stdClass $before, stdClass $f): void
    {
        $this->saveRow('families', 'family_ref', $ref, ['household_id' => $this->household_id((string) $f->household), 'family_name' => self::text($f, 'name', 160)]);
        $family = (int) Database::one('SELECT family_id FROM families WHERE family_ref = ?', [$ref])['family_id'];
        $now = [];
        foreach ($f->members as $member) {
            $now[$this->resident($this->canonical($member->resident ?? ''))] = [self::text($member, 'relation', 40) ?? 'Not recorded', ($member->relation ?? '') === 'Reference person' ? 1 : 0, ($member->primary ?? false) === true ? 1 : 0];
        }
        $last = ($f->history ?? []) === [] ? null : $f->history[count($f->history) - 1];
        $event = $this->event_id($last->event ?? '');
        foreach (Database::all('SELECT * FROM family_members WHERE family_id = ? AND ended_on IS NULL', [$family]) as $row) {
            $same = $now[$row['resident_id']] ?? null;
            if ($same === [$row['relationship'], (int) $row['is_reference'], (int) $row['is_primary']]) {
                unset($now[$row['resident_id']]);
                continue;
            }
            $date = $event === null ? date('Y-m-d') : (self::day($last->superseded ?? null) ?? date('Y-m-d'));
            Database::run('UPDATE family_members SET ended_on = GREATEST(?, COALESCE(started_on, ?)), ended_by_event = ? WHERE family_member_id = ?', [$date, $date, $same === null ? $event : null, $row['family_member_id']]);
        }
        foreach ($now as $resident => [$relation, $reference, $primary]) {
            $this->addRow('family_members', ['family_id' => $family, 'resident_id' => $resident, 'relationship' => $relation, 'is_reference' => $reference,
                'is_primary' => $primary, 'started_on' => date('Y-m-d'), 'recorded_by' => $this->staffId]);
        }
    }

    private function occupancy(string $ref, ?stdClass $before, stdClass $o): void
    {
        $end = self::day($o->end ?? null);
        if ($before !== null) {
            Database::run('UPDATE occupancies SET ended_on = ?, ended_by_event = ? WHERE occupancy_ref = ?', [$end, $this->event_id($o->endedByEvent ?? ''), $ref]);
            return;
        }
        $dwelling = Database::one('SELECT dwelling_id FROM dwellings WHERE dwelling_ref = ?', [$o->dwelling ?? '']) ?? self::missing('dwelling');
        $this->addRow('occupancies', ['occupancy_ref' => $ref, 'dwelling_id' => $dwelling['dwelling_id'], 'household_id' => $this->household_id((string) ($o->household ?? '')),
            'started_on' => self::day($o->start ?? null), 'ended_on' => $end, 'tenure' => self::text($o, 'tenure', 40) ?? 'Unknown', 'tenure_other' => self::text($o, 'tenureOther', 120),
            'landlord_status' => self::text($o, 'landlordStatus', 40), 'landlord_sealed' => self::text($o, 'landlord', 4000),
            'rental_arrangement' => self::text($o, 'rentalArrangement', 40), 'rental_arrangement_other' => self::text($o, 'rentalArrangementOther', 120),
            'rental_unit' => self::text($o, 'rentalUnit', 40), 'living_arrangement' => self::text($o, 'livingArrangement', 40), 'recorded_by' => $this->staffId]);
    }

    // ---- Life events -------------------------------------------------------

    private function event(string $ref, ?stdClass $before, stdClass $e): void
    {
        $status = str_replace(' ', '_', strtolower($e->status ?? ''));
        if ($before !== null) {
            Database::run('UPDATE life_events SET status = ?, purok_at_event = COALESCE(?, purok_at_event), revision = revision + 1 WHERE event_ref = ?',
                [$status, self::text($e, 'purokAtEvent', 8), $ref]);
            return;
        }
        $this->addRow('life_events', ['event_ref' => $ref, 'resident_id' => $this->resident($e->resident ?? ''), 'event_type' => self::EVENT_TYPES[$e->type],
            'event_date' => $e->date, 'supporting_reference' => self::text($e, 'docs', 200), 'civil_status' => self::text($e, 'civil', 20), 'purok_code' => self::text($e, 'purok', 8),
            'street' => self::text($e, 'street', 120), 'remarks' => self::text($e, 'rem', 1000), 'status' => $status, 'submitted_by' => $this->staffId]);
    }

    private function decisions(string $ref, ?stdClass $before, stdClass $e): void
    {
        foreach (array_slice($e->history ?? [], count($before->history ?? [])) as $entry) {
            $event = $this->event_id($ref);
            $decision = Database::insert('INSERT INTO life_event_decisions (event_id, decision, reason, decided_by) VALUES (?, ?, ?, ?)',
                [$event, strtolower($entry->status ?? ''), self::text($entry, 'reason', 500), $this->staffId]);
            if (($entry->status ?? '') !== 'Approved') {
                continue;
            }
            $resident = $this->resident($e->resident);
            $now = SharedState::find('records', $e->resident);
            foreach (get_object_vars($e->effects->before ?? new stdClass()) as $field => $old) {
                $this->effect($decision, 'resident', $resident, (string) $field, self::scalar($old), self::scalar($now->{$field} ?? null));
            }
            foreach (['household_member' => ['household_members', 'membership_id'], 'family_member' => ['family_members', 'family_member_id'], 'occupancy' => ['occupancies', 'occupancy_id']] as $type => [$table, $id]) {
                foreach (Database::all("SELECT $id AS id, ended_on FROM $table WHERE ended_by_event = ?", [$event]) as $row) {
                    $this->effect($decision, $type, (int) $row['id'], 'ended_on', null, $row['ended_on']);
                }
            }
        }
    }

    private function effect(int $decision, string $type, int $id, string $field, ?string $old, ?string $new): void
    {
        $this->addRow('life_event_effects', ['decision_id' => $decision, 'record_type' => $type, 'record_id' => $id, 'field_name' => $field, 'old_value' => $old, 'new_value' => $new]);
    }

    // ---- Census --------------------------------------------------------------

    private function cycle(?stdClass $before, stdClass $c): void
    {
        $channel = static fn (string $name, string $side): ?string => self::day($c->channels->{$name}->{$side} ?? null);
        $this->saveRow('census_cycles', 'cycle_year', (string) $c->year, ['reference_date' => self::day($c->referenceDate ?? null), 'status' => self::CYCLE_STATUS[$c->status ?? 'Draft'] ?? 'draft',
            'public_start' => $channel('public', 'start'), 'public_end' => $channel('public', 'end'), 'internal_start' => $channel('internal', 'start'), 'internal_end' => $channel('internal', 'end')]);
        $cycle = $this->cycle_id('CYCLE-' . $c->year);
        $known = [];
        foreach ($before->periods ?? [] as $period) {
            $known[$period->id] = self::moment($period->closedAt ?? null);
        }
        foreach ($c->periods ?? [] as $period) { // closing first: public collection is open in one cycle only
            if (array_key_exists($period->id, $known) && $known[$period->id] === null && ($closed = self::moment($period->closedAt ?? null)) !== null) {
                Database::run('UPDATE census_periods SET closed_at = ?, closed_by = ? WHERE period_ref = ?', [$closed, $this->staffId, $period->id]);
            }
        }
        foreach ($c->periods ?? [] as $period) {
            if (!array_key_exists($period->id, $known)) {
                $closed = self::moment($period->closedAt ?? null);
                $this->addRow('census_periods', ['period_ref' => $period->id, 'cycle_id' => $cycle, 'channel' => $period->channel ?? null, 'starts_on' => self::day($period->start ?? null),
                    'ends_on' => self::day($period->end ?? null), 'opened_by' => $this->staffId, 'opened_at' => self::moment($period->openedAt ?? null) ?? date('Y-m-d H:i:s'),
                    'closed_by' => $closed === null ? null : $this->staffId, 'closed_at' => $closed]);
            }
        }
        foreach (array_slice($c->assignmentHistory ?? [], count($before->assignmentHistory ?? [])) as $a) {
            Database::run('UPDATE census_assignments SET ended_at = NOW() WHERE cycle_id = ? AND purok_code = ? AND ended_at IS NULL', [$cycle, $a->purok ?? '']);
            if (($a->userId ?? '') !== '') {
                $staff = preg_match('/^STAFF-(\d+)$/', $a->userId, $m) === 1 ? (int) $m[1] : null;
                $this->addRow('census_assignments', ['cycle_id' => $cycle, 'purok_code' => $a->purok ?? '', 'staff_id' => $staff, 'enumerator_name' => self::text($a, 'userName', 160) ?? '',
                    'reason' => self::text($a, 'reason', 500) ?? '', 'assigned_by' => $this->staffId]);
            }
        }
        foreach (array_slice($c->history ?? [], count($before->history ?? [])) as $step) {
            $details = array_diff_key(get_object_vars($step), array_flip(['action', 'at', 'actor', 'actorId', 'previousStatus', 'status', 'channel', 'reason']));
            $this->addRow('census_events', ['cycle_id' => $cycle, 'action' => self::text($step, 'action', 40) ?? 'step', 'from_status' => self::text($step, 'previousStatus', 20),
                'to_status' => self::text($step, 'status', 20), 'channel' => self::text($step, 'channel', 8), 'reason' => self::text($step, 'reason', 500),
                'details' => $details === [] ? null : SharedState::encode($details), 'staff_id' => $this->staffId]);
        }
    }

    private function entry(stdClass $e): void
    {
        $cycle = $this->cycle_id((string) $e->cycleId);
        $added = in_array($e->action, ['Included', 'Additional source'], true);
        $values = $e->entry ?? new stdClass();
        $dwelling = ($values->dwelling ?? '') === '' ? null : (Database::one('SELECT dwelling_id FROM dwellings WHERE dwelling_ref = ?', [$values->dwelling]) ?? self::missing('dwelling'))['dwelling_id'];
        $period = Database::one('SELECT period_id FROM census_periods WHERE period_ref = ? AND cycle_id = ?', [$e->receipt->periodId ?? '', $cycle]);
        $this->addRow('census_entries', ['cycle_id' => $cycle, 'sequence_no' => $this->entries($cycle) + 1, 'action' => str_replace(' ', '_', strtolower($e->action)),
            'resident_id' => $this->resident($e->residentId ?? ''), 'request_ref' => $added ? self::text($e, 'requestId', 80) : null, 'visit_ref' => self::text($values, 'visitId', 80),
            'period_id' => $period['period_id'] ?? null, 'enumerated_on' => self::day($e->receipt->enumeratedOn ?? null), 'received_at' => self::moment($e->receipt->receivedAt ?? null),
            'effective_on' => self::day($e->effectiveDate ?? null), 'purok_code' => self::text($values, 'purok', 8),
            'household_id' => ($values->household ?? '') === '' ? null : $this->household_id($values->household), 'dwelling_id' => $dwelling,
            'age_at_reference' => is_int($values->age ?? null) ? $values->age : null, 'reason' => self::text($e, 'reason', 500) ?? '', 'recorded_by' => $this->staffId]);
    }

    private function versions(?stdClass $before, stdClass $c): void
    {
        foreach (array_slice($c->versions ?? [], count($before->versions ?? [])) as $version) {
            $cycle = $this->cycle_id('CYCLE-' . $c->year);
            $this->addRow('census_versions', ['cycle_id' => $cycle, 'version_no' => $version->number, 'reference_date' => $version->referenceDate, 'through_sequence' => $this->entries($cycle),
                'through_merge' => (int) Database::one('SELECT COALESCE(MAX(merge_id), 0) AS n FROM resident_merges')['n'],
                'action' => ($version->action ?? '') === 'Historical correction' ? 'correction' : 'finalization', 'reason' => self::text($version, 'reason', 500) ?? '', 'created_by' => $this->staffId]);
        }
    }

    private function entries(int $cycle): int
    {
        return (int) Database::one('SELECT COALESCE(MAX(sequence_no), 0) AS n FROM census_entries WHERE cycle_id = ?', [$cycle])['n'];
    }

    // ---- Comparing both copies ----------------------------------------------

    /** @return list<string> records whose table rows do not match the shared record; empty when everything is right */
    public static function differences(): array
    {
        $self = new self(['staff_id' => 0], []);
        $wrong = [];
        $compare = static function (string $name, array $shared, array $stored) use (&$wrong): void {
            ksort($shared);
            ksort($stored);
            foreach (array_unique([...array_keys($shared), ...array_keys($stored)]) as $key) {
                if (($shared[$key] ?? null) !== ($stored[$key] ?? null)) {
                    $wrong[] = "$name $key";
                }
            }
        };
        $sorted = static function (array $list): string {
            sort($list);
            return implode(',', $list);
        };
        $shared = [];
        foreach (SharedState::items('households') as $h) {
            $shared[$h->id] = implode('|', [$h->purok, trim((string) $h->house), $self->canonical($h->head ?? ''), empty($h->headReassignmentRequired) ? 0 : 1, $sorted($self->canonicalAll($h->members))]);
        }
        $compare('household', $shared, array_column(Database::all("SELECT h.household_ref AS k, CONCAT_WS('|', h.purok_code, h.label, COALESCE(r.resident_ref, ''), h.needs_new_head,
                COALESCE((SELECT GROUP_CONCAT(mr.resident_ref ORDER BY CAST(mr.resident_ref AS BINARY)) FROM household_members m JOIN residents mr ON mr.resident_id = m.resident_id
                           WHERE m.household_id = h.household_id AND m.ended_on IS NULL), '')) AS v
              FROM households h LEFT JOIN residents r ON r.resident_id = h.head_resident_id"), 'v', 'k'));
        $shared = [];
        foreach (SharedState::items('families') as $f) {
            $shared[$f->id] = $f->household . '|' . $sorted(array_values(array_unique(array_map(static fn (stdClass $m): string => $self->canonical($m->resident) . ':' . $m->relation, $f->members))));
        }
        $compare('family', $shared, array_column(Database::all("SELECT f.family_ref AS k, CONCAT(h.household_ref, '|', COALESCE((SELECT GROUP_CONCAT(CONCAT(r.resident_ref, ':', m.relationship)
                ORDER BY CAST(CONCAT(r.resident_ref, ':', m.relationship) AS BINARY)) FROM family_members m JOIN residents r ON r.resident_id = m.resident_id WHERE m.family_id = f.family_id AND m.ended_on IS NULL), '')) AS v
              FROM families f JOIN households h ON h.household_id = f.household_id"), 'v', 'k'));
        $simple = static fn (string $collection, callable $value): array => array_column(array_map(static fn (stdClass $x): array => ['k' => (string) ($x->id ?? ''), 'v' => $value($x)], SharedState::items($collection)), 'v', 'k');
        $compare('dwelling', $simple('dwellings', static fn (stdClass $d): string => $d->purok . '|' . trim((string) $d->house)),
            array_column(Database::all("SELECT dwelling_ref AS k, CONCAT(purok_code, '|', label) AS v FROM dwellings"), 'v', 'k'));
        $compare('occupancy', $simple('occupancies', static fn (stdClass $o): string => implode('|', [$o->household, $o->dwelling, $o->start ?? '', $o->end ?? ''])),
            array_column(Database::all("SELECT o.occupancy_ref AS k, CONCAT_WS('|', h.household_ref, d.dwelling_ref, COALESCE(o.started_on, ''), COALESCE(o.ended_on, '')) AS v
                FROM occupancies o JOIN households h ON h.household_id = o.household_id JOIN dwellings d ON d.dwelling_id = o.dwelling_id"), 'v', 'k'));
        $compare('life event', $simple('lifeEvents', static fn (stdClass $e): string => $e->date . '|' . str_replace(' ', '_', strtolower($e->status)) . '|' . count($e->history ?? [])),
            array_column(Database::all("SELECT e.event_ref AS k, CONCAT(e.event_date, '|', e.status, '|', (SELECT COUNT(*) FROM life_event_decisions d WHERE d.event_id = e.event_id)) AS v FROM life_events e"), 'v', 'k'));
        $shared = $counted = [];
        foreach (SharedState::items('censusLedger') as $e) {
            $counted[$e->cycleId] = ($counted[$e->cycleId] ?? 0) + 1;
        }
        foreach (SharedState::items('censusYears') as $c) {
            $shared[$c->year] = implode('|', [self::CYCLE_STATUS[$c->status ?? 'Draft'] ?? 'draft', $c->referenceDate ?? '', count($c->versions ?? []), count($c->periods ?? []), $counted['CYCLE-' . $c->year] ?? 0]);
        }
        $compare('Census', $shared, array_column(Database::all("SELECT c.cycle_year AS k, CONCAT_WS('|', c.status, COALESCE(c.reference_date, ''), (SELECT COUNT(*) FROM census_versions v WHERE v.cycle_id = c.cycle_id),
                (SELECT COUNT(*) FROM census_periods p WHERE p.cycle_id = c.cycle_id), (SELECT COUNT(*) FROM census_entries e WHERE e.cycle_id = c.cycle_id)) AS v FROM census_cycles c"), 'v', 'k'));
        $compare('merges', ['all' => count(SharedState::items('identityMerges'))], ['all' => (int) Database::one('SELECT COUNT(*) AS n FROM resident_merges')['n']]);
        return $wrong;
    }

    // ---- Helpers ---------------------------------------------------------------

    /** The changes of one collection; earlier items first, so a home is left before another is entered. */
    private function changes(string $collection): array
    {
        $found = array_filter($this->log, static fn (array $c): bool => $c[0] === $collection);
        return [...array_filter($found, static fn (array $c): bool => $c[2] !== null), ...array_filter($found, static fn (array $c): bool => $c[2] === null)];
    }

    /** Add the row, or change it and raise its revision. */
    private function saveRow(string $table, string $keyColumn, string $key, array $row): void
    {
        if (Database::one("SELECT 1 FROM $table WHERE $keyColumn = ?", [$key]) === null) {
            $this->addRow($table, [$keyColumn => $key] + $row);
            return;
        }
        Database::run("UPDATE $table SET " . implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($row))) . ", revision = revision + 1 WHERE $keyColumn = ?", [...array_values($row), $key]);
    }

    /** Table and column names are fixed in this file; only values come from the save. */
    private function addRow(string $table, array $row): void
    {
        Database::run("INSERT INTO $table (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    }

    private function resident(mixed $ref): int
    {
        return (int) (Database::one('SELECT resident_id FROM residents WHERE resident_ref = ?', [is_string($ref) ? $ref : '']) ?? self::missing('resident'))['resident_id'];
    }

    private function household_id(string $ref): int
    {
        return (int) (Database::one('SELECT household_id FROM households WHERE household_ref = ?', [$ref]) ?? self::missing('household'))['household_id'];
    }

    private function cycle_id(string $ref): int
    {
        return (int) (Database::one('SELECT cycle_id FROM census_cycles WHERE cycle_year = ?', [(int) str_replace('CYCLE-', '', $ref)]) ?? self::missing('Census cycle'))['cycle_id'];
    }

    private function event_id(mixed $ref): ?int
    {
        $row = is_string($ref) && $ref !== '' ? Database::one('SELECT event_id FROM life_events WHERE event_ref = ?', [$ref]) : null;
        return $row === null ? null : (int) $row['event_id'];
    }

    private function canonical(mixed $ref): string
    {
        $ref = is_string($ref) ? $ref : '';
        for ($i = 0; $i < 30 && is_string($next = SharedState::find('aliases', $ref)); $i++) {
            $ref = $next;
        }
        return $ref;
    }

    /** @return list<string> */
    private function canonicalAll(array $refs): array
    {
        return array_values(array_unique(array_map([$this, 'canonical'], $refs)));
    }

    private static function missing(string $what): never
    {
        throw new RuntimeException("VALIDATION: This change names a $what that does not exist.");
    }

    private static function text(?stdClass $from, string $field, int $max): ?string
    {
        $value = self::scalar($from->{$field} ?? null);
        if ($value !== null && mb_strlen($value) > $max) {
            throw new RuntimeException("VALIDATION: An answer is too long ($field, at most $max characters).");
        }
        return $value;
    }

    private static function scalar(mixed $value): ?string
    {
        $value = is_bool($value) ? ($value ? '1' : '') : (is_scalar($value) ? trim((string) $value) : '');
        return $value === '' ? null : $value;
    }

    private static function day(mixed $value): ?string
    {
        return RecordRules::date($value) ? $value : null;
    }

    /** An exact time such as 2026-12-24T01:00:00.000Z, on the database clock. */
    private static function moment(mixed $value): ?string
    {
        $time = is_string($value) && $value !== '' ? strtotime($value) : false;
        return $time === false ? null : date('Y-m-d H:i:s', $time);
    }

    /** Labels that differ only in case, spaces or signs count as the same. */
    private static function key(mixed $value): string
    {
        $text = mb_strtolower(is_scalar($value) ? trim((string) $value) : '');
        $plain = (string) preg_replace('/[^\p{L}\p{N}]/u', '', $text);
        return $plain === '' ? $text : $plain;
    }
}
