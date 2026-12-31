<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/doctor.php
// Startup configuration checklist (SEC-17).
//
// The doctor inspects the deployment without touching application data. The
// CLI wrapper is tools/doctor.php; container entrypoints and classic installs
// can run it before handing traffic to the web server.
//
// Checks are intentionally report-only: a failed check prints a clear action
// and makes the command exit non-zero, but the doctor never rewrites config.

require_once __DIR__ . '/requirements.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/mfa.php';
require_once __DIR__ . '/external_backup.php';
require_once __DIR__ . '/hashing.php';
require_once __DIR__ . '/public_url.php';
require_once __DIR__ . '/user_quota.php';

const OPNG_DOCTOR_OK = 'ok';
const OPNG_DOCTOR_WARN = 'warn';
const OPNG_DOCTOR_FAIL = 'fail';
const OPNG_DOCTOR_SKIP = 'skip';

/**
 * Build one checklist entry.
 *
 * @return array{id: string, label: string, status: string, detail: string}
 */
function opng_doctor_result(string $id, string $label, string $status, string $detail): array
{
    return [
        'id' => $id,
        'label' => $label,
        'status' => $status,
        'detail' => $detail,
    ];
}

/**
 * Latest migration version present on disk.
 */
function opng_doctor_latest_migration(string $directory): ?string
{
    $files = glob(rtrim($directory, '/\\') . '/*.sql');
    if ($files === false || $files === []) {
        return null;
    }

    $latest = null;
    foreach ($files as $file) {
        $version = basename($file, '.sql');
        if (preg_match('/\A\d{4}_[a-z0-9_]+\z/', $version) !== 1) {
            continue;
        }
        if ($latest === null || strcmp($version, $latest) > 0) {
            $latest = $version;
        }
    }

    return $latest;
}

/**
 * Whether the request/public URL uses TLS.
 *
 * Returns null when TLS cannot be inferred (for example, a CLI run without
 * OPNG_PUBLIC_URL or OPNG_FORCE_HTTPS).
 */
function opng_doctor_https_state(?string $public_url): ?bool
{
    if (is_string($public_url) && $public_url !== '') {
        $scheme = parse_url($public_url, PHP_URL_SCHEME);

        return is_string($scheme) && strtolower($scheme) === 'https';
    }

    if (PHP_SAPI === 'cli') {
        return getenv('OPNG_FORCE_HTTPS') === '1' ? true : null;
    }

    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/**
 * Privileges that the web account does not need, from its SHOW GRANTS rows.
 * Never print a row: MariaDB includes authentication data in it.
 *
 * @param list<string> $grants
 * @return list<string>
 */
function opng_doctor_extra_privileges(array $grants): array
{
    $extra = [];
    foreach ($grants as $grant) {
        if (preg_match('/\AGRANT ([A-Z ,]+) ON (\S+) TO /', $grant, $match) !== 1) {
            $extra[] = 'roles or privileges on single columns';
            continue;
        }
        $privileges = array_diff(explode(', ', $match[1]), ['USAGE']);
        if ($privileges !== [] && $match[2] === '*.*') {
            $extra[] = 'access to every database';
        }
        array_push($extra, ...array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']));
        if (str_contains($grant, ' WITH GRANT OPTION')) {
            $extra[] = 'GRANT OPTION';
        }
    }

    return array_values(array_unique($extra));
}

/**
 * Run every deployment check.
 *
 * Context keys:
 *   php_version       string   runtime PHP version (defaults to PHP_VERSION)
 *   extensions        list     loaded PHP extensions (defaults to the real ones)
 *   config_path       ?string  absolute path to config.php
 *   config_password   ?string  runtime database password (never printed), or null without config.php
 *   database          array    connected (null when it was not tried), server_info, current_schema, applied, grants
 *   migrations_dir    string   absolute path to database/migrations
 *   display_errors    string   effective display_errors value
 *   sapi              string   SAPI name (defaults to PHP_SAPI)
 *   dev_reset         ?string  effective OPNG_DEV_RESET value
 *   install_creds     bool     whether OPNG_INSTALL_DB_* is still populated
 *   https             ?bool    TLS state, or null when unknown
 *   public_url        ?string  canonical public URL (defaults to OPNG_PUBLIC_URL)
 *   reset_available   bool     whether recovery mail can be delivered
 *   mfa_key           ?string  raw OPNG_MFA_KEY value (never printed)
 *   admins            int      administrator accounts
 *   mfa_active_admins int      administrators with MFA enabled
 *   trash_overdue     ?int     trashed or expired threads well past their retention
 *   expired_retention ?string  raw OPNG_EXPIRED_RETENTION_DAYS value
 *   text_bytes        ?int     stored paste text, to estimate the SQL dump
 *   strict            bool     whether warnings should be treated as failures
 *
 * @param array<string, mixed> $context
 * @return list<array{id: string, label: string, status: string, detail: string}>
 */
function opng_doctor_checks(array $context): array
{
    $results = [];
    $sapi = is_string($context['sapi'] ?? null) ? $context['sapi'] : PHP_SAPI;
    $strict = ($context['strict'] ?? false) === true;

    // The runtime must be inside the supported patch range (HYG-12).
    $php_version = is_string($context['php_version'] ?? null)
        ? $context['php_version']
        : PHP_VERSION;
    $php_supported = opng_php_version_supported($php_version);
    $results[] = opng_doctor_result(
        'php_version',
        'PHP version',
        $php_supported ? OPNG_DOCTOR_OK : OPNG_DOCTOR_FAIL,
        $php_supported
            ? "PHP {$php_version} is supported."
            : "PHP {$php_version} is outside the supported range " . OPNG_PHP_REQUIREMENT . '.'
    );

    $extensions = is_array($context['extensions'] ?? null) ? $context['extensions'] : get_loaded_extensions();
    $missing = array_diff(OPNG_PHP_EXTENSIONS, array_map('strtolower', $extensions));
    $results[] = opng_doctor_result(
        'php_extensions',
        'PHP extensions',
        $missing === [] ? OPNG_DOCTOR_OK : OPNG_DOCTOR_FAIL,
        $missing === []
            ? 'The required extensions are loaded.'
            : 'Missing: ' . implode(', ', $missing) . '. Check the web SAPI too; it can load other extensions.'
    );

    // Configuration file: present, readable, and not writable by the web user.
    $config_path = $context['config_path'] ?? null;
    $config_status = OPNG_DOCTOR_OK;
    $config_detail = 'src/config.php exists.';
    if (!is_string($config_path) || $config_path === '' || !is_file($config_path)) {
        $config_status = OPNG_DOCTOR_FAIL;
        $config_detail = 'src/config.php is missing; copy config.example.php and set the credentials.';
    } elseif (!is_readable($config_path)) {
        $config_status = OPNG_DOCTOR_FAIL;
        $config_detail = 'src/config.php is not readable by the application account.';
    } else {
        $perms = fileperms($config_path);
        if ($perms !== false) {
            $mode = $perms & 0777;
            if (($mode & 0022) !== 0) {
                $config_status = OPNG_DOCTOR_FAIL;
                $config_detail = sprintf(
                    'src/config.php is writable by group or others (mode %04o); run chmod 600 src/config.php.',
                    $mode
                );
            } elseif (($mode & 0004) !== 0) {
                $config_status = OPNG_DOCTOR_WARN;
                $config_detail = sprintf(
                    'src/config.php is readable by every account of the server (mode %04o); run chmod 600 src/config.php.',
                    $mode
                );
            } elseif (($mode & 0040) !== 0 && is_writable($config_path)) {
                // An account that reads the file through its group cannot write
                // it. That is the right setup when PHP does not run as the owner.
                $config_status = OPNG_DOCTOR_WARN;
                $config_detail = sprintf(
                    'src/config.php is readable by its group (mode %04o). Run chmod 600 src/config.php or, if the web '
                    . 'server reads it through that group, run the doctor with the account of the web server.',
                    $mode
                );
            }
        }
    }
    $results[] = opng_doctor_result('config_file', 'Configuration file', $config_status, $config_detail);

    // Database password: the shipped example is empty on purpose.
    $password = $context['config_password'] ?? null;
    [$password_status, $password_detail] = match ($password) {
        null => [OPNG_DOCTOR_SKIP, 'Skipped because src/config.php is missing.'],
        '' => [OPNG_DOCTOR_FAIL, 'OPNG_DB_PASS (or $mysql_password) is empty; set a unique runtime password.'],
        default => [OPNG_DOCTOR_OK, 'A non-empty runtime database password is configured.'],
    };
    $results[] = opng_doctor_result('database_password', 'Database password', $password_status, $password_detail);

    // Database connectivity, version, account and schema.
    $database = is_array($context['database'] ?? null) ? $context['database'] : [];
    $connected = ($database['connected'] ?? null) === true;
    $server = (string) ($database['server_info'] ?? '');
    [$connection_status, $connection_detail] = match (true) {
        !array_key_exists('connected', $database) || $database['connected'] === null
            => [OPNG_DOCTOR_SKIP, 'Skipped because src/config.php is missing.'],
        !$connected
            => [OPNG_DOCTOR_FAIL, 'The database connection failed; check the host, account and grants.'],
        !opng_database_supported($server)
            => [OPNG_DOCTOR_FAIL, "The database server {$server} is not supported; use " . opng_database_requirement() . '.'],
        default => [OPNG_DOCTOR_OK, "Connected to {$server}."],
    };
    $results[] = opng_doctor_result(
        'database_connection',
        'Database connection',
        $connection_status,
        $connection_detail
    );

    if ($connected && is_array($database['grants'] ?? null)) {
        $extra = opng_doctor_extra_privileges($database['grants']);
        $results[] = opng_doctor_result(
            'database_account',
            'Database account',
            $extra === [] ? OPNG_DOCTOR_OK : OPNG_DOCTOR_WARN,
            $extra === []
                ? 'The web account can only read and write rows.'
                : 'The web account has more privileges than it needs (' . implode(', ', $extra)
                    . '); give it only SELECT, INSERT, UPDATE and DELETE on its database.'
        );
    } else {
        $results[] = opng_doctor_result(
            'database_account',
            'Database account',
            OPNG_DOCTOR_SKIP,
            'Skipped because its privileges could not be read.'
        );
    }

    if (!$connected) {
        $results[] = opng_doctor_result(
            'schema_version',
            'Schema version',
            OPNG_DOCTOR_SKIP,
            'Skipped because there is no database connection.'
        );
    } else {
        $latest = opng_doctor_latest_migration((string) ($context['migrations_dir'] ?? ''));
        $current = $database['current_schema'] ?? null;
        $applied = is_array($database['applied'] ?? null) ? $database['applied'] : [];
        $schema_status = OPNG_DOCTOR_OK;
        $schema_detail = 'Schema version ' . (is_string($current) ? $current : 'none') . '.';

        if (!is_string($current) || $current === '') {
            $schema_status = OPNG_DOCTOR_FAIL;
            $schema_detail = 'No schema version is recorded; run php src/install.php or php tools/migrate.php.';
        } elseif ($latest !== null && strcmp($current, $latest) < 0) {
            $schema_status = OPNG_DOCTOR_FAIL;
            $schema_detail = "Schema is at {$current} but {$latest} is available; run php tools/migrate.php.";
        } elseif ($latest === null) {
            $schema_status = OPNG_DOCTOR_WARN;
            $schema_detail = 'No migration files were found; verify the deployment includes database/migrations.';
        } elseif (!in_array($latest, $applied, true)) {
            $schema_status = OPNG_DOCTOR_FAIL;
            $schema_detail = "Migration {$latest} is not recorded; run php tools/migrate.php.";
        }

        $results[] = opng_doctor_result('schema_version', 'Schema version', $schema_status, $schema_detail);
    }

    // display_errors must be off in the web SAPI. A CLI run cannot inspect the
    // FPM/Apache configuration, so an enabled CLI value is only a warning there.
    $display_errors = (string) ($context['display_errors'] ?? ini_get('display_errors'));
    $display_on = !in_array(strtolower($display_errors), ['', '0', 'off', 'false', 'no'], true);
    if (!$display_on) {
        $display_status = OPNG_DOCTOR_OK;
        $display_detail = 'display_errors is off.';
    } elseif ($sapi === 'cli') {
        $display_status = OPNG_DOCTOR_WARN;
        $display_detail = 'display_errors is on in this CLI; verify the web SAPI loads deploy/php/opng.ini.';
    } else {
        $display_status = OPNG_DOCTOR_FAIL;
        $display_detail = 'display_errors is on; set display_errors=Off for the web SAPI.';
    }
    $results[] = opng_doctor_result('display_errors', 'Error display', $display_status, $display_detail);

    // The reset simulation must never be enabled outside local development.
    $dev_reset = $context['dev_reset'] ?? getenv('OPNG_DEV_RESET');
    $dev_reset_on = is_string($dev_reset) && in_array($dev_reset, ['1', 'true', 'on', 'yes'], true);
    $results[] = opng_doctor_result(
        'dev_reset',
        'Password-reset simulation',
        $dev_reset_on ? OPNG_DOCTOR_FAIL : OPNG_DOCTOR_OK,
        $dev_reset_on
            ? 'OPNG_DEV_RESET is enabled; unset it before exposing the installation.'
            : 'OPNG_DEV_RESET is not enabled.'
    );

    // Installer credentials should be revoked after the schema is in place.
    $install_creds = ($context['install_creds'] ?? false) === true;
    $results[] = opng_doctor_result(
        'install_credentials',
        'Installer credentials',
        $install_creds ? OPNG_DOCTOR_WARN : OPNG_DOCTOR_OK,
        $install_creds
            ? 'OPNG_INSTALL_DB_* is still set; revoke the migration account and unset these variables.'
            : 'No installer credentials are exposed to the runtime.'
    );

    // TLS is required for __Host- cookies and HSTS.
    $https = $context['https'] ?? null;
    if ($https === true) {
        $https_status = OPNG_DOCTOR_OK;
        $https_detail = 'HTTPS is enabled.';
    } elseif ($https === false) {
        $https_status = OPNG_DOCTOR_FAIL;
        $https_detail = 'The public URL is plain HTTP; terminate TLS before production use.';
    } else {
        $https_status = OPNG_DOCTOR_WARN;
        $https_detail = 'TLS could not be inferred; set OPNG_PUBLIC_URL=https://... for a definitive check.';
    }
    $results[] = opng_doctor_result('https', 'HTTPS', $https_status, $https_detail);

    // SEC-27: reset links are only built from OPNG_PUBLIC_URL. When recovery
    // mail is enabled, a missing or invalid public URL is a hard failure.
    $public_url = array_key_exists('public_url', $context)
        ? $context['public_url']
        : (getenv('OPNG_PUBLIC_URL') ?: null);
    $public_url_valid = is_string($public_url) && opng_public_url_valid($public_url);
    $reset_available = array_key_exists('reset_available', $context)
        ? $context['reset_available'] === true
        : (opng_mail_is_deliverable() && opng_mail_validate_config() === []);
    if ($public_url_valid) {
        $results[] = opng_doctor_result(
            'public_url',
            'Public URL',
            OPNG_DOCTOR_OK,
            'OPNG_PUBLIC_URL is set; password-reset links use the canonical public URL.'
        );
    } elseif ($reset_available) {
        $results[] = opng_doctor_result(
            'public_url',
            'Public URL',
            OPNG_DOCTOR_FAIL,
            'Password resets are enabled but OPNG_PUBLIC_URL is missing or invalid; set it to the canonical http(s) URL because reset links are never derived from the request Host.'
        );
    } else {
        $results[] = opng_doctor_result(
            'public_url',
            'Public URL',
            OPNG_DOCTOR_SKIP,
            'OPNG_PUBLIC_URL is not set and recovery mail is disabled; no reset links are generated.'
        );
    }

    // The retention period is only a promise while something runs the purge.
    $trash_overdue = $context['trash_overdue'] ?? null;
    if (!is_int($trash_overdue)) {
        $trash_status = OPNG_DOCTOR_SKIP;
        $trash_detail = 'Skipped because the trash could not be inspected.';
    } elseif ($trash_overdue > 0) {
        $trash_status = OPNG_DOCTOR_WARN;
        $trash_detail = $trash_overdue . ' thread(s) are past their retention period and still use storage;'
            . ' schedule php tools/trash_purge.php daily.';
    } else {
        $trash_status = OPNG_DOCTOR_OK;
        $trash_detail = 'No thread is overdue.';
    }
    $results[] = opng_doctor_result('trash_purge', 'Trash purge', $trash_status, $trash_detail);

    // Expired pastes are hidden at once but stay stored unless the operator
    // chooses a period (SEC-40).
    $expired_retention = $context['expired_retention'] ?? null;
    $expired_days = filter_var($expired_retention, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 3650],
    ]);
    if ($expired_retention === null || $expired_retention === '') {
        $results[] = opng_doctor_result(
            'expired_pastes',
            'Expired pastes',
            OPNG_DOCTOR_OK,
            'Expired pastes are hidden but stay stored. Set OPNG_EXPIRED_RETENTION_DAYS to delete them.'
        );
    } elseif ($expired_days === false) {
        $results[] = opng_doctor_result(
            'expired_pastes',
            'Expired pastes',
            OPNG_DOCTOR_FAIL,
            'OPNG_EXPIRED_RETENTION_DAYS must be a whole number of days from 0 to 3650;'
                . ' until then expired pastes are not deleted.'
        );
    } else {
        $results[] = opng_doctor_result(
            'expired_pastes',
            'Expired pastes',
            OPNG_DOCTOR_OK,
            'tools/trash_purge.php deletes pastes ' . $expired_days . ' day(s) after they expire.'
        );
    }

    // Guests can no longer publish before the quota is full (ROB-30).
    $text_bytes = $context['text_bytes'] ?? null;
    if (is_int($text_bytes)) {
        $quota_usage = (int) ($text_bytes / global_storage_quota_bytes() * 100);
        $results[] = opng_doctor_result(
            'storage_quota',
            'Storage quota',
            $quota_usage < OPNG_GUEST_QUOTA_PERCENT ? OPNG_DOCTOR_OK : OPNG_DOCTOR_WARN,
            "The pastes use {$quota_usage}% of OPNG_STORAGE_QUOTA_BYTES."
                . ($quota_usage < OPNG_GUEST_QUOTA_PERCENT ? '' : ' Guests cannot publish; free space or raise it.')
        );
    } else {
        $results[] = opng_doctor_result(
            'storage_quota',
            'Storage quota',
            OPNG_DOCTOR_SKIP,
            'Skipped because the storage counter could not be read.'
        );
    }

    // A dump over the limit stops, so warn before the backups do (ROB-29).
    if (!is_int($text_bytes)) {
        $results[] = opng_doctor_result(
            'backup_limit',
            'Backup size',
            OPNG_DOCTOR_SKIP,
            'Skipped because the storage counter could not be read.'
        );
    } else {
        $backup_usage = sql_backup_limit_usage($text_bytes);
        $results[] = opng_doctor_result(
            'backup_limit',
            'Backup size',
            match (true) {
                $backup_usage >= 100 => OPNG_DOCTOR_FAIL,
                $backup_usage >= OPNG_BACKUP_WARN_PERCENT => OPNG_DOCTOR_WARN,
                default => OPNG_DOCTOR_OK,
            },
            'A SQL backup needs about ' . $backup_usage . '% of OPNG_BACKUP_MAX_BYTES.'
                . ($backup_usage >= OPNG_BACKUP_WARN_PERCENT
                    ? ' Raise it, and OPNG_BACKUP_MAX_SECONDS, before backups stop working.'
                    : '')
        );
    }

    // Mail transport (10.1): validate the selected transport at startup. The
    // `log` transport is valid for development and never reaches a mailbox.
    $mail_config = opng_mail_config();
    $mail_errors = opng_mail_validate_config($mail_config);
    if ($mail_errors !== []) {
        $results[] = opng_doctor_result(
            'mail_transport',
            'Mail transport',
            OPNG_DOCTOR_FAIL,
            implode(' ', $mail_errors)
        );
    } else {
        $mail_detail = $mail_config['transport'] === 'log'
            ? 'The log transport is active; password reset emails are written to the application log.'
            : 'The ' . $mail_config['transport'] . ' transport is configured.';
        $results[] = opng_doctor_result('mail_transport', 'Mail transport', OPNG_DOCTOR_OK, $mail_detail);
    }

    // MFA (10.2): administrators need the encryption key to sign in. The
    // counts are supplied by the caller because the doctor does not open its
    // own database connection.
    $admins = (int) ($context['admins'] ?? 0);
    $mfa_active = (int) ($context['mfa_active_admins'] ?? 0);
    $mfa_key_raw = array_key_exists('mfa_key', $context) ? $context['mfa_key'] : getenv('OPNG_MFA_KEY');
    $mfa_key = mfa_decode_key($mfa_key_raw);
    $mfa_key_present = is_string($mfa_key_raw) && trim($mfa_key_raw) !== '';
    if ($mfa_key_present && $mfa_key === null) {
        $results[] = opng_doctor_result(
            'mfa_key',
            'MFA encryption key',
            OPNG_DOCTOR_FAIL,
            'OPNG_MFA_KEY is set but is not 32 bytes encoded as base64.'
        );
    } elseif ($mfa_key === null && $mfa_active > 0) {
        $results[] = opng_doctor_result(
            'mfa_key',
            'MFA encryption key',
            OPNG_DOCTOR_FAIL,
            'Administrators have MFA enabled but OPNG_MFA_KEY is missing; their secrets cannot be decrypted.'
        );
    } elseif ($mfa_key === null) {
        $results[] = opng_doctor_result(
            'mfa_key',
            'MFA encryption key',
            $admins > 0 ? OPNG_DOCTOR_FAIL : OPNG_DOCTOR_WARN,
            $admins > 0
                ? 'OPNG_MFA_KEY is missing: the first administrator cannot sign in and any other signs in without a second factor. Set it to 32 random bytes encoded as base64.'
                : 'OPNG_MFA_KEY is not set; set it to 32 random bytes encoded as base64 before the first administrator signs in.'
        );
    } else {
        $results[] = opng_doctor_result(
            'mfa_key',
            'MFA encryption key',
            OPNG_DOCTOR_OK,
            $mfa_active . ' of ' . $admins . ' administrator(s) have MFA enabled; the others must enable it when they sign in.'
        );
    }

    // Pseudonymous identifiers (SEC-21): audit targets, client IPs and
    // rate-limit keys are stored as digests. Without a key the fallback is a
    // plain SHA-256, which is reversible for low-entropy values.
    $hash_key_raw = array_key_exists('hash_key', $context)
        ? $context['hash_key']
        : getenv('OPNG_HASH_KEY');
    $hash_key_valid = opng_hash_decode_key($hash_key_raw) !== null;
    $hash_key_present = is_string($hash_key_raw) && trim($hash_key_raw) !== '';
    if ($hash_key_present && !$hash_key_valid) {
        $results[] = opng_doctor_result(
            'hash_key',
            'Hashing key',
            OPNG_DOCTOR_FAIL,
            'OPNG_HASH_KEY is set but does not provide at least 32 bytes (raw or base64).'
        );
    } elseif (!$hash_key_valid) {
        $results[] = opng_doctor_result(
            'hash_key',
            'Hashing key',
            $strict ? OPNG_DOCTOR_FAIL : OPNG_DOCTOR_WARN,
            $strict
                ? 'OPNG_HASH_KEY is required in strict mode; set 32+ bytes so audit and rate-limit identifiers use HMAC-SHA-256 instead of a reversible unkeyed SHA-256.'
                : 'OPNG_HASH_KEY is not set; audit and rate-limit identifiers use an unkeyed SHA-256 that can be reversed for IP addresses and emails.'
        );
    } else {
        $results[] = opng_doctor_result(
            'hash_key',
            'Hashing key',
            OPNG_DOCTOR_OK,
            'Audit and rate-limit identifiers use a keyed HMAC-SHA-256 digest.'
        );
    }

    // External backups (10.7): disabled is a valid state; a configured target
    // must be complete and writable.
    $backup_config = external_backup_config();
    if ($backup_config['target'] === 'none') {
        $results[] = opng_doctor_result(
            'external_backup',
            'External backups',
            OPNG_DOCTOR_OK,
            'No off-host backup target is configured.'
        );
    } else {
        $backup_errors = external_backup_validate_config($backup_config);
        $readable = $backup_config['target'] === 's3' && $backup_config['key'] === '';
        $results[] = opng_doctor_result(
            'external_backup',
            'External backups',
            match (true) {
                $backup_errors !== [] => OPNG_DOCTOR_FAIL,
                $readable => OPNG_DOCTOR_WARN,
                default => OPNG_DOCTOR_OK,
            },
            match (true) {
                $backup_errors !== [] => implode(' ', $backup_errors),
                $readable => 'The storage provider can read the backups. Set OPNG_BACKUP_KEY to encrypt them first.',
                default => 'The ' . $backup_config['target'] . ' backup target is ready.',
            }
        );
    }

    return $results;
}

/**
 * Count the checklist by status.
 *
 * @param list<array{status: string}> $results
 * @return array{ok: int, warn: int, fail: int, skip: int}
 */
function opng_doctor_summary(array $results): array
{
    $summary = [
        OPNG_DOCTOR_OK => 0,
        OPNG_DOCTOR_WARN => 0,
        OPNG_DOCTOR_FAIL => 0,
        OPNG_DOCTOR_SKIP => 0,
    ];
    foreach ($results as $result) {
        $status = $result['status'];
        if (isset($summary[$status])) {
            $summary[$status]++;
        }
    }

    return $summary;
}
