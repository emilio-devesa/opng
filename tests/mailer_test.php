<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

/**
 * Mail transport regression: SMTP credentials never travel in clear text, and
 * the log never identifies the recipient (SEC-49, SEC-50).
 */

require __DIR__ . '/../src/includes/mailer.php';

function mailer_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

foreach ([
    ['none', 'smtp.example.test', 'account', false],
    ['none', 'smtp.example.test', '', true],
    ['none', 'localhost', 'account', true],
    ['none', '127.0.0.1', 'account', true],
    ['none', '127.0.0.1.example.test', 'account', false],
    ['tls', 'smtp.example.test', 'account', true],
    ['ssl', 'smtp.example.test', 'account', true],
] as [$encryption, $host, $user, $valid]) {
    putenv('OPNG_MAIL_TRANSPORT=smtp');
    putenv('OPNG_MAIL_FROM=opng@example.test');
    putenv('OPNG_MAIL_SMTP_ENCRYPTION=' . $encryption);
    putenv('OPNG_MAIL_SMTP_HOST=' . $host);
    putenv('OPNG_MAIL_SMTP_USER=' . $user);
    putenv('OPNG_MAIL_SMTP_PASS=' . ($user === '' ? '' : 'secret'));
    mailer_assert(
        (opng_mail_validate_config() === []) === $valid,
        "encryption {$encryption} to {$host} " . ($user === '' ? 'without' : 'with') . ' credentials is '
            . ($valid ? 'accepted' : 'rejected')
    );
}

$recipient = 'Someone@example.test';
$provider = proc_open([PHP_BINARY, '-r', <<<'PHP'
    $server = stream_socket_server('tcp://127.0.0.1:0');
    echo stream_socket_get_name($server, false), "\n";
    $peer = stream_socket_accept($server, 30);
    fwrite($peer, "220 fixture\r\n");
    while (is_string($line = fgets($peer))) {
        fwrite($peer, str_starts_with($line, 'RCPT')
            ? "550-5.1.1 <{$argv[1]}>: Recipient address rejected\r\n550 5.1.1 User unknown\r\n"
            : "250 OK\r\n");
    }
    PHP, $recipient], [1 => ['pipe', 'w']], $pipes);
if (!is_resource($provider)) {
    fwrite(STDERR, "FAIL: the fake SMTP server could not be started\n");
    exit(1);
}
[$host, $port] = explode(':', trim((string) fgets($pipes[1])));
putenv('OPNG_MAIL_SMTP_USER');
putenv('OPNG_MAIL_SMTP_PASS');
putenv('OPNG_MAIL_SMTP_ENCRYPTION=none');
putenv('OPNG_MAIL_SMTP_HOST=' . $host);
putenv('OPNG_MAIL_SMTP_PORT=' . $port);
putenv('OPNG_HASH_KEY=' . str_repeat('k', 32));
$log = (string) tempnam(sys_get_temp_dir(), 'opng_mailer_');
ini_set('error_log', $log);
$sent = opng_mail_send($recipient, 'Subject', 'Body');
$lines = (string) file_get_contents($log);
unlink($log);
proc_terminate($provider);

mailer_assert(!$sent, 'a rejected recipient is reported as a failed delivery');
mailer_assert(
    str_contains($lines, '"stage":"rcpt_to","code":550,"status":"5.1.1"'),
    'the log keeps the stage and the codes of the rejection'
);
mailer_assert(
    stripos($lines, $recipient) === false
        && !str_contains($lines, hash('sha256', strtolower($recipient)))
        && str_contains($lines, opng_hash_identifier(strtolower($recipient))),
    'the log identifies the recipient only with the keyed hash'
);

echo "Mail transport passed: encrypted credentials and private logs.\n";
