<?php
declare(strict_types=1);
/**
 * Undoing an import. Started by run.ps1 on the temporary database; all people
 * here are invented.
 */

date_default_timezone_set('Asia/Manila');
$base = getenv('BIMS_TEST_URL') ?: exit("Start this with run.ps1.\n");
$password = (string) getenv('BIMS_TEST_PASSWORD');
$db = new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', 'root', '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$failed = $passed = 0;
function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' :: ' . substr((string) json_encode($detail), 0, 500)) . "\n";
}

final class Account
{
    public string $me = '';
    private string $csrf = '';
    private CurlHandle $http;

    public function __construct(string $username)
    {
        global $password;
        $this->http = curl_init();
        curl_setopt_array($this->http, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => '']);
        $data = $this->call('POST', '/api/auth/login', ['username' => $username, 'password' => $password])[1]->data;
        [$this->csrf, $this->me] = [$data->csrf, 'STAFF-' . $data->staff_id];
    }

    /** @return array{0:int,1:mixed} */
    public function call(string $method, string $path, mixed $body = null): array
    {
        global $base;
        curl_setopt_array($this->http, [CURLOPT_URL => $base . $path, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:', 'X-CSRF-Token: ' . $this->csrf]]);
        $reply = json_decode((string) curl_exec($this->http));
        return [curl_getinfo($this->http, CURLINFO_RESPONSE_CODE), $reply];
    }

    public function state(): stdClass
    {
        return $this->call('GET', '/api/shared/state')[1]->data;
    }

    public function save(array ...$changes): array
    {
        return $this->call('POST', '/api/shared/changes', ['base_revision' => $this->state()->revision, 'changes' => array_map(static fn (array $c): array => array_combine(['c', 'k', 'v'], $c), $changes)]);
    }

    public function request(string $id): stdClass
    {
        return array_values(array_filter($this->state()->state->requests, static fn (stdClass $r): bool => $r->id === $id))[0];
    }
}

[$admin, $captain, $secretary, $staff] = [new Account('admin'), new Account('barangay_admin'), new Account('secretary'), new Account('staff')];
$today = date('Y-m-d');
$with = static fn (stdClass $item, array $changes): stdClass => (object) array_merge((array) $item, $changes);
/** The admin imports rows: ID => last name. */
$import = static function (string $batch, array $people, array $source = []) use ($admin, $today): array {
    $changes = [['batches', $batch, ['id' => $batch, 'filename' => "$batch.csv", 'sheet' => 'CSV', 'sourceType' => 'Spreadsheet', 'date' => $today, 'count' => count($people), 'total' => count($people)]]];
    $line = 1;
    foreach ($people as $id => $last) {
        $changes[] = ['requests', $id, ['id' => $id, 'type' => 'Legacy record', 'values' => ['first' => 'Undo', 'last' => $last, 'dob' => '1977-07-07', 'sex' => 'Male', 'purok' => 'PRK1', 'religion' => 'Private answer'],
            'source' => $source + ['channel' => 'Migration', 'operatorId' => $admin->me, 'batch' => $batch, 'filename' => "$batch.csv", 'line' => ++$line, 'reference' => 'UNDO-BOOK', 'sourceRecord' => $last, 'kind' => 'Current resident', 'year' => (int) date('Y'), 'date' => $today],
            'group' => '', 'submitted' => $today, 'status' => 'Pending Review']];
    }
    return $admin->save(...$changes);
};
$fine = ['status' => 'Verified', 'method' => 'Interview', 'findings' => 'Checked in person'];
$approve = static function (string $id, string $ref, ?array $record) use ($captain, $with, $fine): array {
    $item = $captain->request($id);
    $decision = ['status' => 'Approved', 'reason' => 'Checked', 'reviewAccountId' => $captain->me, 'residentId' => $ref];
    return $captain->save(['requests', $id, $with($item, $decision + ['reviewedResidentId' => $ref, 'reviewChecks' => ['identity' => $fine, 'residency' => $fine, 'duplicates' => $fine], 'history' => [...($item->history ?? []), $decision]])],
        ...($record === null ? [] : [['records', $ref, $record]]));
};
$person = static fn (string $ref, string $last, array $more = []): array => $more + ['id' => $ref, 'first' => 'Undo', 'middle' => '', 'last' => $last, 'dob' => '1977-07-07', 'sex' => 'Male', 'purok' => 'PRK1', 'street' => '', 'house' => '',
    'contact' => '', 'status' => 'Verified', 'verificationStatus' => 'Verified', 'household' => '', 'religion' => 'Private answer', 'updatedAt' => '2020-01-01T00:00:00.000Z'];
$preview = static fn (string $batch, ?Account $who = null): array => ($who ?? $captain)->call('GET', "/api/imports/$batch/undo");
$undo = static fn (string $batch, mixed $rows, string $reason = 'Wrong file was imported', ?Account $who = null): array => ($who ?? $captain)->call('POST', "/api/imports/$batch/undo", ['reason' => $reason, 'rows' => $rows]);
$reasons = static fn (array $reply): array => array_column(array_map(static fn (stdClass $k): array => [$k->id, $k->reason], $reply[1]->data->keep ?? []), 1, 0);
$table = static fn (string $ref): array => $db->query("SELECT is_deleted, last_name FROM residents WHERE resident_ref = " . $db->quote($ref))->fetch() ?: [];

// ---- Nothing approved yet
$made = $import('BAT-U1', ['U1A' => 'Uno', 'U1B' => 'Dos', 'U1C' => 'Tres']);
check('a file is imported', $made[0] === 200, $made);
check('the same rows cannot be imported twice', $import('BAT-U1X', ['U1X' => 'Uno'])[0] === 422);
$held = $captain->request('U1C');
$captain->save(['requests', 'U1C', $with($held, ['status' => 'On Hold', 'reason' => 'Ask the family', 'reviewAccountId' => $captain->me, 'history' => [['status' => 'On Hold', 'reason' => 'Ask the family', 'reviewAccountId' => $captain->me]]])]);
check('staff without the permissions cannot look or undo', $preview('BAT-U1', $staff)[0] === 403 && $undo('BAT-U1', 3, 'Wrong file was imported', $staff)[0] === 403
    && $preview('BAT-U1', $secretary)[0] === 403 && $undo('BAT-U1', 3, 'Wrong file was imported', $secretary)[0] === 403);
$plan = $preview('BAT-U1');
check('the preview names all three rows and changes nothing', count($plan[1]->data->undo) === 3 && $plan[1]->data->keep === [] && $plan[1]->data->residents === [] && $captain->request('U1A')->status === 'Pending Review', $plan);
check('a reason is needed', $undo('BAT-U1', 3, 'no')[0] === 422 && $undo('BAT-U1', 3, '<b>Wrong file</b>')[0] === 422);
check('an outdated preview is refused', $undo('BAT-U1', 2)[0] === 409 && $undo('BAT-U1', '3')[0] === 400 && $captain->request('U1A')->status === 'Pending Review');
check('an unknown import is refused', $preview('BAT-NONE')[0] === 404 && $undo('BAT-NONE', 0)[0] === 404 && $preview("BAT'--")[0] === 404);
$done = $undo('BAT-U1', 3);
$row = $captain->request('U1C');
check('the import is undone', $done[0] === 200 && $done[1]->data == (object) ['rows' => 3, 'residents' => 0, 'kept' => 0], $done);
check('the rows remain, closed, with who, why and what they were', $row->status === 'Rejected' && $row->importUndone->previousStatus === 'On Hold' && end($row->history)->reason === 'Wrong file was imported'
    && end($row->history)->reviewAccountId === $captain->me && count($row->history) === 2 && $row->values->religion === 'Private answer', $row);
$raw = $db->query("SELECT record_json FROM shared_records WHERE collection = 'requests' AND record_key = 'U1C'")->fetchColumn();
check('restricted answers stay encrypted', !str_contains($raw, 'Private answer') && str_contains($raw, 'enc1:'));
check('a second undo does nothing', $undo('BAT-U1', 0)[0] === 422 && $undo('BAT-U1', 3)[0] === 409);
check('an undone row cannot be approved or reopened', $approve('U1A', 'UNDO-R0', $person('UNDO-R0', 'Uno'))[0] === 422
    && $captain->save(['requests', 'U1B', $with($captain->request('U1B'), ['status' => 'Pending Review'])])[0] === 422);
$pending = $import('BAT-U2', ['U2A' => 'Uno', 'U2B' => 'Dos', 'U2C' => 'Tres', 'U2D' => 'Cuatro', 'U2E' => 'Cinco', 'U2F' => 'Seis']);
check('the same file can be imported again', $pending[0] === 200, $pending);
check('nobody can mark a row as undone by hand', $admin->save(['requests', 'U2A', $with($admin->request('U2A'), ['importUndone' => ['at' => 'x']])])[0] === 422);

// ---- After approvals
$ok = [$approve('U2A', 'UNDO-R1', $person('UNDO-R1', 'Uno')), $approve('U2B', 'UNDO-R2', $person('UNDO-R2', 'Dos')), $approve('U2C', 'UNDO-R3', $person('UNDO-R3', 'Tres')), $approve('U2D', 'UNDO-R4', $person('UNDO-R4', 'Cuatro'))];
check('four rows are approved as new residents', array_column($ok, 0) === [200, 200, 200, 200], $ok);
// R2 is changed later, R3 joins a household, R4 stays; U2E is only linked to an earlier resident, U2F stays open
$record = $captain->state()->state->records->{'UNDO-R2'};
$changed = $captain->save(['records', 'UNDO-R2', $with($record, ['contact' => '09170001111'])]);
$home = $captain->save(['households', 'UNDO-H1', ['id' => 'UNDO-H1', 'purok' => 'PRK1', 'house' => 'UNDO-77', 'street' => '', 'head' => 'UNDO-R3', 'members' => ['UNDO-R3'], 'headHistory' => [['to' => 'UNDO-R3']]]],
    ['records', 'UNDO-R3', $with($captain->state()->state->records->{'UNDO-R3'}, ['household' => 'UNDO-H1'])]);
$before = $captain->state()->state->records->R1;
$link = $approve('U2E', 'R1', null);
check('later work on them is saved', $changed[0] === 200 && $home[0] === 200 && $link[0] === 200, [$changed, $home, $link]);
$plan = $preview('BAT-U2');
$why = $reasons($plan);
check('the preview keeps what was used since', array_keys($why) === ['U2B', 'U2C'] || array_keys($why) === ['U2C', 'U2B'], $plan);
check('and says why', str_contains($why['U2B'] ?? '', 'changed after') && str_contains($why['U2C'] ?? '', 'household'), $why);
$archive = $plan[1]->data->residents ?? [];
sort($archive);
check('only the two untouched residents would be archived', $archive === ['UNDO-R1', 'UNDO-R4'] && count($plan[1]->data->undo) === 4, $plan);
$revision = $captain->state()->revision;
$done = $undo('BAT-U2', 4);
$state = $captain->state();
check('undone in one save', $done[0] === 200 && $done[1]->data == (object) ['rows' => 4, 'residents' => 2, 'kept' => 2] && $state->revision === $revision + 1, $done);
check('the two are archived in both places, and still readable', $state->state->records->{'UNDO-R1'}->status === 'Archived' && $table('UNDO-R1')['is_deleted'] == 1 && $table('UNDO-R4')['is_deleted'] == 1 && $table('UNDO-R1')['last_name'] === 'Uno');
check('the kept ones are untouched', $state->state->records->{'UNDO-R2'}->contact === '09170001111' && $table('UNDO-R2')['is_deleted'] == 0 && $state->state->records->{'UNDO-R3'}->household === 'UNDO-H1'
    && $captain->request('U2C')->status === 'Approved');
check('the resident who was only linked did not change', $state->state->records->R1 == $before && !isset($captain->request('U2E')->residentId) && $captain->request('U2E')->importUndone->residentId === 'R1');
check('archived residents are not in the resident list', !in_array('UNDO-R1', array_column($captain->call('GET', '/api/residents?per_page=10000')[1]->data->data, 'resident_ref'), true));
$again = $import('BAT-U3', ['U3A' => 'Uno', 'U3B' => 'Cuatro']);
check('they can be imported and approved again', $again[0] === 200 && $approve('U3A', 'UNDO-R9', $person('UNDO-R9', 'Uno'))[0] === 200, $again);
check('but not a row that was kept', $import('BAT-U4', ['U4A' => 'Dos'])[0] === 422);

// ---- A row that updated an existing resident
$import('BAT-U5', ['U5A' => 'Uno'], ['reference' => 'NEWER-BOOK']);
$update = $approve('U5A', 'UNDO-R9', (array) $with($captain->state()->state->records->{'UNDO-R9'}, ['contact' => '09998887777']));
$plan = $preview('BAT-U5');
check('a row that changed an existing resident is kept, with the reason', $update[0] === 200 && $plan[1]->data->undo === [] && str_contains($reasons($plan)['U5A'] ?? '', 'changed the details'), [$update, $plan]);
check('the resident it changed now keeps the other import too', str_contains($reasons($preview('BAT-U3'))['U3A'] ?? '', 'another submission') || str_contains($reasons($preview('BAT-U3'))['U3A'] ?? '', 'changed after'), $preview('BAT-U3'));

// ---- Two people at once, and the logs
$import('BAT-U6', ['U6A' => 'Siete', 'U6B' => 'Ocho']);
check('only one of two undos counts', (static function () use ($undo, $admin, $captain): bool {
    $results = [$undo('BAT-U6', 2, 'Wrong file was imported', $admin)[0], $undo('BAT-U6', 2)[0]];
    return $results === [200, 409];
})());
$log = $db->query("SELECT reason, change_detail FROM audit_log WHERE action = 'import.undo' AND record_id = 'BAT-U2'")->fetchAll();
check('the audit log has it once, with every row', count($log) === 1 && count(json_decode($log[0]['change_detail'])->rows) === 4 && $log[0]['reason'] === 'Wrong file was imported', $log);
check('the audit log is intact', $admin->call('GET', '/api/audit/verify')[1]->data->intact ?? false);
$batch = array_values(array_filter($admin->state()->state->batches, static fn (stdClass $b): bool => $b->id === 'BAT-U2'))[0];
check('the import list shows it', $batch->undone->rows === 4 && $batch->undone->kept === 2 && $batch->undone->residents === 2, $batch);

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
