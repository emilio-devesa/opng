<?php

// SPDX-License-Identifier: GPL-2.0-or-later

require_once __DIR__ . '/bootstrap.php';
// Creation form. Refactor: centralized session/CSRF/rules.
session_start_secured();
require_once("includes/paste_form.php");

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

// Early connection to fail fast when the database is unavailable
$db = db_connect();
if (!$db) {
    opng_error_redirect('error_database_unavailable');
}
$db->close();

$rules = [];
try {
    $rules = load_rules();
} catch (RuntimeException $exception) {
    opng_error_redirect('error_language_config');
}

$lang_attr = 'en';
$page_title = 'Create New Entry';
$page_title_i18n = 'title_pastebin';
$base = '';
require(__DIR__ . "/includes/layout_header.php");
?>
    <h1 data-i18n="create_new">Create New Entry</h1>
    <?php paste_form_render(array_keys($rules)); ?>
<?php require(__DIR__ . "/includes/layout_footer.php"); ?>
