<?php
declare(strict_types=1);
/**
 * Backup — one encrypted file holding the database and all uploaded files
 * (Bims\Backup). Used by scripts/backup.php and scripts/restore_backup.php.
 *
 * The file is a normal ZIP with AES-256 encryption. Its password is the
 * APP_KEY text from .env, so it can be opened with common ZIP programs even
 * without this system. APP_KEY itself is never put in the backup: without a
 * separate copy of it, no backup can be opened.
 *
 * Settings in .env (all optional):
 *   BACKUP_DIR         where backups go; default storage/backups
 *   BACKUP_COPY_DIR    second copy, on another drive or a synced cloud folder
 *   BACKUP_KEEP_DAYS   default 30; one per month is also kept for a year. Of days
 *                      before yesterday only the last backup is kept.
 *   MYSQL_BIN          folder of mysqldump and mysql, if not found by itself
 */

namespace Bims\Backup;

use Bims\Config\Config;
use RuntimeException;
use ZipArchive;

final class Backup
{
    private const NAME = '/^bims-(\d{4}-\d{2})-(\d{2})-\d{6}\.zip$/';
    private const DUMP = 'database.sql';
    private const MANIFEST = 'manifest.json';

    /**
     * Make, check and copy a new backup, then remove expired ones.
     * @return array{file:string, bytes:int, uploads:int, copy:?string, copy_error:?string}
     */
    public static function create(): array
    {
        $dir = self::directory();
        $lock = fopen("$dir/.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another backup is running.');
        }
        $work = self::workFolder($dir);
        try {
            $dump = "$work/" . self::DUMP;
            self::mysql('mysqldump', ['--single-transaction', '--hex-blob', '--default-character-set=utf8mb4',
                "--result-file=$dump", self::databaseName()], $work);
            if (!str_contains(self::tail($dump), '-- Dump completed')) {
                throw new RuntimeException('The database export is incomplete.');
            }

            $files = [self::DUMP => $dump];
            foreach (self::uploads() as $relative => $path) {
                $files["uploads/$relative"] = $path;
            }
            $manifest = ['created_at' => date('c'), 'database' => self::databaseName(), 'files' => array_map(static fn (string $p): string => hash_file('sha256', $p), $files)];
            file_put_contents("$work/" . self::MANIFEST, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $files[self::MANIFEST] = "$work/" . self::MANIFEST;

            $partial = "$work/backup.zip";
            self::pack($files, $partial);
            self::verify($partial);
            $target = "$dir/bims-" . date('Y-m-d-His') . '.zip';
            if (file_exists($target) || !rename($partial, $target)) {
                throw new RuntimeException('Could not save the backup file.');
            }
        } finally {
            self::removeFolder($work);
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        [$copy, $copyError] = self::copyElsewhere($target);
        self::prune($dir);
        return ['file' => $target, 'bytes' => (int) filesize($target), 'uploads' => count($files) - 2, 'copy' => $copy, 'copy_error' => $copyError];
    }

    /** Read the whole backup and compare every file with its recorded checksum. */
    public static function verify(string $file): array
    {
        $zip = self::open($file);
        try {
            $text = $zip->getFromName(self::MANIFEST);
            if ($text === false) {
                throw new RuntimeException('This backup cannot be opened with the APP_KEY in .env, or it is damaged.');
            }
            $manifest = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
            if ($zip->numFiles !== count($manifest['files']) + 1 || !isset($manifest['files'][self::DUMP])) {
                throw new RuntimeException('The backup is incomplete.');
            }
            foreach ($manifest['files'] as $name => $checksum) {
                $stream = $zip->getStream($name);
                $hash = hash_init('sha256');
                if ($stream === false || hash_update_stream($hash, $stream) < 0 || !hash_equals($checksum, hash_final($hash))) {
                    throw new RuntimeException("The backup is damaged: $name");
                }
                fclose($stream);
            }
            return $manifest;
        } finally {
            $zip->close();
        }
    }

    /** Unpack a checked backup into an empty folder. */
    public static function extract(string $file, string $folder): array
    {
        $manifest = self::verify($file);
        foreach (array_keys($manifest['files']) as $name) {
            if (preg_match('#^(database\.sql|uploads/[A-Za-z0-9_-]+/[A-Za-z0-9_.-]+)$#', $name) !== 1 || str_contains($name, '..')) {
                throw new RuntimeException("Unexpected file in the backup: $name");
            }
        }
        $zip = self::open($file);
        $done = $zip->extractTo($folder, array_keys($manifest['files']));
        $zip->close();
        if (!$done) {
            throw new RuntimeException('Could not unpack the backup.');
        }
        return $manifest;
    }

    /** @return list<string> backup files, newest first */
    public static function all(?string $dir = null): array
    {
        $dir ??= self::directory();
        $names = array_values(array_filter(scandir($dir) ?: [], static fn (string $n): bool => preg_match(self::NAME, $n) === 1));
        rsort($names);
        return array_map(static fn (string $n): string => "$dir/$n", $names);
    }

    /** Remember the last success and failure, for people checking on backups. */
    public static function recordStatus(string $outcome, array $details): void
    {
        $file = self::directory() . '/status.json';
        $status = self::status();
        $status[$outcome] = ['at' => date('c')] + $details;
        file_put_contents($file, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** What recordStatus() saved: last_success and last_failure, when known. */
    public static function status(): array
    {
        $file = self::directory() . '/status.json';
        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    // ---- Database tools ------------------------------------------------

    public static function databaseName(): string
    {
        $name = Config::database()['name'];
        if (preg_match('/^\w{1,48}$/', $name) !== 1) {
            throw new RuntimeException('DB_NAME has unsupported characters.');
        }
        return $name;
    }

    /**
     * Run mysql or mysqldump. The password goes through a temporary settings
     * file, because command lines are visible to other programs.
     * @param list<string> $arguments
     */
    public static function mysql(string $tool, array $arguments, string $work, ?string $inputFile = null): string
    {
        $db = Config::database();
        $quote = static fn (string $v): string => '"' . addcslashes($v, "\\\"") . '"';
        $settings = "$work/client.cnf";
        file_put_contents($settings, "[client]\nhost={$quote($db['host'])}\nport={$db['port']}\nuser={$quote($db['user'])}\npassword={$quote($db['pass'])}\n");
        @chmod($settings, 0600);
        try {
            $process = proc_open([self::tool($tool), "--defaults-file=$settings", ...$arguments], [
                0 => $inputFile === null ? ['pipe', 'r'] : ['file', $inputFile, 'r'],
                1 => ['file', "$work/out.txt", 'w'],
                2 => ['file', "$work/err.txt", 'w'],
            ], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($process)) {
                throw new RuntimeException("Could not start $tool.");
            }
            if (isset($pipes[0])) {
                fclose($pipes[0]);
            }
            if (proc_close($process) !== 0) {
                throw new RuntimeException("$tool failed: " . mb_substr(trim((string) file_get_contents("$work/err.txt")), 0, 300));
            }
            return trim((string) file_get_contents("$work/out.txt"));
        } finally {
            @unlink($settings);
        }
    }

    private static function tool(string $name): string
    {
        $file = $name . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        foreach (array_filter([Config::get('MYSQL_BIN'), 'C:/xampp/mysql/bin', '/usr/bin', '/usr/local/bin', '/opt/lampp/bin']) as $folder) {
            if (is_file("$folder/$file")) {
                return "$folder/$file";
            }
        }
        throw new RuntimeException("$file was not found. Set MYSQL_BIN in .env to its folder.");
    }

    // ---- Files ----------------------------------------------------------

    public static function directory(): string
    {
        return self::ready(Config::get('BACKUP_DIR') ?: dirname(__DIR__, 2) . '/storage/backups');
    }

    public static function uploadsFolder(): string
    {
        return dirname(__DIR__, 2) . '/storage/uploads';
    }

    /** A private folder for unencrypted working files; always removed afterwards. */
    public static function workFolder(string $dir): string
    {
        // Left behind if an earlier run was interrupted, for example by a power cut.
        foreach (glob($dir . '/.work-*', GLOB_ONLYDIR) ?: [] as $old) {
            if (filemtime($old) < time() - 86400) {
                self::removeFolder($old);
            }
        }
        $work = $dir . '/.work-' . bin2hex(random_bytes(6));
        if (!mkdir($work, 0700)) {
            throw new RuntimeException('Could not create a working folder.');
        }
        return $work;
    }

    public static function removeFolder(string $folder): void
    {
        if (!is_dir($folder)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($folder);
    }

    private static function ready(string $dir): string
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $public = str_replace('\\', '/', dirname(__DIR__, 2)) . '/public';
        if (str_starts_with(strtolower("$dir/"), strtolower("$public/"))) {
            throw new RuntimeException('Backups must not be kept inside the public folder.');
        }
        if ((!is_dir($dir) && !@mkdir($dir, 0770, true)) || !is_writable($dir)) {
            throw new RuntimeException("The backup folder is not available: $dir");
        }
        return $dir;
    }

    /** @return array<string,string> name in the backup => path */
    private static function uploads(): array
    {
        $base = self::uploadsFolder();
        $out = [];
        foreach (glob("$base/*", GLOB_ONLYDIR) ?: [] as $folder) {
            foreach (scandir($folder) ?: [] as $name) {
                if ($name[0] !== '.' && is_file("$folder/$name")) {
                    $out[basename($folder) . "/$name"] = "$folder/$name";
                }
            }
        }
        return $out;
    }

    private static function password(): string
    {
        Config::appKey(); // refuses a missing or placeholder key
        return (string) Config::get('APP_KEY');
    }

    private static function open(string $file): ZipArchive
    {
        $zip = new ZipArchive();
        if (!is_file($file) || $zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('This is not a readable backup file: ' . basename($file));
        }
        $zip->setPassword(self::password());
        return $zip;
    }

    /** @param array<string,string> $files */
    private static function pack(array $files, string $target): void
    {
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Could not create the backup file.');
        }
        foreach ($files as $name => $path) {
            if (!$zip->addFile($path, $name) || !$zip->setEncryptionName($name, ZipArchive::EM_AES_256, self::password())) {
                throw new RuntimeException("Could not add $name to the backup.");
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Could not finish the backup file. Is the disk full?');
        }
    }

    /** @return array{0:?string,1:?string} path of the copy, or what went wrong */
    private static function copyElsewhere(string $file): array
    {
        $configured = Config::get('BACKUP_COPY_DIR');
        if ($configured === null || $configured === '') {
            return [null, null];
        }
        try {
            $dir = self::ready($configured);
            $target = $dir . '/' . basename($file);
            if (!@copy($file, "$target.part") || hash_file('sha256', "$target.part") !== hash_file('sha256', $file) || !rename("$target.part", $target)) {
                @unlink("$target.part");
                throw new RuntimeException('The second copy could not be written.');
            }
            self::prune($dir);
            return [$target, null];
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }
    }

    /**
     * Keep everything of today and yesterday, the last backup of each earlier day
     * (BACKUP_KEEP_DAYS), and the first of each month for a year.
     */
    private static function prune(string $dir): void
    {
        $recent = date('Y-m-d', strtotime('-' . max(1, Config::int('BACKUP_KEEP_DAYS', 30)) . ' days'));
        $yearAgo = date('Y-m', strtotime('-12 months'));
        $yesterday = date('Y-m-d', strtotime('yesterday'));
        $months = $lastOfDay = [];
        foreach (array_reverse(self::all($dir)) as $file) {
            $lastOfDay[substr(basename($file), 5, 10)] = $file;
        }
        foreach (array_reverse(self::all($dir)) as $file) { // oldest first
            preg_match(self::NAME, basename($file), $m);
            $day = "{$m[1]}-{$m[2]}";
            $firstOfMonth = !isset($months[$m[1]]);
            $months[$m[1]] = true;
            $keep = $day >= $yesterday || ($day >= $recent && $lastOfDay[$day] === $file) || ($firstOfMonth && $m[1] >= $yearAgo);
            if (!$keep) {
                unlink($file);
            }
        }
    }

    private static function tail(string $file): string
    {
        $handle = fopen($file, 'rb');
        fseek($handle, -min(300, (int) filesize($file)), SEEK_END);
        $text = (string) stream_get_contents($handle);
        fclose($handle);
        return $text;
    }
}
