<?php
declare(strict_types=1);
/**
 * Script — runs a program from scripts/ for the website (Bims\Backup). Those
 * programs use the maintenance database account, which the website itself never
 * does. The names and arguments are chosen in the code, never by the caller of a page.
 */

namespace Bims\Backup;

use Bims\Config\Config;
use RuntimeException;

final class Script
{
    /** @param list<string> $arguments @return array{0:int,1:string} exit code and what it printed */
    public static function run(string $name, array $arguments = [], string $input = ''): array
    {
        $out = tempnam(Backup::directory(), '.out-');
        try {
            $process = proc_open([self::php(), '-d', 'variables_order=EGPCS', dirname(__DIR__, 2) . "/scripts/$name", ...$arguments],
                [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($process)) {
                throw new RuntimeException("Could not start $name.");
            }
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
            return [proc_close($process), (string) file_get_contents($out)];
        } finally {
            @unlink($out);
        }
    }

    /** The command-line PHP. Inside Apache, PHP_BINARY names Apache itself. */
    private static function php(): string
    {
        $file = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';
        foreach (array_filter([Config::get('PHP_CLI'), basename(PHP_BINARY) === $file ? PHP_BINARY : null, PHP_BINDIR . "/$file", "C:/xampp/php/$file", '/usr/bin/php', '/usr/local/bin/php', '/opt/lampp/bin/php']) as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        throw new RuntimeException('The command-line PHP was not found. Set PHP_CLI in .env to its location.');
    }
}
