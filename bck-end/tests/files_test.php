<?php
declare(strict_types=1);
/**
 * The virus scan of uploads, and what staff receive about minors. Started by
 * run.ps1. A stand-in for ClamAV "finds" a made-up word, so no real or test
 * virus is ever written to this computer.
 */

$copy = $argv[1] ?? exit("Start this with run.ps1.\n");
require "$copy/autoload.php";
use Bims\Core\Database;
use Bims\Security\FileGuard;
use Bims\Security\MinorGuard;
use Bims\Security\VirusScan;

date_default_timezone_set('Asia/Manila');
$failed = $passed = 0;
function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' :: ' . substr((string) json_encode($detail), 0, 400)) . "\n";
}
function setting(string $name, string $value): void
{
    putenv("$name=$value");
    $_ENV[$name] = $value;
}
/** 'kept', or the message of the refusal. */
function keep(string $content): string
{
    try {
        $stored = FileGuard::storeBytes(['name' => 'paper.pdf', 'content' => base64_encode($content)], 'scantest');
        unlink((string) FileGuard::resolve($stored['stored_path']));
        return 'kept';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
}
$files = static fn (): int => count(array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$copy/storage/uploads", FilesystemIterator::SKIP_DOTS)), false), static fn ($f) => $f->isFile()));
$pdf = "%PDF-1.4\n";

$web = (int) parse_url((string) getenv('BIMS_TEST_URL'), PHP_URL_PORT) + 2;
$clam = $web + 1;
$none = [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']];
setting('VIRUS_SCAN', 'clamav');
setting('CLAMAV_ADDRESS', "tcp://127.0.0.1:$clam");
check('scanner not running: the file is refused', str_contains(keep($pdf), 'cannot be checked'), keep($pdf));
$scanner = proc_open([PHP_BINARY, __DIR__ . '/fake_clamd.php', (string) $clam], $none, $pipes, null, null, ['bypass_shell' => true]);
$server = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', "127.0.0.1:$web", '-t', 'public', 'router.php'], $none, $pipes, $copy, null, ['bypass_shell' => true]);
try {
    foreach ([$clam, $web] as $port) {
        for ($i = 0; $i < 50 && ($s = @fsockopen('127.0.0.1', $port, $c, $m, 0.1)) === false; $i++) {
            usleep(100000);
        }
        fclose($s);
    }
    check('a clean file is kept', keep($pdf . 'hello') === 'kept', keep($pdf . 'hello'));
    check('a file with a virus is refused', str_contains(keep($pdf . 'MADE-UP-VIRUS'), 'refused by the virus scan'));
    check('also when it is at the end of a large file', str_contains(keep($pdf . str_repeat('x', 3000000) . 'MADE-UP-VIRUS'), 'refused by the virus scan'));
    check('scanner answers with an error: refused', str_contains(keep($pdf . 'SCANNER-FAILS'), 'cannot be checked'));
    check('no refused file stays behind', $files() === 0, $files());

    // Through the public form
    $hex = static fn (): string => strtoupper(bin2hex(random_bytes(10)));
    $send = static function (string $reference, string $content) use ($hex, $web): array {
        $member = 'MEM-' . $hex();
        $body = ['visit' => ['id' => $reference, 'intentId' => 'INT-' . $hex(), 'address' => ['purok' => 'PRK1'], 'members' => [['draftMemberId' => $member]], 'housing' => new stdClass()],
            'requests' => [['id' => 'SUB-' . $hex(), 'type' => 'New registration', 'values' => ['first' => 'Scan', 'last' => 'Test', 'dob' => '1990-01-01'], 'source' => ['submitter' => ['role' => 'self']], 'draftMemberId' => $member,
                'supportingDocument' => ['id' => 'EVID-' . $hex(), 'type' => 'Birth certificate', 'file' => ['name' => 'paper.pdf', 'content' => base64_encode($content)]]]], 'pin' => '123456'];
        $http = curl_init("http://127.0.0.1:$web/api/public/registrations");
        curl_setopt_array($http, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:'], CURLOPT_POSTFIELDS => json_encode($body)]);
        $reply = json_decode((string) curl_exec($http));
        return [curl_getinfo($http, CURLINFO_RESPONSE_CODE), $reply->error->message ?? ''];
    };
    $rows = static fn (string $reference): int => (int) Database::one("SELECT COUNT(*) AS n FROM shared_records WHERE record_key = ?", [$reference])['n'];
    $bad = $send('REG-SCN222', $pdf . 'MADE-UP-VIRUS');
    check('a resident sends a virus: told clearly, nothing is saved', $bad[0] === 422 && str_contains($bad[1], 'virus scan') && $rows('REG-SCN222') === 0 && $files() === 0, $bad);
    $good = $send('REG-SCN333', $pdf . 'hello');
    check('a resident sends a clean file: saved', $good[0] === 200 && $rows('REG-SCN333') > 0 && $files() === 1, $good);
} finally {
    foreach ([$scanner, $server] as $process) {
        proc_terminate($process);
        proc_close($process);
    }
}

// ---- Choosing the scanner
$config = new ReflectionProperty(Bims\Config\Config::class, 'env'); // settings are read once per program
$config->setAccessible(true);
$choose = static fn (string $value) => $config->setValue(null, ['VIRUS_SCAN' => $value] + $config->getValue());
$choose('off');
check('off: files are kept without a scan', VirusScan::scanner() === null && keep($pdf . 'MADE-UP-VIRUS') === 'kept');
$choose('defnder');
$message = keep($pdf);
check('a typing mistake in .env does not switch it off, and the sender sees no settings', str_contains($message, 'cannot be checked') && !str_contains($message, '.env'), $message);
$choose('auto');
if (VirusScan::scanner() === 'defender') {
    check('Windows Defender accepts a harmless file', keep($pdf . 'hello') === 'kept', keep($pdf . 'hello'));
}
$result = static function (int $exit, string $output): string {
    try {
        return VirusScan::defenderResult($exit, $output) ? 'clean' : 'virus';
    } catch (RuntimeException) {
        return 'failed';
    }
};
check('Defender\'s answers are told apart', [$result(0, 'found no threats.'), $result(2, 'Scanning x found 1 threats.'), $result(2, 'CmdTool: Failed with hr = 0x80070002.'), $result(5, '')] === ['clean', 'virus', 'failed', 'failed']);

// ---- Answers kept for the next page
$base = (string) getenv('BIMS_TEST_URL');
$person = static function (string $username) use ($base): callable {
    $http = curl_init();
    $csrf = '';
    $call = static function (string $path, mixed $body = null) use ($http, $base, &$csrf): array {
        curl_setopt_array($http, [CURLOPT_URL => $base . $path, CURLOPT_COOKIEFILE => '', CURLOPT_ENCODING => 'gzip', CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $body === null ? 'GET' : 'POST',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:', "X-CSRF-Token: $csrf"], CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body)]);
        $text = (string) curl_exec($http);
        return [curl_getinfo($http, CURLINFO_RESPONSE_CODE), $text, json_decode($text)];
    };
    $csrf = $call('/api/auth/login', ['username' => $username, 'password' => getenv('BIMS_TEST_PASSWORD')])[2]->data->csrf;
    return $call;
};
[$admin, $staff, $official] = [$person('admin'), $person('staff'), $person('official')];
$cache = static fn (): array => glob("$copy/storage/cache/*") ?: [];
array_map('unlink', $cache());
$one = $admin('/api/shared/state');
$kept = $cache();
$two = $admin('/api/shared/state');
check('the second page gets the same answer without preparing it again', $one[0] === 200 && $one[1] === $two[1] && count($kept) === 1 && $cache() === $kept, count($kept));
$name = array_values(get_object_vars($one[2]->data->state->records))[0]->last;
check('the file cannot be read', str_starts_with((string) file_get_contents($kept[0]), 'enc1:') && !str_contains((string) @gzdecode((string) file_get_contents($kept[0])), $name));
check('each kind of access gets its own', $staff('/api/shared/state')[1] !== $one[1] && !str_contains($official('/api/shared/state')[1], '"last":"' . $name . '"') && count($cache()) === 3, count($cache()));
$list = $admin('/api/residents?per_page=10000');
check('the resident list too', $list[0] === 200 && $list[1] === $admin('/api/residents?per_page=10000')[1] && count($list[2]->data->data) === $list[2]->data->total
    && $official('/api/residents?per_page=10000')[1] !== $list[1] && count($admin('/api/residents?per_page=2')[2]->data->data) === 2);
$record = array_values(get_object_vars($one[2]->data->state->records))[0];
$record->contact = '09171234567';
$saved = $admin('/api/shared/changes', ['base_revision' => $one[2]->data->revision, 'changes' => [['c' => 'records', 'k' => $record->id, 'v' => $record]]]);
$after = $admin('/api/shared/state')[2]->data;
check('after a save everyone gets the new data', $saved[0] === 200 && $after->revision === $saved[2]->data->revision && $after->state->records->{$record->id}->contact === '09171234567'
    && str_contains($admin('/api/residents?per_page=10000')[1], '09171234567'), $saved[1]);
foreach ($cache() as $file) {
    file_put_contents($file, 'enc1:broken');
}
check('a damaged file is only prepared again', $admin('/api/shared/state')[2]->data == $after);
$out = curl_init("$base/api/shared/state");
curl_setopt_array($out, [CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => 'gzip']);
curl_exec($out);
check('nothing without signing in', curl_getinfo($out, CURLINFO_RESPONSE_CODE) === 401);

// ---- Who counts as a minor, after the faster check
$day = static fn (string $change): string => (new DateTimeImmutable('today -18 years'))->modify($change)->format('Y-m-d');
check('18 today is an adult; one day younger is not', !MinorGuard::isProtected($day('+0 day')) && MinorGuard::isProtected($day('+1 day')) && !MinorGuard::isProtected($day('-1 day')));
check('a missing or impossible birth date counts as a minor', array_filter([null, '', 19800101, '1980', '1980-1-1', '1980-02-30', '1981-02-29', '1980-13-01', "1980-01-01\n", '1980-01-01 ', '01-01-1980'], static fn ($d) => !MinorGuard::isProtected($d)) === []
    && !MinorGuard::isProtected('1980-02-29'));

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
