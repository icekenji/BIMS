<?php
declare(strict_types=1);
/**
 * AuthController — login / logout / me / password rotate (Bims\Controllers).
 *
 * Maps doc-03 error codes:
 *   AUTH_LOCKED → 429 (Retry-After), AUTH_FAILED → 401,
 *   FORBIDDEN   → 403, VALIDATION  → 422.
 */

namespace Bims\Controllers;

use Bims\Core\Database;
use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\AuditLog;
use Bims\Security\AuthManager;
use Bims\Security\RBAC;
use Bims\Security\RateLimiter;
use Bims\Security\TwoStep;
use Bims\Security\Validator;

final class AuthController
{
    public function login(Request $req): never
    {
        $body = $req->jsonBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($username === '' || $password === '') {
            Response::unprocessable('AUTH_FAILED: Username and password are required.', ['fields' => ['username' => 'required', 'password' => 'required']]);
        }

        if (mb_strlen($username) > 64) { // longer than any account name
            Response::unauthorized(AuthManager::FAILED);
        }

        $ip = $req->clientIp();
        try {
            $role = $body['role'] ?? null;
            $staff = AuthManager::login($username, $password, $ip, $role === null ? null : (is_string($role) ? $role : ''));
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            // People sometimes type their password in the username box; never keep that.
            $known = Database::one('SELECT username FROM staff_accounts WHERE username = ?', [$username]);
            $label = 'staff:' . ($known['username'] ?? '?');
            if (str_starts_with($msg, 'AUTH_LOCKED')) {
                AuditLog::record([
                    'action'    => 'auth.login',
                    'decision'  => 'locked',
                    'outcome'   => 'denied',
                    'ip_hash'   => RateLimiter::hashIp($ip),
                    'request_ref' => null,
                ], null, $label);
                Response::tooManyAttempts(max(1, (int) substr($msg, strlen('AUTH_LOCKED: '))));
            }
            AuditLog::record([
                'action'    => 'auth.login',
                'decision'  => $msg === 'AUTH_FAILED: role' ? 'wrong_role' : 'failed', // only the audit log tells
                'outcome'   => 'denied',
                'ip_hash'   => RateLimiter::hashIp($ip),
                'request_ref' => null,
            ], null, $label);
            Response::unauthorized(AuthManager::FAILED);
        }

        // must_rotate: session is granted but restricted — only the
        // password endpoint is usable until a new password is set.
        $restricted = (int) ($staff['must_rotate'] ?? 0) === 1;
        AuditLog::record([
            'action'    => 'auth.login',
            'record_type' => 'staff',
            'record_id' => (int) $staff['staff_id'],
            'decision'  => $staff['two_step'] !== 'ok' ? 'password_only' : ($restricted ? 'restricted_must_rotate' : 'granted'),
            'outcome'   => 'success',
            'ip_hash'   => RateLimiter::hashIp($ip),
        ], (int) $staff['staff_id'], $staff['username']);

        Response::ok($this->account($staff));
    }

    /** What the sign-in page needs to know: who this is, and which step comes next. */
    private function account(array $staff): array
    {
        // A password alone does not show whose account this is or what it may do.
        $known = $staff['two_step'] === 'ok';
        return [
            'staff_id'   => $known ? (int) $staff['staff_id'] : null,
            'username'   => $staff['username'],
            'full_name'  => $known ? $staff['full_name'] : null,
            'roles'      => $known ? RBAC::rolesForStaff((int) $staff['staff_id']) : [],
            'permissions' => $staff['permissions'],
            'must_rotate' => (int) ($staff['must_rotate'] ?? 0) === 1,
            'two_step'   => $staff['two_step'],
            'csrf'       => \Bims\Security\CSRF::token(),
        ] + ($known && TwoStep::required() && TwoStep::enrolled((int) $staff['staff_id']) ? ['backup_codes_left' => TwoStep::backupCodesLeft((int) $staff['staff_id'])] : []);
    }

    /** POST /api/auth/two-step { code } — from the app, or a backup code. */
    public function twoStep(Request $req): never
    {
        $staff = $this->waitingFor('code');
        $how = $this->tryCode($staff, static fn (): string => TwoStep::verify($staff, (string) $req->input('code', ''), $req->clientIp()));
        AuthManager::completeSecondStep((int) $staff['staff_id']);
        AuditLog::record(['action' => 'auth.two_step', 'record_type' => 'staff', 'record_id' => (int) $staff['staff_id'], 'decision' => $how === 'backup' ? 'backup_code' : 'code'], (int) $staff['staff_id'], $staff['username']);
        Response::ok($this->account(AuthManager::currentStaff()) + ['used_backup_code' => $how === 'backup']);
    }

    /** POST /api/auth/two-step/setup — a new key for the authenticator app. */
    public function twoStepSetup(Request $req): never
    {
        $staff = $this->waitingFor('setup');
        try {
            Response::ok(TwoStep::begin($staff));
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
    }

    /** POST /api/auth/two-step/confirm { code } — the first code connects the app. */
    public function twoStepConfirm(Request $req): never
    {
        $staff = $this->waitingFor('setup');
        $codes = $this->tryCode($staff, static fn (): array => TwoStep::confirm($staff, (string) $req->input('code', ''), $req->clientIp()));
        AuthManager::completeSecondStep((int) $staff['staff_id']);
        AuditLog::record(['action' => 'auth.two_step', 'record_type' => 'staff', 'record_id' => (int) $staff['staff_id'], 'decision' => 'connected'], (int) $staff['staff_id'], $staff['username']);
        Response::ok($this->account(AuthManager::currentStaff()) + ['backup_codes' => $codes]);
    }

    /** POST /api/auth/two-step/codes { password } — ten new backup codes; the earlier ones stop working. */
    public function newBackupCodes(Request $req): never
    {
        $staff = AuthManager::currentStaff();
        if ($staff === null) {
            Response::unauthorized('Not authenticated.');
        }
        $id = (int) $staff['staff_id'];
        if ($staff['two_step'] !== 'ok' || (int) ($staff['must_rotate'] ?? 0) === 1 || !TwoStep::required() || !TwoStep::enrolled($id)) {
            Response::conflict('Connect an authenticator app first.');
        }
        $password = $req->input('password');
        try {
            AuthManager::confirmPassword($staff, is_string($password) ? $password : '', $req->clientIp());
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        $codes = TwoStep::newBackupCodes($id);
        AuditLog::record(['action' => 'auth.two_step', 'record_type' => 'staff', 'record_id' => $id, 'decision' => 'new_codes'], $id, $staff['username']);
        Response::ok(['backup_codes' => $codes]);
    }

    /** The signed-in account, if this is the step it has to do now. */
    private function waitingFor(string $step): array
    {
        $staff = AuthManager::currentStaff();
        if ($staff === null) {
            Response::unauthorized('Sign in again to continue.');
        }
        if ($staff['two_step'] !== $step || ($step === 'setup' && (int) $staff['must_rotate'] === 1)) {
            Response::conflict('This step is not needed now. Sign in again.');
        }
        return $staff;
    }

    private function tryCode(array $staff, callable $check): mixed
    {
        try {
            return $check();
        } catch (\RuntimeException $e) {
            AuditLog::record(['action' => 'auth.two_step', 'record_type' => 'staff', 'record_id' => (int) $staff['staff_id'], 'decision' => 'failed', 'outcome' => 'denied'], (int) $staff['staff_id'], $staff['username']);
            Response::fromError($e);
        }
    }

    /** Public: /api/auth/me — current staff + grants. */
    public function me(Request $req): never
    {
        $staff = AuthManager::currentStaff();
        if ($staff === null) {
            Response::unauthorized('Not authenticated.');
        }
        Response::ok(array_diff_key($this->account($staff), ['csrf' => true]));
    }

    /** POST /api/auth/password — self-service rotation. */
    public function rotatePassword(Request $req): never
    {
        $staff = AuthManager::currentStaff();
        if ($staff === null) {
            Response::unauthorized('Not authenticated.');
        }
        // Every account may change its own password; a temporary password
        // allows only this and signing out. Otherwise the second step comes first.
        if ($staff['two_step'] !== 'ok' && !($staff['two_step'] === 'setup' && (int) $staff['must_rotate'] === 1)) {
            Response::forbidden('Finish signing in with your code first.');
        }
        $body = $req->jsonBody();
        try {
            AuthManager::changePassword($staff, (string) ($body['current_password'] ?? ''), (string) ($body['new_password'] ?? ''), $req->clientIp());
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        AuditLog::record([
            'action'      => 'auth.password.rotate',
            'record_type' => 'staff',
            'record_id'   => (int) $staff['staff_id'],
            'decision'    => 'rotated',
            'outcome'     => 'success',
        ], (int) $staff['staff_id'], $staff['username']);
        Response::ok(['message' => 'Password updated.']);
    }

    public function logout(Request $req): never
    {
        $staff = AuthManager::currentStaff();
        if ($staff !== null) {
            AuditLog::record([
                'action'      => 'auth.logout',
                'record_type' => 'staff',
                'record_id'   => (int) $staff['staff_id'],
                'outcome'     => 'success',
            ], (int) $staff['staff_id'], $staff['username']);
        }
        AuthManager::logout();
        Response::ok(['message' => 'Signed out.']);
    }
}
