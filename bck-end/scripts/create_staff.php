<?php
declare(strict_types=1);
/**
 * create_staff.php — CLI: add a staff sign-in account. Accounts are normally
 * added on the Users & Permissions page; this is for setup and recovery.
 *
 * Usage (from the bck-end directory):
 *   php scripts/create_staff.php <username> <role> "<Full name>"
 *
 * Roles: barangay_admin, secretary, staff, official, system_admin, super_admin
 * Prints a temporary password, which must be replaced at the first sign-in.
 */

use Bims\Config\Config;
use Bims\Models\User;

require dirname(__DIR__) . '/autoload.php';
Config::load(dirname(__DIR__) . '/.env');

if (PHP_SAPI !== 'cli') {
    exit(2);
}
[$username, $role, $name] = [trim($argv[1] ?? ''), trim($argv[2] ?? ''), trim($argv[3] ?? '')];
if ($username === '' || $role === '' || mb_strlen($name) < 2) {
    fwrite(STDERR, "Usage: php scripts/create_staff.php <username> <role> \"<Full name>\"\n");
    exit(1);
}
try {
    $created = User::add(null, $username, $name, null, $role);
} catch (Throwable $e) {
    fwrite(STDERR, 'No account was created. ' . preg_replace('/^[A-Z_]+: /', '', $e->getMessage()) . "\n");
    exit(1);
}
echo "OK: '{$username}' can now sign in as {$role}.\nTemporary password: {$created['temporary_password']}\n";
