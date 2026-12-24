<?php
declare(strict_types=1);
/**
 * DatabaseUsers — what each database account may do (Bims\Core).
 *
 * The website signs in as RUNTIME. It can read and save records, but cannot
 * change the structure of the database, and cannot edit or erase the logs.
 * MAINTENANCE is only for the scripts that migrate, back up and restore.
 */

namespace Bims\Core;

use PDO;
use RuntimeException;

final class DatabaseUsers
{
    public const RUNTIME = 'bims_app';
    public const MAINTENANCE = 'bims_maintenance';
    /** The database runs on the same computer; both names can reach it. */
    public const HOSTS = ['localhost', '127.0.0.1'];

    /** Tables that need something other than reading, adding and changing rows. */
    private const EXCEPTIONS = [
        'schema_migrations'   => 'SELECT',
        'audit_log'           => 'SELECT, INSERT',
        'evidence_access_log' => 'SELECT, INSERT',
        // History: added to, never changed.
        'resident_merges'        => 'SELECT, INSERT',
        'household_head_changes' => 'SELECT, INSERT',
        'life_event_decisions'   => 'SELECT, INSERT',
        'life_event_effects'     => 'SELECT, INSERT',
        'census_entries'         => 'SELECT, INSERT',
        'census_versions'        => 'SELECT, INSERT',
        'census_events'          => 'SELECT, INSERT',
        'staff_roles'         => 'SELECT, INSERT, UPDATE, DELETE',
        'blotter_parties'     => 'SELECT, INSERT, UPDATE, DELETE',
    ];

    /**
     * Give the website account access to every table, one by one. Run again
     * after a migration, because new tables start without access.
     */
    public static function grantRuntime(PDO $pdo, string $database): int
    {
        self::checkName($database);
        $query = $pdo->prepare("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE'");
        $query->execute([$database]);
        $tables = $query->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            self::checkName($table);
            $rights = self::EXCEPTIONS[$table] ?? 'SELECT, INSERT, UPDATE';
            foreach (self::HOSTS as $host) {
                $pdo->exec("GRANT $rights ON `$database`.`$table` TO '" . self::RUNTIME . "'@'$host'");
            }
        }
        return count($tables);
    }

    /** Everything inside this database and the one used to test backups. */
    public static function grantMaintenance(PDO $pdo, string $database): void
    {
        self::checkName($database);
        foreach ([$database, $database . '_restore_check'] as $name) {
            $pattern = str_replace('_', '\_', $name); // "_" means "any letter" here
            foreach (self::HOSTS as $host) {
                $pdo->exec("GRANT ALL PRIVILEGES ON `$pattern`.* TO '" . self::MAINTENANCE . "'@'$host' WITH GRANT OPTION");
            }
        }
    }

    private static function checkName(string $name): void
    {
        if (preg_match('/^\w{1,64}$/', $name) !== 1) {
            throw new RuntimeException('A database or table name has unsupported characters.');
        }
    }
}
