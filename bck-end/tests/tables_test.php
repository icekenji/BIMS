<?php
declare(strict_types=1);
/**
 * The tables of 1.9.0. Started by run.ps1 after rules_test.php, on what that test
 * saved: checks that each save reached the tables, then tries to write wrong rows
 * straight into the temporary database.
 */

$db = new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', 'root', '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
if (getenv('DB_NAME') !== 'bims_test') {
    exit("Start this with run.ps1.\n");
}
$db->exec("SET sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");
$failed = $passed = 0;
function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' :: ' . substr((string) json_encode($detail), 0, 400)) . "\n";
}
$one = static fn (string $sql): mixed => $db->query($sql)->fetchColumn();
$rows = static fn (string $sql): array => $db->query($sql)->fetchAll(PDO::FETCH_NUM);

// ---- Each save reached the tables
$stay = $rows("SELECT h.household_ref, m.started_on IS NOT NULL, m.ended_on IS NULL FROM household_members m JOIN households h USING (household_id) JOIN residents r USING (resident_id) WHERE r.resident_ref = 'R2' ORDER BY m.membership_id");
check('a transfer keeps the earlier membership', $stay === [['H1', 1, 0], ['H2', 1, 1]] || $stay === [['H1', '1', '0'], ['H2', '1', '1']], $stay);
check('the first head is recorded', (int) $one("SELECT COUNT(*) FROM household_head_changes c JOIN households h USING (household_id) WHERE h.household_ref = 'H1'") === 1);
check('a move ends one stay and starts another', (int) $one("SELECT COUNT(*) FROM occupancies WHERE ended_on IS NULL") === 1 && (int) $one('SELECT COUNT(*) FROM occupancies') === 2);
check('the landlord name is encrypted', str_starts_with((string) $one("SELECT landlord_sealed FROM occupancies LIMIT 1"), 'enc1:'));
check('death and correction are both kept', $rows("SELECT d.decision FROM life_event_decisions d JOIN life_events e USING (event_id) WHERE e.event_ref = 'E1' ORDER BY d.decision_id") === [['approved'], ['corrected']]);
$effects = array_column($rows("SELECT CONCAT(x.record_type, '.', x.field_name) FROM life_event_effects x JOIN life_event_decisions d USING (decision_id) JOIN life_events e USING (event_id) WHERE e.event_ref = 'E1'"), 0);
check('what the death changed is listed', array_diff(['resident.status', 'resident.household', 'household_member.ended_on', 'family_member.ended_on'], $effects) === [], $effects);
check('the corrected resident is a member again', (int) $one("SELECT COUNT(*) FROM household_members m JOIN residents r USING (resident_id) WHERE r.resident_ref = 'R3'") === 2
    && (int) $one("SELECT COUNT(*) FROM household_members m JOIN residents r USING (resident_id) WHERE r.resident_ref = 'R3' AND ended_on IS NULL") === 1);
check('the merge is kept', $rows('SELECT a.resident_ref, k.resident_ref FROM resident_merges m JOIN residents a ON a.resident_id = m.archived_resident_id JOIN residents k ON k.resident_id = m.kept_resident_id') === [['R8', 'R7']]);
check('Census entries and versions are kept', array_map('intval', array_column($rows('SELECT through_sequence FROM census_versions ORDER BY version_no'), 0)) === [1, 2, 2] && (int) $one('SELECT COUNT(*) FROM census_entries') === 2);
check('the cycle is archived, with its steps', $one('SELECT status FROM census_cycles LIMIT 1') === 'archived' && (int) $one('SELECT COUNT(*) FROM census_events') >= 9);

// ---- The database refuses wrong rows by itself
$household = (int) $one("SELECT household_id FROM households WHERE household_ref = 'H1'");
$other = (int) $one("SELECT household_id FROM households WHERE household_ref = 'H2'");
$dwelling = (int) $one('SELECT dwelling_id FROM dwellings LIMIT 1');
$person = (int) $one("SELECT resident_id FROM residents WHERE resident_ref = 'R1'");
$free = (int) $one("SELECT resident_id FROM residents WHERE resident_ref = 'R5'");
$cycle = (int) $one('SELECT cycle_id FROM census_cycles LIMIT 1');
$refused = static function (string $name, string $sql) use ($db): void {
    $db->beginTransaction();
    try {
        $db->exec($sql);
        check("the database refuses $name", false);
    } catch (PDOException $e) {
        check("the database refuses $name", $e->getCode() === '23000', $e->getMessage());
    } finally {
        $db->rollBack();
    }
};
$member = 'INSERT INTO household_members (household_id, resident_id, relationship, started_on, ended_on, recorded_by) VALUES ';
$refused('a member who does not exist', "$member ($household, 999999, 'Child', NULL, NULL, 1)");
$refused('one person in two households', "$member ($other, $person, 'Child', NULL, NULL, 1)");
$refused('a membership that ends before it starts', "$member ($household, $free, 'Child', '2026-01-02', '2026-01-01', 1)");
$refused('a household label used twice', "INSERT INTO households (household_ref, purok_code, label, label_key) VALUES ('HX', 'PRK1', '1', '1')");
$refused('an unknown purok', "INSERT INTO households (household_ref, purok_code, label, label_key) VALUES ('HX', 'PRK99', '9', '9')");
$refused('two current homes', "INSERT INTO occupancies (occupancy_ref, dwelling_id, household_id, tenure, recorded_by) VALUES ('OX', $dwelling, $other, 'Rented', 1)");
$refused('a second reference person', "INSERT INTO family_members (family_id, resident_id, relationship, is_reference, recorded_by) SELECT family_id, $free, 'Reference person', 1, 1 FROM families LIMIT 1");
$refused('a second approval of one event', "INSERT INTO life_event_decisions (event_id, decision, reason, decided_by) SELECT event_id, 'approved', 'x', 1 FROM life_events WHERE event_ref = 'E1'");
$refused('a resident merged twice', "INSERT INTO resident_merges (archived_resident_id, kept_resident_id, reason, merged_by) SELECT archived_resident_id, $free, 'x', 1 FROM resident_merges LIMIT 1");
$refused('one submission counted twice', "INSERT INTO census_entries (cycle_id, sequence_no, action, resident_id, request_ref, reason, recorded_by) VALUES ($cycle, 99, 'included', $person, 'CEN', 'x', 1)");
$refused('an open Census without a reference date', "INSERT INTO census_cycles (cycle_year, status) VALUES (2050, 'open')");
$refused('deleting a household with members', "DELETE FROM households WHERE household_id = $household");

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
