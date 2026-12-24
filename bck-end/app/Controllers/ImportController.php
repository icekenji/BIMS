<?php
declare(strict_types=1);
/**
 * ImportController — undoing an imported file (Bims\Controllers). Needs both the
 * import and the approval permission. Rules live in Bims\Models\ImportUndo.
 *
 *  GET  /api/imports/{batch}/undo   what would be undone and what would stay
 *  POST /api/imports/{batch}/undo   { reason, rows }  rows: the number shown before
 */

namespace Bims\Controllers;

use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\ImportUndo;
use Bims\Security\AuthManager;

final class ImportController
{
    public function preview(Request $req, array $params): never
    {
        $this->staff();
        try {
            $plan = ImportUndo::preview((string) $params['batch']);
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok($plan);
    }

    public function undo(Request $req, array $params): never
    {
        $staff = $this->staff();
        $reason = $req->input('reason');
        $reason = is_string($reason) ? trim($reason) : '';
        if (mb_strlen($reason) < 8 || mb_strlen($reason) > 500 || strpbrk($reason, '<>') !== false) {
            Response::unprocessable('Enter a reason of 8 to 500 characters.', ['reason' => 'required']);
        }
        $rows = $req->input('rows');
        if (!is_int($rows)) {
            Response::badRequest('Look at the import before undoing it.');
        }
        try {
            $result = ImportUndo::run($staff, (string) $params['batch'], $reason, $rows);
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok($result);
    }

    private function staff(): array
    {
        AuthManager::requirePermission('migration.stage');
        return AuthManager::requirePermission('submission.decide');
    }
}
