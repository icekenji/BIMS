<?php
declare(strict_types=1);
/**
 * BIMS front controller (public/index.php).
 *
 * Request pipeline (doc 07 — enforce before business logic):
 *   1. autoload + config
 *   2. security headers (CSP, anti-clickjacking, nosniff)
 *   3. hardened session boot (HttpOnly/Lax cookie, idle timeout, UA bind)
 *   4. CSRF enforcement on all unsafe methods except login
 *      (login is protected by DB rate-limiting + account lockout instead;
 *       the login response returns the session's CSRF token)
 *   5. router dispatch to controllers
 */

require dirname(__DIR__) . '/autoload.php';

Bims\Core\ErrorLog::register();

use Bims\Config\Config;
use Bims\Controllers\AuditController;
use Bims\Controllers\AuthController;
use Bims\Controllers\BackupController;
use Bims\Controllers\BlotterController;
use Bims\Controllers\EvidenceController;
use Bims\Controllers\ImportController;
use Bims\Controllers\PublicRequestController;
use Bims\Controllers\ResidentController;
use Bims\Controllers\SharedStateController;
use Bims\Controllers\StaffController;
use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Core\Router;
use Bims\Health\HealthController;
use Bims\Security\CSRF;
use Bims\Security\SecurityHeaders;
use Bims\Security\SessionManager;

Config::load(dirname(__DIR__) . '/.env');

SecurityHeaders::send();
if (Bims\Backup\Restore::running()) {
    Response::unavailable('A backup is being restored. Try again in a few minutes.');
}
SessionManager::boot();

$req = new Request();

// CSRF on state-changing methods. Login is exempt: an anonymous caller has
// no session token yet, and brute-force is already throttled + locked out.
$unsafe = in_array($req->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
// Public forms have no staff session to protect; their cookie is SameSite=Lax.
$publicForm = preg_match('#^api/public/(registrations|documents|requests/[A-Z0-9-]+(/[a-z]+)?)$#i', $req->path()) === 1;
if ($unsafe && !$publicForm && $req->path() !== 'api/auth/login') {
    CSRF::enforce($req);
}

$router = new Router();
$router->get('api/health', HealthController::class, 'status');
$router->get('api/system/status', HealthController::class, 'system');
$router->get('api/backups', BackupController::class, 'list');
$router->post('api/backups', BackupController::class, 'create');
$router->post('api/backups/schedule', BackupController::class, 'schedule');
$router->post('api/backups/restore', BackupController::class, 'restore');
$router->get('api/audit', AuditController::class, 'list');
$router->get('api/audit/verify', AuditController::class, 'verify');

// Auth
$router->post('api/auth/login', AuthController::class, 'login');
$router->get('api/auth/me', AuthController::class, 'me');
$router->post('api/auth/password', AuthController::class, 'rotatePassword');
$router->post('api/auth/two-step', AuthController::class, 'twoStep');
$router->post('api/auth/two-step/setup', AuthController::class, 'twoStepSetup');
$router->post('api/auth/two-step/confirm', AuthController::class, 'twoStepConfirm');
$router->post('api/auth/two-step/codes', AuthController::class, 'newBackupCodes');
$router->post('api/auth/logout', AuthController::class, 'logout');

// Staff accounts
$router->get('api/staff', StaffController::class, 'list');
$router->post('api/staff', StaffController::class, 'create');
$router->post('api/staff/{id}', StaffController::class, 'update');
$router->post('api/staff/{id}/password', StaffController::class, 'resetPassword');
$router->post('api/staff/{id}/two-step-reset', StaffController::class, 'resetTwoStep');

// Residents
$router->get('api/residents', ResidentController::class, 'list');

$router->get('api/evidence/{id}/file', EvidenceController::class, 'file');
$router->get('api/submissions/{id}/files/{document}', EvidenceController::class, 'submission');

// Blotter
$router->get('api/blotter', BlotterController::class, 'list');
$router->post('api/blotter', BlotterController::class, 'create');
$router->get('api/blotter/{id}', BlotterController::class, 'show');
$router->post('api/blotter/{id}/actions', BlotterController::class, 'act');
$router->post('api/blotter/{id}/files', BlotterController::class, 'attach');
$router->get('api/blotter/{id}/files/{file}', BlotterController::class, 'file');
$router->post('api/blotter/{id}/print', BlotterController::class, 'printed');

// Imported files
$router->get('api/imports/{batch}/undo', ImportController::class, 'preview');
$router->post('api/imports/{batch}/undo', ImportController::class, 'undo');

// Shared staff data and public requests
$router->get('api/shared/state', SharedStateController::class, 'get');
$router->post('api/shared/changes', SharedStateController::class, 'save');
$router->get('api/public/settings', PublicRequestController::class, 'settings');
$router->post('api/public/registrations', PublicRequestController::class, 'register');
$router->post('api/public/documents', PublicRequestController::class, 'requestDocument');
$router->add('DELETE', 'api/public/requests/private', PublicRequestController::class, 'leave');
$router->get('api/public/requests/{ref}', PublicRequestController::class, 'status');
$router->post('api/public/requests/{ref}/verify', PublicRequestController::class, 'verify');
$router->get('api/public/requests/{ref}/private', PublicRequestController::class, 'privateView');
$router->post('api/public/requests/{ref}/revise', PublicRequestController::class, 'revise');

try {
    $router->dispatch($req);
} catch (\Throwable $e) {
    Response::serverError($e);
}
