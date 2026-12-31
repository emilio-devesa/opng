<?php

// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Prune old audit-log rows for Open Pastebin NG (SEC-14).
 *
 * Usage (from the repository root):
 *   php tools/audit_prune.php [days]
 *
 * - CLI only.
 * - Without an argument it uses OPNG_AUDIT_RETENTION_DAYS (90 by default).
 * - Deletes in bounded batches so a large backlog does not hold one long lock.
 * - The admin panel also removes one bounded batch opportunistically (1 in 100
 *   events), so this command is optional.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

require __DIR__ . '/../src/includes/cli.php';

$days = null;
foreach (cli_arguments() as $argument) {
    $days = filter_var($argument, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($days === false) {
        cli_reject($argument, 'php tools/audit_prune.php [days]');
    }
}

require __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/db_session.php';
require __DIR__ . '/../src/includes/audit_log.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($mysql_server, $mysql_username, $mysql_password, $mysql_dbname);
    db_configure_session($db);
    $deleted = audit_log_prune_all($db, $days);
    $db->close();
    echo "Deleted {$deleted} audit-log row(s).\n";
    exit(0);
} catch (mysqli_sql_exception $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . "\n");
    exit(1);
}
