<?php
declare(strict_types=1);
/**
 * Two-step sign-in. Started by run.ps1 on a second temporary server where it is
 * required. This file plays the authenticator app.
 */

$copy = $argv[1] ?? exit("Start this with run.ps1.\n");
require "$copy/autoload.php";
use Bims\Security\TwoStep;

$base = (string) getenv('BIMS_TEST_URL');
$password = (string) getenv('BIMS_TEST_PASSWORD');
$db = new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', 'root', '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$failed = $passed = 0;
function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' :: ' . substr((string) json_encode($detail), 0, 400)) . "\n";
}

final class Browser
{
    private CurlHandle $http;
    private string $csrf = '';

    public function __construct()
    {
        $this->http = curl_init();
        curl_setopt_array($this->http, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true]);
    }

    /** @return array{0:int,1:mixed} */
    public function call(string $method, string $path, mixed $body = null): array
    {
        global $base;
        curl_setopt_array($this->http, [CURLOPT_URL => $base . $path, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:', 'X-CSRF-Token: ' . $this->csrf],
            CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body)]);
        $reply = json_decode((string) curl_exec($this->http));
        $this->csrf = $reply->data->csrf ?? $this->csrf;
        return [curl_getinfo($this->http, CURLINFO_RESPONSE_CODE), $reply];
    }

    /** @return string the next step, or 'refused' */
    public function signIn(string $username, string $password): string
    {
        $reply = $this->call('POST', '/api/auth/login', ['username' => $username, 'password' => $password]);
        return $reply[0] === 200 ? $reply[1]->data->two_step : 'refused';
    }

    public function code(string $code): int
    {
        return $this->call('POST', '/api/auth/two-step', ['code' => $code])[0];
    }

    public function works(): bool
    {
        return $this->call('GET', '/api/residents')[0] === 200;
    }
}

/** What the phone shows, and a way to have a fresh code without waiting 30 seconds. */
$app = static fn (string $secret, int $offset = 0): string => TwoStep::code($secret, intdiv(time(), 30) + $offset);
$fresh = static fn () => $db->exec('UPDATE staff_two_step SET last_step = 0');
$calm = static fn () => $db->exec("DELETE FROM login_attempts WHERE identifier LIKE '2step:%'");

// ---- What a failed sign-in tells
$try = static function (string $username, string $password, ?string $role): array {
    $browser = new Browser();
    $reply = $browser->call('POST', '/api/auth/login', ['username' => $username, 'password' => $password] + ($role === null ? [] : ['role' => $role]));
    return [$reply[0], json_encode($reply[1]), $browser->call('GET', '/api/auth/me')[0]];
};
$wrong = $try('secretary', 'wrong', 'secretary');
check('wrong password, wrong role, wrong name: the same answer, and no session', $wrong[0] === 401 && $wrong[2] === 401 && $try('secretary', $password, 'official') === $wrong
    && $try('secretary', $password, 'super') === $wrong && $try('secretary', $password, 'nonsense') === $wrong && $try('nobody', $password, 'secretary') === $wrong
    && !preg_match('/secretary|administrator|official/i', $wrong[1]), $wrong);
$db->exec('DELETE FROM login_attempts');
check('every role signs in under its own name on the page', array_map(static fn (string $u, string $r): int => $try($u, $password, $r)[0], ['admin', 'barangay_admin', 'secretary', 'staff', 'official'], ['super', 'admin', 'secretary', 'staff', 'official']) === [200, 200, 200, 200, 200]);
for ($i = 0; $i < 5; $i++) {
    $try('staff', $password, 'official');
}
check('trying roles counts as wrong attempts', $try('staff', $password, 'staff')[0] === 429);
$db->exec('DELETE FROM login_attempts');
check('the audit log tells administrators what happened', (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login' AND decision = 'wrong_role'")->fetchColumn() === 8);
$time = static function (string $username) use ($try, $db): float {
    $all = [];
    for ($i = 0; $i < 5; $i++) {
        $start = microtime(true);
        $try($username, 'wrong', 'staff');
        $all[] = microtime(true) - $start;
        $db->exec('DELETE FROM login_attempts');
    }
    sort($all);
    return $all[2];
};
[$real, $unknown] = [$time('staff'), $time('nobody')];
check('an unknown name takes about as long as a known one', $unknown > $real * 0.6 && $unknown < $real * 1.7, [$real, $unknown]);

// ---- Connecting an app
$office = new Browser();
$first = $office->call('POST', '/api/auth/login', ['username' => 'secretary', 'password' => $password]);
check('after the password alone: asked to connect an app, with no permissions', $first[1]->data->two_step === 'setup' && $first[1]->data->permissions === [] && $first[1]->data->roles === [] && $first[1]->data->full_name === null, $first);
$state = $office->call('GET', '/api/shared/state')[1]->data;
$me = $office->call('GET', '/api/auth/me')[1]->data;
check('nor does asking who is signed in tell the role or name', $me->two_step === 'setup' && $me->roles === [] && $me->full_name === null && $me->staff_id === null, $me);
check('nothing opens yet', !$office->works() && $office->call('GET', '/api/blotter')[0] === 403 && $office->call('GET', '/api/audit')[0] === 403
    && get_object_vars($state->state) === [] && $state->staff === [], $state);
check('the password cannot be changed yet', $office->call('POST', '/api/auth/password', ['current_password' => $password, 'new_password' => $password . 'x'])[0] === 403);
check('a code is no way around the setup', $office->code('123456') === 409);
$key = $office->call('POST', '/api/auth/two-step/setup', new stdClass())[1]->data;
$secret = str_replace(' ', '', $key->secret);
check('a key and a picture are given', preg_match('/^[A-Z2-7]{32}$/', $secret) === 1 && str_starts_with($key->qr, '<svg'), $key);
check('a wrong first code is refused', $office->call('POST', '/api/auth/two-step/confirm', ['code' => $app($secret, 500)])[0] === 422 && !$office->works());
$done = $office->call('POST', '/api/auth/two-step/confirm', ['code' => $app($secret)]);
$backup = $done[1]->data->backup_codes ?? [];
check('the right one connects it and gives 10 backup codes', $done[0] === 200 && $done[1]->data->roles === ['secretary'] && count(array_unique($backup)) === 10 && in_array('resident.view', $done[1]->data->permissions, true) && $office->works(), $done);
check('no second app without a reset', $office->call('POST', '/api/auth/two-step/setup', new stdClass())[0] === 409);
$stored = (string) json_encode([$db->query('SELECT * FROM staff_two_step')->fetchAll(), $db->query('SELECT * FROM staff_backup_codes')->fetchAll(), $db->query('SELECT * FROM audit_log')->fetchAll()]);
check('neither the key nor the codes can be read in the database', !str_contains($stored, $secret) && !str_contains($stored, $backup[0]) && !str_contains($stored, str_replace('-', '', $backup[0])));

// ---- Every day
$office->call('POST', '/api/auth/logout', new stdClass());
check('signing in again on this computer needs only the password', $office->signIn('secretary', $password) === 'ok' && $office->works());
$thief = new Browser();
check('another computer is asked for a code', $thief->signIn('secretary', $password) === 'code' && !$thief->works());
check('connecting another app is refused there', $thief->call('POST', '/api/auth/two-step/setup', new stdClass())[0] === 409);
check('so is changing the password', $thief->call('POST', '/api/auth/password', ['current_password' => $password, 'new_password' => $password . 'x'])[0] === 403);
check('the code used before does not work again', $thief->code($app($secret)) === 422 && !$thief->works());
$fresh();
$home = new Browser();
$home->signIn('secretary', $password);
check('a new code works, also with a space', $home->code(substr_replace($app($secret), ' ', 3, 0)) === 200 && $home->works());
check('old and far future codes do not', $thief->code($app($secret, -3)) === 422 && $thief->code($app($secret, 3)) === 422);
$calm();
$slow = new Browser();
$fresh();
$slow->signIn('secretary', $password);
check('a phone clock 30 seconds late is accepted', $slow->code($app($secret, -1)) === 200);

// ---- Twelve hours
$db->exec('UPDATE staff_trusted_browsers SET verified_at = NOW() - INTERVAL 11 HOUR');
$office->call('POST', '/api/auth/logout', new stdClass());
check('after 11 hours still trusted', $office->signIn('secretary', $password) === 'ok');
$db->exec('UPDATE staff_sessions SET two_step_at = NOW() - INTERVAL 13 HOUR WHERE two_step_at IS NOT NULL');
$db->exec('UPDATE staff_trusted_browsers SET verified_at = NOW() - INTERVAL 13 HOUR');
check('after 12 hours the session ends', $office->call('GET', '/api/auth/me')[0] === 401);
check('and a code is asked for', $office->signIn('secretary', $password) === 'code' && !$office->works());

// ---- Backup codes
check('a backup code works, typed carelessly', $office->code(' ' . strtolower(str_replace('-', ' ', $backup[0]))) === 200 && $office->works());
$thief->signIn('secretary', $password);
check('but only once', $thief->code($backup[0]) === 422 && !$thief->works());
$calm();

$left = static fn (Browser $who): ?int => $who->call('GET', '/api/auth/me')[1]->data->backup_codes_left ?? null;
check('the number of codes left is shown to their owner', $left($office) === 9, $left($office));
check('new codes need the password, and signing in completely', $office->call('POST', '/api/auth/two-step/codes', ['password' => 'wrong'])[0] === 422 && $office->call('POST', '/api/auth/two-step/codes', new stdClass())[0] === 422
    && $thief->call('POST', '/api/auth/two-step/codes', ['password' => $password])[0] === 409 && (new Browser())->call('POST', '/api/auth/two-step/codes', ['password' => $password])[0] !== 200);
$new = $office->call('POST', '/api/auth/two-step/codes', ['password' => $password])[1]->data->backup_codes ?? [];
check('ten new ones, all different from before', count(array_unique($new)) === 10 && array_intersect($new, $backup) === [] && $left($office) === 10);
$desk = new Browser();
$desk->signIn('secretary', $password);
check('the old ones stop working, the new ones work', $desk->code($backup[3]) === 422 && $desk->code($new[0]) === 200 && $left($desk) === 9);
$backup = $new;
$calm();

// ---- Guessing
$codes = [];
for ($i = 0; $i < 6; $i++) {
    $codes[] = $thief->code(str_pad((string) $i, 6, '0', STR_PAD_LEFT));
}
$fresh();
check('after 5 wrong codes even the right one waits', array_unique($codes) === [422] && $thief->code($app($secret)) === 422 && !$thief->works());
$calm();
$id = (int) $db->query("SELECT staff_id FROM staff_accounts WHERE username = 'secretary'")->fetchColumn();
for ($i = 0; $i < 10; $i++) {
    $db->exec("INSERT INTO login_attempts (identifier, ip_hash, success) VALUES ('2step:$id', SHA2('address $i', 256), 0)");
}
check('10 wrong codes from many addresses also stop it', $thief->code($app($secret)) === 422 && !$thief->works());
check('the owner still works on a trusted computer', $office->works());
$calm();

// ---- Two people, one computer
$shared = new Browser();
$fresh();
$shared->signIn('secretary', $password);
$shared->code($app($secret));
$shared->call('POST', '/api/auth/logout', new stdClass());
check('trust for one person is not trust for another', $shared->signIn('staff', $password) === 'setup');

// ---- Changing and resetting
$office->call('POST', '/api/auth/password', ['current_password' => $password, 'new_password' => $password . 'New']);
check('after a password change this computer stays trusted', $office->works() && (static function () use ($office, $password): bool {
    $office->call('POST', '/api/auth/logout', new stdClass());
    return $office->signIn('secretary', $password . 'New') === 'ok';
})());
check('others are asked for a code again', $home->signIn('secretary', $password . 'New') === 'code');
$admin = new Browser();
$admin->signIn('admin', $password);
$adminKey = str_replace(' ', '', $admin->call('POST', '/api/auth/two-step/setup', new stdClass())[1]->data->secret);
$admin->call('POST', '/api/auth/two-step/confirm', ['code' => $app($adminKey)]);
$list = $admin->call('GET', '/api/staff')[1]->data->accounts;
check('the Users page shows who is connected', array_column(array_filter($list, static fn ($a) => (int) $a->two_step === 1), 'username') == ['admin', 'secretary']
    || count(array_filter($list, static fn ($a) => (int) $a->two_step === 1)) === 2, $list);
check('only an administrator resets it', $office->call('POST', "/api/staff/$id/two-step-reset", new stdClass())[0] === 403);
$temporary = $admin->call('POST', "/api/staff/$id/password", new stdClass())[1]->data->temporary_password;
check('a new temporary password still needs the code first', $office->signIn('secretary', $temporary) === 'code');
$fresh();
$reply = $office->call('POST', '/api/auth/two-step', ['code' => $app($secret)]);
check('then the person chooses a password', $reply[1]->data->must_rotate === true && !$office->works()
    && $office->call('POST', '/api/auth/password', ['current_password' => $temporary, 'new_password' => $password])[0] === 200 && $office->works(), $reply);
check('reset for a lost phone', $admin->call('POST', "/api/staff/$id/two-step-reset", new stdClass())[0] === 200 && $office->call('GET', '/api/auth/me')[0] === 401);
check('then a new app is connected, and old backup codes are gone', $office->signIn('secretary', $password) === 'setup' && $office->code($backup[1]) === 409);
$new = $admin->call('POST', '/api/staff', ['username' => 'newcomer', 'full_name' => 'New Comer', 'role' => 'staff'])[1]->data;
$desk = new Browser();
check('a new account: own password first, then the app', $desk->signIn('newcomer', $new->temporary_password) === 'setup' && $desk->call('POST', '/api/auth/two-step/setup', new stdClass())[0] === 409
    && $desk->call('POST', '/api/auth/password', ['current_password' => $new->temporary_password, 'new_password' => $password])[0] === 200
    && $desk->call('POST', '/api/auth/two-step/setup', new stdClass())[0] === 200 && !$desk->works());
exec(escapeshellarg(PHP_BINARY) . ' -d variables_order=EGPCS ' . escapeshellarg("$copy/scripts/reset_two_step.php") . ' admin', $output, $code);
check('the command for a locked-out administrator', $code === 0 && $admin->call('GET', '/api/auth/me')[0] === 401 && $admin->signIn('admin', $password) === 'setup', $output);
$actions = $db->query("SELECT GROUP_CONCAT(DISTINCT COALESCE(decision, action) ORDER BY 1) FROM audit_log WHERE action IN ('auth.two_step', 'staff.two_step.reset')")->fetchColumn();
check('everything is in the audit log', $actions === 'backup_code,code,connected,failed,new_codes,staff.two_step.reset', $actions);
$db->exec("UPDATE staff_accounts SET password_hash = (SELECT h FROM (SELECT password_hash AS h FROM staff_accounts WHERE username = 'admin') x) WHERE username = 'secretary'");

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
