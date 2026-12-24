<?php
declare(strict_types=1);
/**
 * PublicRequestController — what residents can do without an account
 * (Bims\Controllers): send a registration or a document request, and track
 * it. Rules live in PublicRegistration and PublicDocument.
 *
 *  GET    /api/public/settings
 *  POST   /api/public/registrations           { visit, requests, pin }
 *  POST   /api/public/documents               { document, pin }
 *  GET    /api/public/requests/{ref}          status only
 *  POST   /api/public/requests/{ref}/verify   { pin } → private access
 *  GET    /api/public/requests/{ref}/private  after verify, 15 minutes
 *  POST   /api/public/requests/{ref}/revise   requested corrections
 *  DELETE /api/public/requests/private        leave private access
 */

namespace Bims\Controllers;

use Bims\Core\Database;
use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\AuditLog;
use Bims\Models\DocumentRecord;
use Bims\Models\PublicDocument;
use Bims\Models\PublicRegistration;
use Bims\Security\RateLimiter;
use Bims\Security\SessionManager;

final class PublicRequestController
{
    private const SESSION = 'private_request';
    private const SESSION_SECONDS = 900;
    /** Generous enough for a shared computer at the barangay hall. */
    private const MAX_PER_HOUR = 60;

    public function settings(Request $req): never
    {
        Response::ok(PublicRegistration::publicSettings());
    }

    public function register(Request $req): never
    {
        $this->countIntake($req);
        $body = $req->jsonObject();
        $this->attempt(static fn () => PublicRegistration::create($body->visit ?? null, $body->requests ?? null, $body->pin ?? null));
        Response::ok(['reference' => $body->visit->id]);
    }

    public function requestDocument(Request $req): never
    {
        $this->countIntake($req);
        $body = $req->jsonObject();
        $this->attempt(static fn () => PublicDocument::create($body->document ?? null, $body->pin ?? null));
        Response::ok(['reference' => $body->document->publicReference]);
    }

    public function status(Request $req, array $params): never
    {
        $ref = $this->reference($req, $params);
        $status = $this->attempt(static fn () => self::model($ref)::status($ref));
        if ($status === null) {
            RateLimiter::recordAccess($ref, $req->clientIp(), false);
            Response::notFound('Not found.');
        }
        Response::ok($status);
    }

    public function verify(Request $req, array $params): never
    {
        $ref = $this->reference($req, $params);
        $ip = $req->clientIp();
        $pin = $req->input('pin');
        if (!is_string($pin) || !PublicRegistration::verifyPin($ref, $pin)) {
            RateLimiter::recordAccess($ref, $ip, false);
            Response::unauthorized('Private access denied.');
        }
        RateLimiter::recordAccess($ref, $ip, true);
        SessionManager::regenerate();
        SessionManager::set(self::SESSION, [
            'ref' => $ref, 'version' => PublicRegistration::accessVersion($ref), 'until' => time() + self::SESSION_SECONDS,
        ]);
        AuditLog::record([
            'action'      => 'request.private_access',
            'record_type' => 'submission',
            'record_id'   => $ref,
            'ip_hash'     => RateLimiter::hashIp($ip),
        ], null, 'public:anonymous');
        Response::ok(['expires_in' => self::SESSION_SECONDS]);
    }

    public function privateView(Request $req, array $params): never
    {
        $ref = $this->privateReference($params);
        Response::ok(self::model($ref)::privateView($ref));
    }

    public function revise(Request $req, array $params): never
    {
        $ref = $this->privateReference($params);
        $body = $req->jsonObject();
        $isDocument = self::model($ref) === PublicDocument::class;
        $this->attempt(static fn () => $isDocument
            ? PublicDocument::revise($ref, $body->values ?? null, $body->revision ?? null)
            : PublicRegistration::revise($ref, (string) ($body->request_id ?? ''), $body->values ?? null, $body->clears ?? null));
        Response::ok(['reference' => $ref, 'status' => $isDocument ? 'Under Review' : 'Resubmitted']);
    }

    public function leave(Request $req): never
    {
        SessionManager::forget(self::SESSION);
        Response::ok(['left' => true]);
    }

    /** @return class-string<PublicDocument|PublicRegistration> */
    private static function model(string $ref): string
    {
        return preg_match(DocumentRecord::REFERENCE, $ref) === 1 ? PublicDocument::class : PublicRegistration::class;
    }

    private function attempt(callable $action): mixed
    {
        try {
            return $action();
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
    }

    private function countIntake(Request $req): void
    {
        $ip = $req->clientIp();
        $sent = Database::one(
            "SELECT COUNT(*) AS n FROM access_attempts
              WHERE request_ref = 'intake' AND ip_hash = ? AND attempted_at > NOW() - INTERVAL 1 HOUR",
            [RateLimiter::hashIp($ip)]
        );
        if ((int) $sent['n'] >= self::MAX_PER_HOUR) {
            Response::tooManyAttempts(3600);
        }
        RateLimiter::recordAccess('intake', $ip, true);
    }

    /** A well-formed reference that is not throttled for this address. */
    private function reference(Request $req, array $params): string
    {
        $ref = strtoupper((string) $params['ref']);
        if (preg_match(PublicRegistration::REFERENCE, $ref) !== 1 && preg_match(DocumentRecord::REFERENCE, $ref) !== 1) {
            Response::notFound('Not found.');
        }
        $wait = RateLimiter::accessBlocked($ref, $req->clientIp());
        if ($wait > 0) {
            Response::tooManyAttempts($wait);
        }
        return $ref;
    }

    private function privateReference(array $params): string
    {
        $access = SessionManager::get(self::SESSION);
        $ref = strtoupper((string) $params['ref']);
        if (!is_array($access) || $access['ref'] !== $ref || $access['until'] <= time()
            || PublicRegistration::accessVersion($ref) !== $access['version']) {
            Response::unauthorized('Open private access again to continue.');
        }
        return $ref;
    }
}
