<?php

// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Apply pending database migrations for Open Pastebin NG (v1.0).
 *
 * Usage (from the repository root):
 *   php tools/migrate.php
 *
 * - CLI only.
 * - Migrations change the schema: set OPNG_INSTALL_DB_USER and
 *   OPNG_INSTALL_DB_PASS (and optionally _HOST and _PORT) to the migration
 *   account. Without them the credentials from src/config.php are used.
 * - Applies database/migrations/NNNN_*.sql in order and records each version in
 *   schema_migrations.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

require __DIR__ . '/../src/includes/cli.php';

foreach (cli_arguments() as $argument) {
    cli_reject($argument, 'php tools/migrate.php');
}

require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/includes/maintenance_db.php';
require __DIR__ . '/../src/includes/schema.php';

$dedicated = false;
try {
    $settings = maintenance_db_settings(
        (string) $mysql_server,
        (string) $mysql_username,
        (string) $mysql_password
    );
    $dedicated = $settings['dedicated'];
    $db = maintenance_db_connect($settings, (string) $mysql_dbname);

    $applied = schema_apply_migrations($db, __DIR__ . '/../database/migrations');
    if ($applied === []) {
        echo "Schema is up to date.\n";
    } else {
        foreach ($applied as $version) {
            echo "Applied {$version}\n";
        }
    }

    $current = schema_current_version($db);
    echo 'Current schema version: ' . ($current ?? 'none') . "\n";
    $db->close();
    exit(0);
} catch (mysqli_sql_exception | RuntimeException $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . "\n");
    if ($exception instanceof mysqli_sql_exception && maintenance_db_is_privilege_error($exception)) {
        fwrite(STDERR, maintenance_db_privilege_message((string) $mysql_dbname, $dedicated) . "\n");
    }
    exit(1);
}
