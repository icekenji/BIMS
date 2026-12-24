<?php
declare(strict_types=1);
/**
 * backup.php — CLI: back up the database and uploaded files.
 *
 *   php scripts/backup.php          make a backup now
 *   php scripts/backup.php --due    only if one is due (System Status page)
 *
 * Safe while people are working. scripts/install_backup_task.ps1 runs it with
 * --due every 15 minutes. Exit code 0 = done, 1 = failed,
 * 3 = done, but the second copy (BACKUP_COPY_DIR) failed.
 */

use Bims\Backup\Backup;
use Bims\Backup\Schedule;
use Bims\Config\Config;
use Bims\Core\ErrorLog;
use Bims\Models\AuditLog;

require dirname(__DIR__) . '/autoload.php';
if (PHP_SAPI === 'cli-server' || isset($_SERVER['REQUEST_METHOD'])) {
    exit(2);
}
ErrorLog::register();
Config::load(dirname(__DIR__) . '/.env');
Config::useMaintenanceAccount();

if (($argv[1] ?? '') === '--due' && !Schedule::due()) {
    exit(0);
}
try {
    $result = Backup::create();
} catch (Throwable $e) {
    $reference = ErrorLog::write($e);
    try {
        Backup::recordStatus('last_failure', ['message' => $e->getMessage()]);
    } catch (Throwable) {
        // The backup folder itself is the problem; the error log has the reason.
    }
    echo "BACKUP FAILED: {$e->getMessage()}\nReference in storage/logs: $reference\n";
    exit(1);
}

Backup::recordStatus('last_success', ['file' => basename($result['file']), 'bytes' => $result['bytes'], 'copied' => $result['copy'] !== null]);
AuditLog::record(['action' => 'backup.create', 'record_type' => 'backup', 'record_id' => basename($result['file'])], null, 'system:backup');
printf("OK: %s (%.1f MB, %d uploaded files)\n", $result['file'], $result['bytes'] / 1048576, $result['uploads']);
if ($result['copy_error'] !== null) {
    ErrorLog::write(new RuntimeException('Second backup copy: ' . $result['copy_error']));
    Backup::recordStatus('last_copy_failure', ['message' => $result['copy_error']]);
    echo "SECOND COPY FAILED: {$result['copy_error']}\n";
    exit(3);
}
echo $result['copy'] !== null ? "Second copy: {$result['copy']}\n"
    : "Note: this backup is only on this computer. Set BACKUP_COPY_DIR in .env to keep a second copy elsewhere.\n";
