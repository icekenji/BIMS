<?php
declare(strict_types=1);
/**
 * ResidentController — the resident list for staff pages (Bims\Controllers).
 *
 * Read only. Residents are added and changed through the reviewed workflow in
 * Bims\Models\SharedState; there is deliberately no other way in.
 *
 *  GET /api/residents?page=&per_page=   resident.view
 */

namespace Bims\Controllers;

use Bims\Core\Database;
use Bims\Core\Request;
use Bims\Models\AnswerCache;
use Bims\Security\AuthManager;
use Bims\Security\MinorGuard;
use Bims\Security\NameGuard;

final class ResidentController
{
    public function list(Request $req): never
    {
        $staff = AuthManager::requirePermission('resident.view');
        $page = max(1, (int) $req->query('page', '1'));
        $perPage = min(10000, max(1, (int) $req->query('per_page', '25')));

        AnswerCache::send("residents:$page:$perPage", $staff['permissions'], fn (): string => $this->rows($staff, $page, $perPage));
    }

    /** One page of the list, as JSON text. */
    private function rows(array $staff, int $page, int $perPage): string
    {
        // Not ordered by name: that would hint at the names MinorGuard removes.
        $rows = Database::all(
            'SELECT resident_id, resident_ref, last_name, first_name, middle_name, name_suffix,
                    birth_date, birth_place, sex, civil_status, citizenship,
                    house_no, street, sitio, purok_code, mobile_number, email,
                    record_status, verification_status, revision, created_at, updated_at
             FROM residents
             WHERE is_deleted = 0
             ORDER BY resident_id
             LIMIT ? OFFSET ?',
            [$perPage, ($page - 1) * $perPage]
        );
        if (NameGuard::appliesTo($staff['permissions'])) {
            $rows = array_map([NameGuard::class, 'residentRow'], $rows);
        } elseif (MinorGuard::appliesTo($staff['permissions'])) {
            $rows = array_map([MinorGuard::class, 'residentRow'], $rows);
        }
        $total = Database::one('SELECT COUNT(*) AS n FROM residents WHERE is_deleted = 0');

        return json_encode([
            'data'    => $rows,
            'page'    => $page,
            'perPage' => $perPage,
            'total'   => (int) $total['n'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
