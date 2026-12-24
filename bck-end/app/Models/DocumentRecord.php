<?php
declare(strict_types=1);
/**
 * DocumentRecord — the rules for barangay document requests (Bims\Models).
 *
 * A request is one item in the shared "documents" collection, whether it was
 * made online or at the hall. The Documents page works out each step; this
 * class decides whether the step is allowed before SharedState saves it:
 *
 *   Submitted → Under Review → Approved → Preparing Document
 *     → (issue) → Ready for Pickup → Released
 *
 * - A save records exactly one action. ACTIONS lists who may take it, from
 *   which status, and which fields it may touch; everything else must stay
 *   as it was, including all earlier history.
 * - Approval, issuance and release need their requirements verified under the
 *   configuration version the request was made with.
 * - Control numbers are consecutive per type and year.
 *
 * document_requests holds the main columns of each request for queries and to
 * keep control numbers unique. It is written only by sync().
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\FieldVault;
use RuntimeException;
use stdClass;

final class DocumentRecord
{
    public const REFERENCE = '/^DOC-[A-HJ-NP-Z2-9]{6}$/';

    private const REVIEW = ['Under Review', 'Awaiting Requirements'];
    private const OPEN = ['Under Review', 'Awaiting Requirements', 'Preparing Document', 'Ready for Pickup'];
    private const PAYABLE = ['Approved', 'Preparing Document', 'Ready for Pickup'];
    private const BEFORE_ISSUE = ['Submitted', 'Under Review', 'Needs Correction', 'Awaiting Requirements', 'Approved',
        'Preparing Document', 'Ready for Pickup'];
    private const ANY = [...self::BEFORE_ISSUE, 'Released', 'Rejected', 'Cancelled'];

    /** action => [permission, allowed statuses, new status (null: unchanged), fields it may change] */
    private const ACTIONS = [
        'start'             => ['document.request.view', ['Submitted'], 'Under Review', []],
        'resume'            => ['document.request.view', ['Awaiting Requirements'], 'Under Review', []],
        'correction'        => ['document.request.view', ['Under Review'], 'Needs Correction', ['correction', 'applicantInstructions']],
        'hold'              => ['document.request.view', ['Under Review'], 'Awaiting Requirements', ['applicantInstructions']],
        'save-review'       => ['document.request.view', self::REVIEW, null, ['review', 'resident']],
        'verify'            => ['evidence.verify', self::OPEN, null, ['review', 'evidence']],
        'office-correction' => ['evidence.verify', ['Needs Correction'], 'Under Review',
            ['applicant', 'subject', 'purpose', 'review', 'revisions', 'completedCorrection', 'correction', 'applicantInstructions']],
        'approve'           => ['document.approve', ['Under Review'], 'Approved', []],
        'reject'            => ['document.approve', ['Under Review'], 'Rejected', ['applicantInstructions']],
        'cancel'            => ['document.approve', self::BEFORE_ISSUE, 'Cancelled', ['applicantInstructions']],
        'prepare'           => ['document.issue', ['Approved'], 'Preparing Document', []],
        'save-draft'        => ['document.issue', ['Preparing Document'], null, ['draft', 'review']],
        'issue'             => ['document.issue', ['Preparing Document'], null, ['issuance', 'issued', 'ref']],
        'ready'             => ['document.issue', ['Preparing Document'], 'Ready for Pickup', ['pickup']],
        'pay'               => ['document.pay', self::PAYABLE, null, ['payment']],
        'exempt'            => ['document.approve', self::PAYABLE, null, ['payment']],
        'claim'             => ['document.release', ['Ready for Pickup'], null, ['claim']],
        'release'           => ['document.release', ['Ready for Pickup'], 'Released', ['released', 'releasedBy', 'releasedTo', 'release']],
        'reprint'           => ['document.issue', self::ANY, null, []],
        'void'              => ['document.approve', self::ANY, null, ['invalidation']],
        'revoke'            => ['document.approve', self::ANY, null, ['invalidation']],
    ];
    private const VERIFICATIONS = ['identity', 'duplicates', 'eligibility', 'authority', 'nonresident'];
    private const STAGES = ['Approval', 'Issuance', 'Release'];
    private const PERSON = ['first', 'middle', 'last', 'suffix', 'dob'];
    private const FLAGS = ['registrationStatus', 'purposeCategory', 'premises', 'relationship', 'relationshipOther'];
    /** Built-in configuration ID => document_types code. Others use their own ID. */
    private const TYPE_CODES = ['clearance' => 'BARANGAY_CLEARANCE', 'residency' => 'CERT_OF_RESIDENCY',
        'indigency' => 'CERT_OF_INDIGENCY', 'business-clearance' => 'BUSINESS_CLEARANCE'];
    private const TABLE_STATUS = ['Submitted' => 'pending', 'Under Review' => 'in_review', 'Needs Correction' => 'requirements_missing',
        'Awaiting Requirements' => 'requirements_missing', 'Approved' => 'approved', 'Preparing Document' => 'approved',
        'Ready for Pickup' => 'ready_for_pickup', 'Released' => 'released', 'Rejected' => 'rejected', 'Cancelled' => 'cancelled'];

    // ---- Creating -----------------------------------------------------

    /**
     * Build a new request from the submitted answers. Only the answers are
     * taken from $in; type, fee, status and history are set here.
     * @param array|null $staff the receiving staff member; null when online
     */
    public static function create(stdClass $in, ?array $staff): stdClass
    {
        $today = date('Y-m-d');
        if (($in->channel ?? null) !== 'Walk-in') {
            $staff = null; // the online form, even when opened by someone signed in
        }
        $channel = $staff === null ? 'Online' : 'Walk-in';
        $id = self::match($in->id ?? null, '/^REQ-[A-F0-9]{20}$/');
        $reference = self::match($in->publicReference ?? null, self::REFERENCE);
        $intent = self::match($in->intentId ?? null, '/^INT-[A-F0-9]{20}$/');
        if (Database::one('SELECT 1 FROM document_requests WHERE request_ref = ?', [$reference]) !== null) {
            self::invalid('This reference is already in use. Submit again to get a new one.');
        }
        $type = self::currentConfiguration((string) ($in->typeId ?? ''), $today);
        if ($type === null || $type->active !== true || !in_array($channel, $type->channels, true)) {
            self::invalid('This document type is not available.');
        }
        if (($in->configurationVersion ?? null) !== $type->version) {
            self::invalid('The requirements changed. Review the current requirements and submit again.');
        }

        $given = is_object($in->flags ?? null) ? $in->flags : new stdClass();
        $flags = new stdClass();
        foreach (['representative', 'newResident', 'rentedBusiness'] as $name) {
            $flags->{$name} = ($given->{$name} ?? false) === true;
        }
        foreach (self::FLAGS as $name) {
            if (isset($given->{$name})) {
                $flags->{$name} = self::text($given->{$name}, 120);
            }
        }
        $applicant = self::person($in->applicant ?? null, $type->allowedFields, $type->requiredFields);
        $subject = $flags->representative ? self::person($in->subject ?? null, self::PERSON, ['first', 'last', 'dob']) : clone $applicant;

        $resident = '';
        $purok = $applicant->purok ?? '';
        if ($staff !== null && ($in->resident ?? '') !== '') {
            $row = Resident::findRow((string) $in->resident);
            if ($row === null || Resident::statusLabel($row) !== 'Verified' || $row['birth_date'] !== $subject->dob) {
                self::invalid('Choose a verified resident who matches the person named on the document.');
            }
            $resident = $row['resident_ref'];
            $purok = $row['purok_code'] ?? $purok;
        }

        $evidence = self::evidence($in->evidence ?? [], $type, $flags);
        $by = $staff['full_name'] ?? 'Requester (online form)';
        return (object) [
            'id' => $id, 'publicReference' => $reference, 'intentId' => $intent, 'barangay' => self::barangay(),
            'name' => implode(' ', array_filter([$subject->first, $subject->middle ?? '', $subject->last, $subject->suffix ?? ''])),
            'applicant' => $applicant, 'subject' => $subject, 'flags' => $flags, 'purok' => $purok,
            'type' => $type->name, 'typeId' => $type->id, 'configurationVersion' => $type->version,
            'purpose' => $applicant->purpose ?? '', 'fee' => $type->fee, 'channel' => $channel, 'date' => $today,
            'status' => 'Submitted', 'resident' => $resident, 'staff' => $staff['full_name'] ?? '',
            'intake' => (object) ['typeId' => $type->id, 'applicant' => clone $applicant, 'subject' => clone $subject,
                'flags' => clone $flags, 'resident' => $resident, 'evidence' => array_map(static function (stdClass $e): stdClass {
                    $copy = clone $e;
                    if (isset($e->file)) {
                        $copy->file = (object) ['name' => $e->file->name, 'mime' => $e->file->mime, 'bytes' => $e->file->bytes];
                    }
                    return $copy;
                }, $evidence)],
            'evidence' => $evidence, 'review' => (object) ['checks' => new stdClass()], 'events' => [], 'revision' => 1,
            'ref' => '', 'issued' => '',
            'history' => [(object) ['status' => 'Submitted', 'at' => self::now(), 'by' => $by]],
            'payment' => $type->fee > 0 ? (object) ['status' => 'Unpaid', 'amount' => $type->fee] : (object) ['status' => 'Not required'],
        ];
    }

    /** Move attached files out of a new request into private storage. */
    public static function storeFiles(stdClass $doc): void
    {
        $owner = Database::one('SELECT request_id FROM document_requests WHERE request_ref = ?', [$doc->publicReference]);
        foreach ($doc->evidence as $entry) {
            if (!isset($entry->file->content)) {
                continue;
            }
            $entry->file = EvidenceFile::store('document_request', (int) $owner['request_id'], null, $entry->requirement, $entry->file->name, $entry->file->content);
        }
    }

    // ---- Changing -----------------------------------------------------

    /**
     * Check one recorded action. Returns its name.
     * @throws RuntimeException FORBIDDEN or VALIDATION
     */
    public static function checkAction(array $staff, stdClass $before, stdClass $after): string
    {
        $events = $after->events ?? null;
        $old = $before->events ?? [];
        if (!is_array($events) || count($events) !== count($old) + 1 || !self::same(array_slice($events, 0, -1), $old)) {
            self::invalid('A save must record one document action and keep the earlier ones.');
        }
        $event = $events[count($events) - 1];
        $action = (string) ($event->action ?? '');
        if (!isset(self::ACTIONS[$action])) {
            self::invalid('Unknown document action.');
        }
        [$permission, $from, $to, $fields] = self::ACTIONS[$action];
        self::need($staff, $permission);
        $status = $to ?? $before->status;
        if (!in_array($before->status, $from, true) || $after->status !== $status) {
            self::invalid('This action is not available while the request is "' . $before->status . '".');
        }
        if (isset($before->invalidation)) {
            self::invalid('This document was voided or revoked.');
        }
        if (($after->revision ?? null) !== $before->revision + 1) {
            throw new RuntimeException('CONFLICT: This request was changed by someone else.');
        }

        $moves = $to === null ? 0 : 1;
        $history = $after->history ?? null;
        if (!is_array($history) || count($history) !== count($before->history) + $moves
            || !self::same(array_slice($history, 0, count($before->history)), $before->history)
            || ($moves === 1 && ($history[count($history) - 1]->status ?? null) !== $to)) {
            self::invalid('The request history cannot be changed.');
        }
        $mayChange = [...$fields, 'events', 'history', 'revision', 'status', ...($moves === 1 ? ['staff'] : [])];
        foreach (array_unique([...array_keys(get_object_vars($before)), ...array_keys(get_object_vars($after))]) as $field) {
            if (!in_array($field, $mayChange, true) && !self::same($before->{$field} ?? null, $after->{$field} ?? null)) {
                self::invalid('This action cannot change "' . $field . '".');
            }
        }

        $type = self::configuration($before);
        self::checkVerifications($staff, $action, $before, $after);
        $today = date('Y-m-d');
        switch ($action) {
            case 'approve':
            case 'reject':
            case 'cancel':
                if ($type->approval === 'Secretary approval' && User::role((int) $staff['staff_id']) !== 'secretary') {
                    throw new RuntimeException('FORBIDDEN: This document type needs the Secretary’s decision.');
                }
                if ($action === 'approve') {
                    self::checkApproval($after, $type);
                } elseif (!empty($before->issued)) {
                    self::invalid('An issued document must be voided or revoked instead.');
                }
                break;
            case 'save-draft':
            case 'issue':
                if (!empty($before->issued)) {
                    self::invalid('This document was already issued as ' . $before->ref . '.');
                }
                self::checkApproval($after, $type);
                if ($action === 'issue') {
                    self::checkPending($after, $type, 'Issuance');
                    $control = self::nextControlNumber($type);
                    if (!is_object($after->draft ?? null) || !is_object($after->issuance ?? null)
                        || ($after->issuance->control ?? '') !== $control || $after->ref !== $control
                        || $after->issued !== $today || ($after->issuance->date ?? '') !== $today
                        || ($after->issuance->configurationVersion ?? null) !== $type->version) {
                        self::invalid('Prepare the document again before issuing it.');
                    }
                }
                break;
            case 'ready':
                if (empty($after->issuance) || ($after->pickup->date ?? '') < $today) {
                    self::invalid('Issue the document and choose a pickup date first.');
                }
                self::checkPending($after, $type, 'Issuance');
                break;
            case 'pay':
                $p = $after->payment;
                if ($before->fee <= 0 || $p->status !== 'Paid' || (float) $p->amount !== (float) $before->fee
                    || self::text($p->receipt ?? '', 60) === '' || !self::isDate($p->date ?? null) || $p->date > $today) {
                    self::invalid('Record the full fee, the payment date and the official receipt number.');
                }
                break;
            case 'exempt':
                if ($before->fee <= 0 || $after->payment->status !== 'Exempt'
                    || !in_array($after->payment->authority ?? null, $type->exemptions, true) || self::text($after->payment->reason ?? '', 500) === '') {
                    self::invalid('Choose an authorized exemption and record the reason.');
                }
                break;
            case 'claim':
                self::checkClaim($after);
                break;
            case 'release':
                self::checkClaim($before);
                self::checkPending($after, $type, 'Release');
                if (empty($before->issued) || ($before->pickup->date ?? '') > $today || $after->released !== $today) {
                    self::invalid('The document is not yet available for release.');
                }
                if ($before->fee > 0 && !in_array($before->payment->status, ['Paid', 'Exempt'], true)) {
                    self::invalid('Record the payment or an exemption before release.');
                }
                break;
            case 'reprint':
            case 'void':
            case 'revoke':
                if (empty($before->issued) || ($action === 'void' && $before->status === 'Released')
                    || ($action !== 'reprint' && ($after->invalidation->action ?? '') !== $action)) {
                    self::invalid('This action applies only to an issued document.');
                }
                break;
        }
        return $action;
    }

    /** Verification results need evidence.verify, and only "verify" sets a requirement's result. */
    private static function checkVerifications(array $staff, string $action, stdClass $before, stdClass $after): void
    {
        $old = $before->review ?? new stdClass();
        $new = $after->review ?? new stdClass();
        foreach (self::VERIFICATIONS as $name) {
            if (!self::same($old->{$name} ?? null, $new->{$name} ?? null)) {
                self::need($staff, 'evidence.verify');
                if (!in_array($action, ['save-review', 'office-correction'], true)) {
                    self::invalid('Save verification details separately.');
                }
            }
        }
        if (!in_array($action, ['verify', 'office-correction'], true) && !self::same($old->checks ?? null, $new->checks ?? null)) {
            self::invalid('Save requirement results separately.');
        }
        if ($action === 'save-review' && $after->resident !== $before->resident) {
            $row = Resident::findRow((string) $after->resident);
            if ($row === null || Resident::statusLabel($row) !== 'Verified' || $row['birth_date'] !== ($before->subject->dob ?? null)) {
                self::invalid('Choose a verified resident who matches the person named on the document.');
            }
        }
        if ($action === 'verify') {
            $strip = static fn (array $list): array => array_map(static function (stdClass $e): stdClass {
                $copy = clone $e;
                unset($copy->status);
                return $copy;
            }, $list);
            if (!self::same($strip($before->evidence), $strip($after->evidence))) {
                self::invalid('Submitted evidence cannot be replaced.');
            }
        }
    }

    private static function checkApproval(stdClass $doc, stdClass $type): void
    {
        $review = $doc->review;
        if (!isset($review->identity, $review->duplicates, $review->eligibility)
            || (($doc->flags->representative ?? false) && !isset($review->authority))) {
            self::invalid('Verify identity, duplicates, eligibility and any representative authority first.');
        }
        if (!empty($doc->resident)) {
            $row = Resident::findRow((string) $doc->resident);
            if ($row === null || Resident::statusLabel($row) !== 'Verified') {
                self::invalid('The linked resident is not verified.');
            }
        } elseif ($type->eligibility !== 'Verified resident or approved nonresident' || !isset($review->nonresident)) {
            self::invalid('Link the verified resident first.');
        }
        self::checkPending($doc, $type, 'Approval');
    }

    private static function checkClaim(stdClass $doc): void
    {
        $claim = $doc->claim ?? null;
        if (($claim->identityChecked ?? false) !== true || !in_array($claim->relationship ?? '', ['Applicant', 'Authorized representative'], true)
            || ($claim->relationship === 'Authorized representative' && ($claim->authorityChecked ?? false) !== true)) {
            self::invalid('Check the claimant’s identity and any authority first.');
        }
    }

    private static function checkPending(stdClass $doc, stdClass $type, string $stage): void
    {
        $pending = self::pending($doc, $type, $stage);
        if ($pending !== []) {
            self::invalid('Still to verify: ' . implode(', ', $pending) . '.');
        }
    }

    /** Mandatory requirements not yet verified up to a stage. @return list<string> */
    public static function pending(stdClass $doc, stdClass $type, string $stage): array
    {
        $due = array_slice(self::STAGES, 0, (int) array_search($stage, self::STAGES, true) + 1);
        $pending = [];
        foreach (self::applicable($type, $doc->flags) as $rule) {
            $check = $doc->review->checks->{$rule->id} ?? null;
            if (!$rule->mandatory) {
                continue;
            }
            if (!empty($rule->originalStage) && in_array($rule->originalStage, $due, true) && empty($check->originalVerified)) {
                $pending[] = $rule->label . ' (original)';
            } elseif (in_array($rule->stage, $due, true) && ($check->status ?? '') !== 'Verified') {
                $pending[] = $rule->label;
            }
        }
        return $pending;
    }

    // ---- Configuration ------------------------------------------------

    /** A type's versions only grow: earlier ones stay as requests were made under them. */
    public static function checkConfiguration(mixed $before, mixed $after): void
    {
        $old = is_array($before) ? $before : [];
        $last = is_array($after) && $after !== [] ? $after[count($after) - 1] : null;
        if (!is_object($last) || !is_int($last->version ?? null) || !is_numeric($last->fee ?? null) || $last->fee < 0
            || !is_array($last->requirements ?? null) || preg_match('/^[A-Z]{2,8}$/', (string) ($last->prefix ?? '')) !== 1
            || !self::same(array_slice($after, 0, count($old)), $old) || ($old !== [] && count($after) !== count($old) + 1)) {
            self::invalid('Save a document configuration as a new version.');
        }
    }
    /** The exact version a request was made under. */
    public static function configuration(stdClass $doc): stdClass
    {
        foreach (self::versions((string) $doc->typeId) as $version) {
            if ($version->version === $doc->configurationVersion) {
                return $version;
            }
        }
        throw new RuntimeException('VALIDATION: The original document configuration is unavailable.');
    }

    /** The version in force on a date; like catalog() in doc-flow.js. */
    private static function currentConfiguration(string $typeId, string $date): ?stdClass
    {
        $current = null;
        foreach (self::versions($typeId) as $version) {
            if (empty($version->effectiveDate) || $version->effectiveDate <= $date) {
                $current = $version;
            }
        }
        return $current;
    }

    /** @return list<stdClass> oldest first */
    private static function versions(string $typeId): array
    {
        $versions = preg_match('/^[a-z][a-z0-9-]{0,39}$/', $typeId) === 1 ? SharedState::find('documentConfigurations', $typeId) : null;
        return is_array($versions) ? $versions : [];
    }

    /** @return list<stdClass> requirements that apply to these answers */
    private static function applicable(stdClass $type, stdClass $flags): array
    {
        return array_values(array_filter($type->requirements, static fn (stdClass $rule): bool => match ($rule->condition) {
            'Always'           => true,
            'Representative'   => !empty($flags->representative),
            'Newly registered' => !empty($flags->newResident),
            'Rented business'  => !empty($flags->rentedBusiness),
            'Selected purpose' => in_array($flags->purposeCategory ?? null, $rule->purposes ?? [], true),
            default            => false,
        }));
    }

    private static function nextControlNumber(stdClass $type): string
    {
        $series = $type->prefix . '-' . date('Y') . '-';
        $last = Database::one(
            'SELECT MAX(CAST(SUBSTRING(control_number, ?) AS UNSIGNED)) AS n FROM document_requests WHERE LEFT(control_number, ?) = ?',
            [strlen($series) + 1, strlen($series), $series]
        );
        return $series . str_pad((string) ((int) $last['n'] + 1), 6, '0', STR_PAD_LEFT);
    }

    // ---- Table copy ---------------------------------------------------

    /** Copy the main facts into document_requests and evidence_files. */
    public static function sync(stdClass $doc, ?int $staffId, string $action): void
    {
        $existing = Database::one('SELECT request_id, status FROM document_requests WHERE request_ref = ?', [$doc->publicReference]);
        $status = self::TABLE_STATUS[$doc->status];
        $resident = empty($doc->resident) ? null : Resident::findRow((string) $doc->resident);
        $row = [
            'doc_type_id'           => self::typeId($doc),
            'applicant_resident_id' => $resident['resident_id'] ?? null,
            'applicant_name'        => mb_substr($doc->name, 0, 160),
            'applicant_contact'     => mb_substr((string) ($doc->applicant->contact ?? ''), 0, 120) ?: null,
            'purpose'               => mb_substr((string) $doc->purpose, 0, 200),
            'status'                => $status,
            'control_number'        => $doc->ref ?: null,
            'payment_status'        => ['Paid' => 'paid', 'Unpaid' => 'unpaid'][$doc->payment->status] ?? 'exempt',
            'paid_amount'           => $doc->payment->status === 'Paid' ? $doc->payment->amount : null,
            'receipt_no'            => $doc->payment->receipt ?? null,
            'paid_on'               => $doc->payment->status === 'Paid' ? $doc->payment->date : null,
            'payment_note'          => isset($doc->payment->reason) ? mb_substr($doc->payment->reason, 0, 255) : null,
            'revision'              => $doc->revision,
        ];
        $now = date('Y-m-d H:i:s');
        $row += match ($action) {
            'issue'         => ['issue_snapshot' => SharedState::encode($doc->issuance), 'issued_at' => $now, 'issued_by' => $staffId],
            'pay', 'exempt' => ['payment_recorded_by' => $staffId],
            'release'       => ['released_at' => $now, 'released_to' => $doc->releasedTo, 'released_by' => $staffId],
            default         => [],
        };
        if ($existing === null) {
            $row += ['request_ref' => $doc->publicReference, 'shared_key' => $doc->id];
            $id = Database::insert(
                'INSERT INTO document_requests (' . implode(', ', array_keys($row)) . ') VALUES (' . rtrim(str_repeat('?, ', count($row)), ', ') . ')',
                array_values($row)
            );
        } else {
            $id = (int) $existing['request_id'];
            Database::run(
                'UPDATE document_requests SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($row))) . ' WHERE request_id = ?',
                [...array_values($row), $id]
            );
        }
        $last = $doc->history[count($doc->history) - 1];
        if ($status !== ($existing['status'] ?? null)) {
            Database::insert(
                'INSERT INTO request_status_history (request_id, from_status, to_status, reason, changed_by) VALUES (?, ?, ?, ?, ?)',
                [$id, $existing['status'] ?? null, $status, isset($last->reason) ? mb_substr($last->reason, 0, 255) : null, $staffId]
            );
        }
        if ($action === 'verify') {
            foreach ($doc->evidence as $entry) {
                if (isset($entry->file->evidenceId)) {
                    $result = ['Verified' => 'verified', 'Not Accepted' => 'rejected'][$entry->status] ?? 'unverified';
                    Database::run(
                        'UPDATE evidence_files SET verification_status = ?, verified_by = ?, verified_at = NOW()
                          WHERE evidence_id = ? AND owner_id = ? AND verification_status <> ?',
                        [$result, $staffId, $entry->file->evidenceId, $id, $result]
                    );
                }
            }
        }
        AuditLog::record([
            'action'      => 'document.' . $action,
            'record_type' => 'document_request',
            'record_id'   => $doc->publicReference,
            'decision'    => $doc->status,
            'reason'      => $doc->events === [] ? null : ($doc->events[count($doc->events) - 1]->reason ?? null),
        ], $staffId, $staffId === null ? 'public:anonymous' : null);
    }

    private static function typeId(stdClass $doc): int
    {
        $code = self::TYPE_CODES[$doc->typeId] ?? strtoupper(str_replace('-', '_', $doc->typeId));
        $row = Database::one('SELECT doc_type_id FROM document_types WHERE type_code = ?', [$code]);
        return $row !== null ? (int) $row['doc_type_id'] : Database::insert(
            'INSERT INTO document_types (type_code, type_name, fee_amount) VALUES (?, ?, ?)',
            [$code, $doc->type, $doc->fee]
        );
    }

    // ---- Input --------------------------------------------------------

    /** @param list<string> $allowed @param list<string> $required */
    public static function person(mixed $in, array $allowed, array $required): stdClass
    {
        $out = new stdClass();
        foreach ($allowed as $field) {
            $value = is_object($in) ? ($in->{$field} ?? null) : null;
            if ($value !== null) {
                $out->{$field} = self::text($value, 500);
            }
        }
        foreach ($required as $field) {
            if (($out->{$field} ?? '') === '') {
                self::invalid('Complete the required information.');
            }
        }
        if (isset($out->dob) && $out->dob !== '' && (!self::isDate($out->dob) || $out->dob > date('Y-m-d'))) {
            self::invalid('Enter a valid date of birth.');
        }
        return $out;
    }

    /** @return list<stdClass> */
    private static function evidence(mixed $entries, stdClass $type, stdClass $flags): array
    {
        $rules = [];
        foreach (self::applicable($type, $flags) as $rule) {
            if ($rule->kind === 'Evidence') {
                $rules[$rule->id] = $rule;
            }
        }
        $out = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $rule = $rules[$entry->requirement ?? ''] ?? null;
            $method = $entry->method ?? null;
            $kind = self::text($entry->evidenceKind ?? '', 120);
            $attached = in_array($method, ['Upload', 'Camera'], true);
            if ($rule === null || isset($out[$rule->id]) || !in_array($method, $rule->methods, true)
                || ($kind !== '' && !in_array($kind, $rule->acceptedEvidence ?? [], true)) || $attached !== is_object($entry->file ?? null)) {
                self::invalid('Check the selected supporting requirements.');
            }
            $clean = (object) ['requirement' => $rule->id, 'owner' => $rule->id === 'authority' ? 'Representative' : 'Document subject',
                'type' => $rule->label, 'method' => $method,
                'status' => $method === 'Present Later' ? 'Awaiting Physical Presentation' : 'Pending Verification'];
            if ($kind !== '') {
                $clean->evidenceKind = $kind;
            }
            if ($attached) {
                $content = $entry->file->content ?? null;
                if (!is_string($content) || $content === '') {
                    self::invalid('Attach the selected file again.');
                }
                $clean->file = (object) ['name' => self::text($entry->file->name ?? '', 120), 'mime' => self::text($entry->file->mime ?? '', 60),
                    'bytes' => (int) ($entry->file->bytes ?? 0), 'content' => $content];
            }
            $out[$rule->id] = $clean;
        }
        return array_values($out);
    }

    /** Plain text without markup. */
    public static function text(mixed $value, int $max): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (mb_strlen($value) > $max || strpbrk($value, '<>') !== false) {
            self::invalid('Remove the characters < and > and shorten very long answers.');
        }
        return $value;
    }

    private static function match(mixed $value, string $pattern): string
    {
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            self::invalid('The request is incomplete. Review it and submit again.');
        }
        return $value;
    }

    private static function isDate(mixed $value): bool
    {
        $date = is_string($value) ? \DateTime::createFromFormat('!Y-m-d', $value) : false;
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function barangay(): string
    {
        return (string) (Database::one("SELECT setting_value FROM settings WHERE setting_key = 'barangay.name'")['setting_value'] ?? '');
    }

    public static function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Equal content, whatever the key order; null and absent are the same. */
    private static function same(mixed $a, mixed $b): bool
    {
        $canonical = static function (mixed $v) use (&$canonical): mixed {
            if (is_object($v)) {
                $v = array_filter(get_object_vars($v), static fn ($x) => $x !== null);
                ksort($v);
                return (object) array_map($canonical, $v);
            }
            return is_array($v) ? array_map($canonical, $v) : (is_int($v) ? (float) $v : $v);
        };
        // Restricted answers are sealed anew on every save; compare what they contain.
        $plain = static fn (mixed $v): string => FieldVault::reveal(SharedState::encode($canonical($v)), ['resident.view_sensitive', 'resident.view_health']);
        return $plain($a) === $plain($b);
    }

    private static function need(array $staff, string $permission): void
    {
        if (!in_array($permission, $staff['permissions'], true)) {
            throw new RuntimeException('FORBIDDEN: Your account is not allowed to take this action (' . $permission . ').');
        }
    }

    private static function invalid(string $message): never
    {
        throw new RuntimeException('VALIDATION: ' . $message);
    }
}
