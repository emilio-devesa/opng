<?php

// SPDX-License-Identifier: GPL-2.0-or-later

$root = dirname(__DIR__);
$failures = [];

function expect_enumeration(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
        return;
    }

    echo "PASS: {$message}\n";
}

$login = file_get_contents($root . '/src/auth/login.php');
expect_enumeration(
    is_string($login)
        && preg_match(
            '/if \(\$user === null\) \{\s+\$discarded_hash = password_hash\(\$password, PASSWORD_DEFAULT\);\s+'
                . '\} elseif \(password_verify\(\$password, \$user\[\'password_hash\'\]\)\) \{/',
            $login
        ) === 1
        && substr_count($login, 'password_verify(') === 1,
    'login does one password hash for unknown accounts and one check for known ones',
    $failures
);

$register = file_get_contents($root . '/src/auth/register.php');
$duplicate_status = is_string($register) ? strpos($register, "if (\$stmt->num_rows > 0)") : false;
$dummy_hash = is_string($register) ? strpos($register, 'password_hash($password, PASSWORD_DEFAULT);', (int) $duplicate_status) : false;
$registered_error = is_string($register) ? strpos($register, "\$form_error_key = 'error_email_registered';", (int) $duplicate_status) : false;
expect_enumeration(
    $duplicate_status !== false
        && $dummy_hash !== false
        && $registered_error !== false
        && $dummy_hash < $registered_error,
    'registration hashes the password before reporting a duplicate email',
    $failures
);

$request_reset = file_get_contents($root . '/src/auth/request_reset.php');
$english = json_decode((string) file_get_contents($root . '/src/assets/lang/en.json'), true);
expect_enumeration(
    is_string($request_reset)
        && substr_count($request_reset, "'reset_requested_sent'") === 3
        && str_starts_with($english['reset_requested_sent'] ?? '', 'If an account exists for this address')
        && str_contains($request_reset, 'UPDATE users SET reset_token = reset_token WHERE id = 0'),
    'reset requests use a generic message and run the same update shape for unknown accounts',
    $failures
);

$reset_password = file_get_contents($root . '/src/auth/reset_password.php');
expect_enumeration(
    is_string($reset_password)
        && substr_count($reset_password, "'invalid_reset_link'") === 5
        && !str_contains($reset_password, 'No account'),
    'reset confirmation never states whether the account exists',
    $failures
);

$catalogs = ['en', 'es', 'de', 'fr', 'pt', 'zh'];
foreach ($catalogs as $language) {
    $catalog = json_decode((string) file_get_contents($root . "/src/assets/lang/{$language}.json"), true);
    $message = is_array($catalog) ? ($catalog['error_email_registered'] ?? null) : null;
    expect_enumeration(
        is_string($message)
            && $message !== ''
            && !preg_match('/already registered|ya está registrado|bereits registriert|déjà inscrite|já está registado|已注册/i', $message),
        "{$language}.json keeps the duplicate-email message generic",
        $failures
    );
}

$mail = is_string($request_reset) ? strpos($request_reset, 'opng_mail_send(') : false;
expect_enumeration(
    $mail !== false && strrpos(substr($request_reset, 0, $mail), 'opng_finish_response();') !== false,
    'the reset message is sent after the response, so waiting for the mail server reveals nothing',
    $failures
);

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: {$failure}\n");
}
if ($failures !== []) {
    exit(1);
}

echo "Account enumeration contracts passed: generic messages, duplicate-path hashing, and timing equalizers.\n";
