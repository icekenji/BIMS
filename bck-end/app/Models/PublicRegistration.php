<?php
declare(strict_types=1);
/**
 * PublicRegistration — residents' own registrations and updates
 * (Bims\Models).
 *
 * The public can only add a new submission that waits for review, look up its
 * status by reference, and, after giving the PIN, see their own answers and
 * send the corrections staff asked for. Nothing they send is trusted: allowed
 * parts are copied one by one, and the status, dates and Census receipt are
 * always set here.
 *
 * The status wording mirrors publicStatus()/reviewProgress() in
 * resident-workflow.js; change both together.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\FieldVault;
use Bims\Security\PasswordHasher;
use RuntimeException;
use stdClass;

final class PublicRegistration
{
    public const REFERENCE = '/^(REG|HREG|UPD)-[A-HJ-NP-Z2-9]{6}$/';

    private const TYPES = ['New registration' => 'REG', 'Household registration' => 'HREG', 'Update request' => 'UPD'];
    private const VISIT_FIELDS = ['contactIntake', 'householdClue', 'address', 'housingMode', 'housing', 'members',
        'evidenceDeclarations'];
    private const SOURCE_FIELDS = ['submitter', 'eligibilityChecked', 'contactEmail', 'updateProposal', 'identityDemo'];
    /** Lists an applicant may clear in an update; every other field needs a value. */
    private const CLEARABLE = ['email', 'additionalOccupations', 'farmingTypes', 'cropProducts', 'livestockProducts',
        'poultryProducts', 'aquacultureProducts'];
    private const FINAL = ['Applied', 'Verified separately', 'Rejected'];
    private const MAX_MEMBERS = 30;
    private const MAX_BYTES = 400000;
    private const MAX_FILES = 15;
    /** All files of one submission together, as sent (base64 of about 12 MB). */
    private const MAX_FILE_TEXT = 16800000;

    /** Files of the submission being saved: document ID => [name, base64]. @var array<string,array{0:string,1:string}> */
    private static array $files = [];

    /**
     * Store a new submission. Sending the same one again is harmless, so a
     * lost reply can be retried.
     */
    public static function create(mixed $visit, mixed $rows, mixed $pin): void
    {
        $reference = is_object($visit) ? ($visit->id ?? null) : null;
        $intent = $visit->intentId ?? null;
        self::$files = self::takeFiles($visit, $rows);
        if (!is_string($reference) || preg_match(self::REFERENCE, $reference) !== 1
            || !is_string($intent) || preg_match('/^INT-[A-F0-9]{20}$/', $intent) !== 1
            || !is_string($pin) || preg_match('/^\d{6}$/', $pin) !== 1
            || !is_array($rows) || $rows === [] || count($rows) > self::MAX_MEMBERS
            || !is_array($visit->members ?? null) || count($visit->members) !== count($rows)
            || strlen(SharedState::encode([$visit, $rows])) > self::MAX_BYTES) {
            throw new RuntimeException('VALIDATION: The registration is incomplete. Review your answers and try again.');
        }
        self::checkContent([$visit, $rows]);

        SharedState::write(null, static function () use ($reference, $intent, $visit, $rows, $pin): void {
            $existing = SharedState::find('visits', $reference);
            if ($existing !== null) {
                if (($existing->intentId ?? null) === $intent) {
                    return;
                }
                throw new RuntimeException('VALIDATION: This reference is already in use. Submit again to get a new one.');
            }
            $now = self::now();
            $today = date('Y-m-d');
            $stored = [];
            $ids = [];
            foreach ($rows as $row) {
                $stored[] = $item = self::cleanRequest($row, $reference, $now, $today);
                $ids[] = $item->id;
            }
            if (count(array_unique($ids)) !== count($ids)) {
                throw new RuntimeException('VALIDATION: The registration is incomplete. Review your answers and try again.');
            }
            $entry = (object) ['id' => $reference, 'date' => $today, 'receivedAt' => $now, 'collection' => 'Public registration', 'intentId' => $intent];
            $receipt = self::censusReceipt($today, $now);
            if ($receipt !== null) {
                $entry->censusReceipt = $receipt;
            }
            $entry->status = 'Pending Review';
            $entry->sourceReference = $reference;
            $entry->household = $entry->dwelling = '';
            foreach (self::VISIT_FIELDS as $field) {
                if (isset($visit->{$field})) {
                    $entry->{$field} = $visit->{$field};
                }
            }
            $entry->memberIds = $ids;
            if (is_object($visit->housePhoto ?? null)) {
                $entry->housePhoto = (object) ['id' => self::id($visit->housePhoto->id ?? null, 'PHOTO'), 'type' => 'Photo of the house'];
                self::attach($entry->housePhoto, $reference);
            }
            if (is_object($visit->householdEvidence ?? null)) {
                $entry->householdEvidence = self::evidence($visit->householdEvidence, $reference, $now, true);
            }
            if (is_array($visit->additionalHouseholdEvidence ?? null)) {
                $entry->additionalHouseholdEvidence = array_map(static fn ($e) => self::evidence($e, $reference, $now, true), $visit->additionalHouseholdEvidence);
            }

            SharedState::put('visits', $reference, FieldVault::seal($entry), true);
            foreach (array_reverse($stored) as $item) {
                if (SharedState::find('requests', $item->id) !== null) {
                    throw new RuntimeException('VALIDATION: This registration could not be saved. Submit it again.');
                }
                SharedState::put('requests', $item->id, FieldVault::seal($item), true);
            }
            SharedState::put('requestAccess', $reference, (object) ['version' => 1], false, PasswordHasher::make($pin));
            AuditLog::record([
                'action'        => 'registration.submit',
                'record_type'   => 'submission',
                'record_id'     => $reference,
                'change_detail' => ['members' => count($ids), 'files' => count(self::$files)],
            ], null, 'public:anonymous');
        });
    }

    /** What anyone holding the reference may see. */
    public static function status(string $reference): ?array
    {
        $packet = self::packet($reference);
        if ($packet === null) {
            return null;
        }
        [$visit, $rows] = $packet;
        $reviewed = array_filter(array_map(static fn (stdClass $r) => $r->reviewedAt ?? null, $rows));
        return [
            'reference'  => $reference,
            'type'       => $rows[0]->type,
            'date'       => $visit->date,
            'status'     => self::overallStatus($rows),
            'statusDate' => $reviewed === [] ? null : substr(max($reviewed), 0, 10),
            'hasPin'     => true,
        ];
    }

    public static function verifyPin(string $reference, string $pin): bool
    {
        $row = Database::one("SELECT secret_hash FROM shared_records WHERE collection = 'requestAccess' AND record_key = ?", [$reference]);
        return $row !== null && $row['secret_hash'] !== null
            && PasswordHasher::verify($pin, $row['secret_hash']);
    }

    /** Version of the reference's PIN; resetting it ends earlier private sessions. */
    public static function accessVersion(string $reference): int
    {
        return (int) (SharedState::find('requestAccess', $reference)->version ?? 0);
    }

    /**
     * The applicant's own submission, without internal notes, reviewer names
     * or restricted answers.
     */
    public static function privateView(string $reference): ?array
    {
        $packet = self::packet($reference);
        if ($packet === null) {
            return null;
        }
        [$visit, $rows] = $packet;
        $records = new stdClass();
        $members = array_map(static function (stdClass $row) use ($records): stdClass {
            $out = self::pick($row, ['id', 'type', 'requestedChange', 'group', 'submitted', 'status', 'draftMemberId', 'reviewedAt']);
            $out->values = self::withoutRestricted($row->values);
            $out->source = self::pick($row->source, ['channel', 'collection', 'visit', 'reference', 'submitter']);
            if (isset($row->source->updateProposal)) {
                $out->source->updateProposal = self::publicProposal($row->source->updateProposal);
            }
            foreach (['resubmittedAs', 'corrects'] as $link) {
                if (!empty($row->{$link})) {
                    $out->{$link} = true;
                }
            }
            if (!empty((array) ($row->reviewChecks ?? null))) {
                $out->reviewChecks = (object) ['started' => true];
            }
            $out->revisions = array_map(static function (stdClass $r): stdClass {
                $revision = self::pick($r, ['correctionId', 'changed', 'at']);
                if (isset($r->proposal)) {
                    $revision->proposal = self::publicProposal($r->proposal);
                } else {
                    $revision->values = self::withoutRestricted($r->values ?? new stdClass());
                }
                return $revision;
            }, $row->revisions ?? []);
            $out->correctionRequests = array_map(static fn (stdClass $c): stdClass =>
                self::pick($c, ['id', 'fields', 'officeTopics', 'officeAssisted', 'applicantInstructions']), $row->correctionRequests ?? []);
            $out->rejections = array_map(static fn (stdClass $r): stdClass =>
                self::pick($r, ['category', 'applicantInstructions']), $row->rejections ?? []);
            $out->fieldDecisions = new stdClass();
            foreach (get_object_vars($row->fieldDecisions ?? new stdClass()) as $name => $decision) {
                $out->fieldDecisions->{$name} = self::pick($decision, ['outcome']);
            }
            $disclose = (($row->source->submitter->role ?? '') === 'self' && $row->type !== 'Household registration')
                || ($row->authorityVerification->privateResidentIdDisclosure ?? false) === true;
            $record = $row->status === 'Approved' && $disclose && !empty($row->residentId)
                ? SharedState::find('records', $row->residentId) : null;
            if ($record !== null && ($record->status ?? '') === 'Verified') {
                $out->residentId = $row->residentId;
                $out->authorityVerification = (object) ['privateResidentIdDisclosure' => true];
                $records->{$row->residentId} = (object) ['id' => $row->residentId, 'status' => 'Verified'];
            }
            return $out;
        }, $rows);
        return [
            'visit'    => self::pick($visit, ['id', 'date', 'collection', 'sourceReference', 'memberIds', 'status']),
            'requests' => $members,
            'records'  => $records,
        ];
    }

    /** Save corrections the applicant was asked for; review then starts over. */
    public static function revise(string $reference, string $requestId, mixed $values, mixed $clears): void
    {
        if (!is_object($values) || !is_array($clears)) {
            throw new RuntimeException('VALIDATION: Provide only the requested corrected values.');
        }
        self::checkContent($values);
        SharedState::write(null, static function () use ($reference, $requestId, $values, $clears): void {
            [$visit, $rows] = self::packet($reference) ?? throw new RuntimeException('NOT_FOUND: Request not found.');
            $item = null;
            foreach ($rows as $row) {
                $item = $row->id === $requestId ? $row : $item;
            }
            $correction = $item === null ? null : self::pendingCorrection($item);
            if ($correction === null || !empty($correction->officeAssisted) || empty($correction->applicantInstructions)) {
                throw new RuntimeException('VALIDATION: No online correction is open for this submission.');
            }
            $current = self::reviewItem($item);
            $proposal = $current['proposal'];
            $names = array_map('strval', array_keys(get_object_vars($values)));
            $changed = array_values(array_unique([...$names, ...array_filter($clears, 'is_string')]));
            $answers = $proposal === null ? $current['values'] : $proposal->values;
            foreach ($changed as $name) {
                $outcome = $item->fieldDecisions->{$name}->outcome ?? '';
                $cleared = in_array($name, $clears, true);
                if (!in_array($name, $correction->fields, true) || FieldVault::permissionFor($name) !== null
                    || in_array($outcome, self::FINAL, true) || in_array($name, $names, true) === $cleared
                    || ($cleared ? $proposal === null || !in_array($name, self::CLEARABLE, true)
                                 : !is_string($values->{$name}) || trim($values->{$name}) === '')) {
                    throw new RuntimeException('VALIDATION: Provide only the requested corrected values.');
                }
            }
            if ($changed === [] || count($clears) !== count(array_filter($clears, 'is_string'))) {
                throw new RuntimeException('VALIDATION: Enter at least one corrected value.');
            }

            self::checkAnswers($values);
            $corrected = clone $answers;
            foreach ($names as $name) {
                $corrected->{$name} = trim($values->{$name});
            }
            foreach ($clears as $name) {
                unset($corrected->{$name});
            }
            $now = self::now();
            $revision = (object) ['correctionId' => $correction->id, 'changed' => $changed, 'reason' => 'Applicant submitted requested corrections',
                'reviewer' => 'Applicant (private request)', 'reviewAccountId' => '', 'at' => $now];
            if ($proposal === null) {
                $revision->values = $corrected;
            } else {
                $revision->proposal = clone $proposal;
                $revision->proposal->values = $corrected;
                $revision->proposal->clearFields = array_values(array_unique([...array_diff($proposal->clearFields ?? [], $changed), ...$clears]));
            }
            $item->revisions = [...($item->revisions ?? []), $revision];
            foreach ($changed as $name) {
                unset($item->fieldDecisions->{$name});
            }
            // Earlier checks were made on the old answers.
            $item->reviewChecks = new stdClass();
            unset($item->verificationTargetId, $item->authorityVerification);
            $item->status = 'Pending Review';
            $item->reviewer = $revision->reviewer;
            $item->reviewAccountId = '';
            $item->reviewed = date('Y-m-d');
            $item->reviewedAt = $now;
            $item->reason = $revision->reason;
            $item->history = [...($item->history ?? []), (object) ['status' => 'Pending Review', 'reason' => $revision->reason,
                'date' => date('Y-m-d'), 'at' => $now, 'reviewer' => $revision->reviewer, 'reviewAccountId' => '',
                'action' => 'Corrected submission received']];
            $visit->status = 'Pending Review';
            SharedState::put('requests', $item->id, FieldVault::seal($item));
            SharedState::put('visits', $reference, $visit);
            AuditLog::record([
                'action'        => 'registration.correct',
                'record_type'   => 'submission',
                'record_id'     => $item->id,
                'change_detail' => ['fields' => $changed],
            ], null, 'public:anonymous');
        });
    }

    /** What the public forms need: open Census periods and document types. */
    public static function publicSettings(): array
    {
        $configurations = new stdClass();
        foreach (Database::all("SELECT record_key, record_json FROM shared_records WHERE collection = 'documentConfigurations'") as $row) {
            $versions = json_decode($row['record_json'], false, 512, JSON_THROW_ON_ERROR);
            foreach (is_array($versions) ? $versions : [] as $version) {
                unset($version->changedBy, $version->reason, $version->changedById);
            }
            $configurations->{$row['record_key']} = $versions;
        }
        return [
            'censusYears' => array_map(static fn (stdClass $c): stdClass =>
                self::pick($c, ['id', 'year', 'referenceDate', 'status', 'channels']), SharedState::items('censusYears')),
            'documentConfigurations' => $configurations,
        ];
    }

    // ---- Reading ------------------------------------------------------

    /** @return array{0:stdClass,1:list<stdClass>}|null the visit and its members */
    private static function packet(string $reference): ?array
    {
        $visit = preg_match(self::REFERENCE, $reference) === 1 ? SharedState::find('visits', $reference) : null;
        if ($visit === null || ($visit->collection ?? '') !== 'Public registration' || empty($visit->memberIds)) {
            return null;
        }
        $rows = [];
        foreach ($visit->memberIds as $id) {
            $row = SharedState::find('requests', (string) $id);
            if ($row === null || ($row->group ?? '') !== $reference) {
                return null;
            }
            $rows[] = $row;
        }
        return [$visit, $rows];
    }

    /** @param list<stdClass> $rows */
    private static function overallStatus(array $rows): string
    {
        $statuses = array_values(array_unique(array_map([self::class, 'memberStatus'], $rows)));
        if (count($statuses) === 1 && in_array($statuses[0], ['Approved', 'Rejected', 'Cancelled'], true)) {
            return $statuses[0];
        }
        if (array_intersect($statuses, ['Approved', 'Partially Approved', 'Resolved with partial approval']) !== []) {
            return 'Partially Approved';
        }
        foreach (['Needs Correction', 'Awaiting Secretary Approval', 'Resubmitted', 'Under Review', 'Pending Review'] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }
        return array_intersect($statuses, ['On Hold', 'Held or referred']) !== [] ? 'Under Review' : 'Unavailable';
    }

    private static function memberStatus(stdClass $row): string
    {
        if (!empty($row->resubmittedAs)) {
            return 'Resubmitted';
        }
        $progress = self::progress($row);
        return $progress === 'Pending Review' && self::pendingCorrection($row) !== null ? 'Needs Correction' : $progress;
    }

    private static function progress(stdClass $row): string
    {
        $proposal = self::reviewItem($row)['proposal'];
        $outcomes = [];
        if ($proposal !== null) {
            $names = [...array_keys(get_object_vars($proposal->values)), ...($proposal->clearFields ?? []),
                ...(in_array('Housing', $proposal->categories ?? [], true) ? ['housing'] : [])];
            foreach (array_unique($names) as $name) {
                $outcomes[] = $row->fieldDecisions->{$name}->outcome ?? 'Pending';
            }
        }
        return match (true) {
            $row->status === 'Partially Approved' => 'Resolved with partial approval',
            in_array($row->status, ['Approved', 'Rejected', 'On Hold', 'Needs Correction'], true) => $row->status,
            array_intersect($outcomes, self::FINAL) !== [] => 'Partially Approved',
            in_array('Referred', $outcomes, true) => 'Held or referred',
            !empty($row->revisions) || !empty($row->corrects) => 'Resubmitted',
            ($row->source->updateProposal->route ?? '') === 'Secretary' => 'Awaiting Secretary Approval',
            !empty((array) ($row->reviewChecks ?? null)) => 'Under Review',
            default => $row->status,
        };
    }

    private static function pendingCorrection(stdClass $row): ?stdClass
    {
        $correction = ($row->correctionRequests ?? []) === [] ? null : $row->correctionRequests[count($row->correctionRequests) - 1];
        $revisions = $row->revisions ?? [];
        $answered = $revisions === [] ? null : ($revisions[count($revisions) - 1]->correctionId ?? null);
        return $correction !== null && empty($row->resubmittedAs)
            && in_array($row->status, ['Pending Review', 'Needs Correction'], true) && $answered !== $correction->id ? $correction : null;
    }

    /** The answers currently under review, after any corrections. @return array{values:stdClass, proposal:?stdClass} */
    private static function reviewItem(stdClass $row): array
    {
        $revisions = $row->revisions ?? [];
        $latest = $revisions === [] ? null : $revisions[count($revisions) - 1];
        return [
            'values'   => $latest->values ?? $row->values,
            'proposal' => $latest->proposal ?? $row->source->updateProposal ?? null,
        ];
    }

    private static function publicProposal(stdClass $proposal): stdClass
    {
        $out = self::pick($proposal, ['categories', 'clearFields', 'route']);
        $out->values = self::withoutRestricted($proposal->values);
        return $out;
    }

    private static function withoutRestricted(stdClass $values): stdClass
    {
        $out = new stdClass();
        foreach (get_object_vars($values) as $name => $value) {
            $out->{$name} = FieldVault::isSealed($value) ? 'On file' : $value;
        }
        return $out;
    }

    /** @param list<string> $fields */
    private static function pick(stdClass $from, array $fields): stdClass
    {
        $out = new stdClass();
        foreach ($fields as $field) {
            if (property_exists($from, $field)) {
                $out->{$field} = $from->{$field};
            }
        }
        return $out;
    }

    // ---- Intake -------------------------------------------------------

    private static function cleanRequest(mixed $row, string $reference, string $now, string $today): stdClass
    {
        $type = is_object($row) ? ($row->type ?? null) : null;
        if (!is_string($type) || (self::TYPES[$type] ?? null) !== strstr($reference, '-', true)
            || !is_object($row->values ?? null) || !is_object($row->source ?? null)
            || trim((string) ($row->values->last ?? '')) === '' || trim((string) ($row->values->first ?? '')) === '') {
            throw new RuntimeException('VALIDATION: The registration is incomplete. Review your answers and try again.');
        }
        self::checkAnswers($row->values, $type !== 'Update request');
        $source = (object) ['channel' => 'Public form', 'collection' => 'Public registration', 'visit' => $reference,
            'reference' => $reference, 'receivedAt' => $now];
        foreach (self::SOURCE_FIELDS as $field) {
            if (isset($row->source->{$field})) {
                $source->{$field} = $row->source->{$field};
            }
        }
        if (isset($source->updateProposal) && (!is_object($source->updateProposal) || !is_object($source->updateProposal->values ?? null)
            || !is_array($source->updateProposal->clearFields ?? null) || !is_array($source->updateProposal->categories ?? null))) {
            throw new RuntimeException('VALIDATION: The proposed changes are incomplete.');
        }
        if (isset($source->updateProposal)) {
            self::checkAnswers($source->updateProposal->values);
        }
        $item = (object) [
            'id'              => self::id($row->id ?? null, 'SUB'),
            'type'            => $type,
            'values'          => $row->values,
            'requestedChange' => (string) ($row->requestedChange ?? ''),
            'source'          => $source,
            'group'           => $reference,
            'submitted'       => $today,
            'status'          => 'Pending Review',
            'draftMemberId'   => self::id($row->draftMemberId ?? null, 'MEM'),
        ];
        if (is_object($row->supportingDocument ?? null)) {
            $item->supportingDocument = self::evidence($row->supportingDocument, $reference, $now);
        }
        if (is_array($row->additionalSupportingDocuments ?? null)) {
            $item->additionalSupportingDocuments = array_map(static fn ($e) => self::evidence($e, $reference, $now), $row->additionalSupportingDocuments);
        }
        return $item;
    }

    /** Answers with a fixed form; staff check everything else. The forms explain each one first. */
    private static function checkAnswers(stdClass $values, bool $birthDateRequired = false): void
    {
        $text = static fn (string $field): string => is_scalar($values->{$field} ?? null) ? trim((string) $values->{$field}) : '';
        $wrong = [];
        if ($text('dob') === '' ? $birthDateRequired : !RecordRules::past($text('dob')) || $text('dob') < '1900-01-01') {
            $wrong[] = 'date of birth';
        }
        if (!in_array($text('sex'), ['', 'Male', 'Female', 'Intersex', 'Prefer not to disclose'], true)) {
            $wrong[] = 'sex';
        }
        if ($text('purok') !== '' && Database::one('SELECT 1 FROM puroks WHERE purok_code = ?', [$text('purok')]) === null) {
            $wrong[] = 'purok';
        }
        foreach (['contact', 'contactProxy', 'alternativeContact'] as $field) {
            if ($text($field) !== '' && preg_match('/^(09|\+639)\d{9}$/', (string) preg_replace('/[\s()-]/', '', $text($field))) !== 1) {
                $wrong[] = 'mobile number';
            }
        }
        if ($text('email') !== '' && preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $text('email')) !== 1) {
            $wrong[] = 'email';
        }
        if ($wrong !== []) {
            throw new RuntimeException('VALIDATION: Check the ' . implode(', ', array_unique($wrong)) . ' and try again.');
        }
    }

    private static function evidence(mixed $document, string $reference, string $now, bool $household = false): stdClass
    {
        $out = (object) ['id' => self::id($document->id ?? null, 'EVID'), 'type' => (string) ($document->type ?? '')];
        self::attach($out, $reference);
        $out->status = 'Pending Verification';
        $out->receivedAt = $now;
        $out->history = [];
        if ($household) {
            $out->owner = 'household';
        }
        return $out;
    }

    /** Store the file sent for this document, if there is one. */
    private static function attach(stdClass $document, string $reference): void
    {
        if (isset(self::$files[$document->id])) {
            [$name, $content] = self::$files[$document->id];
            $document->file = EvidenceFile::store('submission', 0, $reference, $document->type, $name, $content);
        }
    }

    /**
     * Separate the files from the answers, which have their own size limits.
     * @return array<string,array{0:string,1:string}>
     */
    private static function takeFiles(mixed $visit, mixed $rows): array
    {
        $files = [];
        $size = 0;
        foreach ([$visit, ...(is_array($rows) ? $rows : [])] as $item) {
            foreach (is_object($item) ? EvidenceFile::entries($item) : [] as $entry) {
                if (!isset($entry->file)) {
                    continue;
                }
                $name = is_string($entry->file->name ?? null) ? $entry->file->name : '';
                $content = $entry->file->content ?? null;
                if (!is_string($content) || $content === '' || !is_string($entry->id ?? null) || isset($files[$entry->id])) {
                    throw new RuntimeException('VALIDATION: Attach the selected files again.');
                }
                unset($entry->file);
                $size += strlen($content);
                $files[$entry->id] = [mb_substr((string) preg_replace('/[<>\x00-\x1F]/u', '_', $name), -120), $content];
            }
        }
        if (count($files) > self::MAX_FILES || $size > self::MAX_FILE_TEXT) {
            throw new RuntimeException('VALIDATION: Send up to ' . self::MAX_FILES . ' files, 12 MB in total. Bring the others to the barangay hall.');
        }
        return $files;
    }

    private static function id(mixed $id, string $prefix): string
    {
        if (!is_string($id) || preg_match('/^' . $prefix . '-[A-F0-9]{20}$/', $id) !== 1) {
            throw new RuntimeException('VALIDATION: The registration is incomplete. Review your answers and try again.');
        }
        return $id;
    }

    /** Plain answers only: limited depth and length, and no markup. */
    private static function checkContent(mixed $value, int $depth = 0): void
    {
        $bad = $depth > 8;
        if (is_string($value)) {
            $bad = mb_strlen($value) > 2000 || strpbrk($value, '<>') !== false;
        } elseif (is_array($value) || is_object($value)) {
            $items = is_array($value) ? $value : get_object_vars($value);
            $bad = $bad || count($items) > 200;
            foreach ($bad ? [] : $items as $name => $item) {
                if (is_object($value) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,59}$/', (string) $name) !== 1) {
                    $bad = true;
                    break;
                }
                self::checkContent($item, $depth + 1);
            }
        }
        if ($bad) {
            throw new RuntimeException('VALIDATION: Remove the characters < and > and shorten very long answers.');
        }
    }

    /** Receipt for the one Census cycle open to the public today, if any. */
    private static function censusReceipt(string $today, string $now): ?stdClass
    {
        $open = array_values(array_filter(SharedState::items('censusYears'), static function (stdClass $cycle) use ($today): bool {
            $window = $cycle->channels->public ?? null;
            return ($cycle->status ?? '') === 'Open' && !empty($window->open)
                && ($window->start ?? '') !== '' && $window->start <= $today && $today <= ($window->end ?? '');
        }));
        return count($open) !== 1 ? null : (object) [
            'cycleId'      => $open[0]->id ?? 'CYCLE-' . $open[0]->year,
            'channel'      => 'public',
            'periodId'     => $open[0]->channels->public->periodId ?? null,
            'enumeratedOn' => $today,
            'receivedOn'   => $today,
            'receivedAt'   => $now,
        ];
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }
}
