<?php
declare(strict_types=1);
/**
 * BackupController — making backups, how often, and restoring one of them
 * (Bims\Controllers). Only for super administrators, because a restore replaces
 * all records. Restoring also asks for the password again and the word RESTORE, so an
 * unattended computer or a stolen session is not enough.
 */

namespace Bims\Controllers;

use Bims\Backup\Restore;
use Bims\Backup\Schedule;
use Bims\Backup\Script;
use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\AuditLog;
use Bims\Security\AuthManager;
use Bims\Security\PasswordHasher;
use Bims\Security\RateLimiter;
use Bims\Security\RBAC;

final class BackupController
{
    public function list(Request $req): never
    {
        $this->superAdmin();
        Response::ok(['backups' => Restore::available(), 'schedule' => Schedule::describe()]);
    }

    /** Make one now, with the same program the schedule uses. */
    public function create(Request $req): never
    {
        $staff = $this->superAdmin();
        session_write_close();
        set_time_limit(0);
        AuditLog::record(['action' => 'backup.request', 'record_type' => 'backup'], (int) $staff['staff_id'], $staff['username']);
        [$code, $output] = Script::run('backup.php');
        if ($code === 1 && str_contains($output, 'Another backup is running')) {
            Response::conflict('Another backup is being made right now. Wait a moment.');
        }
        if (!in_array($code, [0, 3], true)) {
            Response::unprocessable('The backup failed. The reason is in the server error log.');
        }
        Response::ok(['backups' => Restore::available(), 'copy_failed' => $code === 3]);
    }

    public function schedule(Request $req): never
    {
        $staff = $this->superAdmin();
        $hours = $req->input('hours');
        try {
            Schedule::set($hours);
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        AuditLog::record(['action' => 'backup.schedule', 'record_type' => 'backup', 'decision' => $hours === 0 ? 'off' : "every $hours h"], (int) $staff['staff_id'], $staff['username']);
        Response::ok(Schedule::describe());
    }

    public function restore(Request $req): never
    {
        $staff = $this->superAdmin();
        [$username, $ip] = [(string) $staff['username'], $req->clientIp()];
        if (RateLimiter::loginBlocked($username, $ip) > 0) {
            Response::unprocessable('Too many wrong passwords. Wait a few minutes and try again.');
        }
        if (!PasswordHasher::verify((string) $req->input('password', ''), (string) $staff['password_hash'])) {
            RateLimiter::recordLogin($username, $ip, false);
            Response::unprocessable('The password is not correct.', ['password' => 'incorrect']);
        }
        if ($req->input('confirm') !== 'RESTORE') {
            Response::unprocessable('Type RESTORE to confirm.', ['confirm' => 'required']);
        }
        session_write_close(); // the restore can take a while
        try {
            $result = Restore::run($staff, (string) $req->input('file', ''));
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok($result);
    }

    private function superAdmin(): array
    {
        $staff = AuthManager::requirePermission('settings.manage');
        if (!in_array('super_admin', RBAC::rolesForStaff((int) $staff['staff_id']), true)) {
            AuditLog::record(['action' => 'access.denied', 'decision' => 'backup.restore', 'outcome' => 'denied'], (int) $staff['staff_id'], $staff['username']);
            Response::forbidden('Only a super administrator can restore backups.');
        }
        return $staff;
    }
}
