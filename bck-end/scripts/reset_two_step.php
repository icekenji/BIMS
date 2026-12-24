<?php
declare(strict_types=1);
/**
 * reset_two_step.php — CLI: someone lost their phone and backup codes, and no
 * administrator can sign in to reset it on the Users page.
 *
 *   php scripts/reset_two_step.php <username>
 *
 * The account connects a new authenticator app at the next sign-in. The password
 * stays the same.
 */

use Bims\Config\Config;
use Bims\Core\Database;
use Bims\Models\AuditLog;
use Bims\Security\TwoStep;

require dirname(__DIR__) . '/autoload.php';
if (PHP_SAPI !== 'cli') {
    exit(2);
}
Config::load(dirname(__DIR__) . '/.env');

$username = trim((string) ($argv[1] ?? ''));
$row = Database::one('SELECT staff_id, username FROM staff_accounts WHERE username = ?', [$username]);
if ($row === null) {
    echo $username === '' ? "Usage: php scripts/reset_two_step.php <username>\n" : "No staff account named '$username'.\n";
    exit(1);
}
Database::transaction(static function () use ($row): void {
    TwoStep::reset((int) $row['staff_id']);
    Database::run('UPDATE staff_sessions SET revoked_at = NOW() WHERE staff_id = ? AND revoked_at IS NULL', [(int) $row['staff_id']]);
    AuditLog::record(['action' => 'staff.two_step.reset', 'record_type' => 'staff', 'record_id' => (int) $row['staff_id']], null, 'cli');
});
echo "OK: {$row['username']} connects a new authenticator app at the next sign-in.\n";
