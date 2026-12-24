<?php
declare(strict_types=1);
// Stands in for the ClamAV service in files_test.php: php fake_clamd.php <port>
// It "finds" the word MADE-UP-VIRUS and fails on the word SCANNER-FAILS.
$server = stream_socket_server('tcp://127.0.0.1:' . (int) $argv[1]) ?: exit(1);
while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        exit(0); // nobody asked for a minute
    }
    $read = static function (int $length) use ($client): string {
        $data = '';
        while (strlen($data) < $length && !feof($client)) {
            $data .= (string) fread($client, $length - strlen($data));
        }
        return $data;
    };
    $file = '';
    if ($read(10) === "zINSTREAM\0") {
        while (strlen($head = $read(4)) === 4 && ($length = unpack('N', $head)[1]) > 0) {
            $file .= $read($length);
        }
        fwrite($client, str_contains($file, 'SCANNER-FAILS') ? "INSTREAM size limit exceeded. ERROR\0"
            : (str_contains($file, 'MADE-UP-VIRUS') ? "stream: Made.Up.Virus FOUND\0" : "stream: OK\0"));
    }
    fclose($client);
}
