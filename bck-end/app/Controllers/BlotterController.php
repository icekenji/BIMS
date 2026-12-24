<?php
declare(strict_types=1);
/**
 * BlotterController — incident and mediation records (Bims\Controllers).
 * Access and rules live in Bims\Models\BlotterCase.
 *
 *  GET  /api/blotter
 *  POST /api/blotter                       { category, date, time, purok, location, narrative, confidential, parties }
 *  GET  /api/blotter/{id}                  logged
 *  POST /api/blotter/{id}/actions          { action, revision, ... }
 *  POST /api/blotter/{id}/files            { name, content (base64), label }
 *  GET  /api/blotter/{id}/files/{file}     logged
 *  POST /api/blotter/{id}/print            logs that the record was printed
 */

namespace Bims\Controllers;

use Bims\Core\Database;
use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\AuditLog;
use Bims\Models\BlotterCase;
use Bims\Security\AuthManager;
use Bims\Security\FileGuard;
use Bims\Security\RateLimiter;

final class BlotterController
{
    public function list(Request $req): never
    {
        $staff = $this->staff();
        $cases = $this->attempt(static fn (): array => BlotterCase::all($staff));
        Response::ok([
            'cases'         => $cases,
            'categories'    => BlotterCase::CATEGORIES,
            'no_mediation'  => BlotterCase::NO_MEDIATION,
            'close_reasons' => BlotterCase::CLOSE_REASONS,
            'officers'      => in_array('blotter.manage', $staff['permissions'], true) ? BlotterCase::officers() : [],
        ]);
    }

    public function create(Request $req): never
    {
        $staff = $this->staff();
        Response::ok($this->attempt(static fn (): array => BlotterCase::create($staff, $req->jsonBody())));
    }

    public function show(Request $req, array $params): never
    {
        $staff = $this->staff();
        $case = $this->attempt(static fn (): array => BlotterCase::find($staff, (int) $params['id']));
        $this->logAccess($req, $staff, 'blotter.open', $case['case_no']);
        Response::ok($case);
    }

    public function act(Request $req, array $params): never
    {
        $staff = $this->staff();
        $body = $req->jsonBody();
        $revision = $this->attempt(static fn (): int => BlotterCase::act(
            $staff, (int) $params['id'], (string) ($body['action'] ?? ''), (int) ($body['revision'] ?? 0), $body
        ));
        Response::ok(['revision' => $revision]);
    }

    public function attach(Request $req, array $params): never
    {
        $staff = $this->staff();
        Response::ok(['file_id' => $this->attempt(static fn (): int => BlotterCase::attach($staff, (int) $params['id'], $req->jsonBody()))]);
    }

    public function file(Request $req, array $params): never
    {
        $staff = $this->staff();
        $file = $this->attempt(static fn (): array => BlotterCase::file($staff, (int) $params['id'], (int) $params['file']));
        $path = FileGuard::resolve($file['stored_path']);
        if ($path === null) {
            Response::notFound('File not found.');
        }
        Database::insert(
            'INSERT INTO evidence_access_log (evidence_id, staff_id, action, ip_hash) VALUES (?, ?, "preview", ?)',
            [$file['evidence_id'], $staff['staff_id'], RateLimiter::hashIp($req->clientIp())]
        );
        Response::file($path, $file['mime_type'], (string) $file['original_name'], false);
    }

    public function printed(Request $req, array $params): never
    {
        $staff = $this->staff();
        $case = $this->attempt(static fn (): array => BlotterCase::find($staff, (int) $params['id']));
        $this->logAccess($req, $staff, 'blotter.print', $case['case_no']);
        Response::ok(['logged' => true]);
    }

    private function logAccess(Request $req, array $staff, string $action, string $number): void
    {
        AuditLog::record([
            'action' => $action, 'record_type' => 'blotter', 'record_id' => $number, 'ip_hash' => RateLimiter::hashIp($req->clientIp()),
        ], (int) $staff['staff_id'], $staff['username']);
    }

    private function staff(): array
    {
        return AuthManager::currentStaff() ?? Response::unauthorized('Not authenticated.');
    }

    private function attempt(callable $action): mixed
    {
        try {
            return $action();
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
    }
}
