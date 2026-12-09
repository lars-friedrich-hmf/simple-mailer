<?php
declare(strict_types=1);
// SMTP-Auffangserver für Tests. Lauscht nur auf 127.0.0.1 und legt jede Mail als Datei ab.
// Aufruf: php smtp-sink.php <port> <ordner> [reject]

[, $port, $dir] = $argv;
$reject = ($argv[3] ?? '') === 'reject';
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error . "\n");
    exit(1);
}
echo "bereit\n";

$count = 0;
while ($conn = @stream_socket_accept($server, 30)) {
    fwrite($conn, "220 sink\r\n");
    $data = false;
    $mail = '';
    while (($line = fgets($conn)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($data) {
            if ($line === '.') {
                $data = false;
                file_put_contents(sprintf('%s/%03d.eml', $dir, ++$count), $mail);
                fwrite($conn, "250 ok\r\n");
            } else {
                $mail .= $line . "\n";
            }
        } elseif ($reject && stripos($line, 'RCPT') === 0) {
            fwrite($conn, "550 nein\r\n");
        } elseif (stripos($line, 'DATA') === 0) {
            $data = true;
            fwrite($conn, "354 go\r\n");
        } elseif (stripos($line, 'QUIT') === 0) {
            fwrite($conn, "221 bye\r\n");
            break;
        } else {
            if (stripos($line, 'MAIL FROM') === 0) {
                $mail = 'ENVELOPE ' . $line . "\n";
            }
            fwrite($conn, "250 ok\r\n");
        }
    }
    fclose($conn);
}
