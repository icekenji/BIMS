<?php
declare(strict_types=1);
/**
 * SharedStateController — the staff pages' shared working data
 * (Bims\Controllers). Rules live in Bims\Models\SharedState.
 *
 *  GET  /api/shared/state[?since=N]  what this account may read; when nothing
 *                                    changed since N, only the revision
 *  POST /api/shared/changes          { base_revision, changes: [...] }
 */

namespace Bims\Controllers;

use Bims\Core\Database;
use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\AnswerCache;
use Bims\Models\AuditLog;
use Bims\Models\SharedState;
use Bims\Security\AuthManager;
use Bims\Security\RateLimiter;

final class SharedStateController
{
    public function get(Request $req): never
    {
        $staff = $this->staff();
        $since = $req->query('since');
        if ($since !== null && (int) $since === SharedState::revision()) {
            Response::ok(['revision' => (int) $since, 'unchanged' => true]);
        }
        $people = in_array('resident.view', $staff['permissions'], true) ? Database::all(
            "SELECT sa.staff_id, sa.username, sa.full_name, sa.account_status, MIN(r.role_code) AS role_code
               FROM staff_accounts sa
               LEFT JOIN staff_roles sr ON sr.staff_id = sa.staff_id
               LEFT JOIN roles r ON r.role_id = sr.role_id
              GROUP BY sa.staff_id, sa.username, sa.full_name, sa.account_status ORDER BY sa.full_name"
        ) : [];
        $people = SharedState::encode($people);
        AnswerCache::send('state:' . md5($people), $staff['permissions'], static function () use ($staff, $people): string {
            $loaded = SharedState::load($staff);
            return '{"revision":' . $loaded['revision'] . ',"staff":' . $people . ',"state":' . $loaded['state'] . '}';
        });
    }

    public function save(Request $req): never
    {
        $staff = $this->staff();
        $body = $req->jsonObject();
        $changes = $body->changes ?? null;
        if (!is_int($body->base_revision ?? null) || !is_array($changes)) {
            Response::badRequest('Malformed save request.');
        }
        try {
            $result = SharedState::apply($staff, $body->base_revision, $changes);
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'FORBIDDEN: ')) {
                AuditLog::record([
                    'action'   => 'access.denied',
                    'decision' => 'shared.save',
                    'reason'   => $e->getMessage(),
                    'outcome'  => 'denied',
                    'ip_hash'  => RateLimiter::hashIp($req->clientIp()),
                ], (int) $staff['staff_id'], $staff['username']);
                Response::forbidden(substr($e->getMessage(), strlen('FORBIDDEN: ')));
            }
            Response::fromError($e);
        }
        Response::ok($result);
    }

    private function staff(): array
    {
        $staff = AuthManager::currentStaff();
        if ($staff === null) {
            Response::unauthorized('Not authenticated.');
        }
        return $staff;
    }
}
