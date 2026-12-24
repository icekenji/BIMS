<?php
declare(strict_types=1);
/**
 * SystemStatus — the real state of this installation, for the System Status
 * page (Bims\Health). Every line is checked when the page is opened.
 *
 * States: ok, warn (works, but should be fixed before real use), bad (broken
 * or data is at risk). Texts never include passwords, keys or folder names.
 */

namespace Bims\Health;

use Bims\Backup\Backup;
use Bims\Config\Config;
use Bims\Core\Database;
use Bims\Core\Migrations;
use Bims\Security\TwoStep;
use Bims\Security\VirusScan;

final class SystemStatus
{
    /** @return list<array{group:string, name:string, state:string, label:string, detail:string}> */
    public static function checks(bool $https): array
    {
        $checks = [];
        foreach ([
            ['System', 'Database', [self::class, 'database']],
            ['System', 'Database version', [self::class, 'schema']],
            ['System', 'Disk space', [self::class, 'disk']],
            ['System', 'Server errors this month', [self::class, 'errors']],
            ['Backups', 'Latest backup', [self::class, 'backup']],
            ['Backups', 'Second copy', [self::class, 'secondCopy']],
            ['Security', 'Secure connection (HTTPS)', static fn (): array => self::https($https)],
            ['Security', 'Database account', [self::class, 'databaseAccount']],
            ['Security', 'Virus scanning of uploads', [self::class, 'virusScan']],
            ['Security', 'Two-step sign-in', [self::class, 'twoStep']],
        ] as [$group, $name, $check]) {
            try {
                [$state, $label, $detail] = $check();
            } catch (\Throwable $e) {
                \Bims\Core\ErrorLog::write($e);
                [$state, $label, $detail] = ['bad', 'Could not be checked', 'The reason is in the server error log.'];
            }
            $checks[] = compact('group', 'name', 'state', 'label', 'detail');
        }
        return $checks;
    }

    private static function database(): array
    {
        $row = Database::one(
            'SELECT VERSION() AS v, (SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()) AS bytes'
        );
        return ['ok', 'Connected', 'MariaDB/MySQL ' . strtok((string) $row['v'], '-') . ', ' . self::size((int) $row['bytes']) . ' of data. PHP ' . PHP_VERSION . '.'];
    }

    /** Whether every file in database/migrations was applied, and none was edited afterwards. */
    private static function schema(): array
    {
        $state = Migrations::state();
        return match (true) {
            $state['changed'] !== [] => ['bad', 'Files were changed', 'These files in database/migrations were edited after they were applied: ' . implode(', ', $state['changed']) . '. Put the original files back.'],
            $state['unknown'] !== [] => ['bad', 'Program is older', 'The database has versions this program does not know: ' . implode(', ', $state['unknown']) . '. Install the newer program.'],
            $state['pending'] !== [] => ['bad', 'Update needed', 'Run php scripts/migrate.php --apply. It makes a backup, then applies: ' . implode(', ', $state['pending']) . '.'],
            $state['unrecorded'] !== [] => ['warn', 'Checksums missing', "Version {$state['current']}. Run php scripts/migrate.php --apply once, so that later edits of applied files are noticed."],
            default => ['ok', 'Up to date', "Version {$state['current']}."],
        };
    }

    private static function disk(): array
    {
        $free = disk_free_space(dirname(__DIR__, 2));
        $files = Database::one('SELECT COUNT(*) AS n, COALESCE(SUM(size_bytes), 0) AS bytes FROM evidence_files WHERE stored_path IS NOT NULL');
        $detail = self::size((int) $free) . ' free. ' . $files['n'] . ' uploaded files use ' . self::size((int) $files['bytes']) . '.';
        return match (true) {
            $free < 1024 ** 3     => ['bad', 'Almost full', $detail],
            $free < 5 * 1024 ** 3 => ['warn', 'Getting low', $detail],
            default               => ['ok', 'Enough space', $detail],
        };
    }

    private static function errors(): array
    {
        $file = dirname(__DIR__, 2) . '/storage/logs/bims-' . date('Y-m') . '.log';
        $count = 0;
        $last = '';
        $handle = is_file($file) ? fopen($file, 'rb') : false;
        while ($handle !== false && ($line = fgets($handle)) !== false) {
            if (preg_match('/^\[([^\]]{17,20})[^\]]*\] (\[[0-9A-F]{8}\]|PHP )/', $line, $m) === 1) {
                $count++;
                $last = trim($m[1]);
            }
        }
        if ($handle !== false) {
            fclose($handle);
        }
        return $count === 0 ? ['ok', 'None', 'No errors were recorded this month.']
            : ['warn', (string) $count, "The latest was on $last. Ask the person who maintains the system to check storage/logs."];
    }

    private static function backup(): array
    {
        $status = Backup::status();
        $success = $status['last_success'] ?? null;
        $failure = $status['last_failure'] ?? null;
        if ($success === null) {
            return ['bad', 'No backup yet', 'Use Back up now below, then choose automatic backups.'];
        }
        $when = date('M j, Y, g:i A', (int) strtotime($success['at']));
        $kept = count(Backup::all());
        $detail = "$when, " . self::size((int) $success['bytes']) . ". $kept kept on this computer.";
        if ($kept === 0) {
            return ['bad', 'Backup files are missing', "The last backup was on $when, but no backup file is left on this computer."];
        }
        // A failed second copy is reported on its own line.
        if ($failure !== null && strtotime($failure['at']) > strtotime($success['at'])) {
            return ['bad', 'The last attempt failed', "The last good backup was on $detail"];
        }
        $hours = (time() - strtotime($success['at'])) / 3600;
        return match (true) {
            $hours > 24 * 7 => ['bad', 'Too old', "$detail Check the automatic backup below."],
            $hours > 48     => ['warn', 'Not recent', "$detail Check the automatic backup below."],
            default         => ['ok', 'Working', $detail],
        };
    }

    private static function secondCopy(): array
    {
        if ((string) Config::get('BACKUP_COPY_DIR') === '') {
            return ['warn', 'Not set up', 'Backups are only on this computer. If it is lost or fails, they are lost too. Set BACKUP_COPY_DIR in .env.'];
        }
        return (Backup::status()['last_success']['copied'] ?? false) === true
            ? ['ok', 'Working', 'The latest backup was also copied to the second location.']
            : ['bad', 'Failed', 'The latest backup was not copied. Check that the drive or folder is connected.'];
    }

    private static function https(bool $https): array
    {
        return $https ? ['ok', 'On', 'Pages and passwords are encrypted on the network.']
            : ['warn', 'Off', 'Fine while only this computer uses the system. Turn it on before other computers connect, because passwords can otherwise be read on the network.'];
    }

    private static function virusScan(): array
    {
        try {
            $scanner = VirusScan::scanner();
        } catch (\RuntimeException $e) {
            return ['bad', 'Not working', $e->getMessage() . ' Until then uploads are refused.'];
        }
        if ($scanner === null) {
            return ['warn', 'Not set up', 'Uploaded files are limited to PDFs and pictures, but they are not scanned for viruses.'];
        }
        $name = VirusScan::NAMES[$scanner];
        try {
            VirusScan::clean($scanner, dirname(__DIR__, 2) . '/README.md');
        } catch (\RuntimeException) {
            return ['bad', 'Not working', "$name does not answer, so uploads are refused. Start it, or change VIRUS_SCAN in .env."];
        }
        return ['ok', 'On', "$name checks every uploaded file before it is kept."];
    }

    private static function twoStep(): array
    {
        if (!TwoStep::required()) {
            return ['warn', 'Off', 'Staff sign in with a username and password only. Remove TWO_STEP_REQUIRED=false from .env.'];
        }
        $waiting = (int) Database::one("SELECT COUNT(*) AS n FROM staff_accounts sa LEFT JOIN staff_two_step t ON t.staff_id = sa.staff_id AND t.confirmed_at IS NOT NULL
            WHERE sa.account_status = 'active' AND t.staff_id IS NULL")['n'];
        return ['ok', 'On', 'Staff give a code from their phone every ' . TwoStep::hours() . ' hours.' . ($waiting === 0 ? '' : " $waiting active accounts have not connected an app yet; they are asked at the next sign-in.")];
    }

    private static function databaseAccount(): array
    {
        $db = Config::database();
        return match (true) {
            $db['pass'] === ''     => ['warn', 'No password', 'Anyone who can use this computer can open the database. Run php scripts/setup_database_users.php before keeping real records.'],
            $db['user'] === 'root' => ['warn', 'Full access', 'The website uses the main database account. Run php scripts/setup_database_users.php to give it a limited one.'],
            default                => ['ok', 'Limited', 'The website uses its own database account with a password.'],
        };
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1) . ' GB' : ($bytes >= 1024 ** 2 ? round($bytes / 1024 ** 2, 1) . ' MB' : ceil($bytes / 1024) . ' KB');
    }
}
