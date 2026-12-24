<?php
declare(strict_types=1);
/**
 * User — staff sign-in accounts (Bims\Models).
 *
 * Each account has one role. Who may manage which accounts is decided by
 * MANAGES, on top of the user.manage / role.grant permissions. Nobody can
 * change their own role or status, and the last active super administrator
 * cannot be demoted or deactivated.
 *
 * New and reset passwords are temporary: they are generated here, shown once
 * to the administrator, and must be replaced at the next sign-in.
 *
 * Errors are RuntimeExceptions prefixed VALIDATION, FORBIDDEN, CONFLICT or
 * NOT_FOUND (see Response::fromError).
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Security\PasswordHasher;
use Bims\Security\TwoStep;
use RuntimeException;

final class User
{
    /** Roles from most to least authority => roles they may manage. */
    private const MANAGES = [
        'super_admin'    => ['super_admin', 'system_admin', 'barangay_admin', 'secretary', 'staff', 'official'],
        'system_admin'   => ['system_admin', 'barangay_admin', 'secretary', 'staff', 'official'],
        'barangay_admin' => ['secretary', 'staff', 'official'],
        'secretary'      => [],
        'staff'          => [],
        'official'       => [],
    ];

    /** The account's role; the most authoritative one if it holds several. */
    public static function role(int $staffId): ?string
    {
        $held = array_column(Database::all(
            'SELECT r.role_code FROM staff_roles sr JOIN roles r ON r.role_id = sr.role_id WHERE sr.staff_id = ?',
            [$staffId]
        ), 'role_code');
        foreach (array_keys(self::MANAGES) as $role) {
            if (in_array($role, $held, true)) {
                return $role;
            }
        }
        return null;
    }

    /** @return list<string> roles this account may give and manage */
    public static function manageableRoles(int $staffId): array
    {
        return self::MANAGES[self::role($staffId) ?? 'staff'];
    }

    /** All accounts, for the Users page. */
    public static function all(int $actorId): array
    {
        $manageable = self::manageableRoles($actorId);
        $rows = Database::all(
            'SELECT sa.staff_id, sa.username, sa.email, sa.full_name, sa.account_status, sa.must_rotate, sa.updated_at,
                    (SELECT MAX(ss.issued_at) FROM staff_sessions ss WHERE ss.staff_id = sa.staff_id) AS last_sign_in,
                    EXISTS (SELECT 1 FROM staff_two_step t WHERE t.staff_id = sa.staff_id AND t.confirmed_at IS NOT NULL) AS two_step
               FROM staff_accounts sa ORDER BY sa.full_name, sa.staff_id'
        );
        return array_map(static function (array $row) use ($manageable, $actorId): array {
            $row['role'] = self::role((int) $row['staff_id']);
            $row['is_self'] = (int) $row['staff_id'] === $actorId;
            $row['manageable'] = !$row['is_self'] && ($row['role'] === null || in_array($row['role'], $manageable, true));
            return $row;
        }, $rows);
    }

    /**
     * Add an active account with a temporary password.
     * @param int|null $actorId null when run from the command line
     * @return array{staff_id:int, temporary_password:string}
     */
    public static function add(?int $actorId, string $username, string $fullName, ?string $email, string $role): array
    {
        return Database::transaction(static function () use ($actorId, $username, $fullName, $email, $role): array {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{2,63}$/', $username) !== 1) {
                throw new RuntimeException('VALIDATION: Use 3 to 64 letters, numbers, dots, dashes or @ for the username.');
            }
            self::requireRole($actorId, $role);
            if (Database::one('SELECT 1 FROM staff_accounts WHERE username = ?', [$username]) !== null) {
                throw new RuntimeException('VALIDATION: This username is already taken.');
            }
            self::requireFreeEmail($email, 0);
            $password = PasswordHasher::temporary();
            $id = Database::insert(
                "INSERT INTO staff_accounts (username, email, password_hash, full_name, account_status, must_rotate, password_set_at)
                 VALUES (?, ?, ?, ?, 'active', 1, NOW())",
                [$username, $email, PasswordHasher::make($password), $fullName]
            );
            self::setRole($id, $role, $actorId);
            self::audit($actorId, 'staff.create', $id, $role, ['username' => $username]);
            return ['staff_id' => $id, 'temporary_password' => $password];
        });
    }

    /**
     * Change an account's name, email, role and status. A changed role or a
     * deactivation signs the person out everywhere.
     */
    public static function change(int $actorId, int $staffId, string $fullName, ?string $email, string $role, string $status, string $expectedUpdatedAt): void
    {
        Database::transaction(static function () use ($actorId, $staffId, $fullName, $email, $role, $status, $expectedUpdatedAt): void {
            $row = self::lock($actorId, $staffId);
            if ($row['updated_at'] !== $expectedUpdatedAt) {
                throw new RuntimeException('CONFLICT: This account was changed by someone else. Reopen it and try again.');
            }
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new RuntimeException('VALIDATION: Choose Active or Deactivated.');
            }
            $before = $row['role'];
            if ($role !== $before) {
                self::requireRole($actorId, $role);
            }
            if ($before === 'super_admin' && $row['account_status'] === 'active' && ($role !== $before || $status !== 'active')) {
                self::requireAnotherSuperAdmin($staffId);
            }
            self::requireFreeEmail($email, $staffId);
            Database::run(
                'UPDATE staff_accounts SET full_name = ?, email = ?, account_status = ? WHERE staff_id = ?',
                [$fullName, $email, $status, $staffId]
            );
            if ($role !== $before) {
                self::setRole($staffId, $role, $actorId);
            }
            if ($role !== $before || $status !== 'active') {
                self::endSessions($staffId);
            }
            self::audit($actorId, 'staff.update', $staffId, $role . ' / ' . $status, array_filter([
                'role'   => $role === $before ? null : [$before, $role],
                'status' => $status === $row['account_status'] ? null : [$row['account_status'], $status],
                'name'   => $fullName === $row['full_name'] ? null : [$row['full_name'], $fullName],
            ]));
        });
    }

    /** Give the account a new temporary password and sign it out everywhere. */
    public static function resetPassword(int $actorId, int $staffId): string
    {
        return Database::transaction(static function () use ($actorId, $staffId): string {
            self::lock($actorId, $staffId);
            $password = PasswordHasher::temporary();
            Database::run(
                'UPDATE staff_accounts SET password_hash = ?, must_rotate = 1, password_set_at = NOW() WHERE staff_id = ?',
                [PasswordHasher::make($password), $staffId]
            );
            self::endSessions($staffId);
            self::audit($actorId, 'staff.password.reset', $staffId, null, null);
            return $password;
        });
    }

    /** Lost phone: the person connects a new authenticator app at the next sign-in. Check who asks first. */
    public static function resetTwoStep(int $actorId, int $staffId): void
    {
        Database::transaction(static function () use ($actorId, $staffId): void {
            self::lock($actorId, $staffId);
            TwoStep::reset($staffId);
            self::endSessions($staffId);
            self::audit($actorId, 'staff.two_step.reset', $staffId, null, null);
        });
    }

    /** Lock the account and confirm the actor may manage it. */
    private static function lock(int $actorId, int $staffId): array
    {
        $row = Database::one('SELECT * FROM staff_accounts WHERE staff_id = ? FOR UPDATE', [$staffId]);
        if ($row === null) {
            throw new RuntimeException('NOT_FOUND: Account not found.');
        }
        if ($staffId === $actorId) {
            throw new RuntimeException('FORBIDDEN: You cannot change your own account here. Use Settings to change your password.');
        }
        $row['role'] = self::role($staffId);
        if ($row['role'] !== null) {
            self::requireRole($actorId, $row['role']);
        }
        return $row;
    }

    private static function requireRole(?int $actorId, string $role): void
    {
        if (!isset(self::MANAGES[$role])) {
            throw new RuntimeException('VALIDATION: Choose a staff role.');
        }
        if ($actorId !== null && !in_array($role, self::manageableRoles($actorId), true)) {
            throw new RuntimeException('FORBIDDEN: Your account cannot manage this role.');
        }
    }

    private static function requireAnotherSuperAdmin(int $staffId): void
    {
        $others = Database::all(
            "SELECT sa.staff_id FROM staff_accounts sa
               JOIN staff_roles sr ON sr.staff_id = sa.staff_id
               JOIN roles r ON r.role_id = sr.role_id
              WHERE r.role_code = 'super_admin' AND sa.account_status = 'active' AND sa.staff_id <> ? FOR UPDATE",
            [$staffId]
        );
        if ($others === []) {
            throw new RuntimeException('VALIDATION: Keep at least one active super administrator.');
        }
    }

    private static function requireFreeEmail(?string $email, int $exceptId): void
    {
        if ($email !== null && Database::one('SELECT 1 FROM staff_accounts WHERE email = ? AND staff_id <> ?', [$email, $exceptId]) !== null) {
            throw new RuntimeException('VALIDATION: Another account already uses this email.');
        }
    }

    private static function setRole(int $staffId, string $role, ?int $actorId): void
    {
        Database::run('DELETE FROM staff_roles WHERE staff_id = ?', [$staffId]);
        Database::run(
            'INSERT INTO staff_roles (staff_id, role_id, granted_by) SELECT ?, role_id, ? FROM roles WHERE role_code = ?',
            [$staffId, $actorId, $role]
        );
    }

    private static function endSessions(int $staffId): void
    {
        Database::run('UPDATE staff_sessions SET revoked_at = NOW() WHERE staff_id = ? AND revoked_at IS NULL', [$staffId]);
        TwoStep::forgetBrowsers($staffId);
    }

    private static function audit(?int $actorId, string $action, int $staffId, ?string $decision, ?array $detail): void
    {
        AuditLog::record([
            'action'        => $action,
            'record_type'   => 'staff',
            'record_id'     => $staffId,
            'decision'      => $decision,
            'change_detail' => $detail ?: null,
        ], $actorId, $actorId === null ? 'cli' : null);
    }
}
