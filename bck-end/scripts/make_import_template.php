<?php
declare(strict_types=1);
/**
 * make_import_template.php — CLI: makes the Excel form for importing residents,
 * public/app/BIMS-Import-Template.xlsx. Run it again after changing the puroks in
 * config.js or the answers in resident-workflow.js.
 *
 *   php scripts/make_import_template.php
 *
 * The headings are the field names of the system, so the import page matches them
 * by itself. It also finds the heading row.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$app = dirname(__DIR__) . '/public/app';
$config = (string) file_get_contents("$app/assets/js/config.js");
if (preg_match('/puroks:\s*\[(.*?)\]/s', $config, $m) !== 1 || preg_match_all('/PRK(\w+)/', $m[1], $puroks) < 1 || preg_match('/name:\s*["\']([^"\']+)["\']/', $config, $name) !== 1) {
    fwrite(STDERR, "The puroks or the barangay name were not found in config.js.\n");
    exit(1);
}
const FIRST = 6;     // first row for people
const ROWS = 500;    // the most the import page takes at once
const LAST = FIRST + ROWS - 1;

$yes = ['Yes', 'No', 'Unknown', 'Not disclosed'];
$lists = [
    'Suffix'       => ['Jr.', 'Sr.', 'II', 'III', 'IV'],
    'Sex'          => ['Male', 'Female', 'Intersex', 'Prefer not to disclose', 'Not recorded'],
    'Civil status' => ['Single', 'Married', 'Widowed', 'Separated', 'Annulled', 'Other', 'Not recorded'],
    'Citizenship'  => ['Filipino', 'Dual citizen', 'Other citizenship', 'Unknown'],
    'Purok'        => array_map(static fn (string $p): string => "Purok $p", $puroks[1]),
    'Relationship' => ['Head', 'Spouse', 'Partner', 'Child', 'Adopted Child', 'Stepchild', 'Parent', 'Sibling', 'Grandparent', 'Grandchild', 'Uncle or aunt', 'Nephew or niece', 'Cousin', 'In-law', 'Relative', 'Non-relative', 'Other'],
    'Education'    => ['None (pre-school)', 'Elementary Level', 'Elementary Graduate', 'Junior High School Level', 'Junior High School Graduate', 'Senior High School Level', 'Senior High School Graduate', 'College Level', 'College Graduate', 'Vocational / Technical', 'Postgraduate', 'Other', 'Not recorded'],
    'Employment'   => ['Employed', 'Self-Employed', 'Unemployed', 'Student', 'Retired', 'Homemaker', 'Unable to work', 'Other', 'Not recorded'],
    'Occupation'   => ['Not applicable', 'Farmer', 'Farm Worker', 'Fisherfolk', 'Livestock / Poultry Worker', 'Government Employee', 'Private Employee', 'Teacher', 'Healthcare Worker', 'Construction Worker', 'Driver', 'Vendor', 'Business Owner', 'Domestic Worker', 'Service Worker', 'Skilled Worker', 'Freelancer', 'Professional', 'Other'],
    'Voter'        => ["Registered in Barangay $name[1]", 'Registered elsewhere', 'Not Registered', 'Unknown', 'Not disclosed'],
    'Yes or no'    => $yes,
    'Disability'   => ['Physical / Orthopedic', 'Visual', 'Hearing', 'Speech and language', 'Intellectual', 'Learning', 'Psychosocial', 'Mental', 'Other', 'Not specified', 'Not disclosed'],
    'Religion'     => ['Roman Catholic', 'Islam', 'Iglesia ni Cristo', 'Seventh-day Adventist', 'Born Again Christian', 'Other Christian denomination', 'Other', 'None', 'Unknown', 'Not disclosed'],
    'Farming'      => ['Crop Farming', 'Livestock Farming', 'Poultry Farming', 'Aquaculture', 'Other', 'Unknown'],
    'Crops'        => ['Rice', 'Corn', 'Banana', 'Coconut', 'Vegetables', 'Fruit Trees', 'Root Crops', 'Cacao', 'Other', 'Unknown'],
    'Livestock'    => ['Cattle', 'Carabao', 'Swine', 'Goat', 'Sheep', 'Other', 'Unknown'],
    'Poultry'      => ['Chicken', 'Duck', 'Quail', 'Other', 'Unknown'],
    'Aquaculture'  => ['Tilapia', 'Bangus', 'Catfish', 'Other', 'Unknown'],
    'Farm role'    => ['Farm Owner', 'Tenant Farmer', 'Farm Worker', 'Farm Operator', 'Other', 'Not recorded'],
    'Fishing'      => ['Inland Fishing', 'Coastal Fishing', 'Aquaculture', 'Other', 'Not recorded'],
    'Business'     => ['Sari-sari Store', 'Food Business', 'Restaurant / Eatery', 'Retail', 'Transportation', 'Online Business', 'Agriculture-Related Business', 'Personal Services', 'Repair Services', 'Other'],
    'Business place' => [...array_map(static fn (string $p): string => "Purok $p", $puroks[1]), 'Outside barangay', 'Unknown'],
    'Tribe'        => ['Ata-Manobo', 'Mandaya', 'Dibabawon', 'Mansaka', 'Kagan', 'Other', 'Not disclosed'],
];
$several = ' One answer from the list, or type several with ; between them.';
// heading, needed, width, kind (text, date, phone, email, a list, or a list with + for several answers), help, example
$sections = [
    'PERSONAL INFORMATION' => [
        ['Last name', true, 18, 'text', 'Family name only.', 'Dela Cruz'],
        ['First name', true, 18, 'text', 'All given names.', 'Juan Miguel'],
        ['Middle name (if any)', false, 17, 'text', 'Full middle name. Leave empty if there is none.', 'Santos'],
        ['Suffix', false, 9, 'Suffix', 'Choose from the list, or leave empty.', 'Jr.'],
        ['Date of birth', true, 14, 'date', 'Type it as year-month-day, such as 1985-03-14.', '1985-03-14'],
        ['Sex', false, 12, 'Sex', 'Choose from the list.', 'Male'],
        ['Civil status', false, 13, 'Civil status', 'Choose from the list.', 'Married'],
        ['Place of birth', false, 20, 'text', 'City or municipality, and province.', 'Panabo City'],
        ['Citizenship', false, 14, 'Citizenship', 'Choose from the list.', 'Filipino'],
    ],
    'CONTACT' => [
        ['Mobile number (if available)', false, 17, 'phone', '11 digits starting with 09.', '09170000000'],
        ['Email', false, 25, 'email', 'Leave empty if there is none.', 'juan@example.test'],
    ],
    'ADDRESS AND HOUSEHOLD' => [
        ['Purok', true, 12, 'Purok', 'Choose from the list.', $lists['Purok'][0]],
        ['Household number or house label', false, 17, 'text', 'The number or label on the house.', '101'],
        ['Street or sitio', false, 20, 'text', 'Leave empty if there is none.', 'Sample Street'],
        ['Living at this address since', false, 15, 'date', 'Type it as year-month-day. If only the year is known, leave it empty.', '2010-06-01'],
        ['Relationship to household head', false, 17, 'Relationship', 'Choose Head for the household head.', 'Head'],
        ['Household head’s full name', false, 24, 'text', 'First name, then last name.', 'Juan Miguel Dela Cruz'],
    ],
    'EDUCATION AND WORK' => [
        ['Educational attainment', false, 25, 'Education', 'Choose the highest level reached.', 'College Graduate'],
        ['Employment status', false, 16, 'Employment', 'Choose from the list.', 'Employed'],
        ['Primary occupation', false, 23, 'Occupation', 'Choose the main work. If it is not listed, choose Other.', 'Teacher'],
        ['Additional occupations', false, 24, '+Occupation', 'Other work besides the main one.' . $several, ''],
        ['Specify other occupation', false, 20, 'text', 'Only when an occupation is Other.', ''],
    ],
    'SOCIAL INFORMATION' => [
        ['Voter registration (reported status)', false, 35, 'Voter', 'Choose from the list.', $lists['Voter'][0]],
        ['Senior citizen (reported status)', false, 15, 'Yes or no', 'Choose from the list.', 'No'],
        ['Senior citizen number', false, 16, 'text', 'Only when Senior citizen is Yes.', ''],
        ['Solo parent', false, 12, 'Yes or no', 'Choose from the list.', 'No'],
        ['PWD', false, 12, 'Yes or no', 'Person with disability. Choose from the list.', 'No'],
        ['Reported disability classification', false, 21, 'Disability', 'Only when PWD is Yes.', ''],
        ['PWD ID number', false, 16, 'text', 'Only when PWD is Yes.', ''],
        ['Religion', false, 22, 'Religion', 'Choose from the list.', 'Roman Catholic'],
        ['Indigenous affiliation', false, 14, 'Yes or no', 'Choose from the list.', 'No'],
        ['Tribe / indigenous group', false, 17, 'Tribe', 'Only when Indigenous affiliation is Yes.', ''],
        ['PhilHealth membership', false, 14, 'Yes or no', 'Choose from the list.', 'Yes'],
        ['PhilHealth number (if available)', false, 18, 'text', 'Only when PhilHealth membership is Yes.', ''],
    ],
    'FARMING AND FISHING (ONLY IF IT APPLIES)' => [
        ['Farming types', false, 22, '+Farming', 'Only when Farmer, Farm Worker or Livestock / Poultry Worker is an occupation.' . $several, ''],
        ['Crop Farming products / animals', false, 22, '+Crops', 'Only for Crop Farming.' . $several, ''],
        ['Other crop farming products / animals', false, 19, 'text', 'Only when the crop is Other.', ''],
        ['Livestock Farming products / animals', false, 22, '+Livestock', 'Only for Livestock Farming.' . $several, ''],
        ['Other livestock farming products / animals', false, 19, 'text', 'Only when the livestock is Other.', ''],
        ['Poultry Farming products / animals', false, 22, '+Poultry', 'Only for Poultry Farming.' . $several, ''],
        ['Other poultry farming products / animals', false, 19, 'text', 'Only when the poultry is Other.', ''],
        ['Aquaculture products / animals', false, 22, '+Aquaculture', 'Only for Aquaculture.' . $several, ''],
        ['Other aquaculture products / animals', false, 19, 'text', 'Only when the aquaculture product is Other.', ''],
        ['Other farming type', false, 18, 'text', 'Only when Farming types is Other.', ''],
        ['Role in farming', false, 16, 'Farm role', 'Choose from the list.', ''],
        ['Other farming role', false, 16, 'text', 'Only when Role in farming is Other.', ''],
        ['Type of fishing or livelihood', false, 18, 'Fishing', 'Only when Fisherfolk is an occupation.', ''],
        ['Specify fishing livelihood', false, 18, 'text', 'Only when the type of fishing is Other.', ''],
    ],
    'BUSINESS (ONLY IF IT APPLIES)' => [
        ['Owns or operates a business', false, 16, 'Yes or no', 'Choose Yes to fill in the next columns.', 'No'],
        ['Declared business name', false, 24, 'text', 'The name on the signboard or permit.', ''],
        ['Nature of business', false, 26, 'Business', 'Choose from the list.', ''],
        ['Other business type', false, 18, 'text', 'Only when Nature of business is Other.', ''],
        ['Business location', false, 16, 'Business place', 'The purok, or Outside barangay.', ''],
        ['Business street or address', false, 24, 'text', 'Leave empty if it is the same as the home address.', ''],
    ],
];

// ---- Small XLSX writer ----------------------------------------------------
$x = static fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$column = static function (int $n): string { // 0 = A
    $out = '';
    for ($n++; $n > 0; $n = intdiv($n - 1, 26)) {
        $out = chr(65 + ($n - 1) % 26) . $out;
    }
    return $out;
};
$cell = static fn (string $ref, int $style, string $text = ''): string => $text === '' ? "<c r=\"$ref\" s=\"$style\"/>" : "<c r=\"$ref\" s=\"$style\" t=\"inlineStr\"><is><t xml:space=\"preserve\">{$x($text)}</t></is></c>";
$row = static fn (int $n, float $height, string $cells): string => "<row r=\"$n\" ht=\"$height\" customHeight=\"1\">$cells</row>";

[$green, $middle, $pale, $amber, $line] = ['FF14532D', 'FF166534', 'FFF0FDF4', 'FFFEF3C7', 'FFBBD0C2'];
$fonts = ['<sz val="10"/>', '<b/><sz val="16"/><color rgb="FFFFFFFF"/>', '<sz val="10"/><color rgb="FFFFFFFF"/>', '<b/><sz val="10"/><color rgb="FFFFFFFF"/>', '<b/><sz val="10"/><color rgb="' . $green . '"/>',
    '<i/><sz val="10"/><color rgb="FF6B7280"/>', '<b/><sz val="10"/>', '<b/><sz val="12"/><color rgb="' . $green . '"/>'];
$fills = [$green, $middle, $pale, $amber, 'FFF3F4F6'];
$styles = [ // font, fill (0 = none), border, horizontal, wrap, unlocked, number format
    [0, 0, 0, 'left', 0, 0, 0],    // 0 plain
    [1, 1, 0, 'left', 0, 0, 0],    // 1 title
    [2, 1, 0, 'left', 0, 0, 0],    // 2 line under the title
    [3, 2, 1, 'center', 0, 0, 0],  // 3 section
    [5, 5, 1, 'left', 0, 0, 0],    // 4 example
    [4, 3, 1, 'center', 1, 0, 0],  // 5 heading
    [4, 4, 1, 'center', 1, 0, 0],  // 6 heading that is needed
    [0, 0, 1, 'left', 0, 1, 49],   // 7 text to fill in
    [0, 0, 1, 'left', 0, 1, 164],  // 8 date to fill in
    [0, 0, 1, 'left', 1, 0, 0],    // 9 table text
    [6, 0, 1, 'left', 1, 0, 0],    // 10 table text, bold
    [7, 0, 0, 'left', 0, 0, 0],    // 11 subheading
    [0, 0, 0, 'left', 1, 0, 0],    // 12 paragraph
];
$style = '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd"/></numFmts><fonts count="' . count($fonts) . '">'
    . implode('', array_map(static fn (string $f): string => "<font>$f<name val=\"Arial\"/><family val=\"2\"/></font>", $fonts)) . '</fonts><fills count="' . (count($fills) + 2) . '"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
    . implode('', array_map(static fn (string $f): string => "<fill><patternFill patternType=\"solid\"><fgColor rgb=\"$f\"/><bgColor indexed=\"64\"/></patternFill></fill>", $fills)) . '</fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>'
    . implode('', array_map(static fn (string $side): string => "<$side style=\"thin\"><color rgb=\"$line\"/></$side>", ['left', 'right', 'top', 'bottom'])) . '<diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="' . count($styles) . '">'
    . implode('', array_map(static fn (array $s): string => '<xf numFmtId="' . $s[6] . '" fontId="' . $s[0] . '" fillId="' . ($s[1] === 0 ? 0 : $s[1] + 1) . '" borderId="' . $s[2] . '" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1" applyProtection="1"><alignment horizontal="' . $s[3] . '" vertical="center"' . ($s[4] ? ' wrapText="1"' : '') . '/><protection locked="' . ($s[5] ? 0 : 1) . '"/></xf>', $styles))
    . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles><dxfs count="1"><dxf><fill><patternFill patternType="solid"><fgColor rgb="FFFCA5A5"/><bgColor rgb="FFFCA5A5"/></patternFill></fill></dxf></dxfs></styleSheet>';

// ---- Sheet 1: Residents
$fields = array_merge(...array_values($sections));
$count = count($fields);
$end = $column($count - 1);
$cells = array_fill(1, 5, '');
$cols = $merges = $checks = $needed = '';
$n = $merged = $checked = 0;
foreach ($sections as $title => $group) {
    $from = $n;
    foreach ($group as $i => [$heading, $must, $width, $kind, $help, $example]) {
        $many = $kind[0] === '+';
        $kind = ltrim($kind, '+');
        $c = $column($n);
        $cols .= '<col min="' . ($n + 1) . '" max="' . ($n + 1) . "\" width=\"$width\" customWidth=\"1\"/>";
        $cells[1] .= $cell("{$c}1", 1, $n === 1 ? "BARANGAY " . mb_strtoupper($name[1]) . ' — RESIDENT IMPORT FORM' : '');
        $cells[2] .= $cell("{$c}2", 2, $n === 1 ? 'One person per row, starting at row ' . FIRST . '. Headings with * are needed. Click a cell to see help or a list of answers. Row 4 is only an example.' : '');
        $cells[3] .= $cell("{$c}3", 3, $i === 0 ? $title : '');
        $cells[4] .= $cell("{$c}4", 4, $n === 0 ? "e.g. $example" : $example);
        $cells[5] .= $cell("{$c}5", $must ? 6 : 5, $heading . ($must ? ' *' : ''));
        $where = $c . FIRST . ":$c" . LAST;
        $first = $c . FIRST;
        [$type, $error, $stop] = match (true) {
            isset($lists[$kind]) => ['type="list"><formula1>' . str_replace(' ', '_', $kind) . '_list</formula1>', 'Choose one of the answers in the list.', $kind !== 'Suffix'],
            $kind === 'date'     => ['type="date" operator="between"><formula1>DATE(1900,3,1)</formula1><formula2>TODAY()</formula2>', 'Type a real date up to today, as year-month-day. Example: 1985-03-14', true],
            $kind === 'phone'    => ["type=\"custom\"><formula1>AND(LEN($first)=11,LEFT($first,2)=\"09\",ISNUMBER(VALUE($first)))</formula1>", 'A mobile number has 11 digits and starts with 09.', false],
            $kind === 'email'    => ["type=\"custom\"><formula1>AND(ISNUMBER(FIND(\"@\",$first)),ISNUMBER(FIND(\".\",$first)))</formula1>", 'This does not look like an email address.', false],
            default              => ['type="textLength" operator="lessThanOrEqual"><formula1>120</formula1>', 'This is too long.', true],
        };
        [$kindPart, $formulas] = explode('>', $type, 2);
        $checks .= "<dataValidation $kindPart allowBlank=\"1\" showInputMessage=\"1\" showErrorMessage=\"" . ($many ? 0 : 1) . '"' . ($stop ? '' : ' errorStyle="warning"') . ' errorTitle="Check this answer" error="' . $x($error) . '" promptTitle="' . $x(mb_substr($heading, 0, 32)) . '" prompt="' . $x($help . ($must ? ' Needed.' : '')) . "\" sqref=\"$where\">$formulas</dataValidation>";
        $checked++;
        if ($must) {
            $needed .= "<conditionalFormatting sqref=\"$where\"><cfRule type=\"expression\" dxfId=\"0\" priority=\"" . ($n + 1) . "\"><formula>AND(COUNTA(\$A" . FIRST . ":\$$end" . FIRST . ")&gt;0,LEN(TRIM($first))=0)</formula></cfRule></conditionalFormatting>";
        }
        $n++;
    }
    if ($n - $from > 1) {
        $merges .= '<mergeCell ref="' . $column($from) . '3:' . $column($n - 1) . '3"/>';
        $merged++;
    }
}
$body = $row(1, 32, $cells[1]) . $row(2, 24, $cells[2]) . $row(3, 20, $cells[3]) . $row(4, 18, $cells[4]) . $row(5, 56, $cells[5]);
for ($r = FIRST; $r <= LAST; $r++) {
    $line = '';
    foreach ($fields as $i => $field) {
        $line .= $cell($column($i) . $r, $field[3] === 'date' ? 8 : 7);
    }
    $body .= $row($r, 18, $line);
}
$top = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
$sheet = static fn (string $inner): string => $top . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . $inner . '</worksheet>';
$locked = '<sheetProtection sheet="1" objects="1" scenarios="1" formatColumns="0" formatRows="0" sort="0"/>';
$print = static fn (string $way): string => '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="' . $way . '" fitToWidth="1" fitToHeight="0"/><headerFooter><oddFooter>&amp;LContains personal information. Keep it private.&amp;RPage &amp;P of &amp;N</oddFooter></headerFooter>';
$fit = '<sheetPr><tabColor rgb="%s"/><pageSetUpPr fitToPage="1"/></sheetPr>';
$residents = $sheet(sprintf($fit, $green) . "<dimension ref=\"A1:$end" . LAST . '"/><sheetViews><sheetView showGridLines="0" tabSelected="1" workbookViewId="0"><pane xSplit="2" ySplit="5" topLeftCell="C' . FIRST . '" activePane="bottomRight" state="frozen"/><selection pane="topRight"/><selection pane="bottomLeft"/><selection pane="bottomRight" activeCell="C' . FIRST . '" sqref="C' . FIRST . "\"/></sheetView></sheetViews><cols>$cols</cols><sheetData>$body</sheetData>$locked<mergeCells count=\"$merged\">$merges</mergeCells>$needed<dataValidations count=\"$checked\">$checks</dataValidations>" . $print('landscape') . '<drawing r:id="rId1"/>');

// ---- Sheet 2: Instructions
$r = 0;
$body = '';
$merges = [];
$add = static function (float $height, array $values) use (&$r, &$body, $row, $cell, $column): void {
    $r++;
    $line = '';
    foreach ($values as $i => [$s, $text]) {
        $line .= $cell($column($i) . $r, $s, $text);
    }
    $body .= $row($r, $height, $line);
};
$wide = static function (float $height, int $s, string $text) use (&$merges, &$r, $add): void {
    $add($height, [[$s, $text], [$s, ''], [$s, ''], [$s, '']]);
    $merges[] = "A$r:D$r";
};
$wide(32, 1, 'HOW TO FILL IN THE RESIDENT IMPORT FORM');
$wide(22, 2, "Barangay $name[1] — Barangay Information Management System (BIMS)");
$wide(10, 0, '');
$wide(22, 11, 'Steps');
foreach ([
    'Save a copy of this file with its own name for every list, such as Purok-1-January.xlsx. BIMS uses the file name to recognise rows it already has.',
    'Open the Residents sheet and type one person per row, starting at row ' . FIRST . '. Do not leave the headings out or change them.',
    'Fill in at least the columns marked *. A needed cell that is still empty turns red.',
    'Where there is a list, click the small arrow in the cell and choose an answer. Leave a cell empty if you do not know it; do not guess.',
    'Where several answers are allowed, type them with ; between them, such as Rice; Corn. The farming, fishing and business columns are at the far right; skip them for everyone else.',
    'Type dates as year-month-day, such as 1985-03-14. Mobile numbers have 11 digits and start with 09.',
    'In BIMS open Record Migration, choose this file, check the list of names, then click Import. One file can have up to ' . ROWS . ' people.',
    'Every person is then checked and approved in BIMS by another account. A wrong file can be taken back with Undo import.',
] as $i => $step) {
    $wide(22, 12, ($i + 1) . '.  ' . $step);
}
$wide(10, 0, '');
$wide(22, 11, 'Privacy');
$wide(32, 12, 'This form holds personal information. Keep it private, do not send it through chat groups, and delete it after the import (Data Privacy Act of 2012, RA 10173).');
$wide(10, 0, '');
$wide(22, 11, 'What to type in each column');
$add(22, [[5, 'Column'], [5, 'Needed?'], [5, 'What to type'], [5, 'Example']]);
foreach ($sections as $title => $group) {
    $wide(20, 3, $title);
    foreach ($group as [$heading, $must, , $kind, $help, $example]) {
        $kind = ltrim($kind, '+');
        $help .= isset($lists[$kind]) ? " See “{$kind}” in the Lists sheet." : '';
        $add(max(mb_strlen($heading) > 40 ? 30 : 18, 13 * (int) ceil(mb_strlen($help) / 78) + 5), [[10, $heading], [9, $must ? 'Yes' : 'If known'], [9, $help], [9, $example]]);
    }
}
$instructions = $sheet(sprintf($fit, 'FFF59E0B') . "<dimension ref=\"A1:D$r\"/><sheetViews><sheetView showGridLines=\"0\" workbookViewId=\"0\"/></sheetViews><cols><col min=\"1\" max=\"1\" width=\"38\" customWidth=\"1\"/><col min=\"2\" max=\"2\" width=\"12\" customWidth=\"1\"/><col min=\"3\" max=\"3\" width=\"72\" customWidth=\"1\"/><col min=\"4\" max=\"4\" width=\"38\" customWidth=\"1\"/></cols><sheetData>$body</sheetData>$locked<mergeCells count=\"" . count($merges) . '">' . implode('', array_map(static fn (string $m): string => "<mergeCell ref=\"$m\"/>", $merges)) . '</mergeCells>' . $print('portrait'));

// ---- Sheet 3: Lists
$most = max(array_map('count', $lists));
$body = $cols = $names = '';
for ($r = 1; $r <= $most + 1; $r++) {
    $line = '';
    foreach (array_keys($lists) as $i => $title) {
        $text = $r === 1 ? $title : ($lists[$title][$r - 2] ?? '');
        $line .= $text === '' ? '' : $cell($column($i) . $r, $r === 1 ? 5 : 9, $text);
    }
    $body .= $row($r, $r === 1 ? 24 : 18, $line);
}
foreach (array_keys($lists) as $i => $title) {
    $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . min(40, max(14, max(array_map('mb_strlen', $lists[$title])) + 4)) . '" customWidth="1"/>';
    $names .= '<definedName name="' . str_replace(' ', '_', $title) . "_list\">Lists!\$" . $column($i) . '$2:$' . $column($i) . '$' . (count($lists[$title]) + 1) . '</definedName>';
}
$listSheet = $sheet(sprintf($fit, 'FF9CA3AF') . '<dimension ref="A1:' . $column(count($lists) - 1) . ($most + 1) . '"/><sheetViews><sheetView showGridLines="0" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft"/></sheetView></sheetViews><cols>' . $cols . "</cols><sheetData>$body</sheetData>$locked" . $print('landscape'));
$names .= "<definedName name=\"_xlnm.Print_Titles\" localSheetId=\"0\">Residents!\$A:\$B,Residents!\$3:\$5</definedName>";

// ---- Package
$rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
$links = static fn (array $items): string => $top . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . implode('', array_map(static fn (int $i, array $l): string => '<Relationship Id="rId' . ($i + 1) . "\" Type=\"$rel/$l[0]\" Target=\"$l[1]\"/>", array_keys($items), $items)) . '</Relationships>';
$parts = [
    '[Content_Types].xml' => $top . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . implode('', array_map(static fn (int $i): string => "<Override PartName=\"/xl/worksheets/sheet$i.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>", [1, 2, 3])) . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/></Types>',
    '_rels/.rels' => $links([['officeDocument', 'xl/workbook.xml']]),
    'xl/workbook.xml' => $top . "<workbook xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\" xmlns:r=\"$rel\"><bookViews><workbookView activeTab=\"0\"/></bookViews><sheets><sheet name=\"Residents\" sheetId=\"1\" r:id=\"rId1\"/><sheet name=\"Instructions\" sheetId=\"2\" r:id=\"rId2\"/><sheet name=\"Lists\" sheetId=\"3\" r:id=\"rId3\"/></sheets><definedNames>$names</definedNames></workbook>",
    'xl/_rels/workbook.xml.rels' => $links([['worksheet', 'worksheets/sheet1.xml'], ['worksheet', 'worksheets/sheet2.xml'], ['worksheet', 'worksheets/sheet3.xml'], ['styles', 'styles.xml']]),
    'xl/worksheets/sheet1.xml' => $residents, 'xl/worksheets/sheet2.xml' => $instructions, 'xl/worksheets/sheet3.xml' => $listSheet,
    'xl/worksheets/_rels/sheet1.xml.rels' => $links([['drawing', '../drawings/drawing1.xml']]),
    'xl/drawings/_rels/drawing1.xml.rels' => $links([['image', '../media/seal.png']]),
    'xl/drawings/drawing1.xml' => $top . "<xdr:wsDr xmlns:xdr=\"http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing\" xmlns:a=\"http://schemas.openxmlformats.org/drawingml/2006/main\"><xdr:oneCellAnchor><xdr:from><xdr:col>0</xdr:col><xdr:colOff>330000</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>38100</xdr:rowOff></xdr:from><xdr:ext cx=\"640000\" cy=\"640000\"/><xdr:pic><xdr:nvPicPr><xdr:cNvPr id=\"2\" name=\"Seal\" descr=\"Seal of Barangay {$x($name[1])}\"/><xdr:cNvPicPr><a:picLocks noChangeAspect=\"1\"/></xdr:cNvPicPr></xdr:nvPicPr><xdr:blipFill><a:blip xmlns:r=\"$rel\" r:embed=\"rId1\"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"640000\" cy=\"640000\"/></a:xfrm><a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor></xdr:wsDr>",
    'xl/styles.xml' => $top . $style,
    'xl/media/seal.png' => (string) file_get_contents("$app/assets/img/seal-128.png"),
];
$file = $argv[1] ?? "$app/BIMS-Import-Template.xlsx";
@unlink($file);
$zip = new ZipArchive();
if ($zip->open($file, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Could not write $file.\n");
    exit(1);
}
foreach ($parts as $path => $content) {
    $zip->addFromString($path, $content);
}
$zip->close();
echo "OK: $file ($count columns, " . ROWS . " rows)\n";
