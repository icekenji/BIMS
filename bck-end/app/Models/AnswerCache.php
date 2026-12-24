<?php
declare(strict_types=1);
/**
 * AnswerCache — the large answers every staff page asks for: the shared records
 * and the resident list (Bims\Models). Preparing them for thousands of residents
 * takes most of a second, and usually nothing changed since the last page.
 *
 * An answer is reused only for the same permissions, on the same day (who is a
 * minor changes at midnight), while nobody saved anything. The files hold resident
 * details, so they are encrypted, like the restricted answers in the database.
 * Anything wrong with a file only means the answer is prepared again.
 */

namespace Bims\Models;

use Bims\Core\Database;
use Bims\Core\Response;
use Bims\Security\FieldVault;

final class AnswerCache
{
    private const PURPOSE = 'answer-cache';
    private const KEEP = 20;

    /**
     * Send the answer, prepared now or earlier.
     * @param string $name what is asked, with everything besides the records that decides the answer
     * @param list<string> $permissions
     * @param callable():string $prepare returns JSON text
     */
    public static function send(string $name, array $permissions, callable $prepare): never
    {
        if (!Response::canCompress()) {
            Response::rawOk($prepare());
        }
        sort($permissions);
        $state = self::state();
        $file = self::folder() . '/' . hash('sha256', json_encode([$name, $permissions, $state, date('Y-m-d'), self::program()], JSON_THROW_ON_ERROR));
        $body = self::read($file);
        if ($body === null) {
            $body = Response::compress($prepare());
            if (self::state() === $state) { // otherwise someone saved in the meantime
                self::write($file, $body);
            }
        }
        Response::compressedOk($body);
    }

    /** Forget everything, after the data was replaced. */
    public static function clear(): void
    {
        array_map('unlink', self::files());
    }

    /** Changes with every save. The time keeps a restored database apart from the one before it. */
    private static function state(): string
    {
        $row = Database::one('SELECT setting_value, updated_at FROM settings WHERE setting_key = ?', [SharedState::REVISION_KEY]);
        return ($row['setting_value'] ?? '') . '@' . ($row['updated_at'] ?? '');
    }

    /** Changes when an update replaces the code that decides what may be seen. */
    private static function program(): string
    {
        $base = dirname(__DIR__);
        $files = ['Models/SharedState.php', 'Security/MinorGuard.php', 'Security/NameGuard.php', 'Security/FieldVault.php', 'Controllers/ResidentController.php', 'Controllers/SharedStateController.php'];
        return implode(',', array_map(static fn (string $f): int => (int) filemtime("$base/$f"), $files));
    }

    private static function read(string $file): ?string
    {
        $sealed = is_file($file) ? @file_get_contents($file) : false;
        try {
            return $sealed === false ? null : FieldVault::unlock(self::PURPOSE, $sealed);
        } catch (\RuntimeException) {
            return null;
        }
    }

    private static function write(string $file, string $body): void
    {
        $folder = dirname($file);
        if (!is_dir($folder) && !@mkdir($folder, 0770, true) && !is_dir($folder)) {
            return;
        }
        $temporary = $file . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, FieldVault::lock(self::PURPOSE, $body)) === false || !@rename($temporary, $file)) {
            @unlink($temporary);
            return;
        }
        $files = self::files();
        if (count($files) > self::KEEP) {
            $ages = array_map(static fn (string $f): int => (int) @filemtime($f), $files);
            array_multisort($ages, SORT_DESC, $files);
            foreach (array_slice($files, self::KEEP) as $old) {
                @unlink($old);
            }
        }
    }

    /** @return list<string> */
    private static function files(): array
    {
        return glob(self::folder() . '/[0-9a-f]*') ?: [];
    }

    private static function folder(): string
    {
        return dirname(__DIR__, 2) . '/storage/cache';
    }
}
