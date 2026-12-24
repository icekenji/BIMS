<?php
declare(strict_types=1);
/**
 * AuditController — the protected audit log on screen (Bims\Controllers).
 * Read only: nothing here can change or remove an entry.
 *
 *  GET /api/audit          ?group=&staff_id=&outcome=&from=&to=&before=   audit.view
 *  GET /api/audit/verify   checks that no entry was changed or removed    audit.view_detail
 */

namespace Bims\Controllers;

use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\AuditLog;
use Bims\Models\AuditView;
use Bims\Security\AuthManager;

final class AuditController
{
    public function list(Request $req): never
    {
        $staff = AuthManager::requirePermission('audit.view');
        $filters = [];
        foreach (['group', 'staff_id', 'outcome', 'from', 'to', 'before'] as $name) {
            $filters[$name] = (string) $req->query($name, '');
        }
        try {
            $page = AuditView::entries($staff, $filters);
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok($page + ['people' => AuditView::people(), 'can_verify' => in_array('audit.view_detail', $staff['permissions'], true)]);
    }

    public function verify(Request $req): never
    {
        AuthManager::requirePermission('audit.view_detail');
        $result = AuditLog::verify();
        Response::ok(['intact' => $result['ok'], 'checked' => $result['checked'], 'broken_at' => $result['brokenAt'] ?? null]);
    }
}
