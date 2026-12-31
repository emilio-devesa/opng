<?php

$root = dirname(__DIR__);
$languages = ['en', 'es', 'de', 'fr', 'pt', 'zh'];
$catalogs = [];
$failures = [];

foreach ($languages as $language) {
    $path = $root . '/src/assets/lang/' . $language . '.json';
    $contents = file_get_contents($path);
    if ($contents === false) {
        $failures[] = "Missing translation catalog: {$language}.json";
        continue;
    }

    $catalog = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($catalog)) {
        $failures[] = "Translation catalog is not an object: {$language}.json";
        continue;
    }
    $catalogs[$language] = $catalog;
}

$reference_keys = array_keys($catalogs['en'] ?? []);
sort($reference_keys);
foreach ($catalogs as $language => $catalog) {
    $keys = array_keys($catalog);
    sort($keys);
    if ($keys !== $reference_keys) {
        $failures[] = "Translation keys differ in {$language}.json";
    }
    foreach ($catalog as $key => $value) {
        if (!is_string($value) || trim($value) === '') {
            $failures[] = "Translation {$language}.json:{$key} must be a non-empty string";
        }
    }
}

$backup_warning = $catalogs['en']['admin_backup_warning'] ?? '';
if (
    !is_string($backup_warning)
    || !str_contains($backup_warning, 'exported as NULL')
    || str_contains($backup_warning, 'password-reset tokens')
) {
    $failures[] = 'The English backup warning must state that reset tokens are exported as NULL';
}
foreach ($catalogs as $language => $catalog) {
    $warning = $catalog['admin_backup_warning'] ?? '';
    if (!is_string($warning) || !str_contains($warning, 'NULL')) {
        $failures[] = "The {$language} backup warning must mention NULL reset tokens";
    }
}
$admin_page = file_get_contents($root . '/src/admin/admin.php');
if (
    !is_string($admin_page)
    || !str_contains($admin_page, 'Password-reset tokens are exported as NULL')
    || str_contains($admin_page, 'password hashes and password-reset tokens')
) {
    $failures[] = 'The admin backup dialog must not claim that reset tokens are included';
}

$required_keys = [
    'copy_error',
    'delete_confirm',
    'language_selector_label',
    'password_policy',
    'change_password_title',
    'current_password',
    'confirm_password',
    'password_changed',
    'password_incorrect',
    'password_mismatch',
    'password_unchanged',
    'skip_to_content',
    'error_password_rate_limit',
    'pagination',
    'reset_unavailable',
    'latest_entries',
    'newer_entries',
    'older_entries',
    'search_help',
    'storage_quota_notice',
    'error_invalid_cursor',
    'error_storage_quota',
    'error_invalid_sort',
    'error_empty_text',
    'error_text_too_large',
    'error_topic_required',
    'error_topic_too_large',
    'error_language_required',
    'length_mb_remaining',
    'length_meter_label',
    'line_numbers_hidden',
    'home',
    'search_clear',
    'admin_search_entries',
    'admin_search_users',
    'role_user',
    'role_admin',
    'admin_preserve_pastes',
    'admin_delete_pastes',
    'admin_confirm_delete_user',
    'admin_last_admin_protected',
    'admin_self_change_denied',
    'admin_delete_database_reason',
    'admin_download_backup',
    'admin_backup_warning',
    'admin_user_confirm_action',
    'admin_metrics',
    'admin_metrics_total_pastes',
    'admin_metrics_total_users',
    'admin_metrics_by_language',
    'admin_metrics_by_user',
    'admin_metrics_paste_size',
    'admin_metrics_rest',
    'admin_metrics_unknown',
    'admin_metrics_no_data',
    'admin_metrics_failed',
    'admin_seed_button',
    'admin_seed_title',
    'admin_seed_warning',
    'admin_seed_cli_only',
    'admin_seed_cleanup_warning',
    'admin_seed_password_warning',
    'error_service_unavailable',
    'error_global_storage_quota',
    'admin_storage_quota',
    'admin_storage_quota_warning',
    'admin_audit_log',
    'admin_audit_empty',
    'audit_entry_delete',
    'audit_backup_download',
];
foreach ($required_keys as $key) {
    if (!array_key_exists($key, $catalogs['en'] ?? [])) {
        $failures[] = "Required translation key is missing: {$key}";
    }
}

$source = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)
);
foreach ($source as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $contents = file_get_contents($file->getPathname());
    if ($contents === false) {
        $failures[] = "Could not read source file: {$file->getPathname()}";
        continue;
    }
    if (preg_match('/\s(?:on[a-z]+|style)\s*=/i', $contents) === 1) {
        $failures[] = "Inline event/style attribute found in {$file->getPathname()}";
    }
}

foreach ([$root . '/src/.htaccess', $root . '/deploy/nginx/opng.conf'] as $policy_file) {
    $policy = file_get_contents($policy_file);
    if ($policy === false) {
        $failures[] = "Could not read CSP configuration: {$policy_file}";
        continue;
    }
    // Nginx keeps the policy in a map, so match the policy text, not its header.
    if (preg_match('/default-src[^\r\n]*unsafe-inline/i', $policy) === 1) {
        $failures[] = "CSP still permits unsafe-inline: {$policy_file}";
    }
    if (preg_match("/default-src 'self'[^\\r\\n]*style-src 'self'; script-src 'self'/", $policy) !== 1) {
        $failures[] = "CSP is missing same-origin style/script restrictions: {$policy_file}";
    }
    if (!str_contains($policy, "worker-src 'self'")) {
        $failures[] = "CSP does not allow same-origin workers: {$policy_file}";
    }
    if (
        !str_contains($policy, "frame-ancestors 'none'")
        || !str_contains($policy, 'X-Frame-Options "DENY"')
    ) {
        $failures[] = "Frame embedding is not fully denied: {$policy_file}";
    }
}

$layout = file_get_contents($root . '/src/includes/layout_header.php');
if (!is_string($layout) || preg_match('/Content-Security-Policy:[^"]*style-src \'self\'; script-src \'self\'/', $layout) !== 1) {
    $failures[] = 'Shared application layout is missing the strict same-origin CSP';
}
if (!is_string($layout) || !str_contains($layout, "worker-src 'self'")) {
    $failures[] = 'Shared application layout does not allow same-origin workers';
}
if (
    !is_string($layout)
    || !str_contains($layout, "frame-ancestors 'none'")
    || !str_contains($layout, 'X-Frame-Options: DENY')
) {
    $failures[] = 'Shared application layout does not deny frame embedding';
}
if (!is_string($layout) || !str_contains($layout, 'data-language-version=')) {
    $failures[] = 'Language catalogs are missing versioned browser-cache URLs';
}
if (!is_string($layout) || !str_contains($layout, 'data-i18n-aria-label="home"')) {
    $failures[] = 'The global home control is missing its translated accessible label';
}
if (!is_string($layout) || !str_contains($layout, 'data-i18n-aria-label="search_clear"')) {
    $failures[] = 'The search clear control is missing its translated accessible label';
}
if (
    !is_string($layout)
    || !str_contains($layout, 'class="skip-link" href="#Content"')
    || !str_contains($layout, 'data-i18n="skip_to_content"')
    || !str_contains($layout, '<main id="Content" tabindex="-1">')
) {
    $failures[] = 'The shared layout is missing the focusable skip link or main landmark';
}
if (
    !is_string($layout)
    || str_contains($layout, '<h1')
    || !str_contains($layout, '<a class="brand" href="<?php echo $base; ?>index.php">')
    || !str_contains($layout, '<span class="brand-mark" aria-hidden="true">&lt;/&gt;</span>')
    || !str_contains($layout, '<span class="brand-text">OPNG</span>')
) {
    $failures[] = 'The shared layout must not add a second h1; the site brand must link home with the shared mark';
}
$heading_pages = [
    '/src/index.php',
    '/src/view.php',
    '/src/pastebin.php',
    '/src/error.php',
    '/src/auth/login.php',
    '/src/auth/register.php',
    '/src/auth/request_reset.php',
    '/src/auth/reset_password.php',
    '/src/auth/change_password.php',
    '/src/admin/admin.php',
    '/src/admin/empty.php',
    '/src/admin/delete_database.php',
    '/src/admin/seed_instructions.php',
];
foreach ($heading_pages as $heading_path) {
    $heading_source = file_get_contents($root . $heading_path);
    if (!is_string($heading_source) || substr_count($heading_source, '<h1') !== 1) {
        $failures[] = "Page must render exactly one h1 heading: {$heading_path}";
    }
}
if (
    !is_string($layout)
    || str_contains($layout, '<select id="language-selector" aria-label=')
    || !str_contains($layout, '<option value="en" lang="en">🇬🇧 English</option>')
) {
    $failures[] = 'The language selector still overrides its translated label or hides option names';
}
$theme_styles = file_get_contents($root . '/src/main.css');
if (
    !is_string($layout)
    || !str_contains($layout, 'class="language-select-wrap"')
    || !is_string($theme_styles)
    || !str_contains($theme_styles, '--control-bg:')
    || !str_contains($theme_styles, '--action-bg:')
    || !str_contains($theme_styles, '.language-select-wrap::after')
) {
    $failures[] = 'Header controls must use theme-aware surfaces and a centered custom language arrow';
}
if (
    !is_string($layout)
    || !str_contains($layout, 'aria-expanded="false"')
    || !str_contains($layout, 'aria-controls="header-search-help"')
    || !str_contains($layout, 'assets/js/search-help.js')
) {
    $failures[] = 'Search help is not an accessible disclosure with a click/touch toggle';
}
$search_help_script = file_get_contents($root . '/src/assets/js/search-help.js');
if (
    !is_string($search_help_script)
    || !str_contains($search_help_script, 'aria-expanded')
    || !str_contains($search_help_script, 'is-open')
    || !str_contains($search_help_script, 'Escape')
) {
    $failures[] = 'Search help script does not toggle aria-expanded or close on Escape';
}
$field_help_script = file_get_contents($root . '/src/assets/js/field-help.js');
if (
    !is_string($field_help_script)
    || !str_contains($field_help_script, 'data-help-trigger')
    || !str_contains($field_help_script, 'aria-expanded')
    || !str_contains($field_help_script, 'is-open')
    || !str_contains($field_help_script, 'Escape')
) {
    $failures[] = 'Field help script does not toggle aria-expanded or close on Escape';
}
foreach ([
    ['/src/pastebin.php', 'visibility-help', 'protection-password-help'],
    ['/src/view.php', 'edit-visibility-help', 'edit-protection-password-help'],
] as [$field_help_path, $visibility_help_id, $password_help_id]) {
    $field_help_page = file_get_contents($root . $field_help_path);
    if (
        !is_string($field_help_page)
        || !str_contains($field_help_page, 'class="field-label-row"')
        || !str_contains($field_help_page, 'data-help-trigger')
        || !str_contains($field_help_page, 'aria-controls="' . $visibility_help_id . '"')
        || !str_contains($field_help_page, 'aria-controls="' . $password_help_id . '"')
        || !str_contains($field_help_page, 'aria-describedby="' . $visibility_help_id . '"')
        || !str_contains($field_help_page, 'aria-describedby="' . $password_help_id . '"')
        || !str_contains($field_help_page, 'assets/js/field-help.js')
    ) {
        $failures[] = "{$field_help_path} does not render the accessible inline field help";
    }
}
$pastebin_quota_page = file_get_contents($root . '/src/pastebin.php');
if (
    !is_string($pastebin_quota_page)
    || !str_contains($pastebin_quota_page, 'class="length-meter-row"')
    || !str_contains($pastebin_quota_page, 'length-meter-quota')
    || !str_contains($pastebin_quota_page, 'data-i18n="storage_quota_notice"')
) {
    $failures[] = 'The creation form does not place the quota notice beside the length meter';
}
if (
    !is_string($pastebin_quota_page)
    || !str_contains($pastebin_quota_page, '<a href="auth/login.php" data-i18n="error_private_requires_login"')
) {
    $failures[] = 'The guest private-entry notice does not link to the sign-in form';
}
$submit_source = file_get_contents($root . '/src/submit.php');
if (
    !is_string($submit_source)
    || !str_contains($submit_source, "\$visibility === 'unlisted'")
    || !str_contains($submit_source, 'view.php?id=')
) {
    $failures[] = 'Creating an unlisted entry does not redirect to its only reachable link';
}
if (
    !is_string($submit_source)
    || !str_contains($submit_source, 'header("Location: view.php?id=" . urlencode($id) . "&msg=" . urlencode("Paste created successfully"));')
    || str_contains($submit_source, 'header("Location: index.php?msg=')
) {
    $failures[] = 'Creating a public or private entry must redirect to its view page instead of the index';
}
foreach ([
    '/src/index.php' => '<h1 class="visually-hidden" data-i18n="latest_entries">',
    '/src/pastebin.php' => '<h1 data-i18n="create_new">',
    '/src/auth/login.php' => '<h1 data-i18n="login_title">',
    '/src/auth/register.php' => '<h1 data-i18n="register_title">',
    '/src/auth/request_reset.php' => '<h1 data-i18n="request_reset_title">',
    '/src/auth/reset_password.php' => '<h1 data-i18n="reset_title">',
    '/src/error.php' => '<h1 data-i18n="error_title">',
    '/src/admin/admin.php' => '<h1 data-i18n="admin_title">',
] as $heading_path => $heading_marker) {
    $heading_source = file_get_contents($root . $heading_path);
    if (!is_string($heading_source) || !str_contains($heading_source, $heading_marker)) {
        $failures[] = "Page content is missing its unique h1 heading: {$heading_path}";
    }
}
if (!is_string($view_page = file_get_contents($root . '/src/view.php')) || !str_contains($view_page, 'class="paste-title"')) {
    $failures[] = 'Paste view is missing its topic h1 heading';
}
$change_password_page = file_get_contents($root . '/src/auth/change_password.php');
if (
    !is_string($change_password_page)
    || !str_contains($change_password_page, 'csrf_valid')
    || !str_contains($change_password_page, 'rate_limit_hit')
    || !str_contains($change_password_page, 'password_validation_error')
    || !str_contains($change_password_page, 'session_regenerate_id(true)')
    || !str_contains($change_password_page, 'reset_token = NULL')
    || !str_contains($change_password_page, 'name="current_password"')
    || !str_contains($change_password_page, 'name="new_password"')
    || !str_contains($change_password_page, 'name="confirm_password"')
) {
    $failures[] = 'Change-password page is missing CSRF, rate limiting, policy, session regeneration, token invalidation, or the three password fields';
}
if (!is_string($layout) || !str_contains($layout, 'auth/change_password.php')) {
    $failures[] = 'The account navigation does not link to the change-password page';
}

$language_script = file_get_contents($root . '/src/assets/js/language.js');
if (
    !is_string($language_script)
    || !str_contains($language_script, 'cache: "force-cache"')
    || !str_contains($language_script, 'translationCache')
    || !str_contains($language_script, 'data-i18n-prefix')
) {
    $failures[] = 'Language catalog caching or document-title prefix support is missing';
}

$highlighter = $root . '/src/assets/vendor/highlight.min.js';
$license = $root . '/src/assets/vendor/HIGHLIGHT-LICENSE.txt';
if (!is_file($highlighter) || filesize($highlighter) < 1000) {
    $failures[] = 'Local Highlight.js bundle is missing or unexpectedly small';
}
$license_contents = is_file($license) ? file_get_contents($license) : false;
if (!is_string($license_contents) || !str_contains($license_contents, 'BSD 3-Clause License')) {
    $failures[] = 'Highlight.js BSD-3-Clause license is missing';
}

foreach ([
    '/src/assets/js/dark-mode.js',
    '/src/assets/js/language.js',
    '/src/assets/js/copy.js',
    '/src/assets/js/search-clear.js',
    '/src/assets/js/search-help.js',
    '/src/assets/js/field-help.js',
    '/src/assets/js/admin-tools.js',
    '/src/assets/js/length-meter.js',
    '/src/assets/js/delete-paste-dialog.js',
] as $script_path) {
    if (!is_file($root . $script_path)) {
        $failures[] = "Frontend resource is missing: {$script_path}";
    }
}

$backup_script = file_get_contents($root . '/src/admin/backup.php');
$backup_library = file_get_contents($root . '/src/includes/sql_backup.php');
$backup_source = is_string($backup_script) && is_string($backup_library)
    ? $backup_script . "\n" . $backup_library
    : '';
if (
    !is_string($backup_script)
    || !is_string($backup_library)
    || !str_contains($backup_script, 'Content-Disposition: attachment')
    || !str_contains($backup_script, 'no-store')
    || !str_contains($backup_library, 'MYSQLI_TRANS_START_READ_ONLY')
    || !str_contains($backup_script, "REQUEST_METHOD'] !== 'POST'")
    || !str_contains($backup_script, 'csrf_valid')
    || !str_contains($backup_script, 'audit_log_record')
    || !str_contains($backup_source, 'OPNG_BACKUP_MAX_SECONDS')
    || !str_contains($backup_source, 'OPNG_BACKUP_MAX_BYTES')
    || !str_contains($backup_script, 'set_time_limit')
    || !str_contains($backup_script, 'error_backup_limit')
    || !str_contains($backup_script, 'sql_backup_dump(')
) {
    $failures[] = 'Database backup is missing download headers, cache protection, a read-only snapshot, POST/CSRF, audit logging, or time/size limits';
}

$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
if (
    !is_array($composer)
    || !isset($composer['require']['ext-ctype'], $composer['require']['ext-dom'])
) {
    $failures[] = 'composer.json does not declare the ctype and DOM extensions';
}

$admin_guard = file_get_contents($root . '/src/includes/admin_guard.php');
if (
    !is_string($admin_guard)
    || !str_contains($admin_guard, 'function require_admin')
    || !str_contains($admin_guard, 'function require_authenticated_user')
) {
    $failures[] = 'The shared administrator guard is missing';
}

foreach ([
    '/src/admin/admin.php',
    '/src/admin/backup.php',
    '/src/admin/delete_database.php',
    '/src/admin/empty.php',
    '/src/admin/seed_instructions.php',
    '/src/admin/user_action.php',
] as $admin_path) {
    $admin_source = file_get_contents($root . $admin_path);
    if (
        !is_string($admin_source)
        || !str_contains($admin_source, 'admin_guard.php')
        || !str_contains($admin_source, 'require_admin(')
        || str_contains($admin_source, 'refresh_account_role')
    ) {
        $failures[] = "Administrator script does not use the shared guard: {$admin_path}";
    }
}

$owner_delete = file_get_contents($root . '/src/admin/drop_id.php');
if (
    !is_string($owner_delete)
    || !str_contains($owner_delete, 'admin_guard.php')
    || !str_contains($owner_delete, 'require_authenticated_user(')
) {
    $failures[] = 'Owner entry deletion does not use the shared authentication guard';
}

$admin_page = file_get_contents($root . '/src/admin/admin.php');
if (!is_string($admin_page)) {
    $failures[] = 'Administration page could not be read';
} else {
    $metrics_position = strpos($admin_page, 'data-i18n="admin_metrics"');
    $entries_position = strpos($admin_page, 'data-i18n="admin_manage_entries"');
    $users_position = strpos($admin_page, 'data-i18n="admin_manage_users"');
    $database_position = strpos($admin_page, 'data-i18n="admin_db_actions"');
    if (
        $metrics_position === false
        || $entries_position === false
        || $users_position === false
        || $database_position === false
        || !($metrics_position < $entries_position && $entries_position < $users_position && $users_position < $database_position)
    ) {
        $failures[] = 'Administration cards are not ordered metrics, entries, users, then database actions';
    }
    $storage_progress_position = strpos($admin_page, 'class="admin-storage-progress');
    $language_chart_position = strpos($admin_page, 'data-i18n="admin_metrics_by_language"');
    $user_chart_position = strpos($admin_page, 'data-i18n="admin_metrics_by_user"');
    $storage_follows_charts = $storage_progress_position !== false
        && $language_chart_position !== false
        && $user_chart_position !== false
        && $storage_progress_position > $language_chart_position
        && $storage_progress_position > $user_chart_position;
    if (
        $storage_progress_position === false
        || $storage_progress_position < $metrics_position
        || $storage_progress_position > $entries_position
        || !$storage_follows_charts
        || !str_contains($admin_page, '<progress')
        || !str_contains($admin_page, 'value="<?php echo $global_quota_value; ?>"')
        || !str_contains($admin_page, 'max="<?php echo $global_quota_max; ?>"')
        || !str_contains($admin_page, 'aria-labelledby="admin-storage-caption"')
        || str_contains($admin_page, 'class="form-help admin-storage-quota')
    ) {
        $failures[] = 'Global paste storage is not rendered as an accessible progress bar inside the metrics card';
    }
    $database_controls_start = strpos($admin_page, 'class="admin-db-cards"');
    $seed_button_position = strpos($admin_page, 'action="seed_instructions.php"');
    $backup_button_position = strpos($admin_page, 'action="backup.php"');
    $empty_button_position = strpos($admin_page, 'action="empty.php"');
    $delete_database_button_position = strpos($admin_page, 'action="delete_database.php"');
    if (
        $database_controls_start === false
        || $seed_button_position === false
        || $backup_button_position === false
        || $empty_button_position === false
        || $delete_database_button_position === false
        || $seed_button_position < $database_controls_start
        || $seed_button_position > $backup_button_position
        || $seed_button_position > $empty_button_position
        || $seed_button_position > $delete_database_button_position
    ) {
        $failures[] = 'Sample-data instructions are not the first database action';
    }
    if (
        preg_match('/<form action="backup\.php" method="post"/', $admin_page) !== 1
        || preg_match('/<form action="empty\.php" method="post"/', $admin_page) !== 1
    ) {
        $failures[] = 'The backup and empty-pastes forms must use POST';
    }
    if (str_contains($admin_page, 'data-i18n="return"')) {
        $failures[] = 'Administration page still contains a redundant return-home link';
    }
    if (
        substr_count($admin_page, 'class="admin-field-clear"') !== 8
        || !str_contains($admin_page, 'data-i18n-aria-label="admin_clear_field"')
    ) {
        $failures[] = 'Administration inputs are missing localized clear controls';
    }
    if (
        !str_contains($admin_page, 'id="admin_record_number" name="admin_record_number"')
        || !str_contains($admin_page, 'autocomplete="new-password"')
        || !str_contains($admin_page, 'class="admin-role-options"')
        || substr_count($admin_page, 'name="role" value=') !== 2
        || substr_count($admin_page, 'class="admin-actions-divider"') !== 2
    ) {
        $failures[] = 'User role radios, non-login ID field, or search/action separators are missing';
    }
    $delete_dialog_start = strpos($admin_page, 'id="admin-delete-user-dialog"');
    $delete_dialog_end = $delete_dialog_start === false
        ? false
        : strpos($admin_page, '</dialog>', $delete_dialog_start);
    $delete_user_button = strpos(
        $admin_page,
        'name="action" value="delete" class="danger" data-i18n="admin_delete_user"',
        $delete_dialog_start === false ? 0 : $delete_dialog_start
    );
    if (
        $delete_dialog_start === false
        || $delete_dialog_end === false
        || $delete_user_button === false
        || $delete_user_button > $delete_dialog_end
        || !str_contains($admin_page, 'class="admin-choice-actions"')
        || !str_contains($admin_page, 'class="admin-entry-delete-form"')
        || !str_contains(
            file_get_contents($root . '/src/admin/user_action.php'),
            '$_POST[\'admin_record_number\']'
        )
    ) {
        $failures[] = 'Entry and user deletion controls are not positioned beside their related fields/options';
    }
    $entry_search_button = strpos($admin_page, 'name="search_entries"');
    $entry_delete_trigger = strpos($admin_page, 'admin-entry-delete-trigger');
    $entry_delete_help = strpos($admin_page, 'admin-entry-delete-help');
    $entry_actions_divider = strpos($admin_page, 'admin-actions-divider');
    if (
        $entry_search_button === false
        || $entry_delete_trigger === false
        || $entry_delete_help === false
        || $entry_actions_divider === false
        || $entry_delete_trigger < $entry_search_button
        || $entry_delete_trigger > $entry_actions_divider
        || $entry_delete_help < $entry_search_button
        || $entry_delete_help > $entry_actions_divider
        || substr_count($admin_page, 'data-i18n="admin_entry_delete_help"') !== 1
    ) {
        $failures[] = 'The entry delete trigger and its help text must live in the entries search form';
    }
    $admin_dialog_ids = [
        'admin-entry-delete-dialog',
        'admin-role-dialog',
        'admin-delete-user-dialog',
        'admin-seed-dialog',
        'admin-backup-dialog',
        'admin-empty-dialog',
        'admin-delete-database-dialog',
    ];
    foreach ($admin_dialog_ids as $dialog_id) {
        if (
            !str_contains($admin_page, 'id="' . $dialog_id . '"')
            || !str_contains($admin_page, 'aria-controls="' . $dialog_id . '"')
        ) {
            $failures[] = 'Administration action dialog is missing its trigger: ' . $dialog_id;
        }
    }
    if (
        substr_count($admin_page, 'class="admin-action-dialog"') !== count($admin_dialog_ids)
        || substr_count($admin_page, 'data-admin-dialog-open') !== count($admin_dialog_ids)
        || !str_contains($admin_page, '<details class="admin-audit-log">')
        || !str_contains($admin_page, '<summary data-i18n="admin_audit_log">')
    ) {
        $failures[] = 'Administration actions or the audit log are not presented as dialogs/collapsible card';
    }
}

$seed_instructions = file_get_contents($root . '/src/admin/seed_instructions.php');
$seed_script = file_get_contents($root . '/tools/seed.php');
if (
    !is_string($seed_instructions)
    || !str_contains($seed_instructions, 'php tools/seed.php')
    || !str_contains($seed_instructions, 'admin_seed_cleanup_warning')
    || !str_contains($seed_instructions, 'admin_seed_password_warning')
    || preg_match('/\b(?:require|include)(?:_once)?\s*\(?\s*[\'"][^\'"]*tools\/seed\.php/', $seed_instructions) === 1
    || !is_string($seed_script)
    || !str_contains($seed_script, "PHP_SAPI !== 'cli'")
) {
    $failures[] = 'Sample-data action must explain safe CLI use while keeping the seeder CLI-only';
}

$metrics_source = file_get_contents($root . '/src/admin/admin.php');
$metrics_include = file_get_contents($root . '/src/includes/admin_metrics.php');
if (
    !is_string($metrics_source)
    || !str_contains($metrics_source, 'admin-pie-chart')
    || !str_contains($metrics_source, 'admin_metrics_rest')
    || str_contains($metrics_source, 'style=')
    || !is_string($metrics_include)
    || !str_contains($metrics_include, 'storage_counters')
    || !str_contains($metrics_include, 'SUM(OCTET_LENGTH(text))')
    || !str_contains($metrics_include, 'LIMIT 5')
    || !str_contains($metrics_include, 'admin_metrics_cache')
    || !str_contains($metrics_include, 'OPNG_ADMIN_METRICS_TTL')
) {
    $failures[] = 'Admin metrics are missing paste storage aggregation, top-five grouping, caching, accessible pie graphics, or CSP-safe markup';
}

$cache_invalidation_files = [
    '/src/admin/drop_id.php',
    '/src/admin/empty.php',
    '/src/admin/user_action.php',
];
foreach ($cache_invalidation_files as $invalidation_path) {
    $invalidation_source = file_get_contents($root . $invalidation_path);
    if (!is_string($invalidation_source) || !str_contains($invalidation_source, 'admin_metrics_invalidate($db)')) {
        $failures[] = "Admin action does not invalidate the metrics cache: {$invalidation_path}";
    }
}

if (
    !is_string($admin_page)
    || str_contains($admin_page, 'OFFSET ')
    || !str_contains($admin_page, 'admin_keyset_condition(')
    || !str_contains($admin_page, 'entry_direction')
    || !str_contains($admin_page, 'user_direction')
) {
    $failures[] = 'Admin listings must page with keyset cursors instead of OFFSET';
}

$database_delete_page = file_get_contents($root . '/src/admin/delete_database.php');
if (
    !is_string($database_delete_page)
    || preg_match('/\bDROP\s+(?:DATABASE|SCHEMA)\b/i', $database_delete_page) === 1
    || !str_contains($database_delete_page, 'SELECT DATABASE() AS database_name')
    || str_contains($database_delete_page, "require_once('../config.php')")
) {
    $failures[] = 'Database deletion guidance must use the active DB connection and never execute a schema-drop statement';
}

$user_actions = file_get_contents($root . '/src/admin/user_action.php');
if (
    !is_string($user_actions)
    || !str_contains($user_actions, "'last_admin_protected'")
    || !str_contains($user_actions, "'self_change_denied'")
    || !str_contains($user_actions, 'delete_entries')
) {
    $failures[] = 'User management is missing its deletion safeguards or paste-retention choices';
}

$admin_tools = file_get_contents($root . '/src/assets/js/admin-tools.js');
if (
    !is_string($admin_tools)
    || !str_contains($admin_tools, '[data-select-entry]')
    || !str_contains($admin_tools, '[data-select-user]')
    || !str_contains($admin_tools, 'dataset.userRole')
) {
    $failures[] = 'Administration result selection does not populate entry and user IDs';
}

$admin_styles = file_get_contents($root . '/src/main.css');
if (
    !is_string($admin_styles)
    || str_contains($admin_styles, '.admin-search-form button {')
    || preg_match('/\.admin-field-clear\s*\{[^}]*margin:\s*0\s*!important;/s', $admin_styles) !== 1
) {
    $failures[] = 'Admin clear buttons are affected by search-submit spacing or lack a zero-margin alignment reset';
}

$pastebin_page = file_get_contents($root . '/src/pastebin.php');
$view_page = file_get_contents($root . '/src/view.php');
$length_script = file_get_contents($root . '/src/assets/js/length-meter.js');
if (
    !is_string($pastebin_page)
    || !str_contains($pastebin_page, 'data-length-meter-for="input_text"')
    || !is_string($view_page)
    || !str_contains($view_page, 'data-length-meter-for="edit_text"')
    || !str_contains($view_page, 'data-length-meter-for="reply_text"')
    || !is_string($length_script)
    || !str_contains($length_script, 'TextEncoder')
    || !str_contains($length_script, 'data-length-meter-for')
) {
    $failures[] = 'Paste length meter is missing from create/edit/reply forms or its script';
}

$register_page = file_get_contents($root . '/src/auth/register.php');
if (
    !is_string($register_page)
    || !str_contains($register_page, 'value="<?php echo htmlspecialchars($posted_username')
    || !str_contains($register_page, 'value="<?php echo htmlspecialchars($posted_email')
) {
    $failures[] = 'Registration form does not preserve username/email on validation errors';
}

$error_page = file_get_contents($root . '/src/error.php');
if (
    !is_string($error_page)
    || !str_contains($error_page, 'opng_error_text($message_key)')
    || str_contains($error_page, "'An error occurred.'")
) {
    $failures[] = 'Error page must render the server-side fallback from the catalog';
}

$asset_helper = file_get_contents($root . '/src/includes/assets.php');
$asset_consumers = [
    '/src/includes/layout_header.php',
    '/src/admin/admin.php',
    '/src/auth/register.php',
    '/src/auth/request_reset.php',
    '/src/view.php',
    '/src/pastebin.php',
];
if (
    !is_string($asset_helper)
    || !str_contains($asset_helper, 'function opng_asset_version()')
    || !str_contains($asset_helper, 'static $version = null;')
) {
    $failures[] = 'The shared asset-version helper is missing or not memoized';
}
foreach ($asset_consumers as $consumer_path) {
    $consumer = file_get_contents($root . $consumer_path);
    if (!is_string($consumer) || !str_contains($consumer, '<?php echo $asset_version; ?>')) {
        $failures[] = "Page does not reuse the shared asset version: {$consumer_path}";
    }
}
if (is_string($layout) && str_contains($layout, 'filemtime(')) {
    $failures[] = 'The shared layout still calls filemtime() per asset';
}

if (
    !is_string($view_page)
    || !str_contains($view_page, 'OPNG_MAX_RENDERED_LINE_NUMBERS')
    || !str_contains($view_page, 'line_numbers_hidden')
    || !str_contains($view_page, 'no-line-numbers')
    || str_contains($view_page, "assets/vendor/highlight.min.js?v=<?php echo filemtime")
) {
    $failures[] = 'View page must cap rendered line numbers and only load the highlighter when needed';
}
if (
    !is_string($admin_styles)
    || !str_contains($admin_styles, '.code-view.no-line-numbers')
    || !str_contains($admin_styles, '.line-numbers-notice')
) {
    $failures[] = 'Line-number cap styles are missing from the stylesheet';
}
$copy_script = file_get_contents($root . '/src/assets/js/copy.js');
if (
    !is_string($copy_script)
    || !str_contains($copy_script, 'MAX_AUTO_HIGHLIGHT_BYTES')
    || !str_contains($copy_script, 'highlight-button')
    || !str_contains($copy_script, 'requestAnimationFrame')
    || !str_contains($copy_script, 'highlight-error-message')
) {
    $failures[] = 'Large-paste highlighting lacks the size threshold, manual control, or progress/error state';
}
if (
    !is_string($view_page)
    || !str_contains($view_page, 'OPNG_MAX_AUTO_HIGHLIGHT_BYTES')
    || !str_contains($view_page, 'highlight-controls')
    || !str_contains($view_page, 'highlight_large_notice')
    || !str_contains($view_page, 'highlight-button')
    || !str_contains($view_page, "\$highlight_enabled")
) {
    $failures[] = 'View page does not expose the manual highlight control for large pastes';
}
if (
    !is_string($admin_styles)
    || !str_contains($admin_styles, '.highlight-controls')
    || !str_contains($admin_styles, '.highlight-status-error')
    || !str_contains($admin_styles, "[hidden] {\n    display: none !important;\n}")
) {
    $failures[] = 'Highlight control styles or the global hidden rule are missing from the stylesheet';
}
if (
    !is_string($length_script)
    || !str_contains($length_script, 'UPDATE_DELAY_MS')
    || !str_contains($length_script, 'clearTimeout')
) {
    $failures[] = 'The paste length meter must debounce input measurement';
}
$dark_mode_script = file_get_contents($root . '/src/assets/js/dark-mode.js');
if (
    !is_string($dark_mode_script)
    || !str_contains($dark_mode_script, 'window.opngLanguageCatalog')
    || str_contains($dark_mode_script, 'fetch(')
) {
    $failures[] = 'Dark mode must reuse the shared language catalog instead of fetching it again';
}
if (
    !is_string($language_script)
    || !str_contains($language_script, 'window.opngLanguageCatalog')
    || !str_contains($language_script, 'CustomEvent("languageChanged"')
    || !str_contains($language_script, 'detail: { lang: lang, catalog: data }')
) {
    $failures[] = 'Language switching must share its catalog through the change event';
}

$rate_limit_source = file_get_contents($root . '/src/includes/ratelimit.php');
if (
    !is_string($rate_limit_source)
    || !str_contains($rate_limit_source, 'ON DUPLICATE KEY UPDATE')
    || !str_contains($rate_limit_source, 'LAST_INSERT_ID(')
    || str_contains($rate_limit_source, 'INSERT IGNORE INTO rate_limits')
    || !str_contains($rate_limit_source, 'enum RateLimitResult')
    || !str_contains($rate_limit_source, 'RateLimitResult::Unavailable')
) {
    $failures[] = 'Rate limiting must record a hit with a single upsert and distinguish DB failures from limits';
}

$index_source = file_get_contents($root . '/src/index.php');
if (
    !is_string($index_source)
    || !str_contains($index_source, "\$sort === 'date' ? 'desc' : 'asc'")
) {
    $failures[] = 'An explicit ?sort=date must default to descending order without ?order=';
}
if (
    !is_string($index_source)
    || !str_contains($index_source, '<span aria-hidden="true">+</span>')
    || str_contains($index_source, '➕')
) {
    $failures[] = 'The create link must use a color-inheriting plus glyph, not an emoji';
}

$layout_header_source = file_get_contents($root . '/src/includes/layout_header.php');
$icons_source = file_get_contents($root . '/src/includes/icons.php');
if (
    !is_string($layout_header_source)
    || !str_contains($layout_header_source, 'opng_icon(')
    || str_contains($layout_header_source, '🏠')
    || str_contains($layout_header_source, '🌙')
    || str_contains($layout_header_source, '🔒')
    || str_contains($layout_header_source, '🔑')
    || str_contains($layout_header_source, '🚪')
    || str_contains($layout_header_source, '🔐')
    || str_contains($layout_header_source, '📝')
    || str_contains($layout_header_source, '🔎')
    || str_contains($layout_header_source, 'ⓘ')
) {
    $failures[] = 'Header actions must use inline SVG icons instead of emoji (UX-08)';
}
if (
    !is_string($icons_source)
    || !str_contains($icons_source, 'aria-hidden="true"')
    || !str_contains($icons_source, 'focusable="false"')
    || !str_contains($icons_source, 'stroke="currentColor"')
) {
    $failures[] = 'Inline icons must be decorative, non-focusable and inherit the text color (UX-08)';
}
if (
    !is_string($dark_mode_script)
    || str_contains($dark_mode_script, '☀️')
    || str_contains($dark_mode_script, '🌙')
    || str_contains($dark_mode_script, 'themeToggle.textContent')
) {
    $failures[] = 'The theme toggle must swap SVG icons through CSS, not rewrite emoji text (UX-08)';
}

$catalog_dark_labels = [];
foreach (glob($root . '/src/assets/lang/*.json') ?: [] as $catalog_file) {
    $catalog = json_decode((string) file_get_contents($catalog_file), true);
    if (is_array($catalog)) {
        $catalog_dark_labels[] = (string) ($catalog['dark_mode'] ?? '');
        $catalog_dark_labels[] = (string) ($catalog['light_mode'] ?? '');
    }
}
if (
    $catalog_dark_labels === []
    || preg_match('/[\x{1F300}-\x{1FAFF}]/u', implode(' ', $catalog_dark_labels)) === 1
) {
    $failures[] = 'Theme labels must not depend on emoji to convey state (UX-08)';
}

$styles = file_get_contents($root . '/src/main.css');
if (
    !is_string($styles)
    || !str_contains($styles, '@media print')
    || !str_contains($styles, 'html.code-font-small .code-view pre')
    || !str_contains($styles, 'html.code-font-large .code-view pre')
    || !str_contains($styles, '#theme-toggle .theme-icon-light')
) {
    $failures[] = 'Print styles and code font-size classes are missing from the stylesheet (UX-10)';
}
$code_font_script = file_get_contents($root . '/src/assets/js/code-font-size.js');
if (
    !is_string($code_font_script)
    || !str_contains($code_font_script, 'localStorage')
    || !str_contains($code_font_script, 'code-font-')
    || !str_contains($code_font_script, 'classList')
) {
    $failures[] = 'The code font-size control must persist a CSS class without inline styles (UX-10)';
}
$view_source = file_get_contents($root . '/src/view.php');
if (
    !is_string($view_source)
    || !str_contains($view_source, 'code-font-controls')
    || !str_contains($view_source, 'code-font-size.js')
    || !str_contains($view_source, "'Paste created successfully' => 'paste_created'")
    || !str_contains($view_source, "'Paste updated successfully' => 'paste_updated'")
    || str_contains($view_source, '🗑️')
) {
    $failures[] = 'The view must expose the code font-size control, render creation/update confirmations and use SVG trash icons (UX-08/UX-10)';
}

$version_source = file_get_contents($root . '/src/includes/version.php');
$footer_layout = file_get_contents($root . '/src/includes/layout_footer.php');
if (
    !is_string($version_source)
    || !str_contains($version_source, "define('OPNG_VERSION'")
    || !is_string($footer_layout)
    || !str_contains($footer_layout, 'OPNG_VERSION')
    || !str_contains($footer_layout, 'https://emilio-devesa.github.io/opng/')
    || !str_contains($footer_layout, 'OPNG v')
    || str_contains($footer_layout, '>v0.8<')
) {
    $failures[] = 'The footer must render the centralized OPNG_VERSION constant';
}

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: {$failure}\n");
}
if ($failures !== []) {
    exit(1);
}

echo 'Frontend contracts passed: translation parity, global controls, catalog caching, no inline attributes, strict CSP, and local vendor license.' . PHP_EOL;
