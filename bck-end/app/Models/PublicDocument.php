<?php
declare(strict_types=1);
/**
 * PublicDocument — document requests as residents see them (Bims\Models):
 * sending one online, its public status, the private view after the PIN, and
 * answering a correction. The request itself follows DocumentRecord.
 *
 * Status wording mirrors publicSummary() in resident-workflow.js; change both
 * together.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\PasswordHasher;
use RuntimeException;
use stdClass;

final class PublicDocument
{
    /** Fields an applicant may correct online; as correctionFields in doc-flow.js. */
    private const CORRECTABLE = ['contact', 'purpose', 'address', 'business', 'businessNature', 'businessLocation'];
    private const LABELS = ['Preparing Document' => 'Preparing', 'Ready for Pickup' => 'Ready for Release'];

    /** Store an online request. Sending the same one again is harmless. */
    public static function create(mixed $in, mixed $pin): void
    {
        if (!is_object($in) || !is_string($pin) || preg_match('/^\d{6}$/', $pin) !== 1) {
            throw new RuntimeException('VALIDATION: The request is incomplete. Review it and submit again.');
        }
        SharedState::write(null, static function () use ($in, $pin): void {
            $existing = self::find((string) ($in->publicReference ?? ''));
            if ($existing !== null && $existing->intentId === ($in->intentId ?? null)) {
                return;
            }
            $doc = DocumentRecord::create($in, null);
            if (SharedState::find('documents', $doc->id) !== null) {
                throw new RuntimeException('VALIDATION: This request could not be saved. Submit it again.');
            }
            DocumentRecord::sync($doc, null, 'submit');
            DocumentRecord::storeFiles($doc);
            SharedState::put('documents', $doc->id, $doc);
            SharedState::put('requestAccess', $doc->publicReference, (object) ['version' => 1], false, PasswordHasher::make($pin));
        });
    }

    public static function find(string $reference): ?stdClass
    {
        if (preg_match(DocumentRecord::REFERENCE, $reference) !== 1) {
            return null;
        }
        $row = Database::one(
            "SELECT sr.record_json FROM document_requests dr
               JOIN shared_records sr ON sr.collection = 'documents' AND sr.record_key = dr.shared_key
              WHERE dr.request_ref = ?",
            [$reference]
        );
        return $row === null ? null : json_decode($row['record_json'], false, 512, JSON_THROW_ON_ERROR);
    }

    /** What anyone holding the reference may see. */
    public static function status(string $reference): ?array
    {
        $doc = self::find($reference);
        if ($doc === null) {
            return null;
        }
        $status = self::LABELS[$doc->status] ?? $doc->status;
        if (isset($doc->invalidation) && $doc->status !== 'Released') {
            $status = 'Unavailable';
        } elseif ($status === 'Ready for Release'
            && (!isset($doc->issuance, $doc->pickup) || DocumentRecord::pending($doc, DocumentRecord::configuration($doc), 'Issuance') !== [])) {
            $status = 'Awaiting Requirements';
        }
        $changed = new \DateTimeImmutable($doc->history[count($doc->history) - 1]->at);
        $out = [
            'reference'  => $reference,
            'type'       => 'Document request',
            'date'       => $doc->date,
            'status'     => $status,
            'statusDate' => $changed->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d'),
            'hasPin'     => true,
        ];
        if ($status === 'Ready for Release') {
            $out['pickupDate'] = $doc->pickup->date;
            $out['pickupGuidance'] = 'Bring your request reference to the barangay hall. Staff will check any remaining requirements before release.';
        }
        return $out;
    }

    /** The applicant's own request, without findings, reasons or staff names. */
    public static function privateView(string $reference): ?array
    {
        $doc = self::find($reference);
        if ($doc === null) {
            return null;
        }
        $out = new stdClass();
        foreach (['id', 'publicReference', 'date', 'name', 'type', 'typeId', 'configurationVersion', 'status', 'channel', 'flags', 'applicant',
                  'subject', 'purpose', 'purok', 'fee', 'revision', 'intake', 'pickup', 'released', 'issued', 'applicantInstructions'] as $field) {
            if (isset($doc->{$field})) {
                $out->{$field} = $doc->{$field};
            }
        }
        $pick = static fn (stdClass $from, array $fields): stdClass => (object) array_intersect_key(get_object_vars($from), array_flip($fields));
        $out->evidence = array_map(static fn (stdClass $e): stdClass => $pick($e, ['requirement', 'type', 'method', 'status', 'evidenceKind', 'file']), $doc->evidence);
        $checks = new stdClass();
        foreach (get_object_vars($doc->review->checks) as $rule => $check) {
            $checks->{$rule} = $pick($check, ['status', 'method', 'originalVerified']);
        }
        $out->review = (object) ['checks' => $checks];
        $out->history = array_map(static fn (stdClass $h): stdClass => $pick($h, ['status', 'at']), $doc->history);
        $out->payment = $pick($doc->payment, ['status']);
        if (isset($doc->correction)) {
            $out->correction = $pick($doc->correction, ['scope', 'instructions', 'officeAssisted']);
        }
        if (isset($doc->issuance)) {
            $out->issuance = $pick($doc->issuance, ['date', 'validityDays']);
        }
        if (isset($doc->invalidation)) {
            $out->invalidation = $pick($doc->invalidation, ['action']);
        }
        return ['document' => $out];
    }

    /** Save the corrections the applicant was asked for and return it to review. */
    public static function revise(string $reference, mixed $values, mixed $expectedRevision): void
    {
        SharedState::write(null, static function () use ($reference, $values, $expectedRevision): void {
            $doc = self::find($reference) ?? throw new RuntimeException('NOT_FOUND: Request not found.');
            if ($doc->status !== 'Needs Correction' || !isset($doc->correction) || $doc->correction->officeAssisted || $doc->revision !== $expectedRevision) {
                throw new RuntimeException('VALIDATION: This online correction is no longer available.');
            }
            $type = DocumentRecord::configuration($doc);
            $changes = new stdClass();
            foreach (is_object($values) ? get_object_vars($values) : [] as $field => $value) {
                $value = DocumentRecord::text($value, 500);
                if (!in_array($field, $doc->correction->scope, true) || !in_array($field, self::CORRECTABLE, true) || $value === '') {
                    throw new RuntimeException('VALIDATION: Enter only the requested corrections.');
                }
                if ($value !== ($doc->applicant->{$field} ?? '')) {
                    $changes->{$field} = $value;
                }
            }
            if (get_object_vars($changes) === []) {
                throw new RuntimeException('VALIDATION: Enter at least one changed value.');
            }
            $doc->applicant = DocumentRecord::person((object) array_merge((array) $doc->applicant, (array) $changes), $type->allowedFields, $type->requiredFields);
            foreach ($type->requirements as $rule) {
                if ($rule->kind === 'Information' && isset($changes->{$rule->field})) {
                    unset($doc->review->checks->{$rule->id});
                }
            }
            $at = DocumentRecord::now();
            $by = 'Requester (private tracking)';
            $doc->completedCorrection = $doc->correction;
            $doc->revisions = [...($doc->revisions ?? []), (object) ['at' => $at, 'scope' => $doc->correction->scope, 'changes' => $changes]];
            unset($doc->correction, $doc->applicantInstructions);
            $doc->purpose = $doc->applicant->purpose ?? '';
            $doc->status = 'Under Review';
            $doc->revision++;
            $doc->history[] = (object) ['status' => 'Under Review', 'at' => $at, 'by' => $by];
            $doc->events[] = (object) ['action' => 'correction submitted', 'at' => $at, 'date' => date('Y-m-d'), 'by' => $by];
            DocumentRecord::sync($doc, null, 'correct');
            SharedState::put('documents', $doc->id, $doc);
        });
    }
}
