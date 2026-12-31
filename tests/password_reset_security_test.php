<?php

// SPDX-License-Identifier: GPL-2.0-or-later
require __DIR__ . '/../src/includes/password_reset.php';

if (in_array($argv[1] ?? '', ['--route=request', '--route=reset'], true)) {
    putenv('OPNG_DEV_RESET');
    $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
    $_SERVER['HTTP_HOST'] = 'public.example.test';
    $_SERVER['REQUEST_METHOD'] = 'GET';

    if ($argv[1] === '--route=request') {
        require __DIR__ . '/../src/auth/request_reset.php';
        exit(0);
    }

    $_GET['token'] = str_repeat('b', 64);
    require __DIR__ . '/../src/auth/reset_password.php';
    exit(0);
}

function assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }

    echo "PASS: $message\n";
}

function assert_public_route_disabled(string $route, string $forbidden_content, string $message): void
{
    $command = [PHP_BINARY, __FILE__, '--route=' . $route];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, __DIR__ . '/../src/auth');
    if (!is_resource($process)) {
        fwrite(STDERR, "FAIL: could not start route security probe\n");
        exit(1);
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error_output = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit_code = proc_close($process);

    if ($exit_code !== 0 || !str_contains($output, 'Password resets are unavailable') ||
        str_contains($output, '<form') || str_contains($output, $forbidden_content)) {
        fwrite(STDERR, "FAIL: $message (exit $exit_code)\n$output\n$error_output\n");
        exit(1);
    }

    echo "PASS: $message\n";
}

putenv('OPNG_DEV_RESET');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost:8888';
assert_same(false, password_reset_simulation_enabled(), 'simulation is disabled by default');

putenv('OPNG_DEV_RESET=1');
assert_same(true, password_reset_simulation_enabled(), 'explicit local IPv4 simulation is allowed');

$_SERVER['REMOTE_ADDR'] = '::1';
$_SERVER['HTTP_HOST'] = '[::1]:8888';
assert_same(true, password_reset_simulation_enabled(), 'explicit local IPv6 simulation is allowed');

$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
assert_same(false, password_reset_simulation_enabled(), 'remote clients cannot access the simulation');

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost.attacker.example';
assert_same(false, password_reset_simulation_enabled(), 'lookalike hostnames cannot access the simulation');

$_SERVER['HTTP_HOST'] = 'localhost';
putenv('OPNG_DEV_RESET=0');
assert_same(false, password_reset_simulation_enabled(), 'any flag other than 1 disables the simulation');

putenv('OPNG_DEV_RESET=1');
$_SERVER['REMOTE_ADDR'] = ['127.0.0.1'];
assert_same(false, password_reset_simulation_enabled(), 'malformed server address data disables the simulation');

$token = str_repeat('a', 64);
$token_hash = password_reset_token_hash($token);
assert_same(hash('sha256', $token), $token_hash, 'valid reset tokens are stored as SHA-256 hashes');
assert_same(null, password_reset_token_hash('not-a-token'), 'malformed reset tokens are rejected');

// SEC-27: reset links never use the request Host, and requests from an
// unexpected Host are rejected even with a valid public URL.
putenv('OPNG_DEV_RESET');
putenv('OPNG_PUBLIC_URL');
$_SERVER['HTTP_HOST'] = 'evil.example';
assert_same(
    null,
    password_reset_public_base_url(),
    'without OPNG_PUBLIC_URL the reset base URL is not derived from Host'
);
assert_same(null, password_reset_link($token), 'without OPNG_PUBLIC_URL no reset link is generated');

putenv('OPNG_PUBLIC_URL=https://paste.example.test');
assert_same(
    'https://paste.example.test',
    password_reset_public_base_url(),
    'a valid OPNG_PUBLIC_URL is authoritative'
);
assert_same(
    'https://paste.example.test/auth/reset_password.php?token=' . $token,
    password_reset_link($token),
    'reset links use the configured public URL'
);
assert_same(false, opng_request_host_allowed(), 'a forged Host is rejected even with a valid public URL');
assert_same(false, password_reset_available(), 'reset stays unavailable when the Host does not match');

$_SERVER['HTTP_HOST'] = 'paste.example.test';
assert_same(true, opng_request_host_allowed(), 'the canonical host is accepted');
assert_same(
    'https://paste.example.test/auth/reset_password.php?token=' . $token,
    password_reset_link($token),
    'the request Host never changes the generated link'
);

putenv('OPNG_MAIL_TRANSPORT=smtp');
putenv('OPNG_MAIL_SMTP_HOST=smtp.example.test');
putenv('OPNG_MAIL_FROM=no-reply@example.test');
assert_same(true, password_reset_available(), 'reset is available with mail configured and a matching Host');

$_SERVER['HTTP_HOST'] = 'evil.example';
assert_same(false, password_reset_available(), 'reset is unavailable when the Host does not match');

$_SERVER['HTTP_HOST'] = 'internal.example:8443';
putenv('OPNG_TRUSTED_HOSTS=internal.example:8443,[::1]:8080');
assert_same(true, opng_request_host_allowed(), 'OPNG_TRUSTED_HOSTS extends the allowed hosts');

$_SERVER['HTTP_HOST'] = "paste.example.test\r\nX-Injected: 1";
assert_same(false, opng_request_host_allowed(), 'CR/LF in the Host header is rejected');

putenv('OPNG_PUBLIC_URL=ftp://paste.example.test');
assert_same(null, password_reset_public_base_url(), 'non-http(s) public URLs are rejected');

putenv('OPNG_PUBLIC_URL');
putenv('OPNG_TRUSTED_HOSTS=evil.example');
$_SERVER['HTTP_HOST'] = 'evil.example';
assert_same(
    false,
    password_reset_available(),
    'trusted hosts alone do not enable reset without a public URL'
);

putenv('OPNG_TRUSTED_HOSTS');
putenv('OPNG_MAIL_TRANSPORT');
putenv('OPNG_MAIL_SMTP_HOST');
putenv('OPNG_MAIL_FROM');
$_SERVER['HTTP_HOST'] = 'localhost';

putenv('OPNG_DEV_RESET');
assert_public_route_disabled(
    'request',
    'reset_password.php?token=',
    'public reset requests show neither a form nor a simulated email link'
);
assert_public_route_disabled(
    'reset',
    str_repeat('b', 64),
    'public reset links cannot reveal a password form or reflect the supplied token'
);

// SEC-01: an anonymous request with a forged token must not reach bcrypt.
$reset_source = file_get_contents(__DIR__ . '/../src/auth/reset_password.php');
assert_same(true, is_string($reset_source), 'reset route source is readable');
$token_lookup = strpos((string) $reset_source, 'reset_token = ?');
$password_hash = strpos((string) $reset_source, 'password_hash($password');
assert_same(
    true,
    $token_lookup !== false && $password_hash !== false && $token_lookup < $password_hash,
    'the reset token is validated before password_hash()'
);
assert_same(
    true,
    str_contains((string) $reset_source, "rate_limit_hit(\$db, 'reset_password'"),
    'the reset endpoint is rate limited before the token lookup'
);

// SEC-08: the token is exchanged for a short-lived session and never leaked by
// the Referer header or kept in the form markup.
assert_same(
    true,
    str_contains((string) $reset_source, "header('Referrer-Policy: no-referrer')")
        && str_contains((string) $reset_source, "header('Cache-Control: no-store"),
    'the reset page sets no-referrer and no-store response headers'
);
assert_same(
    true,
    str_contains((string) $reset_source, 'password_reset_session_store($token_hash)')
        && str_contains((string) $reset_source, 'header("Location: reset_password.php", true, 303)'),
    'a valid reset token is exchanged for a session and removed from the URL'
);
assert_same(
    true,
    !str_contains((string) $reset_source, "\$_POST, 'token'")
        && substr_count((string) $reset_source, 'password_reset_session_store($token_hash)') === 1,
    'posted reset tokens are rejected instead of being stored before validation (ROB-17)'
);
assert_same(
    false,
    str_contains((string) $reset_source, 'name="token"'),
    'the reset form no longer embeds the token in the page'
);
assert_same(
    true,
    function_exists('password_reset_session_store')
        && function_exists('password_reset_session_get')
        && function_exists('password_reset_session_clear'),
    'the reset session helpers are available'
);

// SEC-18: the login page must not advertise a reset flow that is unavailable.
$login_source = (string) file_get_contents(__DIR__ . '/../src/auth/login.php');
assert_same(
    true,
    str_contains($login_source, 'require_once("../includes/password_reset.php")')
        && str_contains($login_source, 'password_reset_available()'),
    'the login page checks whether password resets are available'
);
$reset_guard_position = strpos($login_source, 'if ($reset_available)');
$forgot_link_position = strpos($login_source, 'href="request_reset.php"');
assert_same(
    true,
    $reset_guard_position !== false
        && $forgot_link_position !== false
        && $reset_guard_position < $forgot_link_position,
    'the forgot-password link is only rendered when resets are available'
);
