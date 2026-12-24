<?php
declare(strict_types=1);
/**
 * migrate.php — CLI: check or update the structure of the database.
 *
 *   php scripts/migrate.php            show what would be done; changes nothing
 *   php scripts/migrate.php --apply    back up, then apply the missing files
 *
 * It stops if a file that was already applied has been edited since. Run it
 * with --apply once after a new installation too, to record the checksums.
 */

use Bims\Backup\Backup;
use Bims\Config\Config;
use Bims\Core\Database;
use Bims\Core\DatabaseUsers;
use Bims\Core\ErrorLog;
use Bims\Core\Migrations;
use Bims\Models\AuditLog;

require dirname(__DIR__) . '/autoload.php';
if (PHP_SAPI !== 'cli') {
    exit(2);
}
ErrorLog::register();
Config::load(dirname(__DIR__) . '/.env');

/** Returns the exit code instead of exiting, so that working files are always removed. */
function main(array $argv): int
{
    $mode = $argv[1] ?? '';
    if (!in_array($mode, ['', '--apply'], true)) {
        echo "Usage: php scripts/migrate.php [--apply]\n";
        return 1;
    }
    $websiteAccount = Config::database()['user'];
    Config::useMaintenanceAccount();
    $work = null;
    try {
        if ((int) Database::one("SELECT GET_LOCK('bims.migrate', 0) AS ok")['ok'] !== 1) {
            throw new RuntimeException('Another update of this database is running.');
        }
        $state = Migrations::state();
        echo "Database version: {$state['current']}\n";
        if ($state['changed'] !== []) {
            throw new RuntimeException('These files were edited after they were applied: ' . implode(', ', $state['changed'])
                . '. Put the original files back, and make a new migration for the change.');
        }
        if ($state['unknown'] !== []) {
            throw new RuntimeException('The database is newer than this program. Unknown versions: ' . implode(', ', $state['unknown']) . '.');
        }
        echo $state['pending'] === [] ? "No files are waiting to be applied.\n" : 'Waiting to be applied: ' . implode(', ', $state['pending']) . "\n";
        if ($mode === '') {
            if ($state['pending'] !== [] || $state['unrecorded'] !== []) {
                echo "Nothing was changed. To continue: php scripts/migrate.php --apply\n";
            }
            return 0;
        }

        if ($state['pending'] !== []) {
            echo 'Backup first: ' . Backup::create()['file'] . "\n";
            $work = Backup::workFolder(Backup::directory());
            foreach ($state['pending'] as $version) {
                try {
                    Migrations::apply($version, $work);
                } catch (RuntimeException $e) {
                    throw new RuntimeException("Migration $version did not finish, so the database may be partly changed. "
                        . 'Restore the backup named above before trying again. ' . $e->getMessage(), 0, $e);
                }
                echo "Applied $version\n";
            }
            if ($websiteAccount === DatabaseUsers::RUNTIME) {
                DatabaseUsers::grantRuntime(Database::pdo(), Backup::databaseName());
            }
        }
        $recorded = Migrations::recordChecksums();
        if ($state['pending'] !== []) {
            AuditLog::record(['action' => 'database.migrate', 'record_type' => 'database', 'record_id' => implode(', ', $state['pending'])], null, 'system:migrate');
        }
        echo $recorded === [] ? '' : 'Checksums recorded: ' . implode(', ', $recorded) . "\n";
        echo 'OK: version ' . Migrations::state()['current'] . "\n";
        return 0;
    } catch (Throwable $e) {
        echo "FAILED: {$e->getMessage()}\nReference in storage/logs: " . ErrorLog::write($e) . "\n";
        return 1;
    } finally {
        if ($work !== null) {
            Backup::removeFolder($work);
        }
    }
}

exit(main($argv));
