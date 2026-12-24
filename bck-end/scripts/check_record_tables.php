<?php
declare(strict_types=1);
/**
 * check_record_tables.php — CLI: confirm that the household, life event and
 * Census tables match the shared records the pages use. Changes nothing.
 *
 *   php scripts/check_record_tables.php
 */

use Bims\Config\Config;
use Bims\Models\RecordTables;

require dirname(__DIR__) . '/autoload.php';
if (PHP_SAPI !== 'cli') {
    exit(2);
}
Config::load(dirname(__DIR__) . '/.env');

$wrong = RecordTables::differences();
if ($wrong === []) {
    echo "OK: the tables match the shared records.\n";
    exit(0);
}
echo count($wrong) . " records do not match:\n  " . implode("\n  ", array_slice($wrong, 0, 50)) . "\n";
exit(1);
