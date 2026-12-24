<?php
declare(strict_types=1);
/**
 * RecordRules — rules between the records of one save (Bims\Models).
 *
 * SharedState has checked the permissions and written the changes. This runs
 * before the commit and looks at the result, so a broken rule cancels the whole
 * save. The rules mirror resident-workflow.js, where the pages check them first;
 * change both together.
 *
 * Who did something is compared with the signed-in account, never with a name
 * sent by the page.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\FieldVault;
use Bims\Security\MinorGuard;
use Bims\Security\RBAC;
use RuntimeException;
use stdClass;

final class RecordRules
{
    private const IDENTITY = ['first', 'middle', 'last', 'suffix', 'dob', 'sex', 'pob'];
    private const LIFE_FIELDS = ['deathDate', 'residencyEndedOn', 'lifeStatusEvent', 'temporaryAbsence'];
    private const ENDED = ['Deceased', 'Transferred'];
    /** What was received; corrections are added as revisions. */
    private const RECEIVED = ['type', 'values', 'source', 'group', 'submitted', 'draftMemberId', 'requestedChange'];
    /** Proposed changes only the Secretary may decide: secretaryFields in resident-workflow.js. */
    private const SECRETARY_FIELDS = ['first', 'middle', 'last', 'suffix', 'dob', 'pob', 'sex', 'civil', 'citizenship', 'nationalIdAvailability', 'identityMethod',
        'identityException', 'hhRole', 'hhHead', 'relation', 'proposedFamily', 'proposedRental', 'proposedResidency'];
    private const PENDING_EVENT = ['Submitted', 'Under Review'];
    private const CIVIL_EVENTS = ['Marriage', 'Change of Civil Status', 'Separation'];
    private const ADDRESS_EVENTS = ['Change of Address', 'Address Correction', 'Return after Permanent Departure'];
    private const RESIDENCY_EVENTS = ['Transfer of Residency', 'Temporary Absence', 'Return from Temporary Absence'];
    private const EVENTS = ['Birth', 'Death', 'Other', ...self::CIVIL_EVENTS, ...self::ADDRESS_EVENTS, ...self::RESIDENCY_EVENTS];
    private const CENSUS_STATUS = ['Planning' => 'Draft', 'Ongoing' => 'Open', 'Completed' => 'Closed / Finalized'];
    /** Census status => [next status => permission]. */
    private const CENSUS_STEPS = [
        'Draft'              => ['Open' => 'census.manage'],
        'Open'               => ['Under Review' => 'census.manage'],
        'Under Review'       => ['Closed / Finalized' => 'census.finalize'],
        'Closed / Finalized' => ['Archived' => 'census.finalize', 'Open' => 'census.finalize'],
    ];

    private string $me;
    /** Imported source rows by reference and record. @var array<string,list<int>>|null */
    private ?array $imported = null;

    /** @param list<array{0:string,1:string,2:mixed,3:mixed}> $log collection, key, before, after */
    private function __construct(private array $staff, private array $log)
    {
        $this->me = 'STAFF-' . $staff['staff_id'];
    }

    /** @param list<array{0:string,1:string,2:mixed,3:mixed}> $log */
    public static function check(array $staff, array $log): void
    {
        $rules = new self($staff, $log);
        foreach ($log as [$collection, $key, $before, $after]) {
            match ($collection) {
                'requests'          => $rules->request($before, $after),
                'visits'            => $rules->visit($before, $after),
                'records'           => $rules->record($key, $before, $after),
                'aliases'           => $rules->alias($key, $after),
                'identityMerges'    => $rules->merge($after),
                'households'        => $rules->household($key, $before, $after),
                'membershipHistory' => $rules->membership($after),
                'families'          => $rules->family($key, $before, $after),
                'dwellings'         => $rules->dwelling($key, $before, $after),
                'occupancies'       => $rules->occupancy($key, $before, $after),
                'lifeEvents'        => $rules->lifeEvent($key, $before, $after),
                'censusYears'       => $rules->censusCycle($before, $after),
                'censusLedger'      => $rules->censusEntry($after),
                default             => null,
            };
        }
    }

    // ---- Submissions ----------------------------------------------------

    private function request(?stdClass $before, stdClass $after): void
    {
        self::need(!isset($before->importUndone) && !isset($after->importUndone), 'This import was undone. Import the file again to use this row.');
        if ($before === null) {
            if (($after->source->operatorId ?? null) !== $this->me) {
                self::invalid('A new entry must carry your own account. Reload the page and try again.');
            }
            if (($after->source->collection ?? '') === 'Public registration' || !empty($after->history)) {
                self::invalid('This entry cannot be added here.');
            }
            self::need(($after->status ?? '') === 'Pending Review', 'A new entry starts as Pending Review.');
            if (($after->source->channel ?? '') === 'Migration') {
                $this->imported($after->source);
            }
            return;
        }
        foreach (self::RECEIVED as $field) {
            self::need(self::same($before->{$field} ?? null, $after->{$field} ?? null),
                'The original submission cannot be changed. Record a correction instead.');
        }
        foreach (['revisions', 'correctionRequests', 'rejections'] as $list) {
            $this->own(self::added($before, $after, $list), 'reviewAccountId');
        }
        $this->own(self::added($before, $after, 'history'), 'reviewAccountId');
        if (($after->reviewAccountId ?? '') !== ($before->reviewAccountId ?? '') && ($after->reviewAccountId ?? '') !== $this->me) {
            self::invalid('A decision must carry your own account.');
        }
        $this->fieldDecisions($before, $after);
        if (in_array($after->status ?? '', ['Approved', 'Partially Approved'], true)
            && (($before->status ?? '') !== $after->status || ($before->residentId ?? '') !== ($after->residentId ?? ''))) {
            self::need($this->resident($after->residentId ?? '') !== null, 'Link the approved submission to an existing resident.');
            if (($before->status ?? '') !== $after->status) {
                $this->checked($after);
            }
        }
    }

    /** Recorded checks an approval needs: requireApprovalChecks() in resident-workflow.js. */
    private function checked(stdClass $item): void
    {
        $needed = ['identity' => 'Identity', 'residency' => 'Residency'];
        if ($this->changed('records', fn (?stdClass $was, stdClass $now): bool => $was === null && ($now->id ?? '') === $item->residentId) === null) {
            $needed['duplicates'] = 'Duplicate review';
        }
        if (in_array($item->type ?? '', ['Household registration', 'Census record'], true)) {
            $needed['household'] = 'Household information';
        }
        foreach ([$item->supportingDocument ?? null, ...(array) ($item->additionalSupportingDocuments ?? [])] as $document) {
            if (isset($document->file)) {
                $needed['evidence'] = 'Supporting evidence';
            }
        }
        foreach ($needed as $name => $label) {
            $check = $item->reviewChecks->{$name} ?? null;
            self::need(($check->status ?? '') === 'Verified' && self::text($check, 'method') !== '' && mb_strlen(self::text($check, 'findings')) >= 8,
                $label . ' must be verified, with method and findings, before approval.');
        }
    }

    private function fieldDecisions(stdClass $before, stdClass $after): void
    {
        foreach (get_object_vars($after->fieldDecisions ?? new stdClass()) as $field => $decision) {
            if (self::same($before->fieldDecisions->{$field} ?? null, $decision)) {
                continue;
            }
            $this->own([$decision], 'reviewAccountId');
            if (in_array($decision->outcome ?? '', ['Applied', 'Verified separately', 'Rejected'], true) && (in_array($field, self::SECRETARY_FIELDS, true)
                || ($field === 'housing' && ($after->source->updateProposal->route ?? '') === 'Secretary'))) {
                $this->secretary();
            }
        }
    }

    private function secretary(): void
    {
        if (!in_array('secretary', RBAC::rolesForStaff((int) $this->staff['staff_id']), true)) {
            self::denied('Sensitive update fields require Secretary approval.');
        }
    }

    /** One row of an imported source: needs the import permission, and is staged only once per year. */
    private function imported(stdClass $source): void
    {
        $this->permission('migration.stage');
        $key = static fn (stdClass $s): string => mb_strtolower(self::text($s, 'reference') . "\n" . self::text($s, 'sourceRecord'));
        self::need(self::text($source, 'reference') !== '' && self::text($source, 'sourceRecord') !== '', 'Enter the source reference and record ID.');
        if ($this->imported === null) {
            $this->imported = [];
            foreach (SharedState::items('requests') as $item) {
                if (($item->source->channel ?? '') === 'Migration' && !isset($item->importUndone)) {
                    $this->imported[$key($item->source)][] = (int) ($item->source->year ?? 0);
                }
            }
        }
        $year = (int) ($source->year ?? 0);
        $same = array_filter($this->imported[$key($source)] ?? [], static fn (int $y): bool => $y === 0 || $year === 0 || $y === $year);
        self::need(count($same) <= 1, 'This source record was already imported.');
    }

    private function visit(?stdClass $before, stdClass $after): void
    {
        self::need(($before->collection ?? 'Staff census') === ($after->collection ?? null), 'This visit cannot be added or changed here.');
        $submitted = ($after->status ?? '') !== 'Draft';
        if (($after->collection ?? '') !== 'Staff census' || ($before !== null && ($before->status ?? '') !== 'Draft')) {
            return;
        }
        // saveVisit() in resident-workflow.js: collection must be open to start or to submit a visit.
        $cycle = SharedState::find('censusYears', (string) ($after->year ?? ''));
        $channel = $cycle->channels->internal ?? null;
        $today = date('Y-m-d');
        self::need(self::censusStatus($cycle) === 'Open' && (($before !== null && !$submitted) || (!empty($channel->open)
            && ($channel->start ?? '') <= $today && $today <= ($channel->end ?? ''))), 'Internal Census collection is closed for this cycle.');
        if ($submitted) {
            $receipt = $after->censusReceipt ?? new stdClass();
            self::need(($receipt->cycleId ?? '') === 'CYCLE-' . $after->year && ($receipt->periodId ?? '') === ($channel->periodId ?? null) && ($receipt->receivedOn ?? '') === $today
                && self::past($receipt->enumeratedOn ?? null) && $receipt->enumeratedOn >= $channel->start, 'Enter a visit date within the open collection period.');
        }
    }

    // ---- Residents ------------------------------------------------------

    private function record(string $ref, ?stdClass $before, stdClass $after): void
    {
        $status = $after->status ?? '';
        $created = $before === null;
        if ($before === null) {
            self::need($this->changed('requests', fn (?stdClass $was, stdClass $now): bool => $was !== null
                && ($now->residentId ?? '') === $ref && ($now->status ?? '') === 'Approved') !== null,
                'A resident record is created by approving a submission.');
            $this->distinct($ref, $after);
            $before = (object) ['status' => $status, 'household' => ''];
        } elseif (($before->status ?? '') === 'Verified') {
            foreach (self::IDENTITY as $field) {
                if (self::text($before, $field) !== self::text($after, $field)) {
                    self::need($this->changed('requests', fn (?stdClass $was, stdClass $now): bool => $was !== null
                        && ($now->residentId ?? '') === $ref && ($now->source->operatorId ?? '') !== $this->me
                        && count($now->history ?? []) > count($was->history ?? [])) !== null,
                        'Submit a reviewed update to change verified identity information.');
                    if ($this->changed('requests', static fn (?stdClass $was, stdClass $now): bool => ($now->residentId ?? '') === $ref && ($now->type ?? '') === 'Update request') !== null) {
                        $this->secretary();
                    }
                    $this->distinct($ref, $after);
                    break;
                }
            }
        }
        $this->newerSource($ref, $created ? null : $before, $after);
        $was = $before->status ?? '';
        if ($was !== $status && $status === 'Archived') {
            self::need($this->changed('identityMerges', fn (mixed $x, stdClass $now): bool => ($now->archive ?? '') === $ref) !== null,
                'A record is archived only by merging duplicates.');
        }
        self::need($was !== 'Archived' || $status === 'Archived', 'A merged record stays archived.');
        $life = $was !== $status && array_intersect([$was, $status], self::ENDED) !== [];
        foreach (self::LIFE_FIELDS as $field) {
            $life = $life || self::text($before, $field) !== self::text($after, $field);
        }
        if ($life) {
            self::need($this->changed('lifeEvents', fn (?stdClass $x, stdClass $now): bool => $x !== null && $this->canonical($now->resident ?? '') === $ref
                && in_array($now->status ?? '', ['Approved', 'Corrected'], true)) !== null,
                'Use the Life Events page to change this status.');
        }
        $old = self::text($before, 'household');
        $new = self::text($after, 'household');
        if ($old !== $new) {
            self::need($old === '' || !in_array($ref, $this->members(SharedState::find('households', $old)), true),
                'Remove the resident from the previous household first.');
            self::need($new === '' || in_array($ref, $this->members(SharedState::find('households', $new)), true),
                'Add the resident to the household as well.');
        }
    }

    /** One person has one record: verifiedIdentityMatch() in resident-workflow.js. */
    private function distinct(string $ref, stdClass $record): void
    {
        foreach (Database::all('SELECT resident_ref, first_name, middle_name, last_name, name_suffix FROM residents WHERE birth_date = ? AND is_deleted = 0 AND resident_ref <> ?',
            [self::text($record, 'dob') ?: null, $ref]) as $row) {
            self::need(!self::sameName($record, (object) ['first' => $row['first_name'], 'middle' => $row['middle_name'], 'last' => $row['last_name'], 'suffix' => $row['name_suffix']]),
                'A resident with this name and birth date already exists. Link the submission to that record.');
        }
    }

    /** Names that can belong to one person: a missing middle name, or only its initial, is no difference. */
    private static function sameName(stdClass $a, stdClass $b): bool
    {
        $part = static fn (stdClass $p, string $field): string => self::plain($p->{$field} ?? '');
        [$m, $n] = [$part($a, 'middle'), $part($b, 'middle')];
        $initial = min(mb_strlen($m), mb_strlen($n)) === 1 && mb_substr($m, 0, 1) === mb_substr($n, 0, 1);
        [$s, $t] = [$part($a, 'suffix'), $part($b, 'suffix')];
        return $part($a, 'first') === $part($b, 'first') && $part($a, 'last') === $part($b, 'last')
            && ($m === '' || $n === '' || $m === $n || $initial) && ($s === '' || $t === '' || $s === $t);
    }

    /** An imported source may change a record only when it is clearly newer: migrationLinkOnly() in resident-workflow.js. */
    private function newerSource(string $ref, ?stdClass $before, stdClass $after): void
    {
        $import = $this->changed('requests', static fn (?stdClass $was, stdClass $now): bool => $was !== null && ($now->residentId ?? '') === $ref
            && ($was->status ?? '') !== ($now->status ?? '') && ($now->source->channel ?? '') === 'Migration');
        if ($import === null || ($before !== null && self::same($before, $after))) {
            return;
        }
        $source = $import[3]->source;
        $historical = (self::text($source, 'kind') ?: 'Current resident') !== 'Current resident' || ((int) ($source->year ?? 0) !== 0 && (int) $source->year < (int) date('Y'));
        self::need(!$historical, 'Historical sources only link to an existing resident. They never create or change one.');
        if ($before === null) {
            return;
        }
        $date = self::text($source, 'date');
        $exact = preg_match('/^\d{4}-\d{2}-\d{2}T[\d:.]+(Z|[+-]\d{2}:\d{2})$/', $date) === 1 ? strtotime($date) : false;
        $updated = strtotime(self::text($before, 'updatedAt') ?: self::text($before, 'updated'));
        $day = $exact === false ? $date : date('Y-m-d', $exact);
        self::need(self::past($day) && $updated !== false && ($exact === false ? $day > date('Y-m-d', $updated) : $exact > $updated && $exact <= time()),
            'Link this source without changing the resident. It is not clearly newer than the record.');
    }

    private function alias(string $ref, mixed $target): void
    {
        $merged = is_string($target) && $target !== $ref && $this->changed('identityMerges') !== null;
        self::need($merged && (SharedState::find('records', $ref)->status ?? '') === 'Archived'
            && ($this->residentRow($target)->status ?? 'Archived') !== 'Archived', 'Identities are linked only by merging duplicates.');
    }

    private function merge(stdClass $entry): void
    {
        $keep = $this->residentRow($entry->primary ?? '');
        $other = $this->before('records', (string) ($entry->archive ?? ''));
        self::need($keep !== null && $other !== null && $entry->primary !== $entry->archive, 'Select two existing residents to merge.');
        $this->own([$entry], 'reviewAccountId', true);
        self::need(SharedState::find('aliases', $entry->archive) === $entry->primary
            && (SharedState::find('records', $entry->archive)->status ?? '') === 'Archived', 'The merge is incomplete.');
        self::need(($keep->status ?? '') === ($other->status ?? '') && self::text($keep, 'dob') === self::text($other, 'dob')
            && self::text($keep, 'household') === self::text($other, 'household') && self::sameName($keep, $other), 'Resolve different names, birth dates, households or status before merging.');
        self::need(self::text($entry, 'reason') !== '', 'Record a reason for the merge.');
    }

    // ---- Households, families, dwellings ---------------------------------

    private function household(string $id, ?stdClass $before, stdClass $after): void
    {
        self::need(($after->id ?? '') === $id && is_array($after->members ?? null), 'The household is incomplete.');
        $now = $this->members($after);
        self::need(count(array_unique($after->members)) === count($after->members), 'A resident is listed twice in this household.');
        $earlier = $this->members($before);
        foreach (array_diff($now, $earlier) as $ref) {
            $resident = $this->residentRow($ref);
            self::need(($resident->status ?? '') === 'Verified' && self::text($resident, 'household') === $id,
                'Household members must be verified residents who belong to this household only.');
        }
        foreach (array_diff($earlier, $now) as $ref) {
            self::need(self::text($this->residentRow($ref), 'household') !== $id, 'The removed member is still linked to this household.');
        }
        $head = $this->canonical($after->head ?? '');
        self::need(in_array($head, $now, true) || ($after->headReassignmentRequired ?? false) === true, 'The household head must be a member.');
        if ($before === null || $head !== $this->canonical($before->head ?? '')) {
            self::need(count($after->headHistory ?? []) > count($before->headHistory ?? []), 'Record the change of household head.');
            if (MinorGuard::isProtected($this->residentRow($head)->dob ?? null) && !in_array('submission.decide', $this->staff['permissions'], true)) {
                self::denied('An authorized reviewer must approve a household head who is a minor.');
            }
        }
        self::added($before, $after, 'headHistory');
        $this->place($after);
        if ($before === null || $this->address($before) !== $this->address($after)) {
            foreach (SharedState::items('households') as $other) {
                self::need(($other->id ?? '') === $id || $this->label($other) !== $this->label($after), 'This household label is already used in the selected purok.');
            }
            self::need($before === null || $this->current('household', $id) === [] || $this->changed('occupancies') !== null,
                'Use Dwellings & Occupancy to move a linked household.');
        }
    }

    private function membership(stdClass $entry): void
    {
        self::need($this->resident($entry->resident ?? '') !== null && self::past($entry->date ?? null), 'The membership entry needs a resident and a valid date.');
        foreach (['from', 'to'] as $side) {
            self::need(($entry->{$side} ?? '') === '' || SharedState::find('households', (string) $entry->{$side}) !== null, 'The membership entry names an unknown household.');
        }
    }

    private function family(string $id, ?stdClass $before, stdClass $after): void
    {
        self::need(($after->id ?? '') === $id && is_array($after->members ?? null) && self::text($after, 'name') !== '', 'Enter a family label and its members.');
        self::added($before, $after, 'history');
        $now = $this->people($after);
        self::need(count(array_unique(array_column($after->members, 'resident'))) === count($after->members), 'A resident is listed twice in this family.');
        $moved = ($before->household ?? null) !== ($after->household ?? '');
        $new = $moved ? $now : array_diff($now, $this->people($before));
        if ($new === [] && $before !== null) { // only removals, by a life event or a merge
            return;
        }
        $household = SharedState::find('households', (string) ($after->household ?? ''));
        self::need($household !== null, 'Select the household of this family.');
        self::need(count(array_filter($after->members, static fn (stdClass $m): bool => ($m->relation ?? '') === 'Reference person')) === 1,
            'Choose exactly one reference person.');
        foreach ($new as $ref) {
            $resident = $this->residentRow($ref);
            self::need(($resident->status ?? '') === 'Verified' && self::text($resident, 'household') === $household->id
                && in_array($ref, $this->members($household), true), 'Select verified members of the household.');
        }
        $primary = $this->people($after, true);
        foreach (SharedState::items('families') as $other) {
            self::need(($other->id ?? '') === $id || array_intersect($primary, $this->people($other, true)) === [],
                'A resident already has another primary family.');
        }
    }

    private function dwelling(string $id, ?stdClass $before, stdClass $after): void
    {
        self::need(($after->id ?? '') === $id, 'The dwelling is incomplete.');
        $this->place($after);
        $address = fn (stdClass $d): array => [...$this->address($d), self::norm($d->unit ?? '')];
        if ($before !== null && $address($before) === $address($after)) {
            return;
        }
        foreach (SharedState::items('dwellings') as $other) {
            self::need(($other->id ?? '') === $id || $address($other) !== $address($after), 'A dwelling already has this label and address.');
        }
        self::need($before === null || $this->address($before) === $this->address($after) || $this->current('dwelling', $id) === [],
            'Do not change an occupied dwelling address. Record a new dwelling and move the household.');
    }

    private function occupancy(string $id, ?stdClass $before, stdClass $after): void
    {
        $household = (string) ($after->household ?? '');
        $end = self::text($after, 'end');
        if ($before === null) {
            self::need(SharedState::find('households', $household) !== null && SharedState::find('dwellings', (string) ($after->dwelling ?? '')) !== null,
                'Select an existing household and dwelling.');
            self::need(self::past($after->start ?? null), 'Enter a valid move-in date.');
            foreach (SharedState::items('occupancies') as $row) {
                if (($row->household ?? '') === $household && ($row->id ?? '') !== $id) {
                    $last = self::text($row, 'end') !== '' ? self::text($row, 'end') : self::text($row, 'start');
                    self::need($last <= $after->start, 'Move-in date overlaps earlier occupancy history.');
                }
            }
        } else {
            $fixed = static function (stdClass $row): stdClass {
                $row = clone $row;
                unset($row->end, $row->endedByEvent);
                return $row;
            };
            self::need(self::same($fixed($before), $fixed($after)), 'Recorded occupancy cannot be changed. End it and add a new one.');
            if (self::text($before, 'end') !== $end && $end === '') {
                self::need($this->changed('lifeEvents', static fn (?stdClass $x, stdClass $now): bool => ($now->status ?? '') === 'Corrected') !== null,
                    'An ended occupancy cannot be reopened.');
            }
        }
        self::need($end === '' || (self::past($end) && $end >= self::text($after, 'start')), 'Enter a valid move-out date.');
        self::need(count($this->current('household', $household)) <= 1, 'This household already has a current dwelling.');
    }

    // ---- Life events -----------------------------------------------------

    private function lifeEvent(string $id, ?stdClass $before, stdClass $after): void
    {
        self::need(($after->id ?? '') === $id, 'The life event is incomplete.');
        $status = $after->status ?? '';
        $resident = $this->before('records', $this->canonical($after->resident ?? ''));
        if ($before === null) {
            self::need($status === 'Submitted' && empty($after->history), 'A new life event starts as Submitted.');
            $this->own([$after], 'submittedById', true);
            $this->evidence($id, $after, $resident);
            return;
        }
        if (self::same($before, $after)) {
            return;
        }
        $was = $before->status ?? '';
        $decided = in_array($was, self::PENDING_EVENT, true) && in_array($status, ['Approved', 'Rejected'], true);
        $corrected = $was === 'Approved' && $status === 'Corrected' && ($before->type ?? '') === 'Death' && isset($before->effects);
        self::need($decided || $corrected, 'This life event is already decided and cannot be changed.');
        if (!in_array('submission.decide', $this->staff['permissions'], true)) {
            self::denied('Your account cannot decide life events.');
        }
        if ($decided && ($before->submittedById ?? $this->me) === $this->me) {
            self::denied('A different authorized account must review this event.');
        }
        foreach (['type', 'date', 'docs', 'civil', 'purok', 'street', 'rem', 'submittedBy', 'submittedById', 'submittedAt'] as $field) {
            self::need(self::same($before->{$field} ?? null, $after->{$field} ?? null), 'The reported event cannot be changed.');
        }
        self::need($this->canonical($before->resident ?? '') === $after->resident, 'The reported event cannot be changed.');
        $entries = self::added($before, $after, 'history');
        self::need(count($entries) === 1 && self::text($entries[0], 'reason') !== '', 'Record the decision and its reason.');
        $this->own([$after, $entries[0]], 'reviewerId', true);
        if ($status === 'Rejected') {
            return;
        }
        self::need($resident !== null, 'Select an existing resident.');
        $now = $this->residentRow($after->resident);
        if ($corrected) {
            self::need(self::same($before->effects, $after->effects ?? null) && ($resident->status ?? '') === 'Deceased'
                && ($resident->lifeStatusEvent ?? '') === $id && ($now->status ?? '') === ($before->effects->before->status ?? 'Verified'),
                'Reconcile later resident changes before correction.');
            return;
        }
        $this->evidence($id, $after, $resident);
        $expected = ['Death' => 'Deceased', 'Transfer of Residency' => 'Transferred'][$after->type] ?? null;
        if ($expected !== null) {
            $field = $after->type === 'Death' ? 'deathDate' : 'residencyEndedOn';
            self::need(($now->status ?? '') === $expected && ($now->lifeStatusEvent ?? '') === $id && self::text($now, $field) === $after->date
                && self::text($now, 'household') === '', 'The approval must update the resident and the household together.');
        }
    }

    /** checkLifeEvidence() in resident-workflow.js. */
    private function evidence(string $id, stdClass $event, ?stdClass $resident): void
    {
        $type = $event->type ?? '';
        $date = $event->date ?? null;
        self::need(in_array($type, self::EVENTS, true), 'Select the event type.');
        self::need(self::text($event, 'docs') !== '', 'Enter a supporting record reference.');
        $status = $resident->status ?? '';
        self::need($resident !== null && ($status === 'Verified' || in_array($status, self::ENDED, true)), 'Select an existing verified resident.');
        $born = self::text($resident, 'dob');
        self::need(self::past($date) && ($born === '' || $date >= $born), 'Enter the actual event date on or before today and on or after the birth date.');
        self::need($type !== 'Birth' || $born === $date, 'A birth event must match the verified birth date.');
        self::need($type !== 'Death' || ($status !== 'Deceased' && $date >= self::text($resident, 'residencyEndedOn')), 'This resident is already deceased, or left after this date.');
        if ($type === 'Return after Permanent Departure') {
            self::need($status === 'Transferred' && self::text($resident, 'household') === '', 'Confirm permanent departure first.');
        } elseif (in_array($type, [...self::ADDRESS_EVENTS, ...self::RESIDENCY_EVENTS], true)) {
            self::need($status === 'Verified', 'Select a current verified resident for this event.');
        }
        self::need($type !== 'Temporary Absence' || empty($resident->temporaryAbsence), 'This resident already has a verified temporary absence.');
        self::need($type !== 'Return from Temporary Absence' || !empty($resident->temporaryAbsence), 'Select a resident with a verified temporary absence.');
        self::need(!in_array($type, self::CIVIL_EVENTS, true) || in_array($event->civil ?? '', ['Single', 'Married', 'Widowed', 'Separated', 'Annulled'], true), 'Select the verified civil status.');
        self::need(!in_array($type, self::ADDRESS_EVENTS, true) || self::purok($event->purok ?? ''), 'Select the verified address purok.');
        if (in_array($type, ['Death', ...self::ADDRESS_EVENTS, ...self::RESIDENCY_EVENTS], true)) {
            $last = SharedState::find('lifeEvents', self::text($resident, 'lifeStatusEvent'));
            self::need($last === null || $date >= ($last->date ?? ''), 'The event date precedes the most recent verified residency change.');
        }
        if (in_array($type, ['Birth', 'Death', 'Transfer of Residency'], true)) {
            foreach (SharedState::items('lifeEvents') as $row) {
                if (($row->id ?? '') === $id || ($row->type ?? '') !== $type || $this->canonical($row->resident ?? '') !== $this->canonical($event->resident)) {
                    continue;
                }
                self::need(!in_array($row->status ?? '', self::PENDING_EVENT, true) && (($row->status ?? '') !== 'Approved'
                    || ($type === 'Transfer of Residency' && $row->id !== self::text($resident, 'lifeStatusEvent'))), 'This resident already has an active report of this event.');
            }
        }
    }

    // ---- Census ----------------------------------------------------------

    private function censusCycle(?stdClass $before, stdClass $after): void
    {
        $year = $after->year ?? null;
        $id = 'CYCLE-' . (is_int($year) ? $year : '');
        self::need(is_int($year) && $year >= 2000 && $year <= 2100 && ($after->id ?? $id) === $id, 'Enter a valid Census year.');
        $was = self::censusStatus($before);
        $now = self::censusStatus($after);
        $this->own(self::added($before, $after, 'history'), 'actorId');
        $this->own(self::added($before, $after, 'assignmentHistory'), 'actorId');
        $versions = self::added($before, $after, 'versions');
        $reference = self::text($after, 'referenceDate');
        if ($before === null) {
            self::need($now === 'Draft' && $versions === [], 'A new Census cycle starts as a draft.');
            return;
        }
        if ($was !== $now) {
            $permission = self::CENSUS_STEPS[$was][$now] ?? null;
            self::need($permission !== null, 'This Census lifecycle transition is not allowed.');
            $this->permission($permission);
            self::need(self::date($reference), 'Configure the Census reference date first.');
            self::need(count($after->history ?? []) > count($before->history ?? []), 'Record the Census step.');
        } elseif ($was === 'Archived') {
            self::need(self::same($before, $after), 'An archived Census cycle cannot be changed.');
        }
        self::need($was === 'Draft' || $reference === self::text($before, 'referenceDate'), 'The reference date is fixed once the Census opens.');
        self::need(self::same($before->assignments ?? new stdClass(), $after->assignments ?? new stdClass()) || in_array($was, ['Draft', 'Open', 'Under Review'], true),
            'Assignments for finalized and archived cycles are retained.');

        $finalized = $was === 'Under Review' && $now === 'Closed / Finalized';
        $correction = $was === $now && $was === 'Closed / Finalized' && $this->changed('censusLedger', static fn (mixed $x, stdClass $e): bool =>
            ($e->cycleId ?? '') === $id && in_array($e->action ?? '', ['Corrected', 'Excluded'], true)) !== null;
        self::need(count($versions) === ($finalized || $correction ? 1 : 0), 'A finalized Census result cannot be changed.');
        if ($versions !== []) {
            $this->permission('census.finalize');
            self::need($reference <= date('Y-m-d'), 'A Census cycle cannot be finalized before its reference date.');
            $entries = (int) Database::one("SELECT COUNT(*) AS n FROM shared_records WHERE collection = 'censusLedger'")['n'];
            self::need(($versions[0]->number ?? null) === count($after->versions) && ($versions[0]->through ?? null) === $entries
                && ($versions[0]->referenceDate ?? null) === $reference, 'The finalized Census result is incomplete.');
        }
        $this->collection($id, $before, $after, $now);
    }

    /** Collection windows: earlier periods stay, and the public one is open in one cycle only. */
    private function collection(string $id, stdClass $before, stdClass $after, string $status): void
    {
        $periods = [];
        foreach ($after->periods ?? [] as $period) {
            $periods[$period->id ?? ''] = $period;
        }
        foreach ($before->periods ?? [] as $old) {
            $new = isset($periods[$old->id ?? '']) ? clone $periods[$old->id ?? ''] : null;
            if ($new !== null && self::text($old, 'closedAt') === '') {
                $new->closedAt = $old->closedAt ?? '';
            }
            self::need($new !== null && self::same($old, $new), 'Earlier collection periods cannot be changed.');
        }
        foreach (['public', 'internal'] as $name) {
            $channel = $after->channels->{$name} ?? null;
            if (empty($channel->open)) {
                continue;
            }
            self::need($status === 'Open', 'Only an open Census cycle can collect answers.');
            self::need(self::date($channel->start ?? null) && self::date($channel->end ?? null) && $channel->start <= $channel->end
                && $channel->end >= self::text($after, 'referenceDate'), 'Enter a valid collection period.');
            foreach ($name === 'public' ? SharedState::items('censusYears') : [] as $other) {
                self::need('CYCLE-' . $other->year === $id || self::censusStatus($other) !== 'Open' || empty($other->channels->public->open),
                    'Close public collection in the other cycle before opening this one.');
            }
        }
    }

    private function censusEntry(stdClass $event): void
    {
        $id = (string) ($event->cycleId ?? '');
        $cycle = SharedState::find('censusYears', str_replace('CYCLE-', '', $id));
        self::need($cycle !== null, 'Select a configured Census cycle.');
        $resident = $this->canonical($event->residentId ?? '');
        self::need($this->resident($resident) !== null, 'The Census entry needs an existing resident.');
        $action = $event->action ?? '';
        $earlier = array_filter(SharedState::items('censusLedger'), static fn (stdClass $e): bool => ($e->cycleId ?? '') === $id);
        if (in_array($action, ['Corrected', 'Excluded'], true)) {
            $this->permission('census.finalize');
            self::need(self::censusStatus($cycle) === 'Closed / Finalized' && $this->changed('censusYears') !== null
                && array_filter($earlier, static fn (stdClass $e): bool => ($e->entry->residentId ?? '') === ($event->residentId ?? '')) !== []
                && self::text($event, 'reason') !== '', 'Select a finalized Census entry to correct.');
            return;
        }
        self::need(in_array($action, ['Included', 'Additional source'], true) && in_array(self::censusStatus($cycle), ['Open', 'Under Review'], true),
            'This Census cycle is closed to eligibility review.');
        $request = SharedState::find('requests', (string) ($event->requestId ?? ''));
        $visit = SharedState::find('visits', (string) ($request->source->visit ?? ''));
        self::need(($request->status ?? '') === 'Approved' && $this->canonical($request->residentId ?? '') === $resident
            && ($visit->censusReceipt->cycleId ?? '') === $id, 'Complete ordinary resident review of a Census submission first.');
        self::need(count(array_filter($earlier, static fn (stdClass $e): bool => ($e->requestId ?? '') === $event->requestId)) === 1,
            'This source has already been reviewed for Census inclusion.');
        $reference = self::text($cycle, 'referenceDate');
        self::need(self::date($event->effectiveDate ?? null) && $event->effectiveDate <= $reference && $reference <= date('Y-m-d'),
            'Confirm residency as of the Census reference date.');
        self::need(!isset($event->entry) || ($this->canonical($event->entry->residentId ?? '') === $resident && ($event->entry->referenceDate ?? '') === $reference),
            'The Census entry does not match its source.');
    }

    private static function censusStatus(?stdClass $cycle): string
    {
        $status = (string) ($cycle->status ?? 'Draft');
        return self::CENSUS_STATUS[$status] ?? $status;
    }

    // ---- Shared helpers --------------------------------------------------

    /** The first matching change of this save, or null. */
    private function changed(string $collection, ?callable $match = null): ?array
    {
        foreach ($this->log as $change) {
            if ($change[0] === $collection && ($match === null || $match($change[2], $change[3]))) {
                return $change;
            }
        }
        return null;
    }

    /** The record as it was before this save. */
    private function before(string $collection, string $key): ?stdClass
    {
        foreach ($this->log as $change) {
            if ($change[0] === $collection && $change[1] === $key) {
                return $change[2];
            }
        }
        return $collection === 'records' ? $this->residentRow($key) : SharedState::find($collection, $key);
    }

    /** Follow merged IDs to the surviving one. */
    private function canonical(mixed $ref): string
    {
        $ref = is_string($ref) ? $ref : '';
        for ($i = 0; $i < 30 && is_string($next = SharedState::find('aliases', $ref)); $i++) {
            $ref = $next;
        }
        return $ref;
    }

    private function resident(mixed $ref): ?stdClass
    {
        return $this->residentRow($this->canonical($ref));
    }

    private function residentRow(mixed $ref): ?stdClass
    {
        if (!is_string($ref) || $ref === '') {
            return null;
        }
        $record = SharedState::find('records', $ref);
        if ($record === null && ($row = Resident::findRow($ref)) !== null) {
            $record = Resident::asRecord($row);
        }
        return $record;
    }

    /** @return list<string> */
    private function members(?stdClass $household): array
    {
        return array_values(array_unique(array_map([$this, 'canonical'], $household->members ?? [])));
    }

    /** @return list<string> */
    private function people(?stdClass $family, bool $primaryOnly = false): array
    {
        $rows = array_filter($family->members ?? [], static fn (stdClass $m): bool => !$primaryOnly || ($m->primary ?? false) === true);
        return array_values(array_unique(array_map(fn (stdClass $m): string => $this->canonical($m->resident ?? ''), $rows)));
    }

    /** @return list<stdClass> occupancies without an end date */
    private function current(string $field, string $id): array
    {
        return array_values(array_filter(SharedState::items('occupancies'), static fn (stdClass $o): bool => ($o->{$field} ?? '') === $id && self::text($o, 'end') === ''));
    }

    /** New list entries must carry the signed-in account. @param list<mixed> $entries */
    private function own(array $entries, string $field, bool $required = false): void
    {
        foreach ($entries as $entry) {
            $id = $entry->{$field} ?? '';
            self::need($id === $this->me || (!$required && $id === ''), 'An entry must carry your own account. Reload the page and try again.');
        }
    }

    private function permission(string $code): void
    {
        if (!in_array($code, $this->staff['permissions'], true)) {
            self::denied('Your account is not allowed to make this change (' . $code . ').');
        }
    }

    private function place(stdClass $record): void
    {
        self::need(self::purok($record->purok ?? '') && self::text($record, 'house') !== '', 'Enter a label and purok.');
    }

    /** @return list<string> */
    private function address(stdClass $record): array
    {
        return [...$this->label($record), self::norm($record->street ?? '')];
    }

    /** @return list<string> */
    private function label(stdClass $record): array
    {
        return [self::text($record, 'purok'), self::norm($record->house ?? '')];
    }

    /** Entries added to a list whose earlier entries must stay. @return list<mixed> */
    private static function added(?stdClass $before, stdClass $after, string $list): array
    {
        $old = $before->{$list} ?? [];
        $new = $after->{$list} ?? [];
        self::need(is_array($old) && is_array($new) && count($new) >= count($old) && self::same($old, array_slice($new, 0, count($old))),
            'Recorded history cannot be changed.');
        return array_slice($new, count($old));
    }

    /** Equal content: encrypted answers are compared by their value, and field order is ignored. */
    private static function same(mixed $a, mixed $b): bool
    {
        return $a === $b || self::comparable($a) === self::comparable($b);
    }

    private static function comparable(mixed $value): string
    {
        $open = json_decode(FieldVault::reveal(SharedState::encode($value), ['resident.view_sensitive', 'resident.view_health']), true);
        $sort = static function (mixed &$item) use (&$sort): void {
            if (is_array($item)) {
                if (array_keys($item) !== range(0, count($item) - 1)) {
                    ksort($item);
                }
                array_walk($item, $sort);
            }
        };
        $sort($open);
        return json_encode($open, JSON_THROW_ON_ERROR);
    }

    private static function text(?stdClass $record, string $field): string
    {
        $value = $record->{$field} ?? '';
        return is_bool($value) ? ($value ? '1' : '') : (is_scalar($value) ? trim((string) $value) : '');
    }

    /** As norm() in resident-workflow.js, for labels. */
    private static function norm(mixed $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower(is_scalar($value) ? (string) $value : ''));
    }

    /** norm(), also without accents, for names. */
    private static function plain(mixed $value): string
    {
        return strtr(self::norm($value), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c']);
    }

    private static function purok(mixed $code): bool
    {
        return is_string($code) && Database::one('SELECT 1 FROM puroks WHERE purok_code = ?', [$code]) !== null;
    }

    public static function date(mixed $value): bool
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /** A real date that is not in the future. */
    public static function past(mixed $value): bool
    {
        return self::date($value) && $value <= date('Y-m-d');
    }

    private static function need(bool $holds, string $message): void
    {
        if (!$holds) {
            self::invalid($message);
        }
    }

    private static function invalid(string $message): never
    {
        throw new RuntimeException('VALIDATION: ' . $message);
    }

    private static function denied(string $message): never
    {
        throw new RuntimeException('FORBIDDEN: ' . $message);
    }
}
