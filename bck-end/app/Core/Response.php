<?php
declare(strict_types=1);
/**
 * Response — JSON API output with safe error mapping (Bims\Core).
 *
 * Follows Documentation/03 API conventions: stable error codes, safe
 * messages, field paths. Never leaks stack traces, SQL or paths to the
 * client; errors are written to storage/logs (see ErrorLog).
 */

namespace Bims\Core;

final class Response
{
    /** Emit a JSON response and terminate. */
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function ok(mixed $data): never
    {
        self::json(['ok' => true, 'data' => $data]);
    }

    /** 200 with data that is already JSON text; compressed, as it can be large. */
    public static function rawOk(string $json): never
    {
        if (self::canCompress()) {
            self::compressedOk(self::compress($json));
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Vary: Accept-Encoding');
        echo '{"ok":true,"data":', $json, '}';
        exit;
    }

    public static function canCompress(): bool
    {
        return str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') && !ini_get('zlib.output_compression');
    }

    /** A whole answer, ready for compressedOk(). */
    public static function compress(string $json): string
    {
        return (string) gzencode('{"ok":true,"data":' . $json . '}', 1);
    }

    public static function compressedOk(string $body): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Vary: Accept-Encoding');
        header('Content-Encoding: gzip');
        echo $body;
        exit;
    }

    /** Send a private file; the caller has checked access and logged it. */
    public static function file(string $path, string $mime, string $name, bool $download): never
    {
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename*=UTF-8''" . rawurlencode($name));
        readfile($path);
        exit;
    }

    /** Turn a model's coded error ("CONFLICT: ...") into its HTTP response. */
    public static function fromError(\RuntimeException $e): never
    {
        [$code, $message] = explode(': ', $e->getMessage(), 2) + [1 => ''];
        match ($code) {
            'NOT_FOUND'  => self::notFound('Record not found.'),
            'CONFLICT'   => self::conflict($message),
            'VALIDATION' => self::unprocessable($message),
            'FORBIDDEN'  => self::forbidden($message),
            'GATES_OPEN' => self::conflict('This request is not ready to be issued.', ['gates' => explode(',', $message)]),
            default      => self::serverError($e),
        };
    }

    /** 400 malformed request. */
    public static function badRequest(string $message, array $fields = []): never
    {
        self::json(['ok' => false, 'error' => ['code' => 'bad_request', 'message' => $message, 'fields' => $fields]], 400);
    }

    /** 422 validation failure. */
    public static function unprocessable(string $message, array $fields = []): never
    {
        self::json(['ok' => false, 'error' => ['code' => 'validation_failed', 'message' => $message, 'fields' => $fields]], 422);
    }

    /** 401 absent/expired authentication. */
    public static function unauthorized(string $message = 'Authentication required.'): never
    {
        self::json(['ok' => false, 'error' => ['code' => 'unauthenticated', 'message' => $message]], 401);
    }

    /** 403 denied access (safe to disclose). */
    public static function forbidden(string $message = 'Access denied.'): never
    {
        self::json(['ok' => false, 'error' => ['code' => 'forbidden', 'message' => $message]], 403);
    }

    /** 404 neutral — existence is protected, no differences for missing records. */
    public static function notFound(string $message = 'Not found.'): never
    {
        self::json(['ok' => false, 'error' => ['code' => 'not_found', 'message' => $message]], 404);
    }

    /** 409 stale revision / conflicting state. */
    public static function conflict(string $message = 'State changed; reload and retry.', array $fields = []): never
    {
        self::json(['ok' => false, 'error' => ['code' => 'conflict', 'message' => $message, 'fields' => $fields]], 409);
    }

    /** 429 rate limited. */
    public static function tooManyAttempts(int $retryAfterSeconds): never
    {
        header('Retry-After: ' . max(1, $retryAfterSeconds));
        self::json(['ok' => false, 'error' => ['code' => 'rate_limited', 'message' => 'Too many attempts. Try again later.']], 429);
    }

    /** 503 closed for a moment, for everyone. */
    public static function unavailable(string $message): never
    {
        header('Retry-After: 60');
        self::json(['ok' => false, 'error' => ['code' => 'unavailable', 'message' => $message]], 503);
    }

    /** 500 — safe generic body; detail only in server logs. */
    public static function serverError(\Throwable $e): never
    {
        $reference = ErrorLog::write($e);
        self::json(['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'Unexpected error. Please retry. If it happens again, report reference ' . $reference . '.', 'reference' => $reference]], 500);
    }
}
