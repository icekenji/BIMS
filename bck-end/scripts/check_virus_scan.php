<?php
declare(strict_types=1);
/**
 * check_virus_scan.php — CLI: does the virus scan of uploads work here?
 *
 *   php scripts/check_virus_scan.php           scans a harmless file
 *   php scripts/check_virus_scan.php --virus   also scans the EICAR test file: a
 *                                              harmless text every scanner reports
 *
 * With --virus, Windows can show a "Threats found" message for the test file.
 * That is expected.
 */

use Bims\Config\Config;
use Bims\Security\VirusScan;

require dirname(__DIR__) . '/autoload.php';
if (PHP_SAPI !== 'cli') {
    exit(2);
}
Config::load(dirname(__DIR__) . '/.env');

$scanner = VirusScan::scanner();
if ($scanner === null) {
    echo "Uploads are not scanned: no scanner was found, or VIRUS_SCAN=off.\n";
    exit(1);
}
echo 'Scanner: ' . VirusScan::NAMES[$scanner] . "\n";
$folder = dirname(__DIR__) . '/storage/uploads';
is_dir($folder) || mkdir($folder, 0770, true);
$file = "$folder/scan-check-" . bin2hex(random_bytes(6));
try {
    file_put_contents($file, "%PDF-1.4\nA harmless file.\n");
    if (!VirusScan::clean($scanner, $file)) {
        throw new RuntimeException('A harmless file was refused.');
    }
    echo "OK: a harmless file is accepted.\n";
    if (($argv[1] ?? '') === '--virus') {
        // In pieces, so that scanners do not report this program itself.
        $found = false;
        try {
            @file_put_contents($file, 'X5O!P%@AP[4\PZX54(P^)7CC)7}$' . 'EICAR-STANDARD-' . 'ANTIVIRUS-TEST-FILE!$H+H*');
            $found = !VirusScan::clean($scanner, $file);
        } catch (RuntimeException $e) {
            clearstatcache();
            $found = !is_file($file) || @file_get_contents($file) === false; // taken away at once by the scanner
            if (!$found) {
                throw $e;
            }
        }
        if (!$found) {
            throw new RuntimeException('The test virus was not found.');
        }
        echo "OK: the test virus is refused.\n";
    }
    exit(0);
} catch (RuntimeException $e) {
    echo 'FAILED: ' . $e->getMessage() . "\n";
    exit(1);
} finally {
    @unlink($file);
}
