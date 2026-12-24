<?php
declare(strict_types=1);
/**
 * EvidenceFile — private files sent with registrations and document requests
 * (Bims\Models).
 *
 * The bytes are in storage/uploads and each file has an evidence_files row.
 * The shared record keeps only {name, mime, bytes, evidenceId}. A file is
 * always opened through the record it belongs to, and SharedState refuses
 * saves that add, swap or remove one (sameFiles), so a record can never be
 * used to open somebody else's file.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\FileGuard;
use RuntimeException;
use stdClass;

final class EvidenceFile
{
    /** Files written during the current save; removed if it fails. @var list<string> */
    private static array $new = [];

    /**
     * Check and store one file.
     * @param string|null $ownerKey reference of the submission it belongs to
     * @return stdClass what the shared record keeps
     */
    public static function store(string $ownerType, int $ownerId, ?string $ownerKey, string $kind, string $name, string $content): stdClass
    {
        try {
            $stored = FileGuard::storeBytes(['name' => $name, 'content' => $content], $ownerType);
        } catch (RuntimeException $e) {
            throw new RuntimeException('VALIDATION: ' . $e->getMessage());
        }
        self::$new[] = $stored['stored_path'];
        $id = Database::insert(
            'INSERT INTO evidence_files (owner_type, owner_id, owner_key, purpose, evidence_type, availability, stored_path,
                                         original_name, mime_type, size_bytes, sha256, verification_status)
             VALUES (?, ?, ?, ?, ?, "attached", ?, ?, ?, ?, ?, "unverified")',
            [$ownerType, $ownerId, $ownerKey, $ownerType, mb_substr($kind, 0, 60), $stored['stored_path'], $name,
             $stored['mime_type'], $stored['size_bytes'], $stored['sha256']]
        );
        return (object) ['name' => $name, 'mime' => $stored['mime_type'], 'bytes' => $stored['size_bytes'], 'evidenceId' => $id];
    }

    /** End of a save: keep the new files, or remove them when it failed. */
    public static function finish(bool $saved): void
    {
        foreach ($saved ? [] : self::$new as $path) {
            $file = FileGuard::resolve($path);
            if ($file !== null) {
                @unlink($file);
            }
        }
        self::$new = [];
    }

    /** Every document entry of a submission or of its visit. @return list<stdClass> */
    public static function entries(?stdClass $item): array
    {
        $list = [
            $item->supportingDocument ?? null, ...(array) ($item->additionalSupportingDocuments ?? []),
            $item->householdEvidence ?? null, ...(array) ($item->additionalHouseholdEvidence ?? []),
            $item->housePhoto ?? null,
        ];
        return array_values(array_filter($list, 'is_object'));
    }

    /** Whether two versions of a record have exactly the same files. */
    public static function sameFiles(?stdClass $before, stdClass $after): bool
    {
        $files = static function (?stdClass $item): array {
            $out = [];
            foreach (self::entries($item) as $entry) {
                if (isset($entry->file)) {
                    $out[] = ($entry->id ?? '') . '=' . ($entry->file->evidenceId ?? '');
                }
            }
            sort($out);
            return $out;
        };
        $kept = $files($before);
        return $kept === $files($after) && ($kept === [] || ($before->group ?? '') === ($after->group ?? ''));
    }

    /** Copy changed review results into evidence_files. */
    public static function syncReview(?stdClass $before, stdClass $after, int $staffId): void
    {
        $old = [];
        foreach (self::entries($before) as $entry) {
            $old[$entry->id ?? ''] = $entry->status ?? '';
        }
        foreach (self::entries($after) as $entry) {
            if (isset($entry->file->evidenceId) && ($entry->status ?? '') !== ($old[$entry->id ?? ''] ?? '')) {
                Database::run(
                    'UPDATE evidence_files SET verification_status = ?, verified_by = ?, verified_at = NOW() WHERE evidence_id = ?',
                    [['Verified' => 'verified', 'Invalid' => 'rejected'][$entry->status] ?? 'unverified', $staffId, $entry->file->evidenceId]
                );
            }
        }
    }

    /**
     * The file of one document entry of a submission, or null.
     * The caller has checked the reader's permissions.
     * @param bool $guarded whether minors must stay hidden from the reader
     */
    public static function forSubmission(string $requestId, string $entryId, bool $guarded): ?array
    {
        $item = SharedState::find('requests', $requestId);
        $visit = isset($item->group) ? SharedState::find('visits', (string) $item->group) : null;
        if ($item === null || ($guarded && (\Bims\Security\MinorGuard::hides('requests', $item) || \Bims\Security\MinorGuard::hides('visits', $visit)))) {
            return null;
        }
        foreach ([...self::entries($item), ...self::entries($visit)] as $entry) {
            if (($entry->id ?? null) === $entryId && isset($entry->file->evidenceId)) {
                return Database::one(
                    'SELECT evidence_id, stored_path, original_name, mime_type FROM evidence_files
                      WHERE evidence_id = ? AND owner_type = "submission" AND owner_key = ? AND retention_state = "active"',
                    [$entry->file->evidenceId, $item->group]
                );
            }
        }
        return null;
    }
}
