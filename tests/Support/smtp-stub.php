<?php

/**
 * A minimal SMTP server for tests. It accepts one password and records every
 * command it receives, one per line, in a log file.
 *
 * It listens on a free port on 127.0.0.1, prints that port as its first line,
 * and serves connections one at a time until it is killed.
 *
 * Usage: php tests/Support/smtp-stub.php <log-file> <password>
 */

declare(strict_types=1);

[, $log, $password] = $argv + [null, null, null];
if ($log === null || $password === null) {
    fwrite(STDERR, "Usage: php smtp-stub.php <log-file> <password>\n");
    exit(2);
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "Cannot listen: $error\n");
    exit(1);
}
echo explode(':', (string) stream_socket_get_name($server, false))[1], "\n";
fflush(STDOUT);

$record = static function (string $line) use ($log): void {
    file_put_contents($log, $line . "\n", FILE_APPEND);
};

while ($client = @stream_socket_accept($server, -1)) {
    $send = static fn (string $reply) => fwrite($client, $reply . "\r\n");
    $read = static fn (): string => rtrim((string) fgets($client), "\r\n");
    $send('220 stub ready');
    while (($line = $read()) !== '' || !feof($client)) {
        if ($line === '') {
            break;
        }
        $command = strtoupper(strtok($line, ' '));
        $record($command === 'AUTH' ? 'AUTH ' . strtoupper((string) strtok(' ')) : $command);
        if ($command === 'EHLO' || $command === 'HELO') {
            $send('250-stub');
            $send('250 AUTH PLAIN LOGIN');
        } elseif ($command === 'AUTH') {
            $parts = explode(' ', $line);
            if (strtoupper($parts[1] ?? '') === 'PLAIN') {
                $decoded = explode("\0", (string) base64_decode($parts[2] ?? ''));
                $given = $decoded[2] ?? '';
            } else {
                $send('334 VXNlcm5hbWU6');
                $read();
                $send('334 UGFzc3dvcmQ6');
                $given = (string) base64_decode($read());
            }
            $ok = hash_equals($password, $given);
            $record($ok ? 'LOGIN ACCEPTED' : 'LOGIN REFUSED');
            $send($ok ? '235 accepted' : '535 bad password');
        } elseif ($command === 'QUIT') {
            $send('221 bye');
            break;
        } elseif ($command === 'DATA') {
            $send('354 go on');
            while (($body = $read()) !== '.' && !feof($client)) {
            }
            $send('250 queued');
        } else {
            $send('250 ok');
        }
    }
    fclose($client);
}
