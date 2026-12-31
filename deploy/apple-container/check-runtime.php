<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// Container preflight, run by the entrypoint from /var/www/opng. SHOW GRANTS can
// contain authentication metadata on MariaDB: never print a grant or include it
// in an exception message.
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $database = (string) getenv('OPNG_DB_NAME');
    if (!preg_match('/\A[A-Za-z0-9_]+\z/', $database)) {
        exit(1);
    }
    $db = new mysqli(
        (string) getenv('OPNG_DB_HOST'),
        (string) getenv('OPNG_DB_USER'),
        (string) getenv('OPNG_DB_PASS'),
        $database
    );
    $required = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];
    $seen = [];
    foreach ($db->query('SHOW GRANTS')->fetch_all() as [$grant]) {
        if (stripos($grant, 'WITH GRANT OPTION') !== false) {
            exit(1);
        }
        if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
            continue;
        }
        if (!preg_match('/^GRANT ([A-Z ,]+) ON `([^`]+)`\.\* TO /', $grant, $match)) {
            exit(1); // Includes global privileges, role grants and PROXY.
        }
        // A schema grant is a pattern: an underscore must be escaped.
        if ($match[2] !== str_replace('_', '\\_', $database)) {
            exit(1);
        }
        $privileges = explode(', ', $match[1]);
        if (array_diff($privileges, $required) !== []) {
            exit(1);
        }
        $seen = array_merge($seen, $privileges);
    }
    if (array_diff($required, $seen) !== []) {
        exit(1);
    }

    // The site starts anyway, but it fails wherever it needs the missing changes.
    require 'src/includes/schema.php';
    try {
        $applied = array_column($db->query('SELECT version FROM schema_migrations')->fetch_all(), 0);
    } catch (mysqli_sql_exception) {
        $applied = []; // The installer has not run yet.
    }
    $missing = array_diff(array_keys(schema_migration_files('database/migrations')), $applied);
    if ($missing !== []) {
        fwrite(STDERR, '[opng-entrypoint] WARNING: the database lacks ' . implode(', ', $missing)
            . ". Apply the migrations of this version with the migration account.\n");
    }
    exit(0);
} catch (Throwable) {
    exit(1);
}
