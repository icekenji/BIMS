<?php
declare(strict_types=1);
/**
 * Server rules, tested by sending requests without the pages. Started by run.ps1
 * on a temporary database; all people here are invented.
 *
 * "refused" tests: saves the server must not accept, with the audit finding they
 * came from. "works" tests: the normal steps, which must keep working.
 */

date_default_timezone_set('Asia/Manila');
$base = getenv('BIMS_TEST_URL') ?: exit("Start this with run.ps1.\n");
$password = (string) getenv('BIMS_TEST_PASSWORD');
$failed = $passed = 0;

function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' :: ' . substr((string) json_encode($detail), 0, 400)) . "\n";
}

final class Person
{
    public int $id = 0;
    public string $me = '';
    private string $csrf = '';
    private int $revision = 0;
    private CurlHandle $http;

    public function __construct(?string $username = null)
    {
        global $password;
        $this->http = curl_init();
        curl_setopt_array($this->http, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => '']);
        if ($username !== null) {
            $data = $this->call('POST', '/api/auth/login', ['username' => $username, 'password' => $password])[1]->data;
            [$this->csrf, $this->id, $this->me] = [$data->csrf, $data->staff_id, 'STAFF-' . $data->staff_id];
        }
    }

    /** @return array{0:int,1:mixed} */
    public function call(string $method, string $path, mixed $body = null): array
    {
        global $base;
        curl_setopt_array($this->http, [CURLOPT_URL => $base . $path, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:', 'X-CSRF-Token: ' . $this->csrf],
            CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body)]);
        $reply = json_decode((string) curl_exec($this->http));
        return [curl_getinfo($this->http, CURLINFO_RESPONSE_CODE), $reply];
    }

    public function state(): stdClass
    {
        $data = $this->call('GET', '/api/shared/state')[1]->data;
        $this->revision = $data->revision;
        return $data->state;
    }

    /** One save of [collection, key, value] changes on the newest data. */
    public function save(array ...$changes): array
    {
        $this->state();
        return $this->call('POST', '/api/shared/changes', ['base_revision' => $this->revision,
            'changes' => array_map(static fn (array $c): array => array_combine(['c', 'k', 'v'], $c), $changes)]);
    }

    public function get(string $collection, string $key): ?stdClass
    {
        $all = $this->state()->{$collection} ?? [];
        if (is_object($all)) {
            return $all->{$key} ?? null;
        }
        foreach ($all as $item) {
            if ((string) ($collection === 'censusYears' ? $item->year : $item->id) === $key) {
                return $item;
            }
        }
        return null;
    }
}

$refused = static fn (string $name, array $reply) => check("refused: $name", in_array($reply[0], [403, 422], true), $reply);
$works = static fn (string $name, array $reply) => check("works: $name", $reply[0] === 200, $reply);
$with = static fn (stdClass $item, array $changes): stdClass => (object) array_merge((array) $item, $changes);
$today = date('Y-m-d');
$day = static fn (int $ago): string => date('Y-m-d', strtotime("-$ago days"));

$admin = new Person('admin');
$captain = new Person('barangay_admin');
$secretary = new Person('secretary');
$staff = new Person('staff');
$official = new Person('official');
$public = new Person();

// ---- K-04: intake and approval ------------------------------------------

$entry = static fn (string $id, Person $by, array $values = [], array $source = []): array => ['id' => $id, 'type' => 'Staff entry',
    'values' => $values + ['first' => 'Test', 'last' => $id, 'dob' => '1980-02-03', 'sex' => 'Female', 'purok' => 'PRK1'],
    'source' => $source + ['channel' => 'Staff entry', 'operatorId' => $by->me], 'status' => 'Pending Review'];
$verified = ['status' => 'Verified', 'method' => 'Personal appearance', 'findings' => 'Checked in person'];
$checks = ['identity' => $verified, 'residency' => $verified, 'duplicates' => $verified, 'household' => $verified];
$approved = static fn (stdClass $item, Person $by, string $resident): stdClass => $with($item, ['status' => 'Approved', 'residentId' => $resident, 'reviewChecks' => $checks,
    'reviewAccountId' => $by->me, 'reason' => 'Checked', 'history' => [...($item->history ?? []), ['status' => 'Approved', 'reason' => 'Checked', 'reviewAccountId' => $by->me]]]);
$record = static fn (string $id, array $more = []): array => $more + ['id' => $id, 'first' => 'Test', 'middle' => '', 'last' => $id, 'dob' => '1980-02-03', 'sex' => 'Female',
    'purok' => 'PRK1', 'street' => '', 'house' => '', 'contact' => '09170000000', 'status' => 'Verified', 'verificationStatus' => 'Verified', 'household' => ''];
/** A resident made the normal way: entered by staff, approved by the secretary. */
$resident = static function (string $id, array $more = []) use ($staff, $secretary, $entry, $approved, $record): array {
    $made = $staff->save(['requests', "SUB-$id", $entry("SUB-$id", $staff)]);
    return $made[0] !== 200 ? $made : $secretary->save(['requests', "SUB-$id", $approved($secretary->get('requests', "SUB-$id"), $secretary, $id)], ['records', $id, $record($id, $more)]);
};
foreach (['R1', 'R2', 'R3', 'R4', 'R5', 'R6'] as $id) {
    $reply = $resident($id);
    if ($id === 'R1' || $reply[0] !== 200) {
        $works("staff enter, secretary approves resident $id", $reply);
    }
}
// Two records of one person, as an older system could have left them; the server no longer lets anyone make them.
$db = new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['R7', 'R8'] as $n => $id) {
    $db->prepare("INSERT INTO residents (resident_ref, last_name, first_name, birth_date, purok_code, verification_status) VALUES (?, 'Twin', 'Test', '1980-02-03', 'PRK1', 'verified')")->execute([$id]);
    $db->prepare("INSERT INTO shared_records (collection, record_key, sort_no, record_json) VALUES ('records', ?, ?, ?)")->execute([$id, 900 + $n, json_encode($record($id, ['last' => 'Twin']))]);
}
$db->exec("UPDATE settings SET setting_value = setting_value + 1 WHERE setting_key = 'shared.revision'");
$works('child registered and approved', $resident('KID', ['dob' => date('Y') - 9 . '-01-01']));

$refused('K05-5 resident without a submission', $secretary->save(['records', 'R99', $record('R99')]));
$works('secretary makes an entry', $secretary->save(['requests', 'OWN', $entry('OWN', $secretary)]));
$refused('K04-1 approving own entry', $secretary->save(['requests', 'OWN', $approved($secretary->get('requests', 'OWN'), $secretary, 'R1')]));
$refused('K04-2 entry labelled as another account', $secretary->save(['requests', 'FAKE', $entry('FAKE', $secretary, [], ['operatorId' => 'STAFF-999'])]));
$refused('entry that starts approved', $secretary->save(['requests', 'FAKE', ['status' => 'Approved', 'residentId' => 'R1'] + $entry('FAKE', $secretary)]));
$refused('K04-6 approved for a resident who does not exist', $admin->save(['requests', 'OWN', $approved($admin->get('requests', 'OWN'), $admin, 'NOBODY')]));

$staff->save(['requests', 'PLAIN', $entry('PLAIN', $staff)]);
$refused('approval without recorded checks', $secretary->save(['requests', 'PLAIN', $with($approved($secretary->get('requests', 'PLAIN'), $secretary, 'PLAIN'), ['reviewChecks' => new stdClass()])], ['records', 'PLAIN', $record('PLAIN')]));
$refused('a second record for the same person', $secretary->save(['requests', 'PLAIN', $approved($secretary->get('requests', 'PLAIN'), $secretary, 'PLAIN')], ['records', 'PLAIN', $record('PLAIN', ['last' => 'r-1'])]));
$works('same name and date, other middle name', $secretary->save(['requests', 'PLAIN', $approved($secretary->get('requests', 'PLAIN'), $secretary, 'PLAIN')], ['records', 'PLAIN', $record('PLAIN', ['last' => 'Twin', 'middle' => 'Santos', 'dob' => '1980-02-04'])]));

$hex = static fn (): string => strtoupper(bin2hex(random_bytes(10)));
$registration = static function (string $reference, array $values, string $type = 'New registration', array $source = []) use ($hex): array {
    $member = 'MEM-' . $hex();
    return ['visit' => ['id' => $reference, 'intentId' => 'INT-' . $hex(), 'address' => ['purok' => 'PRK1'], 'members' => [['draftMemberId' => $member]], 'housing' => new stdClass()],
        'requests' => [['id' => 'SUB-' . $hex(), 'type' => $type, 'draftMemberId' => $member, 'source' => $source + ['submitter' => ['role' => 'self']],
            'values' => $values + ['first' => 'Ana', 'last' => 'Cruz', 'dob' => '1990-01-01', 'sex' => 'Female', 'contact' => '0917 123 4567', 'email' => 'ana@example.test']]], 'pin' => '123456'];
};
$send = static fn (array $packet): array => $public->call('POST', '/api/public/registrations', $packet);
$works('public registration', $send($registration('REG-AAA222', [])));
$works('newborn registered today', $send($registration('REG-AAA223', ['dob' => $today, 'contact' => ''])));
foreach (['birth date that does not exist' => ['dob' => '2090-13-45'], 'birth date tomorrow' => ['dob' => date('Y-m-d', strtotime('+1 day'))], 'no birth date' => ['dob' => ''],
    'unknown sex' => ['sex' => 'zzz'], 'short mobile number' => ['contact' => '0917'], 'unknown purok' => ['purok' => 'PRK99'], 'wrong email' => ['email' => 'ana']] as $name => $values) {
    $refused("K04-7 public registration with $name", $send($registration('REG-BBB222', $values)));
}
$proposal = ['updateProposal' => ['values' => ['contact' => '09171234567'], 'clearFields' => [], 'categories' => ['Contact']]];
$packet = $registration('UPD-AAA222', [], 'Update request', $proposal);
$works('public update request', $send($packet));
$key = $packet['requests'][0]['id'];
$item = $staff->get('requests', $key);
$changed = clone $item;
$changed->source = json_decode((string) json_encode($item->source));
$changed->source->updateProposal->values->contact = '09990000000';
$refused('K04-3 staff changes what the resident proposed', $staff->save(['requests', $key, $changed]));
$refused('secretary changes it too', $secretary->save(['requests', $key, $changed]));
$refused('K04-4 staff writes review history', $staff->save(['requests', $key, $with($item, ['history' => [['status' => 'Checked', 'reviewer' => 'Someone Else']]])]));
$refused('secretary writes history under another account', $secretary->save(['requests', $key, $with($item, ['history' => [['status' => 'Checked', 'reviewAccountId' => 'STAFF-999']]])]));
$held = $with($item, ['status' => 'On Hold', 'reason' => 'Call first', 'reviewAccountId' => $secretary->me, 'history' => [['status' => 'On Hold', 'reason' => 'Call first', 'reviewAccountId' => $secretary->me]]]);
$works('secretary puts it on hold', $secretary->save(['requests', $key, $held]));
$refused('history removed later', $secretary->save(['requests', $key, $with($secretary->get('requests', $key), ['history' => []])]));

// ---- K-05: identity ------------------------------------------------------

$r4 = $staff->get('records', 'R4');
$works('staff changes a contact number', $staff->save(['records', 'R4', $with($r4, ['contact' => '09180000000'])]));
$refused('K05-1 staff changes a verified name', $staff->save(['records', 'R4', $with($r4, ['first' => 'Changed'])]));
$refused('secretary changes a birth date without a request', $secretary->save(['records', 'R4', $with($r4, ['dob' => '1999-09-09'])]));
$item = $secretary->get('requests', $key);
$works('verified name changed by a reviewed update', $secretary->save(['requests', $key, $approved($item, $secretary, 'R4')], ['records', 'R4', $with($secretary->get('records', 'R4'), ['first' => 'Anna'])]));
$staff->save(['requests', 'UPD', ['type' => 'Update request'] + $entry('UPD', $staff, [], ['updateProposal' => ['values' => ['civil' => 'Married'], 'clearFields' => [], 'categories' => ['Personal information'], 'route' => 'Secretary']])]);
$decided = static fn (Person $by): stdClass => $with($approved($by->get('requests', 'UPD'), $by, 'R6'), ['fieldDecisions' => ['civil' => ['outcome' => 'Applied', 'reviewAccountId' => $by->me]]]);
$captain = new Person('barangay_admin');
$refused('a Secretary-only change decided by a Barangay Admin', $captain->save(['requests', 'UPD', $decided($captain)]));
$works('the same change decided by the Secretary', $secretary->save(['requests', 'UPD', $decided($secretary)]));

// ---- K-09: imported records ----------------------------------------------

$row = static fn (string $id, Person $by, array $source, array $values = []): array => ['type' => 'Legacy record'] + $entry($id, $by, $values, $source + ['channel' => 'Migration', 'reference' => 'BOOK-1', 'sourceRecord' => $id,
    'kind' => 'Current resident', 'year' => (int) date('Y'), 'date' => $today, 'batch' => 'BAT1']);
$old = ['kind' => 'Historical resident', 'year' => 2001, 'date' => '2001-01-01'];
$refused('import by staff without the permission', $staff->save(['requests', 'IMP0', $row('IMP0', $staff, [])]));
$works('source rows imported', $admin->save(['requests', 'IMP1', $row('IMP1', $admin, [])], ['requests', 'IMP2', $row('IMP2', $admin, $old)], ['requests', 'IMP3', $row('IMP3', $admin, $old)], ['requests', 'IMP4', $row('IMP4', $admin, ['date' => date('Y') . '-01-01'])]));
$refused('the same source row again', $admin->save(['requests', 'IMP5', $row('IMP5', $admin, ['sourceRecord' => 'imp1 '])]));
$works('the same row of another year', $admin->save(['requests', 'IMP6', $row('IMP6', $admin, ['sourceRecord' => 'IMP1', 'year' => 1999, 'date' => '1999-01-01'])]));
$refused('an old source creates a resident', $secretary->save(['requests', 'IMP2', $approved($secretary->get('requests', 'IMP2'), $secretary, 'IMP2')], ['records', 'IMP2', $record('IMP2')]));
$r6 = $secretary->get('records', 'R6');
$refused('an old source changes a resident', $secretary->save(['requests', 'IMP3', $approved($secretary->get('requests', 'IMP3'), $secretary, 'R6')], ['records', 'R6', $with($r6, ['contact' => '09170000009'])]));
$works('an old source is linked only', $secretary->save(['requests', 'IMP3', $approved($secretary->get('requests', 'IMP3'), $secretary, 'R6')]));
$secretary->save(['records', 'R6', $with($r6, ['updatedAt' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime('-2 days')), 'updated' => $day(2)])]);
$refused('a source older than the last update changes it', $secretary->save(['requests', 'IMP4', $approved($secretary->get('requests', 'IMP4'), $secretary, 'R6')], ['records', 'R6', $with($secretary->get('records', 'R6'), ['contact' => '09170000009'])]));
$works('a newer source changes it', $secretary->save(['requests', 'IMP1', $approved($secretary->get('requests', 'IMP1'), $secretary, 'R6')], ['records', 'R6', $with($secretary->get('records', 'R6'), ['contact' => '09170000009'])]));

$refused('K05-2 alias to nobody', $secretary->save(['aliases', 'R5', 'NOBODY']));
$refused('archive without a merge', $secretary->save(['records', 'R5', $with($secretary->get('records', 'R5'), ['status' => 'Archived'])]));
$merge = static fn (string $keep, string $other, Person $by): array => [['records', $other, $with($by->get('records', $other), ['status' => 'Archived', 'mergedInto' => $keep])],
    ['aliases', $other, $keep], ['identityMerges', '', ['primary' => $keep, 'archive' => $other, 'reason' => 'Same person', 'reviewAccountId' => $by->me]]];
$refused('merge of two different people', $secretary->save(...$merge('R5', 'R6', $secretary)));
$works('duplicates merged', $secretary->save(...$merge('R7', 'R8', $secretary)));
$refused('merged record brought back', $secretary->save(['records', 'R8', $with($secretary->get('records', 'R8'), ['status' => 'Verified'])]));

$text = (string) json_encode($official->state()) . json_encode($official->call('GET', '/api/residents?per_page=500')[1]);
check('refused: K05-3, K05-4 names, contacts and birth dates for an Official', preg_match('/"Test"|"Anna"|Twin|0917|0918|1980-02-03|1980-02-/', $text, $found) === 0, $found);
$rows = array_values((array) $official->state()->records);
$age = static fn (string $born): int => (new DateTime($born))->diff(new DateTime('today'))->y;
check('works: an Official still gets every record and the right ages', count($rows) === 10 && $age($rows[0]->dob) === $age('1980-02-03') && $rows[0]->purok === 'PRK1' && $rows[0]->sex === 'Female', $rows[0]);
check('works: staff still see names', ($staff->get('records', 'R1')->last ?? '') === 'R1');

// ---- K-06: households ----------------------------------------------------

$home = static fn (string $id, array $members, string $head, string $label): array => ['id' => $id, 'purok' => 'PRK1', 'house' => $label, 'street' => '', 'head' => $head, 'members' => $members,
    'size' => count($members), 'status' => 'Active', 'headReassignmentRequired' => false, 'headHistory' => [['from' => '', 'to' => $head]]];
$joined = static fn (Person $by, string $id, string $household, string $relation = 'Child'): array => ['records', $id, $with($by->get('records', $id), ['household' => $household, 'relation' => $relation])];
$moved = static fn (string $id, string $from, string $to, string $date): array => ['membershipHistory', '', ['resident' => $id, 'from' => $from, 'to' => $to, 'date' => $date, 'reason' => 'Test']];

$refused('K06-1 household with an unknown head and member', $staff->save(['households', 'H1', $home('H1', ['R1', 'NOBODY'], 'NOBODY', '1')]));
$works('household created', $staff->save(['households', 'H1', $home('H1', ['R1'], 'R1', '1')], $joined($staff, 'R1', 'H1', 'Head'), $moved('R1', '', 'H1', $today)));
$works('second household', $staff->save(['households', 'H2', $home('H2', ['R3'], 'R3', '2')], $joined($staff, 'R3', 'H2', 'Head'), $moved('R3', '', 'H2', $day(30))));
$refused('K06-2 the same person in another household', $staff->save(['households', 'H3', $home('H3', ['R1'], 'R1', '3')]));
$refused('K06-2 the same label in the purok', $staff->save(['households', 'H3', $home('H3', ['R5'], 'R5', ' 1 ')], $joined($staff, 'R5', 'H3', 'Head')));
$refused('member recorded without the household', $staff->save($joined($staff, 'R5', 'H1')));
$refused('child as head by staff', $staff->save(['households', 'H3', $home('H3', ['KID'], 'KID', '3')], $joined($staff, 'KID', 'H3', 'Head')));
$h1 = $staff->get('households', 'H1');
$works('member added', $staff->save(['households', 'H1', $with($h1, ['members' => ['R1', 'R2'], 'size' => 2])], $joined($staff, 'R2', 'H1'), $moved('R2', '', 'H1', $day(20))));
$h1 = $staff->get('households', 'H1');
$h2 = $staff->get('households', 'H2');
$refused('half a transfer', $staff->save(['households', 'H2', $with($h2, ['members' => ['R3', 'R2']])], $joined($staff, 'R2', 'H2')));
$works('transfer', $staff->save(['households', 'H1', $with($h1, ['members' => ['R1'], 'size' => 1])], ['households', 'H2', $with($h2, ['members' => ['R3', 'R2'], 'size' => 2])],
    $joined($staff, 'R2', 'H2'), $moved('R2', 'H1', 'H2', $day(10))));
$refused('transfer dated tomorrow', $staff->save($moved('R2', 'H2', 'H1', date('Y-m-d', strtotime('+1 day')))));

$house = static fn (string $id, string $label): array => ['id' => $id, 'purok' => 'PRK1', 'house' => $label, 'street' => '', 'unit' => ''];
$stay = static fn (string $id, string $household, string $dwelling, string $start, string $end = ''): array => ['id' => $id, 'household' => $household, 'dwelling' => $dwelling, 'tenure' => 'Rented',
    'landlord' => 'Private Name', 'start' => $start, 'end' => $end];
$works('dwellings saved', $staff->save(['dwellings', 'D1', $house('D1', 'A')], ['dwellings', 'D2', $house('D2', 'B')]));
$refused('same dwelling address twice', $staff->save(['dwellings', 'D3', $house('D3', 'a')]));
$refused('K06-3 unknown dwelling', $staff->save(['occupancies', 'O1', $stay('O1', 'H2', 'NONE', $day(9))]));
$refused('K06-3 move-in tomorrow', $staff->save(['occupancies', 'O1', $stay('O1', 'H2', 'D1', date('Y-m-d', strtotime('+1 day')))]));
$works('move in', $staff->save(['occupancies', 'O1', $stay('O1', 'H2', 'D1', $day(9))]));
$refused('K06-3 two current homes', $staff->save(['occupancies', 'O2', $stay('O2', 'H2', 'D2', $day(5))]));
$refused('occupied address changed', $staff->save(['dwellings', 'D1', $house('D1', 'Z')]));
$o1 = $secretary->get('occupancies', 'O1');
$works('move to another dwelling', $secretary->save(['occupancies', 'O1', $with($o1, ['end' => $day(5)])], ['occupancies', 'O2', $stay('O2', 'H2', 'D2', $day(5))]));
$refused('earlier stay rewritten', $staff->save(['occupancies', 'O1', $with($staff->get('occupancies', 'O1'), ['start' => $day(100)])]));
$refused('earlier stay reopened', $staff->save(['occupancies', 'O1', $with($staff->get('occupancies', 'O1'), ['end' => ''])]));

$family = static fn (string $id, array $members, string $household = 'H2'): array => ['id' => $id, 'name' => 'Test family', 'household' => $household, 'history' => [],
    'members' => array_map(static fn (array $m): array => ['resident' => $m[0], 'relation' => $m[1], 'primary' => true], $members)];
$refused('K06-4 unknown household and member', $staff->save(['families', 'F1', $family('F1', [['NOBODY', 'Child']], 'NONE')]));
$refused('K06-4 no reference person', $staff->save(['families', 'F1', $family('F1', [['R3', 'Spouse'], ['R2', 'Child']])]));
$refused('member of another household', $staff->save(['families', 'F1', $family('F1', [['R3', 'Reference person'], ['R1', 'Child']])]));
$works('family saved', $staff->save(['families', 'F1', $family('F1', [['R3', 'Reference person'], ['R2', 'Child']])]));
$refused('second main family', $staff->save(['families', 'F2', $family('F2', [['R2', 'Reference person']])]));

// ---- K-07: life events ---------------------------------------------------

$event = static fn (string $id, Person $by, array $more = []): array => $more + ['id' => $id, 'workflowVersion' => 1, 'resident' => 'R3', 'type' => 'Death', 'date' => $day(1), 'docs' => 'Certificate 1',
    'civil' => '', 'purok' => '', 'street' => '', 'rem' => '', 'status' => 'Submitted', 'submittedBy' => 'Test', 'submittedById' => $by->me, 'history' => []];
$decide = static function (stdClass $item, Person $by, string $status, array $more = []) use ($with): stdClass {
    $decision = ['status' => $status, 'reason' => 'Checked', 'reviewerId' => $by->me];
    return $with($item, $more + $decision + ['history' => [...($item->history ?? []), $decision]]);
};
foreach (['unknown type' => ['type' => 'Nonsense'], 'unknown resident' => ['resident' => 'NOBODY'], 'date before birth' => ['date' => '1900-01-01'], 'date tomorrow' => ['date' => date('Y-m-d', strtotime('+1 day'))],
    'no supporting record' => ['docs' => ''], 'another reporter' => ['submittedById' => 'STAFF-999'], 'already approved' => ['status' => 'Approved']] as $name => $more) {
    $refused("K07-2 event with $name", $staff->save(['lifeEvents', 'E0', $event('E0', $staff, $more)]));
}
$works('secretary reports a death', $secretary->save(['lifeEvents', 'E1', $event('E1', $secretary)]));
$refused('second report of the same death', $staff->save(['lifeEvents', 'E2', $event('E2', $staff)]));

/** Everything an approved death changes, as reviewLifeEvent() builds it. */
$death = static function (Person $by) use ($with, $decide, $moved, $day): array {
    [$e, $r, $h, $f] = [$by->get('lifeEvents', 'E1'), $by->get('records', 'R3'), $by->get('households', 'H2'), $by->get('families', 'F1')];
    $changes = ['household' => '', 'relation' => '', 'status' => 'Deceased', 'temporaryAbsence' => false, 'deathDate' => $day(1), 'lifeStatusEvent' => 'E1'];
    $before = [];
    foreach (array_keys($changes) as $field) {
        $before[$field] = $r->{$field} ?? '';
    }
    return [['lifeEvents', 'E1', $decide($e, $by, 'Approved', ['effects' => ['before' => $before, 'household' => ['household' => 'H2', 'head' => 'R3', 'previousHeadFlag' => false]]])],
        ['records', 'R3', $with($r, $changes)], ['households', 'H2', $with($h, ['members' => ['R2'], 'size' => 1, 'headReassignmentRequired' => true])],
        ['families', 'F1', $with($f, ['members' => [$f->members[1]], 'history' => [['members' => $f->members, 'event' => 'E1']]])], $moved('R3', 'H2', '', $day(1))];
};
$refused('K07-1 the reporter approves', $secretary->save(...$death($secretary)));
$refused('approval without its effects', $admin->save($death($admin)[0]));
$refused('K07-4 deceased without a life event', $secretary->save(['records', 'R5', $with($secretary->get('records', 'R5'), ['status' => 'Deceased', 'deathDate' => $today])]));
$refused('K07-4 transferred without a life event', $admin->save(['records', 'R5', $with($admin->get('records', 'R5'), ['status' => 'Transferred'])]));
$works('another account approves with all effects', $admin->save(...$death($admin)));
$refused('K07-3 decided event returned', $staff->save(['lifeEvents', 'E1', $with($staff->get('lifeEvents', 'E1'), ['status' => 'Submitted'])]));
$refused('decided event reworded', $secretary->save(['lifeEvents', 'E1', $with($secretary->get('lifeEvents', 'E1'), ['date' => $day(3)])]));
$e = $admin->get('lifeEvents', 'E1');
$r = $admin->get('records', 'R3');
$h = $admin->get('households', 'H2');
$f = $admin->get('families', 'F1');
$works('death corrected', $admin->save(['lifeEvents', 'E1', $decide($e, $admin, 'Corrected')], ['records', 'R3', $with($r, (array) $e->effects->before)],
    ['households', 'H2', $with($h, ['members' => ['R2', 'R3'], 'size' => 2, 'headReassignmentRequired' => false])], $moved('R3', '', 'H2', $day(1)),
    ['families', 'F1', $with($f, ['members' => $f->history[0]->members, 'history' => [...$f->history, ['members' => $f->members, 'event' => 'E1']]])]));
$works('marriage reported by staff', $staff->save(['lifeEvents', 'E3', $event('E3', $staff, ['resident' => 'R5', 'type' => 'Marriage', 'civil' => 'Married'])]));
$works('and rejected by the secretary', $secretary->save(['lifeEvents', 'E3', $decide($secretary->get('lifeEvents', 'E3'), $secretary, 'Rejected')]));

// ---- K-08: Census --------------------------------------------------------

$year = (int) date('Y');
$cycle = "CYCLE-$year";
$step = static function (Person $by, array $changes, string $action = 'status changed') use ($with, $year): array {
    $now = $by->get('censusYears', (string) $year);
    return ['censusYears', (string) $year, $with($now, $changes + ['history' => [...($now->history ?? []), ['action' => $action, 'actorId' => $by->me]]])];
};
$channel = static fn (bool $open): array => ['public' => ['start' => '', 'end' => '', 'open' => false], 'internal' => ['start' => $day(30), 'end' => $today, 'open' => $open, 'periodId' => 'P1']];
$opened = gmdate('Y-m-d\TH:i:s.000\Z');
$period = static fn (string $closed): array => ['id' => 'P1', 'channel' => 'internal', 'start' => $day(30), 'end' => $today, 'openedAt' => $opened, 'closedAt' => $closed];
$refused('cycle that starts finalized', $admin->save(['censusYears', (string) $year, ['year' => $year, 'id' => $cycle, 'status' => 'Closed / Finalized']]));
$works('cycle created', $admin->save(['censusYears', (string) $year, ['year' => $year, 'id' => $cycle, 'status' => 'Draft', 'referenceDate' => $day(20), 'assignments' => new stdClass(), 'channels' => $channel(false),
    'periods' => [], 'versions' => [], 'history' => [['action' => 'created', 'actorId' => $admin->me]]]]));
$refused('finalized directly from draft', $admin->save($step($admin, ['status' => 'Closed / Finalized'])));
$works('opened', $admin->save($step($admin, ['status' => 'Open', 'channels' => $channel(true), 'periods' => [$period('')]])));
$refused('reference date moved after opening', $secretary->save($step($secretary, ['referenceDate' => '2020-01-01'])));
$visit = ['id' => 'V1', 'collection' => 'Staff census', 'status' => 'Pending Review', 'year' => $year, 'members' => [], 'date' => $today, 'censusReceipt' => ['cycleId' => $cycle, 'channel' => 'internal', 'periodId' => 'P1', 'enumeratedOn' => $today, 'receivedOn' => $today, 'receivedAt' => $opened]];
$refused('visit dated before collection opened', $staff->save(['visits', 'V0', ['id' => 'V0', 'censusReceipt' => ['enumeratedOn' => $day(60)] + $visit['censusReceipt']] + $visit]));
$works('visit submitted', $staff->save(['visits', 'V1', $visit], ['requests', 'CEN', $entry('CEN', $staff, [], ['channel' => 'Census', 'visit' => 'V1'])]));
$count = static fn (string $resident, string $request = 'CEN', string $of = null): array => ['censusLedger', '', ['cycleId' => $of ?? $cycle, 'requestId' => $request, 'residentId' => $resident, 'action' => 'Included',
    'effectiveDate' => $day(100), 'entry' => ['residentId' => $resident, 'requestId' => $request, 'referenceDate' => $day(20), 'purok' => 'PRK1', 'age' => 45]]];
$refused('counted before the resident review', $secretary->save($count('R1')));
$works('submission approved', $secretary->save(['requests', 'CEN', $approved($secretary->get('requests', 'CEN'), $secretary, 'R1')]));
$refused('K08-3 entry for nobody', $secretary->save($count('NOBODY')));
$refused('K08-3 entry in an unknown cycle', $secretary->save($count('R1', 'CEN', 'CYCLE-1900')));
$works('resident counted', $secretary->save($count('R1'), $step($secretary, [], 'included')));
$refused('counted twice', $secretary->save($count('R1')));
$works('under review', $admin->save($step($admin, ['status' => 'Under Review', 'channels' => $channel(false), 'periods' => [$period(gmdate('Y-m-d\TH:i:s.000\Z'))]])));
$version = static fn (int $number, int $through): array => ['number' => $number, 'through' => $through, 'referenceDate' => $day(20), 'aliases' => new stdClass()];
$refused('K08-1 the secretary finalizes', $secretary->save($step($secretary, ['status' => 'Closed / Finalized', 'versions' => [$version(1, 1)]])));
$refused('finalized without a result', $admin->save($step($admin, ['status' => 'Closed / Finalized'])));
$works('a Barangay Admin finalizes', $captain->save($step($captain, ['status' => 'Closed / Finalized', 'versions' => [$version(1, 1)]], 'finalized')));
$refused('K08-2 result erased', $admin->save($step($admin, ['versions' => []])));
$refused('K08-2 returned to draft', $secretary->save($step($secretary, ['status' => 'Draft', 'versions' => []])));
$refused('visit after collection closed', $staff->save(['visits', 'V2', ['id' => 'V2'] + $visit]));
$refused('draft visit after collection closed', $staff->save(['visits', 'V3', ['id' => 'V3', 'status' => 'Draft'] + $visit]));
$refused('counted after finalizing', $secretary->save($count('R2')));
$exclude = ['censusLedger', '', ['cycleId' => $cycle, 'residentId' => 'R1', 'action' => 'Excluded', 'reason' => 'Counted by mistake', 'entry' => ['residentId' => 'R1']]];
$second = static fn (Person $by): array => $step($by, ['versions' => [...$by->get('censusYears', (string) $year)->versions, $version(2, 2)]], 'historical correction');
$refused('correction by the secretary', $secretary->save($exclude, $second($secretary)));
$works('a Barangay Admin corrects; this adds a version', $captain->save($exclude, $second($captain)));
$refused('the secretary reopens', $secretary->save($step($secretary, ['status' => 'Open'], 'reopened')));
$works('a Barangay Admin reopens', $captain->save($step($captain, ['status' => 'Open'], 'reopened')));
$refused('a result erased after reopening', $captain->save($step($captain, ['versions' => []])));
$works('under review again', $captain->save($step($captain, ['status' => 'Under Review'])));
$works('finalized again, earlier versions kept', $captain->save($step($captain, ['status' => 'Closed / Finalized',
    'versions' => [...$captain->get('censusYears', (string) $year)->versions, $version(3, 2)]], 'finalized')));
$works('archived', $admin->save($step($admin, ['status' => 'Archived'])));

// ---- K-03 and K-10 -------------------------------------------------------

$refused('K03-1 secretary changes the shared staff list', $secretary->save(['users', $admin->me, ['id' => $admin->me, 'status' => 'Deactivated']]));
$official->save(['audit', '', ['t' => date('c'), 'user' => 'Someone Else', 'action' => 'Approved', 'record' => 'R1']]);
check('refused: K03-2 activity under another name', ($admin->state()->audit[0]->user ?? '') === 'Test official', $admin->state()->audit[0]);
$before = json_encode($admin->get('records', 'R6'));
$refused('one wrong item cancels the save', $admin->save(['records', 'R6', $with($admin->get('records', 'R6'), ['contact' => '09190000000'])], ['aliases', 'R5', 'NOBODY']));
check('works: nothing of it was kept', json_encode($admin->get('records', 'R6')) === $before);
check('works: the audit log is intact', $admin->call('GET', '/api/health?deep=1')[0] === 200);

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
