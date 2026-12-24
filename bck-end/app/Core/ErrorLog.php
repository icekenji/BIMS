<?php
declare(strict_types=1);
/**
 * ErrorLog — every server error goes to storage/logs/bims-YYYY-MM.log
 * (Bims\Core), whatever the settings. The person using the page only sees a
 * short reference, which finds the entry in the log.
 *
 * Entries say what failed and where, but leave out submitted values, because
 * those can be personal information.
 */

namespace Bims\Core;

final class ErrorLog
{
    /** Call once, before anything else can fail. */
    public static function register(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        ini_set('error_log', dirname(__DIR__, 2) . '/storage/logs/bims-' . date('Y-m') . '.log');
        error_reporting(E_ALL);
        set_exception_handler(static fn (\Throwable $e) => Response::serverError($e));
        register_shutdown_function(static function (): void {
            $error = error_get_last();
            // PHP has already logged fatal errors; the caller still needs an answer.
            if ($error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) && !headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                echo '{"ok":false,"error":{"code":"server_error","message":"Unexpected error. Please retry."}}';
            }
        });
    }

    /** @return string reference to show to the person */
    public static function write(\Throwable $e): string
    {
        $reference = strtoupper(bin2hex(random_bytes(4)));
        $lines = [];
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $lines[] = get_class($cause) . ': ' . self::withoutValues($cause->getMessage()) . ' at ' . self::place($cause->getFile(), $cause->getLine());
        }
        $path = [];
        foreach (array_slice($e->getTrace(), 0, 8) as $frame) {
            if (isset($frame['file'])) {
                $path[] = self::place($frame['file'], $frame['line'] ?? 0);
            }
        }
        $request = ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');
        error_log("[$reference] $request | " . implode(' | caused by ', $lines) . ' | via ' . implode(' < ', $path));
        return $reference;
    }

    /** Database messages quote the rejected value. */
    private static function withoutValues(string $message): string
    {
        return (string) preg_replace("/(Duplicate entry|value:) '.*?'(?= for |$)/s", "$1 '...'", str_replace(["\r", "\n"], ' ', $message));
    }

    private static function place(string $file, int $line): string
    {
        return str_replace('\\', '/', substr($file, strlen(dirname(__DIR__, 2)) + 1)) . ':' . $line;
    }
}
