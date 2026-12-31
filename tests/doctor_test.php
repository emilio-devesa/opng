<?php

// SPDX-License-Identifier: GPL-2.0-or-later

require __DIR__ . '/../src/includes/doctor.php';

$root = dirname(__DIR__);
$failures = [];

function expect_doctor(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
        return;
    }

    echo "PASS: {$message}\n";
}

$temp = sys_get_temp_dir() . '/opng-doctor-' . bin2hex(random_bytes(6));
mkdir($temp, 0700, true);
$migrations = $temp . '/migrations';
mkdir($migrations, 0700, true);
file_put_contents($migrations . '/0001_baseline.sql', "-- baseline\n");
file_put_contents($migrations . '/0002_foreign_keys.sql', "-- foreign keys\n");

$config = $temp . '/config.php';
file_put_contents($config, "<?php\n");
chmod($config, 0600);

$base = [
    'php_version' => '8.3.36',
    'extensions' => ['Core', 'ctype', 'dom', 'gd', 'mbstring', 'mysqli', 'openssl'],
    'config_path' => $config,
    'config_password' => 'not-the-example-password',
    'database' => [
        'connected' => true,
        'server_info' => '8.4.13',
        'current_schema' => '0002_foreign_keys',
        'applied' => ['0001_baseline', '0002_foreign_keys'],
        'grants' => [
            'GRANT USAGE ON *.* TO `opng`@`%` IDENTIFIED BY PASSWORD \'*fixture\'',
            'GRANT SELECT, INSERT, UPDATE, DELETE ON `opng`.* TO `opng`@`%`',
        ],
    ],
    'migrations_dir' => $migrations,
    'display_errors' => '0',
    'sapi' => 'fpm-fcgi',
    'dev_reset' => null,
    'install_creds' => false,
    'https' => true,
    'hash_key' => base64_encode(str_repeat('h', 32)),
    'public_url' => 'https://paste.example.com',
    'reset_available' => false,
    'mfa_key' => base64_encode(str_repeat('m', 32)),
    'admins' => 2,
    'mfa_active_admins' => 1,
    'trash_overdue' => 0,
    'expired_retention' => '30',
    'text_bytes' => 100 * 1024 * 1024,
    'strict' => false,
];

$results = opng_doctor_checks($base);
$summary = opng_doctor_summary($results);
expect_doctor(
    $summary[OPNG_DOCTOR_FAIL] === 0
        && $summary[OPNG_DOCTOR_WARN] === 0
        && $summary[OPNG_DOCTOR_SKIP] === 0
        && count($results) === 20,
    'a healthy production context passes every check',
    $failures
);

$by_id = [];
foreach ($results as $result) {
    $by_id[$result['id']] = $result['status'];
}
expect_doctor(
    ($by_id['php_version'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['php_extensions'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['database_account'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['storage_quota'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['config_file'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['database_password'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['database_connection'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['schema_version'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['display_errors'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['dev_reset'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['install_credentials'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['https'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['public_url'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['mail_transport'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['mfa_key'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['hash_key'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['external_backup'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['trash_purge'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['expired_pastes'] ?? null) === OPNG_DOCTOR_OK
        && ($by_id['backup_limit'] ?? null) === OPNG_DOCTOR_OK,
    'the checklist reports every required deployment control',
    $failures
);

$cases = [
    'an unsupported PHP patch level fails' => [
        array_replace($base, ['php_version' => '8.4.26']),
        'php_version',
        OPNG_DOCTOR_FAIL,
    ],
    'a PHP branch without security support fails' => [
        array_replace($base, ['php_version' => '8.2.40']),
        'php_version',
        OPNG_DOCTOR_FAIL,
    ],
    'the first supported patch of a later branch passes' => [
        array_replace($base, ['php_version' => '8.5.12']),
        'php_version',
        OPNG_DOCTOR_OK,
    ],
    'a missing PHP extension fails' => [
        array_replace($base, ['extensions' => ['ctype', 'dom', 'gd', 'mysqli', 'openssl']]),
        'php_extensions',
        OPNG_DOCTOR_FAIL,
    ],
    'MySQL 8.0 fails' => [
        array_replace_recursive($base, ['database' => ['server_info' => '8.0.44-0ubuntu0.24.04.1']]),
        'database_connection',
        OPNG_DOCTOR_FAIL,
    ],
    'MariaDB 10 fails' => [
        array_replace_recursive($base, ['database' => ['server_info' => '10.11.14-MariaDB-ubu2404']]),
        'database_connection',
        OPNG_DOCTOR_FAIL,
    ],
    'MariaDB 11 is supported' => [
        array_replace_recursive($base, ['database' => ['server_info' => '11.8.10-MariaDB-ubu2404']]),
        'database_connection',
        OPNG_DOCTOR_OK,
    ],
    'an account that can change the schema is a warning' => [
        array_replace_recursive($base, ['database' => ['grants' => [1 => 'GRANT ALL PRIVILEGES ON `opng`.* TO `opng`@`%`']]]),
        'database_account',
        OPNG_DOCTOR_WARN,
    ],
    'an account that can read other databases is a warning' => [
        array_replace_recursive($base, ['database' => ['grants' => [1 => 'GRANT SELECT, INSERT, UPDATE, DELETE ON *.* TO `opng`@`%`']]]),
        'database_account',
        OPNG_DOCTOR_WARN,
    ],
    'an account that can grant its privileges is a warning' => [
        array_replace_recursive($base, ['database' => ['grants' => [2 => 'GRANT SELECT ON `opng`.* TO `opng`@`%` WITH GRANT OPTION']]]),
        'database_account',
        OPNG_DOCTOR_WARN,
    ],
    'a quota that stops guests is a warning' => [
        array_replace($base, ['text_bytes' => 9 * 1024 ** 3 + 1024 ** 2 * 300]),
        'storage_quota',
        OPNG_DOCTOR_WARN,
    ],
    'an empty database password fails' => [
        array_replace($base, ['config_password' => '']),
        'database_password',
        OPNG_DOCTOR_FAIL,
    ],
    'display_errors in the web SAPI fails' => [
        array_replace($base, ['display_errors' => '1']),
        'display_errors',
        OPNG_DOCTOR_FAIL,
    ],
    'the password-reset simulation fails when enabled' => [
        array_replace($base, ['dev_reset' => '1']),
        'dev_reset',
        OPNG_DOCTOR_FAIL,
    ],
    'plain HTTP fails' => [
        array_replace($base, ['https' => false]),
        'https',
        OPNG_DOCTOR_FAIL,
    ],
    'a missing hashing key is a warning' => [
        array_replace($base, ['hash_key' => null]),
        'hash_key',
        OPNG_DOCTOR_WARN,
    ],
    'invalid hashing key material fails' => [
        array_replace($base, ['hash_key' => 'too-short']),
        'hash_key',
        OPNG_DOCTOR_FAIL,
    ],
    'a missing hashing key fails in strict mode' => [
        array_replace($base, ['hash_key' => null, 'strict' => true]),
        'hash_key',
        OPNG_DOCTOR_FAIL,
    ],
    'recovery mail without a public URL fails' => [
        array_replace($base, ['public_url' => null, 'reset_available' => true]),
        'public_url',
        OPNG_DOCTOR_FAIL,
    ],
    'an invalid public URL with recovery mail fails' => [
        array_replace($base, ['public_url' => 'ftp://paste.example.com', 'reset_available' => true]),
        'public_url',
        OPNG_DOCTOR_FAIL,
    ],
    'a missing public URL without recovery mail is skipped' => [
        array_replace($base, ['public_url' => null, 'reset_available' => false]),
        'public_url',
        OPNG_DOCTOR_SKIP,
    ],
    'a missing MFA key fails when administrators need it' => [
        array_replace($base, ['mfa_key' => null, 'mfa_active_admins' => 0]),
        'mfa_key',
        OPNG_DOCTOR_FAIL,
    ],
    'a missing MFA key is a warning before there are administrators' => [
        array_replace($base, ['mfa_key' => '', 'admins' => 0, 'mfa_active_admins' => 0]),
        'mfa_key',
        OPNG_DOCTOR_WARN,
    ],
    'an invalid MFA key fails' => [
        array_replace($base, ['mfa_key' => 'too-short']),
        'mfa_key',
        OPNG_DOCTOR_FAIL,
    ],
    'keeping expired pastes is a valid choice' => [
        array_replace($base, ['expired_retention' => null]),
        'expired_pastes',
        OPNG_DOCTOR_OK,
    ],
    'a retention for expired pastes that cannot be read fails' => [
        array_replace($base, ['expired_retention' => '30 days']),
        'expired_pastes',
        OPNG_DOCTOR_FAIL,
    ],
    'a database whose backup comes close to its limit is a warning' => [
        array_replace($base, ['text_bytes' => 180 * 1024 * 1024]),
        'backup_limit',
        OPNG_DOCTOR_WARN,
    ],
    'a database that no longer fits in a backup fails' => [
        array_replace($base, ['text_bytes' => 256 * 1024 * 1024]),
        'backup_limit',
        OPNG_DOCTOR_FAIL,
    ],
    'trashed threads past their retention are a warning' => [
        array_replace($base, ['trash_overdue' => 3]),
        'trash_purge',
        OPNG_DOCTOR_WARN,
    ],
    'a pending migration fails' => [
        array_replace($base, [
            'database' => [
                'connected' => true,
                'server_info' => '8.4.13',
                'current_schema' => '0001_baseline',
                'applied' => ['0001_baseline'],
            ],
        ]),
        'schema_version',
        OPNG_DOCTOR_FAIL,
    ],
    'a missing migration record fails' => [
        array_replace($base, [
            'database' => [
                'connected' => true,
                'server_info' => '8.4.13',
                'current_schema' => '0002_foreign_keys',
                'applied' => ['0001_baseline'],
            ],
        ]),
        'schema_version',
        OPNG_DOCTOR_FAIL,
    ],
    'a failed database connection fails and skips schema inspection' => [
        array_replace($base, [
            'database' => [
                'connected' => false,
                'server_info' => '',
                'current_schema' => null,
                'applied' => [],
            ],
        ]),
        'database_connection',
        OPNG_DOCTOR_FAIL,
    ],
];

foreach ($cases as $message => [$context, $id, $expected]) {
    $statuses = [];
    foreach (opng_doctor_checks($context) as $result) {
        $statuses[$result['id']] = $result['status'];
    }
    expect_doctor(($statuses[$id] ?? null) === $expected, $message, $failures);
}

$failed_connection = array_replace($base, [
    'database' => [
        'connected' => false,
        'server_info' => '',
        'current_schema' => null,
        'applied' => [],
    ],
]);
$skip_statuses = [];
foreach (opng_doctor_checks($failed_connection) as $result) {
    $skip_statuses[$result['id']] = $result['status'];
}
expect_doctor(
    ($skip_statuses['schema_version'] ?? null) === OPNG_DOCTOR_SKIP,
    'schema inspection is skipped when the database is unreachable',
    $failures
);

putenv('OPNG_BACKUP_TARGET=s3');
putenv('OPNG_BACKUP_S3_ENDPOINT=https://s3.example.com');
foreach (['BUCKET', 'ACCESS_KEY', 'SECRET_KEY'] as $setting) {
    putenv("OPNG_BACKUP_S3_{$setting}=fixture");
}
foreach (['' => OPNG_DOCTOR_WARN, base64_encode(str_repeat('b', 32)) => OPNG_DOCTOR_OK] as $backup_key => $expected) {
    putenv('OPNG_BACKUP_KEY=' . $backup_key);
    expect_doctor(
        array_column(opng_doctor_checks($base), 'status', 'id')['external_backup'] === $expected,
        'S3 backups that the provider can read are a warning',
        $failures
    );
}
putenv('OPNG_BACKUP_TARGET');
putenv('OPNG_BACKUP_KEY');

chmod($config, 0666);
clearstatcache(true, $config);
$writable_statuses = [];
foreach (opng_doctor_checks($base) as $result) {
    $writable_statuses[$result['id']] = $result['status'];
}
expect_doctor(
    ($writable_statuses['config_file'] ?? null) === OPNG_DOCTOR_FAIL,
    'a group/world-writable config.php fails the permission check',
    $failures
);
foreach ([0644 => 'every account', 0640 => 'its group'] as $mode => $readers) {
    chmod($config, $mode);
    clearstatcache(true, $config);
    $detail = '';
    foreach (opng_doctor_checks($base) as $result) {
        if ($result['id'] === 'config_file' && $result['status'] === OPNG_DOCTOR_WARN) {
            $detail = $result['detail'];
        }
    }
    expect_doctor(
        str_contains($detail, "readable by {$readers}"),
        "a config.php readable by {$readers} is reported as a warning",
        $failures
    );
}

$missing_config = array_replace($base, ['config_path' => $temp . '/missing.php']);
$missing_statuses = [];
foreach (opng_doctor_checks($missing_config) as $result) {
    $missing_statuses[$result['id']] = $result['status'];
}
expect_doctor(
    ($missing_statuses['config_file'] ?? null) === OPNG_DOCTOR_FAIL,
    'a missing config.php fails',
    $failures
);

$cli_display = array_replace($base, ['sapi' => 'cli', 'display_errors' => '1']);
$cli_statuses = [];
foreach (opng_doctor_checks($cli_display) as $result) {
    $cli_statuses[$result['id']] = $result['status'];
}
expect_doctor(
    ($cli_statuses['display_errors'] ?? null) === OPNG_DOCTOR_WARN,
    'an enabled CLI display_errors is a warning, not a web failure',
    $failures
);

$unknown_tls = array_replace($base, ['https' => null]);
$tls_statuses = [];
foreach (opng_doctor_checks($unknown_tls) as $result) {
    $tls_statuses[$result['id']] = $result['status'];
}
expect_doctor(
    ($tls_statuses['https'] ?? null) === OPNG_DOCTOR_WARN,
    'unknown TLS state is a warning with an actionable hint',
    $failures
);

$installer = array_replace($base, ['install_creds' => true]);
$installer_statuses = [];
foreach (opng_doctor_checks($installer) as $result) {
    $installer_statuses[$result['id']] = $result['status'];
}
expect_doctor(
    ($installer_statuses['install_credentials'] ?? null) === OPNG_DOCTOR_WARN,
    'leftover installer credentials are reported',
    $failures
);

// OPS-02: without src/config.php the tool stopped with a fatal error.
$copy = $temp . '/copy';
mkdir($copy);
foreach (['src', 'tools', 'database'] as $directory) {
    exec('cp -R ' . escapeshellarg("{$root}/{$directory}") . ' ' . escapeshellarg($copy));
}
if (is_file($copy . '/src/config.php')) {
    unlink($copy . '/src/config.php');
}
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($copy . '/tools/doctor.php') . ' --json', $output, $exit_code);
$report = json_decode(implode("\n", $output), true);
$statuses = array_column(is_array($report) ? $report['checks'] : [], 'status', 'id');
expect_doctor(
    $exit_code === 1
        && ($statuses['config_file'] ?? null) === OPNG_DOCTOR_FAIL
        && ($statuses['database_password'] ?? null) === OPNG_DOCTOR_SKIP
        && ($statuses['database_connection'] ?? null) === OPNG_DOCTOR_SKIP
        && ($statuses['schema_version'] ?? null) === OPNG_DOCTOR_SKIP,
    'the tool explains that src/config.php is missing',
    $failures
);
exec('rm -rf ' . escapeshellarg($copy));

$summary = opng_doctor_summary([
    ['status' => OPNG_DOCTOR_OK],
    ['status' => OPNG_DOCTOR_WARN],
    ['status' => OPNG_DOCTOR_FAIL],
    ['status' => OPNG_DOCTOR_SKIP],
]);
expect_doctor(
    $summary === [
        OPNG_DOCTOR_OK => 1,
        OPNG_DOCTOR_WARN => 1,
        OPNG_DOCTOR_FAIL => 1,
        OPNG_DOCTOR_SKIP => 1,
    ],
    'the summary counts every status',
    $failures
);

$tool = file_get_contents($root . '/tools/doctor.php');
expect_doctor(
    is_string($tool)
        && str_contains($tool, "PHP_SAPI !== 'cli'")
        && str_contains($tool, 'opng_doctor_checks(')
        && str_contains($tool, '--strict')
        && str_contains($tool, "\$options['json'] = true")
        && str_contains($tool, "'strict' => \$options['strict']")
        && str_contains($tool, 'OPNG_PUBLIC_URL'),
    'tools/doctor.php is CLI-only and supports text, JSON and strict modes',
    $failures
);

$install = file_get_contents($root . '/src/install.php');
expect_doctor(
    is_string($install) && str_contains($install, 'tools/doctor.php'),
    'the installer points operators to the startup doctor',
    $failures
);

$readme = file_get_contents($root . '/README.md');
expect_doctor(
    is_string($readme)
        && str_contains($readme, 'php tools/doctor.php')
        && str_contains($readme, 'OPNG_PUBLIC_URL'),
    'README.md documents the doctor and OPNG_PUBLIC_URL',
    $failures
);

$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
expect_doctor(
    is_array($composer)
        && ($composer['require']['php'] ?? null) === OPNG_PHP_REQUIREMENT,
    'the doctor PHP range matches the Composer constraint',
    $failures
);

foreach (glob($migrations . '/*.sql') ?: [] as $file) {
    unlink($file);
}
rmdir($migrations);
@unlink($config);
rmdir($temp);

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: {$failure}\n");
}
if ($failures !== []) {
    exit(1);
}

echo "Doctor contracts passed: configuration, schema, security flags, TLS and CLI output.\n";
