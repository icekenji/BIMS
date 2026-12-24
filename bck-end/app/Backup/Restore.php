<?php
declare(strict_types=1);
/**
 * Restore — puts the system back to a backup, from the System Status page
 * (Bims\Backup). The work is done by scripts/restore_backup.php, the same as by
 * hand: it tests the backup in a temporary database and saves the current data
 * first. This class runs it, keeps everyone else out meanwhile, updates an older
 * database, and goes back to the current data when a step fails.
 */

namespace Bims\Backup;

use Bims\Core\Database;
use Bims\Core\ErrorLog;
use Bims\Core\Migrations;
use Bims\Models\AuditLog;
use RuntimeException;

final class Restore
{
    /** If the server stops during a restore, the site opens again after this time. */
    private const LONGEST_SECONDS = 1800;

    /** @return list<array{file:string, at:string, bytes:int}> newest first */
    public static function available(): array
    {
        return array_map(static function (string $path): array {
            $made = \DateTimeImmutable::createFromFormat('\b\i\m\s-Y-m-d-His\.\z\i\p', basename($path));
            return ['file' => basename($path), 'at' => $made === false ? '' : $made->format('Y-m-d H:i:s'), 'bytes' => (int) filesize($path)];
        }, Backup::all());
    }

    /** Whether a restore is running now; nobody may use the system then. */
    public static function running(): bool
    {
        clearstatcache(true, self::flag());
        return is_file(self::flag()) && time() - (int) filemtime(self::flag()) < self::LONGEST_SECONDS;
    }

    /**
     * Replace the current data with a backup.
     * @param array $staff the signed-in super administrator
     * @return array{version:string, safety:string} the version now, and the backup of the data that was replaced
     */
    public static function run(array $staff, string $file): array
    {
        if (!in_array($file, array_column(self::available(), 'file'), true)) {
            throw new RuntimeException('VALIDATION: Choose a backup from the list.');
        }
        $flag = @fopen(self::flag(), self::running() ? 'x' : 'w');
        if ($flag === false) {
            throw new RuntimeException('CONFLICT: Another restore is running.');
        }
        fclose($flag);
        $app = Database::one('SELECT secret_sealed, confirmed_at, last_step FROM staff_two_step WHERE staff_id = ?', [(int) $staff['staff_id']]);
        $codes = Database::all('SELECT code_hash, used_at, created_at FROM staff_backup_codes WHERE staff_id = ? ORDER BY code_id', [(int) $staff['staff_id']]);
        ignore_user_abort(true);
        set_time_limit(0);
        try {
            [$code, $output] = Script::run('restore_backup.php', ['--replace', $file], "RESTORE\n");
            $safety = preg_match('/Safety backup: .*?(bims-[\d-]+\.zip)/', $output, $m) === 1 ? $m[1] : '';
            if ($code === 0 && Migrations::state()['pending'] !== []) {
                [$code, $output] = Script::run('migrate.php', ['--apply']);
            }
            if ($code !== 0) {
                self::goBack($safety, $output);
            }
            self::keepAccess($staff, $app, $codes);
            AuditLog::record(['action' => 'backup.restore', 'record_type' => 'backup', 'record_id' => $file, 'change_detail' => ['safety' => $safety]], null, 'staff:' . $staff['username']);
            return ['version' => Migrations::state()['current'], 'safety' => $safety];
        } finally {
            @unlink(self::flag());
        }
    }

    /** A step failed. Before the safety backup nothing was changed; after it, put that one back. */
    private static function goBack(string $safety, string $output): never
    {
        ErrorLog::write(new RuntimeException('Restore: ' . trim($output)));
        if ($safety === '') {
            throw new RuntimeException('VALIDATION: This backup could not be used, so nothing was changed. It may be damaged, or made with another APP_KEY.');
        }
        [$code, $again] = Script::run('restore_backup.php', ['--replace', $safety], "RESTORE\n");
        if ($code !== 0) {
            ErrorLog::write(new RuntimeException('Going back after a failed restore: ' . trim($again)));
            throw new RuntimeException("CONFLICT: The restore failed and the earlier data could not be put back. Stop using the system and restore $safety with scripts/restore_backup.php.");
        }
        throw new RuntimeException('VALIDATION: This backup could not be restored. The data from before was put back, so nothing was lost.');
    }

    /**
     * A backup also brings back old accounts. The person restoring keeps their
     * present password, authenticator app, backup codes and role, so nobody is locked out;
     * everyone signs in again.
     */
    private static function keepAccess(array $staff, ?array $app, array $codes): void
    {
        Database::transaction(static function () use ($staff, $app, $codes): void {
            Database::run('UPDATE staff_trusted_browsers SET revoked_at = NOW() WHERE revoked_at IS NULL');
            Database::run('UPDATE staff_sessions SET revoked_at = NOW() WHERE revoked_at IS NULL');
            Database::run("INSERT INTO staff_accounts (username, full_name, password_hash, account_status, must_rotate, password_set_at) VALUES (?, ?, ?, 'active', 0, NOW())
                ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), account_status = 'active', must_rotate = 0", [$staff['username'], $staff['full_name'], $staff['password_hash']]);
            Database::run("INSERT IGNORE INTO staff_roles (staff_id, role_id) SELECT sa.staff_id, r.role_id FROM staff_accounts sa JOIN roles r ON r.role_code = 'super_admin' WHERE sa.username = ?", [$staff['username']]);
            Database::run('INSERT INTO staff_two_step (staff_id, secret_sealed, confirmed_at, last_step) SELECT staff_id, ?, ?, ? FROM staff_accounts WHERE username = ?
                ON DUPLICATE KEY UPDATE secret_sealed = VALUES(secret_sealed), confirmed_at = VALUES(confirmed_at), last_step = VALUES(last_step)',
                [$app['secret_sealed'] ?? '', $app['confirmed_at'] ?? null, $app['last_step'] ?? 0, $staff['username']]);
            // The codes of the backup are older: some may have been used or replaced since.
            Database::run('UPDATE staff_backup_codes b JOIN staff_accounts sa ON sa.staff_id = b.staff_id SET b.used_at = NOW() WHERE sa.username = ? AND b.used_at IS NULL', [$staff['username']]);
            foreach ($codes as $code) {
                Database::run('INSERT INTO staff_backup_codes (staff_id, code_hash, used_at, created_at) SELECT staff_id, ?, ?, ? FROM staff_accounts WHERE username = ?',
                    [$code['code_hash'], $code['used_at'], $code['created_at'], $staff['username']]);
            }
        });
    }

    private static function flag(): string
    {
        return dirname(__DIR__, 2) . '/storage/restoring';
    }
}
