<?php
declare(strict_types=1);
/**
 * setup_database_users.php — CLI: stop using "root" for the website.
 *
 *   php scripts/setup_database_users.php
 *   php scripts/setup_database_users.php --reset    make both accounts again
 *
 * Creates two database accounts with random passwords, tests them, and saves
 * them in .env. See DatabaseUsers for what each may do. The passwords are not
 * shown. "root" itself is not changed.
 *
 * Signs in as root without a password, the XAMPP default. If yours differs,
 * set the environment variables DB_ROOT_USER and DB_ROOT_PASS first.
 */

use Bims\Backup\Backup;
use Bims\Config\Config;
use Bims\Core\DatabaseUsers;
use Bims\Core\ErrorLog;

require dirname(__DIR__) . '/autoload.php';
if (PHP_SAPI !== 'cli') {
    exit(2);
}
ErrorLog::register();
Config::load(dirname(__DIR__) . '/.env');

function connect(string $user, string $password): PDO
{
    $db = Config::database();
    return new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/** Set values in .env. The new file replaces the old one in one step, so APP_KEY cannot be lost. */
function saveSettings(array $values): void
{
    $file = dirname(__DIR__) . '/.env';
    $text = file_get_contents($file);
    if ($text === false || !str_contains($text, 'APP_KEY=')) {
        throw new RuntimeException('Could not read .env.');
    }
    foreach ($values as $key => $value) {
        $count = 0;
        $text = preg_replace("/^$key=[^\\r\\n]*/m", "$key=$value", $text, -1, $count);
        if ($count === 0) {
            $text = rtrim($text) . "\n$key=$value\n";
        }
    }
    $new = Backup::directory() . '/.env-new'; // a private folder that Git ignores
    try {
        if (file_put_contents($new, $text) !== strlen($text) || !rename($new, $file)) {
            throw new RuntimeException('Could not save .env.');
        }
    } finally {
        @unlink($new);
    }
}

try {
    $database = Backup::databaseName();
    try {
        $root = connect(getenv('DB_ROOT_USER') ?: 'root', getenv('DB_ROOT_PASS') ?: '');
    } catch (PDOException) {
        throw new RuntimeException('Could not sign in to the database as root. Check that MySQL is running. If root has a password, set DB_ROOT_PASS first.');
    }
    $existing = $root->query("SELECT COUNT(*) FROM mysql.user WHERE user IN ('" . DatabaseUsers::RUNTIME . "', '" . DatabaseUsers::MAINTENANCE . "')")->fetchColumn();
    if ((int) $existing > 0 && ($argv[1] ?? '') !== '--reset') {
        throw new RuntimeException('The accounts already exist. To make them again with new passwords, add --reset.');
    }

    $passwords = [];
    foreach ([DatabaseUsers::RUNTIME, DatabaseUsers::MAINTENANCE] as $user) {
        $passwords[$user] = bin2hex(random_bytes(24));
        foreach (DatabaseUsers::HOSTS as $host) {
            $root->exec("DROP USER IF EXISTS '$user'@'$host'");
            $root->exec("CREATE USER '$user'@'$host' IDENTIFIED BY '{$passwords[$user]}'");
        }
    }
    $tables = DatabaseUsers::grantRuntime($root, $database);
    DatabaseUsers::grantMaintenance($root, $database);

    // Both must work before .env is changed.
    foreach ($passwords as $user => $password) {
        connect($user, $password)->query('SELECT COUNT(*) FROM schema_migrations');
    }
    saveSettings([
        'DB_USER'       => DatabaseUsers::RUNTIME,
        'DB_PASS'       => $passwords[DatabaseUsers::RUNTIME],
        'DB_ADMIN_USER' => DatabaseUsers::MAINTENANCE,
        'DB_ADMIN_PASS' => $passwords[DatabaseUsers::MAINTENANCE],
    ]);
    echo "OK: the website now uses its own limited account ($tables tables).\nThe passwords are in .env. Accounts are not part of backups: on a new computer, run this again.\n";
} catch (Throwable $e) {
    // Database messages may repeat a statement, so only their code is shown.
    echo 'FAILED: ' . ($e instanceof PDOException ? 'the database refused a step (' . $e->getCode() . ').' : $e->getMessage())
        . "\n.env was not changed. Reference in storage/logs: " . ErrorLog::write($e) . "\n";
    exit(1);
}
