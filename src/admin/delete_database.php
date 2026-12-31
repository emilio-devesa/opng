<?php

// SPDX-License-Identifier: GPL-2.0-or-later

require_once __DIR__ . '/../bootstrap.php';
session_start_secured();
require_once('../includes/admin_guard.php');
$db = database_connect();
if (!$db) {
    opng_error_redirect('error_database_unavailable', '../error.php');
}
require_admin($db, 'delete_database.php');

try {
    $database_result = $db->query('SELECT DATABASE() AS database_name');
    $database_row = $database_result->fetch_assoc();
    $database_result->free();
    $database_name = is_array($database_row) && is_string($database_row['database_name'] ?? null)
        ? $database_row['database_name']
        : '';
    if ($database_name === '') {
        throw new RuntimeException('Current database name is unavailable.');
    }
} catch (mysqli_sql_exception | RuntimeException $exception) {
    error_log('OPNG delete_database.php: ' . $exception->getMessage());
    $db->close();
    opng_error_redirect('error_database_operation', '../error.php');
}
$db->close();

$lang_attr = 'en';
$page_title = 'Admin - Delete database';
$page_title_i18n = 'admin_delete_database';
$base = '../';
require(__DIR__ . '/../includes/layout_header.php');
?>
    <h1 data-i18n="admin_delete_database">Delete database completely</h1>
    <section class="box admin-database-warning" aria-labelledby="database-delete-warning">
        <h2 id="database-delete-warning" data-i18n="admin_delete_database_warning">This operation is manual and irreversible.</h2>
        <p data-i18n="admin_delete_database_reason">The web application deliberately has no permission to drop its database. Use your database administration tool instead; do not grant DROP privileges to the runtime account.</p>
        <ol>
            <li data-i18n="admin_delete_database_step_backup">Back up the database before deleting it.</li>
            <li>
                <span data-i18n="admin_delete_database_step_select">In that tool, select the database configured for the application:</span>
                <code><?php echo htmlspecialchars($database_name, ENT_QUOTES, 'UTF-8'); ?></code>
            </li>
            <li data-i18n="admin_delete_database_step_drop">Use the database tool's drop/delete database action. This removes all pastes, user accounts, and application tables.</li>
        </ol>
        <p data-i18n="admin_delete_database_after">The site will stop working until the database and migration account are recreated and the CLI installer is run.</p>
        <a href="admin.php" data-i18n="cancel">Cancel</a>
    </section>
<?php require(__DIR__ . '/../includes/layout_footer.php'); ?>
