<?php
declare(strict_types=1);
/**
 * restore_backup.php — CLI: check a backup, or restore the system from one.
 *
 *   php scripts/restore_backup.php --list
 *   php scripts/restore_backup.php --check [file]     newest when no file is given
 *   php scripts/restore_backup.php --replace <file>   replaces the current data
 *
 * --check restores into a temporary database and removes it again, so it shows
 * that the backup really works without touching the current data.
 *
 * --replace first makes a backup of the current data and asks for
 * confirmation. Stop the web server before using it. On a new computer, put
 * the original APP_KEY in .env first; the database is created if needed.
 */

use Bims\Backup\Backup;
use Bims\Config\Config;
use Bims\Core\ErrorLog;
use Bims\Models\AnswerCache;

require dirname(__DIR__) . '/autoload.php';
if (PHP_SAPI !== 'cli') {
    exit(2);
}
ErrorLog::register();
Config::load(dirname(__DIR__) . '/.env');
Config::useMaintenanceAccount();

/** Load a dump and check what arrived. @return string short description */
function loadInto(string $database, string $folder, string $work): string
{
    Backup::mysql('mysql', ['--default-character-set=utf8mb4', $database], $work, "$folder/database.sql");
    $query = static fn (string $sql): string => Backup::mysql('mysql', ['-N', '-e', $sql, $database], $work);
    foreach (array_filter(explode("\n", $query('SELECT stored_path FROM evidence_files WHERE stored_path IS NOT NULL'))) as $path) {
        $path = trim($path);
        if (!is_file("$folder/uploads/$path") && !is_file(Backup::uploadsFolder() . "/$path")) {
            throw new RuntimeException("An uploaded file is missing from the backup: $path");
        }
    }
    // The audit check runs in its own process, pointed at this database.
    exec(escapeshellarg(PHP_BINARY) . ' -d variables_order=EGPCS ' . escapeshellarg(__DIR__ . '/verify_audit_chain.php') . ' 2>&1', $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('The audit log in this backup does not verify: ' . implode(' ', $output));
    }
    return $query('SELECT CONCAT((SELECT COUNT(*) FROM residents), " residents, ", (SELECT COUNT(*) FROM document_requests), " document requests, ",
        (SELECT COUNT(*) FROM blotter_cases), " blotter cases, ", (SELECT COUNT(*) FROM audit_log), " audit entries, version ",
        (SELECT MAX(version) FROM schema_migrations))');
}

/**
 * Returns the exit code instead of exiting, so that the unencrypted working
 * files are always removed.
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $mode = $argv[1] ?? '';
    $work = null;
    $temporary = null;
    try {
        $dir = Backup::directory();
        if ($mode === '--list') {
            foreach (Backup::all() as $file) {
                printf("%s  %.1f MB\n", basename($file), filesize($file) / 1048576);
            }
            return 0;
        }
        $file = $argv[2] ?? ($mode === '--check' ? (Backup::all()[0] ?? '') : '');
        if (!in_array($mode, ['--check', '--replace'], true) || $file === '') {
            echo "Usage: php scripts/restore_backup.php --list | --check [file] | --replace <file>\n";
            return 1;
        }
        if (!is_file($file) && is_file("$dir/" . basename($file))) {
            $file = "$dir/" . basename($file);
        }
        $work = Backup::workFolder($dir);
        $folder = "$work/content";
        mkdir($folder, 0700);
        $manifest = Backup::extract($file, $folder);
        $live = Backup::databaseName();
        $temporary = $live . '_restore_check';
        $create = static fn (string $name): string => Backup::mysql('mysql', ['-e', "CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"], $work);

        Backup::mysql('mysql', ['-e', "DROP DATABASE IF EXISTS `$temporary`"], $work);
        $create($temporary);
        putenv("DB_NAME=$temporary");
        $found = loadInto($temporary, $folder, $work);
        printf("Backup of %s is complete and restores correctly:\n  %s, %d uploaded files\n", $manifest['created_at'], $found, count($manifest['files']) - 1);
        if ($mode === '--check') {
            return 0;
        }

        echo "\nThis will REPLACE everything in the database '$live' with this backup.\nAnything entered since then will only be in the safety backup made now.\nType RESTORE to continue: ";
        if (trim((string) fgets(STDIN)) !== 'RESTORE') {
            echo "Nothing was changed.\n";
            return 1;
        }
        $exists = Backup::mysql('mysql', ['-N', '-e', "SHOW DATABASES LIKE '" . str_replace('_', '\_', $live) . "'"], $work) !== '';
        $tables = $exists ? array_filter(array_map('trim', explode("\n", Backup::mysql('mysql', ['-N', '-e', 'SHOW TABLES', $live], $work)))) : [];
        if ($tables !== []) {
            echo 'Safety backup: ' . Backup::create()['file'] . "\n";
            Backup::mysql('mysql', ['-e', 'SET FOREIGN_KEY_CHECKS = 0; DROP TABLE `' . implode('`, `', $tables) . '`', $live], $work);
        } elseif (!$exists) {
            $create($live);
        }
        putenv("DB_NAME=$live");
        loadInto($live, $folder, $work);
        AnswerCache::clear();
        $added = 0;
        foreach (array_keys($manifest['files']) as $name) {
            $target = dirname(Backup::uploadsFolder()) . "/$name";
            if (str_starts_with($name, 'uploads/') && !is_file($target)) {
                @mkdir(dirname($target), 0770, true);
                if (!copy("$folder/$name", $target)) {
                    throw new RuntimeException("Could not restore $name");
                }
                $added++;
            }
        }
        echo "RESTORED: $found. $added uploaded files put back.\nIf the version is older than this program, run: php scripts/migrate.php --apply\n";
        return 0;
    } catch (Throwable $e) {
        echo "FAILED: {$e->getMessage()}\nReference in storage/logs: " . ErrorLog::write($e) . "\n";
        return 1;
    } finally {
        if ($work !== null) {
            try {
                if ($temporary !== null) {
                    Backup::mysql('mysql', ['-e', "DROP DATABASE IF EXISTS `$temporary`"], $work);
                }
            } finally {
                Backup::removeFolder($work);
            }
        }
    }
}

exit(main($argv));
