<?php
declare(strict_types=1);
/**
 * VirusScan — checks an uploaded file before it is kept (Bims\Security).
 *
 * VIRUS_SCAN in .env:
 *   auto      (default) Windows Defender on Windows, ClamAV when its service is
 *             found; without either, files are kept unscanned and System Status says so
 *   defender  Windows Defender
 *   clamav    the ClamAV service at CLAMAV_ADDRESS; use this on a Linux server
 *   off       no scan
 *
 * A chosen scanner that does not answer means the file is refused, not kept.
 */

namespace Bims\Security;

use Bims\Config\Config;
use Bims\Core\ErrorLog;
use RuntimeException;

final class VirusScan
{
    public const NAMES = ['defender' => 'Windows Defender', 'clamav' => 'ClamAV'];
    private const SECONDS = 30;
    private const CHUNK = 65536;

    /** @throws RuntimeException with a message for the sender when the file must not be kept */
    public static function check(string $path): void
    {
        try {
            $scanner = self::scanner();
            if ($scanner === null) {
                return;
            }
            $clean = self::clean($scanner, $path);
        } catch (RuntimeException $e) {
            ErrorLog::write($e);
            throw new RuntimeException('Files cannot be checked for viruses at the moment, so this one was not accepted. Try again later or tell the barangay office.');
        }
        if (!$clean) {
            ErrorLog::write(new RuntimeException('Virus scan (' . self::NAMES[$scanner] . ') refused an uploaded file.'));
            throw new RuntimeException('This file was refused by the virus scan. Choose another file.');
        }
    }

    /** 'defender', 'clamav' or null when nothing scans. */
    public static function scanner(): ?string
    {
        $choice = strtolower(trim((string) (Config::get('VIRUS_SCAN') ?: 'auto')));
        return match ($choice) {
            'defender', 'clamav' => $choice,
            'off'  => null,
            'auto' => PHP_OS_FAMILY === 'Windows' && is_file(self::defenderProgram()) ? 'defender' : (@file_exists(self::clamAddress()) ? 'clamav' : null),
            // A typing mistake must not switch the scan off.
            default => throw new RuntimeException('VIRUS_SCAN in .env must be auto, defender, clamav or off.'),
        };
    }

    /** @throws RuntimeException when the scanner itself does not work */
    public static function clean(string $scanner, string $path): bool
    {
        return $scanner === 'defender' ? self::defender($path) : self::clamav($path);
    }

    private static function defender(string $path): bool
    {
        $file = realpath($path);
        if ($file === false) {
            throw new RuntimeException('Virus scan: the file is gone.');
        }
        $process = proc_open([self::defenderProgram(), '-Scan', '-ScanType', '3', '-File', $file, '-DisableRemediation'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Virus scan: Windows Defender could not be started.');
        }
        fclose($pipes[0]);
        $until = microtime(true) + self::SECONDS;
        while (($status = proc_get_status($process))['running']) { // it prints only a few lines, so it cannot get stuck on a full pipe
            if (microtime(true) > $until) {
                proc_terminate($process);
                throw new RuntimeException('Virus scan: Windows Defender took too long.');
            }
            usleep(10000);
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);
        return self::defenderResult((int) $status['exitcode'], $output);
    }

    /** 0 is clean; 2 means a threat, and also any failure, which names an error number. Public for tests. */
    public static function defenderResult(int $exit, string $output): bool
    {
        if ($exit === 0) {
            return true;
        }
        if ($exit !== 2 || preg_match('/\bhr\s*=\s*0x|0x8[0-9a-f]{7}/i', $output) === 1) {
            throw new RuntimeException("Virus scan: Windows Defender did not work (exit $exit).");
        }
        return false;
    }

    /** The ClamAV service: the file goes over its socket, so it needs no rights on our folders. */
    private static function clamav(string $path): bool
    {
        $address = self::clamAddress();
        $socket = @stream_socket_client(str_contains($address, '://') ? $address : "unix://$address", $code, $reason, 5);
        $file = @fopen($path, 'rb');
        if ($socket === false || $file === false) {
            throw new RuntimeException('Virus scan: ' . ($socket === false ? "ClamAV does not answer ($reason)." : 'the file is gone.'));
        }
        stream_set_timeout($socket, self::SECONDS);
        fwrite($socket, "zINSTREAM\0");
        while (($part = fread($file, self::CHUNK)) !== '' && $part !== false) {
            $data = pack('N', strlen($part)) . $part;
            for ($sent = 0; $sent < strlen($data); $sent += $n) {
                $n = @fwrite($socket, substr($data, $sent));
                if ($n === false || $n === 0) {
                    break 2; // it stopped reading, for example because the file is too large for it
                }
            }
        }
        @fwrite($socket, pack('N', 0));
        $answer = rtrim((string) stream_get_contents($socket), "\0\n");
        fclose($file);
        fclose($socket);
        if (str_ends_with($answer, ' FOUND')) {
            return false;
        }
        if ($answer !== 'stream: OK') {
            throw new RuntimeException('Virus scan: ClamAV answered "' . substr($answer, 0, 100) . '".');
        }
        return true;
    }

    private static function clamAddress(): string
    {
        return (string) (Config::get('CLAMAV_ADDRESS') ?: '/var/run/clamav/clamd.ctl');
    }

    private static function defenderProgram(): string
    {
        return (getenv('ProgramFiles') ?: 'C:\Program Files') . '\Windows Defender\MpCmdRun.exe';
    }
}
