<?php

declare(strict_types=1);

/**
 * Isolated loopback mock ESMTP server for SAPI tests.
 * Usage: php mock-smtp-server.php <port-file> <transcript-file> [--reject-auth]
 */

if ($argc < 3) {
    fwrite(STDERR, "Usage: php mock-smtp-server.php <port-file> <transcript-file> [--reject-auth]\n");
    exit(1);
}

$portFile = $argv[1];
$transcriptFile = $argv[2];
$rejectAuth = in_array('--reject-auth', array_slice($argv, 3), true);

$writeAtomic = static function (string $path, string $contents): void {
    $tmp = $path . '.tmp.' . getmypid();
    file_put_contents($tmp, $contents);
    rename($tmp, $path);
};

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Failed to bind mock SMTP server: {$errstr} ({$errno})\n");
    exit(1);
}

$address = stream_socket_get_name($server, false);
$parts = explode(':', (string) $address);
$port = (int) end($parts);

$writeAtomic($portFile, (string) $port);

$client = @stream_socket_accept($server, 10);
if ($client === false) {
    fclose($server);
    exit(1);
}

stream_set_timeout($client, 5);

$commands = [];
$authCredentials = [];
$dataLines = [];
$inData = false;
$authStep = 0;

fwrite($client, "220 mock-smtp.local ESMTP ready\r\n");

while (!feof($client)) {
    $line = fgets($client, 8192);
    if ($line === false) {
        break;
    }

    $trimmed = rtrim($line, "\r\n");

    if ($inData) {
        if ($trimmed === '.') {
            $inData = false;
            fwrite($client, "250 2.0.0 Queued\r\n");
            continue;
        }
        // RFC 5321 dot-unstuffing
        $dataLines[] = str_starts_with($trimmed, '..') ? substr($trimmed, 1) : $trimmed;
        continue;
    }

    if ($authStep === 1) {
        $authCredentials['username'] = (string) base64_decode($trimmed, true);
        $authStep = 2;
        fwrite($client, "334 UGFzc3dvcmQ6\r\n");
        continue;
    }

    if ($authStep === 2) {
        $authCredentials['password'] = (string) base64_decode($trimmed, true);
        $authStep = 0;
        if ($rejectAuth) {
            fwrite($client, "535 5.7.8 Authentication failed for {$authCredentials['username']} token={$trimmed}\r\n");
        } else {
            fwrite($client, "235 2.7.0 Authentication successful\r\n");
        }
        continue;
    }

    if ($authStep === 3) {
        $decoded = (string) base64_decode($trimmed, true);
        $authParts = explode("\0", $decoded);
        $authCredentials['username'] = $authParts[1] ?? '';
        $authCredentials['password'] = $authParts[2] ?? '';
        $authStep = 0;
        if ($rejectAuth) {
            fwrite($client, "535 5.7.8 Authentication failed token={$trimmed}\r\n");
        } else {
            fwrite($client, "235 2.7.0 Authentication successful\r\n");
        }
        continue;
    }

    $commands[] = $trimmed;
    $upper = strtoupper($trimmed);

    if (str_starts_with($upper, 'EHLO ')) {
        fwrite($client, "250-mock-smtp.local\r\n250-AUTH LOGIN PLAIN\r\n250 OK\r\n");
    } elseif (str_starts_with($upper, 'HELO ')) {
        fwrite($client, "250 mock-smtp.local\r\n");
    } elseif ($upper === 'AUTH LOGIN') {
        $authStep = 1;
        fwrite($client, "334 VXNlcm5hbWU6\r\n");
    } elseif (str_starts_with($upper, 'AUTH PLAIN')) {
        $rest = trim(substr($trimmed, 10));
        if ($rest === '') {
            $authStep = 3;
            fwrite($client, "334 \r\n");
        } else {
            $decoded = (string) base64_decode($rest, true);
            $authParts = explode("\0", $decoded);
            $authCredentials['username'] = $authParts[1] ?? '';
            $authCredentials['password'] = $authParts[2] ?? '';
            if ($rejectAuth) {
                fwrite($client, "535 5.7.8 Authentication failed token={$rest}\r\n");
            } else {
                fwrite($client, "235 2.7.0 Authentication successful\r\n");
            }
        }
    } elseif (str_starts_with($upper, 'MAIL FROM:')) {
        fwrite($client, "250 2.1.0 OK\r\n");
    } elseif (str_starts_with($upper, 'RCPT TO:')) {
        fwrite($client, "250 2.1.5 OK\r\n");
    } elseif ($upper === 'DATA') {
        $inData = true;
        fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");
    } elseif ($upper === 'RSET') {
        fwrite($client, "250 2.0.0 Reset\r\n");
    } elseif ($upper === 'QUIT') {
        fwrite($client, "221 2.0.0 Bye\r\n");
        break;
    } else {
        fwrite($client, "500 5.5.1 Unrecognized command\r\n");
    }
}

fclose($client);
fclose($server);

$writeAtomic(
    $transcriptFile,
    json_encode([
        'commands' => $commands,
        'auth' => $authCredentials,
        'data' => implode("\n", $dataLines),
    ], JSON_THROW_ON_ERROR)
);
