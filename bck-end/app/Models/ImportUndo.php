<?php
declare(strict_types=1);
/**
 * ImportUndo — takes back one imported file (Bims\Models).
 *
 *  - A row that was not approved, or only linked to an existing resident, is closed.
 *  - A resident the import created is archived, if nobody changed or used the record since.
 *  - Anything else is kept, with the reason: undoing it would lose later work.
 *
 * Nothing is erased. The rows stay as rejected entries and can be imported again.
 * What an approval did is read from the protected audit log, not from the pages.
 */

namespace Bims\Models;

use Bims\Core\Database;
use RuntimeException;
use stdClass;

final class ImportUndo
{
    /** Collections that show a record is in use, as people know them. */
    private const PLACES = ['households' => 'a household', 'families' => 'a family', 'dwellings' => 'a dwelling', 'occupancies' => 'a dwelling', 'businesses' => 'a business',
        'lifeEvents' => 'a life event', 'documents' => 'a document request', 'censusLedger' => 'the Census', 'censusYears' => 'the Census', 'visits' => 'a visit',
        'requests' => 'another submission', 'identityMerges' => 'a merge of duplicates', 'aliases' => 'a merge of duplicates', 'membershipHistory' => 'a household'];

    /**
     * What an undo would do now.
     * @return array{batch:string, undo:list<array{id:string,line:?int,resident:?string}>, residents:list<string>, keep:list<array{id:string,line:?int,resident:?string,reason:string}>}
     */
    public static function preview(string $batch): array
    {
        [$rows, $undo, $created, $kept] = self::plan($batch);
        $row = static fn (stdClass $item): array => ['id' => $item->id, 'line' => is_int($item->source->line ?? null) ? $item->source->line : null, 'resident' => $item->residentId ?? null];
        return [
            'batch'     => $batch,
            'undo'      => array_map(static fn (string $id): array => $row($rows[$id]), $undo),
            'residents' => $created,
            'keep'      => array_map(static fn (string $id): array => $row($rows[$id]) + ['reason' => $kept[$id]], array_keys($kept)),
        ];
    }

    /**
     * @param int $expected rows the person was shown; refused when it is different by now
     * @return array{rows:int, residents:int, kept:int}
     */
    public static function run(array $staff, string $batch, string $reason, int $expected): array
    {
        $result = [];
        SharedState::write(null, static function () use ($staff, $batch, $reason, $expected, &$result): void {
            [$rows, $undo, $created, $kept] = self::plan($batch);
            if (count($undo) !== $expected) {
                throw new RuntimeException('CONFLICT: This import changed in the meantime. Look at it again before undoing it.');
            }
            if ($undo === []) {
                throw new RuntimeException('VALIDATION: Nothing in this import can be undone.');
            }
            $id = (int) $staff['staff_id'];
            $at = gmdate('Y-m-d\TH:i:s.000\Z');
            $by = ['reviewer' => $staff['full_name'], 'reviewAccountId' => "STAFF-$id"];
            foreach ($undo as $key) {
                $item = $rows[$key];
                $item->importUndone = (object) (['at' => $at, 'previousStatus' => $item->status, 'residentId' => $item->residentId ?? null] + $by);
                unset($item->residentId, $item->reviewedResidentId);
                $item->history = [...($item->history ?? []), (object) (['status' => 'Rejected', 'action' => 'Import undone', 'reason' => $reason, 'date' => date('Y-m-d'), 'at' => $at] + $by)];
                foreach (['status' => 'Rejected', 'reason' => $reason, 'reviewed' => date('Y-m-d'), 'reviewedAt' => $at] + $by as $field => $value) {
                    $item->{$field} = $value;
                }
                SharedState::put('requests', $key, $item);
            }
            foreach ($created as $ref) {
                $record = SharedState::find('records', $ref);
                foreach (['status' => 'Archived', 'importUndone' => $batch, 'updated' => date('Y-m-d'), 'updatedAt' => $at, 'updatedBy' => $staff['full_name']] as $field => $value) {
                    $record->{$field} = $value;
                }
                SharedState::put('records', $ref, $record);
                Resident::syncRecord($ref, $record, Resident::findRow($ref), $id);
            }
            $result = ['rows' => count($undo), 'residents' => count($created), 'kept' => count($kept)];
            $entry = SharedState::find('batches', $batch);
            $entry->undone = (object) (['at' => $at, 'reason' => $reason, 'by' => $staff['full_name']] + $result);
            SharedState::put('batches', $batch, $entry);
            SharedState::put('audit', bin2hex(random_bytes(12)), (object) ['t' => $at, 'user' => $staff['full_name'], 'staffId' => "STAFF-$id", 'action' => 'Import undone', 'record' => $batch,
                'reason' => $reason, 'residentId' => '', 'result' => 'Recorded', 'ip' => '—', 'kind' => 'edit'], true);
            AuditLog::record(['action' => 'import.undo', 'record_type' => 'import', 'record_id' => $batch, 'reason' => $reason,
                'change_detail' => ['rows' => $undo, 'residents' => $created, 'kept' => array_keys($kept)]], $id, $staff['username']);
        });
        return $result;
    }

    /** @return array{0:array<string,stdClass>,1:list<string>,2:list<string>,3:array<string,string>} rows by ID, rows to undo, residents to archive, rows to keep and why */
    private static function plan(string $batch): array
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,79}$/', $batch) !== 1 || SharedState::find('batches', $batch) === null) {
            throw new RuntimeException('NOT_FOUND: import');
        }
        $rows = $created = $kept = $names = [];
        foreach (SharedState::items('requests') as $item) {
            if (($item->source->channel ?? '') === 'Migration' && ($item->source->batch ?? '') === $batch && !isset($item->importUndone)) {
                $rows[$item->id] = $item;
                $names[$item->id] = $names[$item->residentId ?? $item->id] = true;
            }
        }
        $used = self::uses($names, $rows);
        foreach ($rows as $id => $item) {
            $ref = (string) ($item->residentId ?? '');
            if (isset($used[$id])) {
                $kept[$id] = 'This row is part of ' . $used[$id] . '.';
            } elseif ($item->status !== 'Approved') {
                if ($ref !== '') {
                    $kept[$id] = 'The review of this row is partly done. Finish it first.';
                }
            } elseif (($effect = self::effect($id, $ref)) === 'created') {
                $created[$ref] = true;
                $why = self::inUse($ref, $used);
                if ($why !== null) {
                    $kept[$id] = $why;
                }
            } elseif ($effect !== 'linked') {
                $kept[$id] = $effect === 'updated' ? 'This row changed the details of an existing resident. Correct that record instead.' : 'What this approval changed is not in the audit log.';
            }
        }
        // A resident stays while any row that belongs to them stays, and then so do the rows that made them.
        foreach (array_keys($kept) as $id) {
            $ref = (string) ($rows[$id]->residentId ?? '');
            if (!isset($created[$ref])) {
                continue;
            }
            unset($created[$ref]);
            foreach ($rows as $other => $item) {
                if (($item->residentId ?? '') === $ref) {
                    $kept[$other] ??= $kept[$id];
                }
            }
        }
        return [$rows, array_values(array_map('strval', array_diff(array_keys($rows), array_keys($kept)))), array_map('strval', array_keys($created)), $kept];
    }

    /** What approving a row did to its resident: 'created', 'updated', 'linked', or 'unknown'. */
    private static function effect(string $request, string $ref): string
    {
        $decided = Database::one("SELECT MAX(audit_id) AS id FROM audit_log WHERE record_type = 'submission' AND record_id = ? AND action = 'submission.decide' AND decision LIKE '%Approved'", [$request])['id'];
        if ($decided === null) {
            return 'unknown';
        }
        // Everything written in one save lies between two shared.save entries.
        $from = (int) Database::one("SELECT COALESCE(MAX(audit_id), 0) AS id FROM audit_log WHERE action = 'shared.save' AND audit_id < ?", [$decided])['id'];
        $to = Database::one("SELECT MIN(audit_id) AS id FROM audit_log WHERE action = 'shared.save' AND audit_id > ?", [$decided])['id'];
        if ($to === null) {
            return 'unknown';
        }
        $actions = array_column(Database::all("SELECT action FROM audit_log WHERE record_type = 'resident' AND record_id = ? AND audit_id > ? AND audit_id < ?", [$ref, $from, $to]), 'action');
        return in_array('resident.create', $actions, true) ? 'created' : ($actions === [] ? 'linked' : 'updated');
    }

    /** Why a resident made by the import must stay, or null. @param array<string,string> $used */
    private static function inUse(string $ref, array $used): ?string
    {
        if (isset($used[$ref])) {
            return 'The resident is already in ' . $used[$ref] . '.';
        }
        $record = SharedState::find('records', $ref);
        $row = Resident::findRow($ref);
        if ($record === null || $row === null || ($record->status ?? '') !== 'Verified' || ($record->household ?? '') !== ''
            || Database::one("SELECT 1 FROM audit_log WHERE record_type = 'resident' AND record_id = ? AND action = 'resident.update' LIMIT 1", [$ref]) !== null) {
            return 'The resident record was changed after the import.';
        }
        if (Database::one('SELECT 1 FROM blotter_parties WHERE resident_id = ? LIMIT 1', [$row['resident_id']]) !== null) {
            return 'The resident is already in a blotter case.';
        }
        return null;
    }

    /**
     * Where else these IDs appear.
     * @param array<string,true> $names @param array<string,stdClass> $rows
     * @return array<string,string> ID => place
     */
    private static function uses(array $names, array $rows): array
    {
        $found = [];
        if ($names === []) {
            return $found;
        }
        foreach (Database::run("SELECT collection, record_key, record_json FROM shared_records WHERE collection NOT IN ('audit', 'batches', 'requestAccess', 'users', 'documentConfigurations')") as $row) {
            if (($row['collection'] === 'requests' && isset($rows[$row['record_key']])) || ($row['collection'] === 'records' && isset($names[$row['record_key']]))) {
                continue; // the import itself
            }
            preg_match_all('/"([A-Za-z0-9][A-Za-z0-9._:\-]{0,79})"/', $row['record_json'], $match);
            foreach ([...$match[1], $row['record_key']] as $text) {
                if (isset($names[$text])) {
                    $found[$text] ??= self::PLACES[$row['collection']] ?? 'another record';
                }
            }
        }
        return $found;
    }
}
