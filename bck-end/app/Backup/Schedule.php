<?php
declare(strict_types=1);
/**
 * Schedule — how often a backup is made by itself (Bims\Backup).
 *
 * The choice is a small file next to the backups, not a database setting, so
 * restoring an old backup does not change it. Windows Task Scheduler (or cron)
 * runs "backup.php --due" every 15 minutes; that asks due() whether it is time.
 */

namespace Bims\Backup;

use RuntimeException;

final class Schedule
{
    /** Hours between backups; 0 = off. */
    public const CHOICES = [0, 1, 6, 12, 24];
    /** No visit for this long means the scheduled task is not running. */
    private const MISSING_AFTER = 3600;
    /** After a failure, wait before trying again. */
    private const RETRY_AFTER = 3300;

    public static function hours(): int
    {
        $hours = self::read()['hours'] ?? 0;
        return in_array($hours, self::CHOICES, true) ? $hours : 0;
    }

    public static function set(mixed $hours): void
    {
        if (!in_array($hours, self::CHOICES, true)) {
            throw new RuntimeException('VALIDATION: Choose how often to back up from the list.');
        }
        self::write(['hours' => $hours]);
    }

    /** For the page. @return array{hours:int, choices:list<int>, running:bool, next:?string} */
    public static function describe(): array
    {
        $hours = self::hours();
        $last = strtotime(Backup::status()['last_success']['at'] ?? '') ?: 0;
        return ['hours' => $hours, 'choices' => self::CHOICES, 'running' => time() - (self::read()['visited'] ?? 0) < self::MISSING_AFTER,
            'next' => $hours === 0 ? null : date('Y-m-d H:i:s', max(time(), $last + $hours * 3600))];
    }

    /** Called by the scheduled task. Remembers the visit, and says whether to make a backup now. */
    public static function due(): bool
    {
        self::write(['visited' => time()]);
        $hours = self::hours();
        $status = Backup::status();
        $ago = static fn (string $what): int => time() - (strtotime($status[$what]['at'] ?? '') ?: 0);
        // A minute early is on time: the task never runs at exactly the same second.
        return $hours !== 0 && !Restore::running() && $ago('last_success') >= $hours * 3600 - 60 && $ago('last_failure') >= self::RETRY_AFTER;
    }

    private static function read(): array
    {
        $file = self::file();
        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    private static function write(array $changes): void
    {
        if (file_put_contents(self::file(), json_encode($changes + self::read()), LOCK_EX) === false) {
            throw new RuntimeException('The backup schedule could not be saved.');
        }
    }

    private static function file(): string
    {
        return Backup::directory() . '/schedule.json';
    }
}
