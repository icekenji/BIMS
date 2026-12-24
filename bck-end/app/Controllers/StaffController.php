<?php
declare(strict_types=1);
/**
 * StaffController — managing staff accounts (Bims\Controllers). All need
 * user.manage; giving or changing a role also needs role.grant. Rules live in
 * Bims\Models\User.
 *
 *  GET  /api/staff
 *  POST /api/staff                  { username, full_name, email, role }
 *  POST /api/staff/{id}             { full_name, email, role, status, updated_at }
 *  POST /api/staff/{id}/password    new temporary password
 *  POST /api/staff/{id}/two-step-reset   lost phone: connect a new app
 */

namespace Bims\Controllers;

use Bims\Core\Request;
use Bims\Core\Response;
use Bims\Models\User;
use Bims\Security\AuthManager;
use Bims\Security\Validator;

final class StaffController
{
    public function list(Request $req): never
    {
        $id = (int) AuthManager::requirePermission('user.manage')['staff_id'];
        Response::ok(['accounts' => User::all($id), 'roles' => User::manageableRoles($id)]);
    }

    public function create(Request $req): never
    {
        $actor = $this->manager();
        $clean = $this->fields($req);
        try {
            $created = User::add($actor, trim((string) $req->input('username', '')), $clean['full_name'], $clean['email'] ?? null, $clean['role']);
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok($created);
    }

    public function update(Request $req, array $params): never
    {
        $actor = $this->manager();
        $clean = $this->fields($req);
        try {
            User::change($actor, (int) $params['id'], $clean['full_name'], $clean['email'] ?? null, $clean['role'],
                (string) $req->input('status', ''), (string) $req->input('updated_at', ''));
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok(['saved' => true]);
    }

    public function resetPassword(Request $req, array $params): never
    {
        $actor = $this->manager();
        try {
            $password = User::resetPassword($actor, (int) $params['id']);
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok(['temporary_password' => $password]);
    }

    public function resetTwoStep(Request $req, array $params): never
    {
        $actor = $this->manager();
        try {
            User::resetTwoStep($actor, (int) $params['id']);
        } catch (\RuntimeException $e) {
            Response::fromError($e);
        }
        Response::ok(['reset' => true]);
    }

    private function manager(): int
    {
        AuthManager::requirePermission('user.manage');
        return (int) AuthManager::requirePermission('role.grant')['staff_id'];
    }

    /** @return array{full_name:string, email?:string, role:string} */
    private function fields(Request $req): array
    {
        $v = (new Validator())
            ->field('full_name', $req->input('full_name'))->required()->string(2, 160)
            ->field('email', $req->input('email'))->email()
            ->field('role', $req->input('role'))->required()->string(2, 40);
        if ($v->fails()) {
            Response::unprocessable('Check the account details: ' . implode(' ', array_unique($v->errors())), $v->errors());
        }
        return $v->validated();
    }
}
