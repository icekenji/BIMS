<?php
declare(strict_types=1);
/**
 * Migrations — which files in database/migrations have been applied, and
 * whether an applied file was changed afterwards (Bims\Core).
 *
 * Each applied file is remembered by its SHA-256 checksum. An applied
 * migration must never be edited: databases that already ran it would silently
 * differ from new ones. Make a new file with the next version number instead.
 */

namespace Bims\Core;

use Bims\Backup\Backup;
use RuntimeException;

final class Migrations
{
    /** The version created by the two schema files; it has no migration file. */
    private const BASELINE = '1.0.0';

    /**
     * @return array{current:string, pending:list<string>, changed:list<string>, unknown:list<string>, unrecorded:list<string>}
     *   pending: not applied yet; changed: edited after being applied; unknown:
     *   applied, but this program has no such file; unrecorded: no checksum yet.
     */
    public static function state(): array
    {
        $files = self::files();
        // "SELECT *" because the checksum column only exists from 1.8.0.
        $applied = array_column(Database::all('SELECT * FROM schema_migrations'), null, 'version');
        $versions = array_map('strval', array_keys($applied));
        usort($versions, 'version_compare');

        $state = ['current' => (string) end($versions), 'pending' => [], 'changed' => [], 'unknown' => [], 'unrecorded' => []];
        foreach ($files as $version => $path) {
            $checksum = $applied[$version]['checksum'] ?? null;
            if (!isset($applied[$version])) {
                $state['pending'][] = $version;
            } elseif ($checksum === null) {
                $state['unrecorded'][] = $version;
            } elseif (!hash_equals($checksum, self::checksum($path))) {
                $state['changed'][] = $version;
            }
        }
        $state['unknown'] = array_values(array_diff($versions, array_keys($files), [self::BASELINE]));
        return $state;
    }

    /** Run one pending file with the mysql program, then confirm that it finished. */
    public static function apply(string $version, string $work): void
    {
        $path = self::files()[$version] ?? throw new RuntimeException("There is no migration $version.");
        Backup::mysql('mysql', ['--default-character-set=utf8mb4', Backup::databaseName()], $work, $path);
        if (Database::one('SELECT version FROM schema_migrations WHERE version = ?', [$version]) === null) {
            throw new RuntimeException("Migration $version ran but did not record itself as applied.");
        }
    }

    /**
     * Remember the checksum of applied files that have none yet.
     * @return list<string>
     */
    public static function recordChecksums(): array
    {
        $files = self::files();
        $versions = self::state()['unrecorded'];
        foreach ($versions as $version) {
            Database::run('UPDATE schema_migrations SET checksum = ? WHERE version = ? AND checksum IS NULL', [self::checksum($files[$version]), $version]);
        }
        return $versions;
    }

    /** Line endings are ignored: Git may change them between computers. */
    private static function checksum(string $path): string
    {
        $text = file_get_contents($path);
        if ($text === false) {
            throw new RuntimeException('Could not read ' . basename($path) . '.');
        }
        return hash('sha256', str_replace("\r\n", "\n", $text));
    }

    /** @return array<string,string> version => path, oldest first */
    private static function files(): array
    {
        $files = [];
        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [] as $path) {
            $files[basename($path, '.sql')] = $path;
        }
        uksort($files, 'version_compare');
        return $files;
    }
}
