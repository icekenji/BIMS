<?php
declare(strict_types=1);
/**
 * Restoring a backup from the page. Started by run.ps1 after the other tests and
 * after one backup was made; everything happens in the temporary copy.
 */

$base = getenv('BIMS_TEST_URL') ?: exit("Start this with run.ps1.\n");
$password = (string) getenv('BIMS_TEST_PASSWORD');
$copy = $argv[1] ?? exit("Start this with run.ps1.\n");
$connect = static fn (): PDO => new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', 'root', '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db = $connect();
$failed = $passed = 0;
function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' :: ' . substr((string) json_encode($detail), 0, 500)) . "\n";
}
/** @return callable(string,string,mixed=):array{0:int,1:mixed} */
function signIn(string $username, string $password): callable
{
    global $base;
    $http = curl_init();
    curl_setopt_array($http, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true]);
    $csrf = '';
    $call = static function (string $method, string $path, mixed $body = null) use ($http, $base, &$csrf): array {
        curl_setopt_array($http, [CURLOPT_URL => $base . $path, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:', 'X-CSRF-Token: ' . $csrf],
            CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body)]);
        $reply = json_decode((string) curl_exec($http));
        return [curl_getinfo($http, CURLINFO_RESPONSE_CODE), $reply];
    };
    $csrf = $call('POST', '/api/auth/login', ['username' => $username, 'password' => $password])[1]->data->csrf ?? '';
    return $call;
}
$dir = "$copy/storage/backups";
$admin = signIn('admin', $password);
$captain = signIn('barangay_admin', $password);
$list = $admin('GET', '/api/backups');
$file = $list[1]->data->backups[0]->file ?? '';
check('the backup is listed with its date', $list[0] === 200 && str_starts_with($list[1]->data->backups[0]->at, date('Y-m-d')), $list);
$body = ['file' => $file, 'password' => $password, 'confirm' => 'RESTORE'];

// ---- Back up now, and automatically
check('back up now adds one', ($r = $admin('POST', '/api/backups', new stdClass()))[0] === 200 && count($r[1]->data->backups) === 2, $r);
check('only for a super administrator', $captain('POST', '/api/backups', new stdClass())[0] === 403 && $captain('POST', '/api/backups/schedule', ['hours' => 1])[0] === 403);
$plan = $admin('GET', '/api/backups')[1]->data->schedule;
check('automatic backup starts off, and the missing task is noticed', $plan->hours === 0 && $plan->running === false, $plan);
$task = static function () use ($copy, $dir): int { // what the scheduled task runs; returns how many backups it added
    sleep(1);
    $before = count(glob("$dir/bims-*.zip"));
    exec(escapeshellarg(PHP_BINARY) . ' -d variables_order=EGPCS ' . escapeshellarg("$copy/scripts/backup.php") . ' --due');
    return count(glob("$dir/bims-*.zip")) - $before;
};
$last = static function (int $hoursAgo, string $what = 'last_success') use ($dir): void {
    $status = json_decode((string) file_get_contents("$dir/status.json"), true);
    $status[$what] = ['at' => date('c', time() - $hoursAgo * 3600)] + ($status[$what] ?? []);
    file_put_contents("$dir/status.json", json_encode($status));
};
$last(100);
check('off: nothing is made', $task() === 0);
foreach ([3, '1', -1, null] as $wrong) {
    check('refused: every ' . json_encode($wrong) . ' hours', $admin('POST', '/api/backups/schedule', ['hours' => $wrong])[0] === 422);
}
foreach ([1, 6, 12, 24] as $hours) {
    $admin('POST', '/api/backups/schedule', ['hours' => $hours]);
    $last(0);
    $early = $task();
    $last($hours);
    check("every $hours h: not before, and once when due", $early === 0 && $task() === 1 && $task() === 0);
}
$last(100);
$last(0, 'last_failure');
check('after a failure it waits before trying again', $task() === 0);
$last(100, 'last_failure');
touch("$copy/storage/restoring");
check('never during a restore', $task() === 0);
unlink("$copy/storage/restoring");
$plan = $admin('GET', '/api/backups')[1]->data->schedule;
check('the page sees that the task runs', $plan->running === true && $plan->hours === 24, $plan);

// ---- Clean-up: all of today and yesterday, then one a day, then one a month
$made = [];
foreach (['yesterday' => ['010000', '020000'], '-3 days' => ['010000', '020000', '230000'], '-40 days' => ['010000'], '-13 months' => ['010000']] as $day => $times) {
    foreach ($times as $time) {
        touch($made["$day $time"] = "$dir/bims-" . date('Y-m-d', strtotime($day)) . "-$time.zip");
    }
}
$admin('POST', '/api/backups', new stdClass());
$left = array_keys(array_filter($made, 'is_file'));
$monthly = date('Y-m', strtotime('-3 days')) !== date('Y-m', strtotime('-40 days')) && date('Y-m', strtotime('-3 days')) !== date('Y-m') ? ['-3 days 010000'] : [];
check('clean-up keeps the right ones', array_diff(['yesterday 010000', 'yesterday 020000', '-3 days 230000', '-40 days 010000'], $left) === []
    && array_diff($left, ['yesterday 010000', 'yesterday 020000', '-3 days 230000', '-3 days 010000', '-40 days 010000']) === [] && !in_array('-3 days 020000', $left, true) && !in_array('-13 months 010000', $left, true), $left);
array_map('unlink', array_filter($made, 'is_file'));

// ---- Who may do it, and how
check('a Barangay Admin cannot list or restore', $captain('GET', '/api/backups')[0] === 403 && $captain('POST', '/api/backups/restore', $body)[0] === 403);
check('nobody without signing in', (signIn('nobody', 'x'))('GET', '/api/backups')[0] === 401);
check('wrong password', $admin('POST', '/api/backups/restore', ['password' => 'wrong'] + $body)[0] === 422);
check('without the word RESTORE', $admin('POST', '/api/backups/restore', ['confirm' => 'yes'] + $body)[0] === 422);
foreach (['../../.env', 'bims-2020-01-01-000000.zip', $file . '/../x', ''] as $name) {
    check("a file that is not in the list: '$name'", $admin('POST', '/api/backups/restore', ['file' => $name] + $body)[0] === 422);
}

// ---- Closed while a restore runs
touch("$copy/storage/restoring");
check('closed for everyone during a restore', $admin('GET', '/api/shared/state')[0] === 503 && $admin('POST', '/api/backups/restore', $body)[0] === 503);
touch("$copy/storage/restoring", time() - 7200);
check('open again when an old one was interrupted', $admin('GET', '/api/health')[0] === 200);
unlink("$copy/storage/restoring");

// ---- A damaged backup changes nothing
$bad = 'bims-2020-01-01-000000.zip';
file_put_contents("$dir/$bad", substr((string) file_get_contents("$dir/$file"), 0, 4000));
$before = $db->query('SELECT COUNT(*) FROM residents')->fetchColumn();
$reply = $admin('POST', '/api/backups/restore', ['file' => $bad] + $body);
check('a damaged backup is refused, and nothing changes', $reply[0] === 422 && str_contains($reply[1]->error->message, 'nothing was changed')
    && $connect()->query('SELECT COUNT(*) FROM residents')->fetchColumn() === $before && !is_file("$copy/storage/restoring"), $reply);
unlink("$dir/$bad");

// ---- A real restore
$residents = $db->query('SELECT GROUP_CONCAT(resident_ref ORDER BY resident_ref) FROM residents')->fetchColumn();
$db->exec("INSERT INTO residents (resident_ref, last_name, first_name) VALUES ('AFTER', 'Entered', 'Later')");
$db->exec("UPDATE staff_accounts SET account_status = 'inactive' WHERE username = 'staff'");
$changed = $password . 'New';
// A phone connected after the backup: one code used, two left; and one code that the backup itself holds.
$db->exec("INSERT INTO staff_two_step (staff_id, secret_sealed, confirmed_at) SELECT staff_id, 'enc1:x', NOW() FROM staff_accounts WHERE username = 'admin' ON DUPLICATE KEY UPDATE secret_sealed = 'enc1:x', confirmed_at = NOW()");
$db->exec("UPDATE staff_backup_codes b JOIN staff_accounts a USING (staff_id) SET b.used_at = NOW() WHERE a.username = 'admin' AND b.used_at IS NULL");
foreach (['a' => 'NOW()', 'b' => 'NULL', 'c' => 'NULL'] as $letter => $used) {
    $db->exec("INSERT INTO staff_backup_codes (staff_id, code_hash, used_at) SELECT staff_id, REPEAT('$letter', 64), $used FROM staff_accounts WHERE username = 'admin'");
}
$codes = static fn (PDO $db): string => (string) $db->query("SELECT GROUP_CONCAT(LEFT(code_hash, 1) ORDER BY code_hash) FROM staff_backup_codes b JOIN staff_accounts a USING (staff_id) WHERE a.username = 'admin' AND b.used_at IS NULL")->fetchColumn();
check('the password is changed after the backup', $admin('POST', '/api/auth/password', ['current_password' => $password, 'new_password' => $changed])[0] === 200);
$reply = $admin('POST', '/api/backups/restore', ['password' => $changed] + $body);
$db = $connect();
check('restored', $reply[0] === 200 && preg_match('/^bims-/', $reply[1]->data->safety ?? '') === 1, $reply);
check('records are as they were', $db->query('SELECT GROUP_CONCAT(resident_ref ORDER BY resident_ref) FROM residents')->fetchColumn() === $residents);
check('everyone is signed out', $admin('GET', '/api/auth/me')[0] === 401 && $captain('GET', '/api/auth/me')[0] === 401);
$admin = signIn('admin', $changed);
check('the person who restored keeps the present password', $admin('GET', '/api/auth/me')[0] === 200);
check('and the phone and unused backup codes', $codes($db) === 'b,c' && $db->query("SELECT secret_sealed FROM staff_two_step t JOIN staff_accounts a USING (staff_id) WHERE a.username = 'admin'")->fetchColumn() === 'enc1:x', $codes($db));
check('other accounts are as they were', $db->query("SELECT account_status FROM staff_accounts WHERE username = 'staff'")->fetchColumn() === 'active');
check('the audit log is intact and names the restore', $admin('GET', '/api/health?deep=1')[0] === 200
    && (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'backup.restore' AND actor_label = 'staff:admin'")->fetchColumn() === 1);
check('normal work goes on', $admin('GET', '/api/shared/state')[0] === 200 && !is_file("$copy/storage/restoring") && glob("$dir/.work-*") === [] && glob("$dir/.out-*") === []);

// ---- And back again with the safety backup
$reply = $admin('POST', '/api/backups/restore', ['file' => $reply[1]->data->safety ?? '', 'password' => $changed] + $body);
check('the safety backup brings the later record back', $reply[0] === 200 && (int) $connect()->query("SELECT COUNT(*) FROM residents WHERE resident_ref = 'AFTER'")->fetchColumn() === 1, $reply);

check('a second restore does not bring used codes back', $codes($connect()) === 'b,c', $codes($connect()));

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
