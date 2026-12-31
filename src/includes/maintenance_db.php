<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/maintenance_db.php
// Database account for CLI tools that change the schema (ROB-28).
//
// The runtime account has DML only, so restores and migrations need the
// separate migration account. OPNG_INSTALL_DB_* selects it, exactly as in
// src/install.php. Without it the tools use the configured account, which only
// works on single-account development installations; the missing privileges are
// reported before any existing table is touched.

require_once __DIR__ . '/db_session.php';

/**
 * Split the server notations accepted by mysqli: "host", "host:port" or an
 * absolute socket path.
 *
 * @return array{host: string, port: int|null, socket: string|null}
 */
function maintenance_db_server_parts(string $server): array
{
    if ($server === '') {
        return ['host' => 'localhost', 'port' => null, 'socket' => null];
    }
    if (str_starts_with($server, '/')) {
        return ['host' => 'localhost', 'port' => null, 'socket' => $server];
    }
    if (preg_match('/\A(.+):(\d+)\z/', $server, $matches) === 1) {
        return ['host' => $matches[1], 'port' => (int) $matches[2], 'socket' => null];
    }

    return ['host' => $server, 'port' => null, 'socket' => null];
}

/**
 * @return array{
 *   host: string,
 *   port: int|null,
 *   socket: string|null,
 *   user: string,
 *   password: string,
 *   dedicated: bool
 * }
 */
function maintenance_db_settings(string $server, string $username, string $password): array
{
    $install_user = getenv('OPNG_INSTALL_DB_USER');
    if (!is_string($install_user) || $install_user === '') {
        return maintenance_db_server_parts($server)
            + ['user' => $username, 'password' => $password, 'dedicated' => false];
    }

    $parts = maintenance_db_server_parts(getenv('OPNG_INSTALL_DB_HOST') ?: $server);
    $port = getenv('OPNG_INSTALL_DB_PORT');
    if (is_string($port) && $port !== '') {
        $valid_port = filter_var($port, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($valid_port === false) {
            throw new RuntimeException('OPNG_INSTALL_DB_PORT is not a valid port.');
        }
        $parts['port'] = $valid_port;
    }

    return $parts + [
        'user' => $install_user,
        'password' => (string) (getenv('OPNG_INSTALL_DB_PASS') ?: ''),
        'dedicated' => true,
    ];
}

/**
 * @param array{host: string, port: int|null, socket: string|null, user: string, password: string, dedicated: bool} $settings
 */
function maintenance_db_connect(array $settings, string $database): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(
        $settings['host'],
        $settings['user'],
        $settings['password'],
        $database,
        $settings['port'],
        $settings['socket']
    );
    db_configure_session($db);

    return $db;
}

/**
 * Access-denied errors for a database, table or global privilege.
 */
function maintenance_db_is_privilege_error(mysqli_sql_exception $exception): bool
{
    return in_array($exception->getCode(), [1044, 1142, 1227], true);
}

function maintenance_db_privilege_message(string $database, bool $dedicated): string
{
    return $dedicated
        ? "The account in OPNG_INSTALL_DB_USER needs SELECT, INSERT, UPDATE, CREATE, ALTER, INDEX, DROP"
            . " and REFERENCES on '{$database}'."
        : "The configured runtime account cannot change the schema of '{$database}'. Set OPNG_INSTALL_DB_USER"
            . ' and OPNG_INSTALL_DB_PASS to the migration account for this command.';
}

/**
 * Fail before a restore drops anything when the account cannot rebuild tables.
 *
 * Creating and dropping one empty table exercises the effective privileges,
 * including roles and wildcard grants that SHOW GRANTS only describes.
 */
function maintenance_db_assert_can_rebuild(mysqli $db, string $database, bool $dedicated): void
{
    $table = 'opng_restore_probe_' . bin2hex(random_bytes(6));
    $created = false;
    try {
        $db->query(
            "CREATE TABLE `{$table}` (
                id INT PRIMARY KEY,
                parent_id INT NULL,
                FOREIGN KEY (parent_id) REFERENCES `{$table}` (id)
            ) ENGINE=InnoDB"
        );
        $created = true;
        $db->query("INSERT INTO `{$table}` (id) VALUES (1)");
        $db->query("DROP TABLE `{$table}`");
    } catch (mysqli_sql_exception $exception) {
        if (!maintenance_db_is_privilege_error($exception)) {
            throw $exception;
        }
        if ($created) {
            try {
                $db->query("DROP TABLE `{$table}`");
                $created = false;
            } catch (mysqli_sql_exception) {
                // Reported below: only an administrator can remove the probe.
            }
        }
        throw new RuntimeException(
            maintenance_db_privilege_message($database, $dedicated)
            . ' No existing table was changed.'
            . ($created ? " Remove the empty table '{$table}' with an administrator account." : ''),
            0,
            $exception
        );
    }
}
