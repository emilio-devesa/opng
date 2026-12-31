<?php

// SPDX-License-Identifier: GPL-2.0-or-later

require_once __DIR__ . '/../bootstrap.php';
session_start_secured();
require_once('../includes/admin_guard.php');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$db = database_connect();
if (!$db) {
    opng_error_redirect('error_database_unavailable', '../error.php');
}
require_admin($db, 'seed_instructions.php');
$db->close();

$lang_attr = 'en';
$page_title = 'Admin - Sample data';
$page_title_i18n = 'admin_seed_title';
$base = '../';
require(__DIR__ . '/../includes/layout_header.php');
?>
    <h1 data-i18n="admin_seed_title">Load sample data</h1>
    <section class="box admin-database-warning" aria-labelledby="sample-data-warning">
        <h2 id="sample-data-warning" data-i18n="admin_seed_warning">Sample data is loaded manually from the command line.</h2>
        <p data-i18n="admin_seed_cli_only">The website never runs this tool, and only the source repository includes it. Run this command in a terminal from the repository root.</p>
        <pre><code>php tools/seed.php</code></pre>
        <p data-i18n="admin_seed_cleanup_warning">It asks for confirmation and stops if there is any account that it did not create. Running it again replaces only its own accounts and entries.</p>
        <p data-i18n="admin_seed_password_warning">All the sample accounts share a random password that the command prints at the end. Two of them are administrators, so never use them in production.</p>
        <a href="admin.php" data-i18n="cancel">Cancel</a>
    </section>
<?php require(__DIR__ . '/../includes/layout_footer.php'); ?>
