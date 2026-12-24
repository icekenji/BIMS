<?php
declare(strict_types=1);
/**
 * EvidenceController — opening private files (Bims\Controllers). Files are
 * stored and reviewed with the record they belong to; see EvidenceFile and
 * DocumentRecord. Every opening is written to evidence_access_log.
 *
 *  GET /api/evidence/{id}/file                    file of a document request:
 *      evidence.view, or evidence.download with ?download=1
 *  GET /api/submissions/{id}/files/{document}     file of a registration:
 *      the same, and submission.decide, because these are mostly IDs
 */

namespace Bims\Controllers;

use Bims\Core\Database;
use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\EvidenceFile;
use Bims\Models\SharedState;
use Bims\Security\AuthManager;
use Bims\Security\FileGuard;
use Bims\Security\MinorGuard;
use Bims\Security\RateLimiter;

final class EvidenceController
{
    public function file(Request $req, array $params): never
    {
        [$staff, $download] = $this->reader($req);
        $row = Database::one(
            'SELECT ef.evidence_id, ef.stored_path, ef.original_name, ef.mime_type, dr.shared_key
               FROM evidence_files ef JOIN document_requests dr ON dr.request_id = ef.owner_id
              WHERE ef.evidence_id = ? AND ef.owner_type = "document_request" AND ef.retention_state = "active"',
            [(int) $params['id']]
        );
        if ($row !== null && MinorGuard::appliesTo($staff['permissions'])
            && MinorGuard::hides('documents', SharedState::find('documents', (string) $row['shared_key']))) {
            $row = null;
        }
        $this->send($req, $staff, $row, $download);
    }

    public function submission(Request $req, array $params): never
    {
        AuthManager::requirePermission('submission.decide');
        [$staff, $download] = $this->reader($req);
        $row = EvidenceFile::forSubmission((string) $params['id'], (string) $params['document'], MinorGuard::appliesTo($staff['permissions']));
        $this->send($req, $staff, $row, $download);
    }

    /** @return array{0:array,1:bool} staff member and whether this is a download */
    private function reader(Request $req): array
    {
        $download = $req->query('download') === '1';
        return [AuthManager::requirePermission($download ? 'evidence.download' : 'evidence.view'), $download];
    }

    private function send(Request $req, array $staff, ?array $row, bool $download): never
    {
        $path = $row === null || $row['stored_path'] === null ? null : FileGuard::resolve($row['stored_path']);
        if ($path === null) {
            Response::notFound('File not found.');
        }
        Database::insert(
            'INSERT INTO evidence_access_log (evidence_id, staff_id, action, ip_hash) VALUES (?, ?, ?, ?)',
            [$row['evidence_id'], $staff['staff_id'], $download ? 'download' : 'preview', RateLimiter::hashIp($req->clientIp())]
        );
        Response::file($path, $row['mime_type'], (string) $row['original_name'], $download);
    }
}
