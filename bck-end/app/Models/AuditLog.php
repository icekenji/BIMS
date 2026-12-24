<?php
declare(strict_types=1);
/**
 * AuditLog — tamper-evident, hash-chained audit writer (Bims\Models).
 *
 * Each row stores prev_hash (previous row's row_hash) and its own row_hash.
 * Two formats exist, told apart by audit_log.hash_version:
 *
 *   1  SHA-256 over the action fields only. Legacy rows; still verified, but
 *      they never covered the actor, the reason or the time.
 *   2  HMAC-SHA-256 over every meaningful column, including the actor and the
 *      time, keyed from APP_KEY. Someone with database access but not the
 *      server key can neither edit a row nor recompute a matching hash.
 *
 * The newest row_hash is also kept in settings('audit.chain_head'). Writers
 * lock that row, so concurrent requests cannot fork the chain, and removing
 * the newest rows is detected as well.
 *
 * The chain is append-only; corrections are new rows (decision='reversal').
 * Changing APP_KEY makes existing version-2 rows unverifiable.
 */

namespace Bims\Models;

use Bims\Config\Config;
use Bims\Core\Database;

final class AuditLog
{
    private const GENESIS = 'GENESIS';
    private const HEAD_KEY = 'audit.chain_head';
    private const VERSION = 2;
    private const VERIFY_BATCH = 1000;

    /**
     * Append one audit event. Must be called on the session that performed
     * the action (actor_staff_id null + actor_label for public actors).
     * Joins the caller's transaction when there is one, so the event and the
     * change it describes are saved together or not at all.
     *
     * @param array{
     *   action:string, record_type?:string, record_id?:int|string|null,
     *   scope?:string|null, decision?:string|null, reason?:string|null,
     *   change_detail?:array|null, request_ref?:string|null,
     *   outcome?:string, ip_hash?:string|null
     * } $event
     * @param int|null $actorStaffId
     * @param string|null $actorLabel e.g. 'public:anonymous'
     */
    public static function record(
        array $event,
        ?int $actorStaffId = null,
        ?string $actorLabel = null,
    ): void {
        // Cut to the column sizes first: the hash must cover what is stored.
        $row = [
            'actor_staff_id' => $actorStaffId,
            'actor_label'    => self::fit($actorLabel, 120),
            'action'         => self::fit($event['action'], 80),
            'record_type'    => self::fit($event['record_type'] ?? null, 60),
            'record_id'      => self::fit($event['record_id'] ?? null, 60),
            'scope'          => self::fit($event['scope'] ?? null, 120),
            'decision'       => self::fit($event['decision'] ?? null, 40),
            'reason'         => self::fit($event['reason'] ?? null, 500),
            'change_detail'  => isset($event['change_detail'])
                ? json_encode($event['change_detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : null,
            'request_ref'    => self::fit($event['request_ref'] ?? null, 24),
            'outcome'        => $event['outcome'] ?? 'success',
            'ip_hash'        => $event['ip_hash'] ?? null,
        ];

        Database::transaction(static function () use ($row): void {
            $prev = self::lockHead();
            $row['at'] = time();
            $hash = self::hashV2($prev, $row);
            Database::insert(
                'INSERT INTO audit_log
                   (actor_staff_id, actor_label, action, record_type, record_id,
                    scope, decision, reason, change_detail, request_ref, outcome,
                    ip_hash, created_at, prev_hash, row_hash, hash_version)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?), ?, ?, ?)',
                [...array_values($row), $prev === self::GENESIS ? null : $prev, $hash, self::VERSION]
            );
            Database::run('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [$hash, self::HEAD_KEY]);
        });
    }

    private static function fit(mixed $value, int $max): ?string
    {
        return $value === null ? null : mb_substr((string) $value, 0, $max);
    }

    /** Lock the chain head until commit and return the hash to link to. */
    private static function lockHead(): string
    {
        $head = Database::one('SELECT setting_value FROM settings WHERE setting_key = ? FOR UPDATE', [self::HEAD_KEY]);
        if ($head === null) {
            throw new \RuntimeException('Audit chain head is missing; apply database/migrations/1.1.0.sql.');
        }
        return $head['setting_value'] === '' ? self::GENESIS : (string) $head['setting_value'];
    }

    /** @param array<string,mixed> $r row values plus 'at' (Unix time) */
    private static function hashV2(string $prev, array $r): string
    {
        $payload = [self::VERSION, $prev];
        foreach (['actor_staff_id', 'actor_label', 'action', 'record_type', 'record_id', 'scope', 'decision',
                  'reason', 'change_detail', 'request_ref', 'outcome', 'ip_hash', 'at'] as $field) {
            $payload[] = $r[$field] === null ? null : (string) $r[$field];
        }
        $key = hash_hmac('sha256', 'bims-audit-chain-v2', Config::appKey(), true);
        return hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $key);
    }

    /** Legacy hash; the field order is part of the format. */
    private static function hashV1(string $prev, array $r): string
    {
        $detail = '';
        if ($r['change_detail'] !== null) {
            $data = json_decode((string) $r['change_detail'], true) ?? [];
            self::ksortRecursive($data);
            $detail = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $payload = [
            'prev'     => $prev,
            'action'   => $r['action'],
            'rtype'    => $r['record_type'] ?? '',
            'rid'      => $r['record_id'] ?? '',
            'scope'    => $r['scope'] ?? '',
            'decision' => $r['decision'] ?? '',
            'detail'   => $detail,
            'ref'      => $r['request_ref'] ?? '',
            'outcome'  => $r['outcome'],
            'ip'       => $r['ip_hash'] ?? '',
        ];
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function ksortRecursive(array &$a): void
    {
        ksort($a);
        foreach ($a as &$v) {
            if (is_array($v)) {
                self::ksortRecursive($v);
            }
        }
    }

    /**
     * Verify the whole chain from the start.
     * @return array{ok:bool, checked:int, brokenAt?:int}
     */
    public static function verify(): array
    {
        // One consistent snapshot, so events written meanwhile are not misread.
        return Database::transaction(static function (): array {
            $head = Database::one('SELECT setting_value FROM settings WHERE setting_key = ?', [self::HEAD_KEY]);
            $prev = self::GENESIS;
            $checked = 0;
            $lastId = 0;
            $sawV2 = false;
            do {
                $rows = Database::all(
                    'SELECT audit_id, prev_hash, row_hash, hash_version, actor_staff_id, actor_label,
                            action, record_type, record_id, scope, decision, reason, change_detail,
                            request_ref, outcome, ip_hash, UNIX_TIMESTAMP(created_at) AS at
                       FROM audit_log WHERE audit_id > ? ORDER BY audit_id ASC LIMIT ' . self::VERIFY_BATCH,
                    [$lastId]
                );
                foreach ($rows as $r) {
                    $checked++;
                    $lastId = (int) $r['audit_id'];
                    $isV2 = (int) $r['hash_version'] === self::VERSION;
                    $linked = hash_equals($prev === self::GENESIS ? '' : $prev, (string) ($r['prev_hash'] ?? ''));
                    // An unkeyed row after a keyed one can only be a forgery.
                    $downgraded = $sawV2 && !$isV2;
                    $expected = $isV2 ? self::hashV2($prev, $r) : self::hashV1($prev, $r);
                    if (!$linked || $downgraded || !hash_equals($expected, (string) $r['row_hash'])) {
                        return ['ok' => false, 'checked' => $checked, 'brokenAt' => $lastId];
                    }
                    $sawV2 = $sawV2 || $isV2;
                    $prev = (string) $r['row_hash'];
                }
            } while (count($rows) === self::VERIFY_BATCH);

            // The newest rows were removed, or the head was replaced.
            $expectedHead = $prev === self::GENESIS ? '' : $prev;
            if ($head === null || !hash_equals($expectedHead, (string) $head['setting_value'])) {
                return ['ok' => false, 'checked' => $checked, 'brokenAt' => $lastId];
            }
            return ['ok' => true, 'checked' => $checked];
        });
    }
}
