<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/paste_form.php
// The editor for new entries, edits and replies. A rejected submission shows it
// again with everything that the author wrote except the password (UX-15).

require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/assets.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/entry_access.php';
require_once __DIR__ . '/error_messages.php';
require_once __DIR__ . '/paste_validation.php';

/**
 * Identify the version of an entry that an edit form was opened with, so that
 * two people cannot overwrite each other without noticing (ROB-35).
 *
 * @param array<string, mixed> $entry
 */
function entry_revision(array $entry): string
{
    $fields = [$entry['language'], $entry['topic'], $entry['text']];
    if ((int) $entry['depth'] === 0) {
        // Replies take these from the thread, and their form does not show them.
        array_push($fields, $entry['visibility'], $entry['expires_at'], $entry['protection_hash']);
    }

    return hash('sha256', serialize($fields));
}

/**
 * Form field that an error key refers to.
 */
function paste_form_error_field(string $error): string
{
    return match ($error) {
        'error_topic_required', 'error_topic_too_large' => 'input_topic',
        'error_language_required', 'error_invalid_language' => 'input_language',
        'error_empty_text', 'error_text_too_large' => 'input_text',
        'error_visibility_invalid', 'error_private_requires_login' => 'visibility',
        'error_expiry_invalid' => 'expiry',
        'error_protection_password' => 'protection_password',
        'captcha_incorrect' => 'captcha_answer',
        default => '',
    };
}

/**
 * @param list<string> $languages
 * @param array{
 *   mode?: 'create'|'edit'|'reply',
 *   id?: string,
 *   revision?: string,
 *   topic?: string,
 *   language?: string,
 *   text?: string,
 *   access?: bool,
 *   visibility?: string,
 *   expiry?: string,
 *   protected?: bool,
 *   remove_protection?: bool,
 *   retype_password?: bool
 * } $form
 */
function paste_form_render(array $languages, array $form = [], string $error = ''): void
{
    $mode = $form['mode'] ?? 'create';
    $editing = $mode === 'edit';
    $is_guest = !isset($_SESSION['user_id']);
    $text = $form['text'] ?? '';
    $rows = $text === '' ? 25 : min(max(substr_count($text, "\n") + 1, 10), 50);
    $visibility = $form['visibility'] ?? 'public';
    $expiry = $form['expiry'] ?? ($editing ? 'keep' : 'never');
    $retype = $form['retype_password'] ?? false;
    $expiries = ($editing ? ['keep' => 'expiry_keep'] : []) + entry_expiry_options();
    $error_field = paste_form_error_field($error);
    $asset_version = opng_asset_version();
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Descriptions of a field, including the error when it refers to it.
    $describe = static function (string $field, string $help = '') use ($error_field): string {
        $invalid = $field === $error_field;
        $ids = trim($help . ($invalid ? ' form-error' : ''));

        return ($ids === '' ? '' : ' aria-describedby="' . $ids . '"') . ($invalid ? ' aria-invalid="true"' : '');
    };
    ?>
    <form method="post" action="<?php echo $editing ? 'update.php' : 'submit.php'; ?>" class="editor-form">
        <?php echo csrf_input(), "\n"; ?>
        <?php if ($editing) : ?>
        <input type="hidden" name="input_ID" value="<?php echo $e($form['id'] ?? ''); ?>">
        <input type="hidden" name="revision" value="<?php echo $e($form['revision'] ?? ''); ?>">
        <?php elseif ($mode === 'reply') : ?>
        <input type="hidden" name="parent_id" value="<?php echo $e($form['id'] ?? ''); ?>">
        <?php endif; ?>

        <label for="input_topic" data-i18n="topic:">Topic:</label>
        <input id="input_topic" type="text" name="input_topic" maxlength="255" value="<?php echo $e($form['topic'] ?? ''); ?>"<?php echo $describe('input_topic'); ?> required>

        <label for="input_language" data-i18n="select_language:">Select language:</label>
        <select id="input_language" name="input_language"<?php echo $describe('input_language'); ?> required>
            <?php foreach ($languages as $language) : ?>
            <option value="<?php echo $e($language); ?>"<?php echo $language === ($form['language'] ?? '') ? ' selected' : ''; ?>><?php echo $e($language); ?></option>
            <?php endforeach; ?>
        </select>

        <label for="input_text" data-i18n="text">Enter your text here</label>
        <?php // Browsers drop the first line break of a textarea, so send one of ours. ?>
        <textarea id="input_text" name="input_text" rows="<?php echo $rows; ?>" cols="80" maxlength="1048576"<?php echo $describe('input_text'); ?> required><?php echo "\n", $e($text); ?></textarea>
        <div class="length-meter-row">
            <p class="form-help length-meter-quota" data-i18n="storage_quota_notice">Normal accounts can store up to 100 MiB across all pastes. Administrators are exempt.</p>
            <div class="length-meter" data-length-meter-for="input_text" data-max-bytes="1048576">
                <progress class="length-meter-bar" max="1048576" value="0" aria-label="Paste length" data-i18n-aria-label="length_meter_label"></progress>
                <span class="length-meter-text"><span class="length-meter-value">1.00</span> <span data-i18n="length_mb_remaining">MB remaining</span></span>
            </div>
        </div>

        <?php if ($form['access'] ?? true) : ?>
        <fieldset class="access-options">
            <legend data-i18n="access_options">Access and lifetime</legend>
            <div class="field-label-row">
                <label for="input_visibility" data-i18n="visibility_label">Visibility:</label>
                <button class="field-help-trigger" type="button" data-help-trigger aria-label="Visibility help" title="Visibility help" aria-expanded="false" aria-controls="visibility-help" data-i18n-aria-label="visibility_help_label" data-i18n-title="visibility_help_label"><?php echo opng_icon('info'); ?></button>
                <span id="visibility-help" class="field-help-tooltip" role="note" data-i18n="visibility_help">Unlisted entries are reachable only by link. Private entries are visible to their author and administrators.</span>
            </div>
            <select id="input_visibility" name="visibility"<?php echo $describe('visibility', 'visibility-help'); ?>>
                <?php foreach (entry_visibility_options() as $value => $label_key) : ?>
                    <?php
                    // Never drop a choice that was sent as private: the browser
                    // would select the first one, which is public.
                    if ($is_guest && $value === 'private' && $visibility !== 'private') {
                        continue;
                    }
                    ?>
                    <option value="<?php echo $value; ?>" data-i18n="<?php echo $label_key; ?>"<?php echo $value === $visibility ? ' selected' : ''; ?>><?php echo ucfirst($value); ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($is_guest) : ?>
            <p class="form-help field-note">
                <span data-i18n="error_private_requires_login">Sign in to create a private paste.</span>
                <a href="auth/login.php" target="_blank" rel="noopener" data-i18n="sign_in_new_tab">Sign in (new tab)</a>
            </p>
            <?php endif; ?>

            <label for="input_expiry" data-i18n="expiry_label">Expires:</label>
            <select id="input_expiry" name="expiry"<?php echo $describe('expiry', 'expiry-note'); ?>>
                <?php foreach ($expiries as $value => $label_key) : ?>
                <option value="<?php echo $value; ?>" data-i18n="<?php echo $label_key; ?>"<?php echo $value === $expiry ? ' selected' : ''; ?>><?php echo ucfirst($value); ?></option>
                <?php endforeach; ?>
            </select>
            <?php entry_expiry_note_render('expiry-note'); ?>

            <div class="field-label-row">
                <?php if ($editing) : ?>
                <label for="input_protection_password" data-i18n="protection_password_replace_label">New protection password (optional):</label>
                <?php else : ?>
                <label for="input_protection_password" data-i18n="protection_password_label">Password protection (optional):</label>
                <?php endif; ?>
                <button class="field-help-trigger" type="button" data-help-trigger aria-label="Password protection help" title="Password protection help" aria-expanded="false" aria-controls="protection-password-help" data-i18n-aria-label="protection_password_help_label" data-i18n-title="protection_password_help_label"><?php echo opng_icon('info'); ?></button>
                <?php if ($editing) : ?>
                <span id="protection-password-help" class="field-help-tooltip" role="note" data-i18n="protection_password_keep_help">Leave blank to keep the current protection. Changing it applies to every reply in the thread.</span>
                <?php else : ?>
                <span id="protection-password-help" class="field-help-tooltip" role="note" data-i18n="protection_password_help">Minimum 4 characters. Replies inherit this protection automatically.</span>
                <?php endif; ?>
            </div>
            <input id="input_protection_password" type="password" name="protection_password" maxlength="72" autocomplete="new-password"<?php echo $describe('protection_password', 'protection-password-help' . ($retype ? ' retype-password' : '')), $retype ? ' required' : ''; ?>>
            <?php if ($retype) : ?>
            <p id="retype-password" class="form-help field-note" data-i18n="protection_password_retype">Type the password again. It is not kept when the entry is not saved.</p>
            <?php endif; ?>
            <?php
            // The hidden value tells a later rejection that there is a password.
            if ($form['protected'] ?? false) :
                ?>
            <input type="hidden" name="remove_protection" value="no">
            <label class="confirm-check">
                <input type="checkbox" name="remove_protection" value="yes"<?php echo $form['remove_protection'] ?? false ? ' checked' : ''; ?>>
                <span data-i18n="protection_remove">Remove password protection</span>
            </label>
            <?php endif; ?>
        </fieldset>
        <?php else : ?>
        <p class="form-help" data-i18n="reply_inherits_access">Replies inherit the thread's visibility, expiry and password protection.</p>
        <?php endif; ?>

        <?php
        if ($is_guest && !$editing) {
            // Without JavaScript the challenge links leave the page and come
            // back; submit.php only answers to a form, so return to the editor.
            $directory = preg_replace('#[^/]*\z#', '', (string) strtok($_SERVER['REQUEST_URI'] ?? '/', '?'));
            captcha_render(
                'auth/captcha.php',
                $error_field === 'captcha_answer' ? 'form-error' : null,
                $directory . ($mode === 'reply'
                    ? 'view.php?tab=reply&id=' . urlencode($form['id'] ?? '')
                    : 'pastebin.php')
            );
        }
        ?>
        <button type="submit" data-i18n="<?php echo $editing ? 'save' : 'submit'; ?>"><?php echo $editing ? 'Save changes' : 'Submit'; ?></button>
    </form>
    <script src="assets/js/length-meter.js?v=<?php echo $asset_version; ?>" defer></script>
    <script src="assets/js/field-help.js?v=<?php echo $asset_version; ?>" defer></script>
    <?php if ($is_guest && !$editing) : ?>
    <script src="assets/js/refresh-captcha.js?v=<?php echo $asset_version; ?>" defer></script>
    <?php endif;
}

/**
 * Show the editor again with what was sent and why it was not saved.
 *
 * Everything comes from the request, so it works at any point: with an expired
 * session, without a database or when the entry no longer exists.
 *
 * @param array<string, mixed>|null $stored version saved by somebody else meanwhile
 */
function paste_form_reject(string $error, ?array $stored = null): never
{
    if ($_POST === []) {
        // PHP discards a request larger than post_max_size, so there is nothing
        // to show again; the text is still in the previous page.
        opng_error_redirect((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 ? 'error_text_too_large' : $error);
    }

    $sent = static fn (string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    $mode = match (true) {
        isset($_POST['input_ID']) => 'edit',
        isset($_POST['parent_id']) => 'reply',
        default => 'create',
    };
    $form = [
        'mode' => $mode,
        'id' => $sent($mode === 'edit' ? 'input_ID' : 'parent_id'),
        'revision' => $stored === null ? $sent('revision') : entry_revision($stored),
        'topic' => $sent('input_topic'),
        'language' => $sent('input_language'),
        'text' => $sent('input_text'),
        'access' => $mode === 'create' || isset($_POST['visibility']),
        'visibility' => $sent('visibility'),
        'expiry' => $sent('expiry'),
        'protected' => isset($_POST['remove_protection']),
        'remove_protection' => $sent('remove_protection') === 'yes',
        'retype_password' => $sent('protection_password') !== '',
    ];
    try {
        $languages = array_keys(load_rules());
    } catch (RuntimeException) {
        $languages = [$form['language']];
    }

    [$page_title_i18n, $page_title] = match ($mode) {
        'edit' => ['edit:', 'Edit:'],
        'reply' => ['reply:', 'Reply (new paste):'],
        default => ['create_new', 'Create New Entry'],
    };
    http_response_code(opng_error_status($error));
    $base = '';
    require __DIR__ . '/layout_header.php';
    ?>
    <h1 data-i18n="<?php echo $page_title_i18n; ?>"><?php echo $page_title; ?></h1>
    <p class="form-error" id="form-error" role="alert" data-i18n="<?php echo opng_error_key($error); ?>"><?php echo htmlspecialchars(opng_error_text($error), ENT_QUOTES, 'UTF-8'); ?></p>
    <?php // What the author has to do first, without leaving the text. ?>
    <?php if ($error === 'error_sign_in_to_edit') : ?>
    <p class="form-help"><a href="auth/login.php" target="_blank" rel="noopener" data-i18n="sign_in_new_tab">Sign in (new tab)</a></p>
    <?php elseif ($error === 'error_protection_required') : ?>
    <p class="form-help"><a href="unlock.php?id=<?php echo urlencode($form['id']); ?>" target="_blank" rel="noopener" data-i18n="unlock_new_tab">Unlock (new tab)</a></p>
    <?php endif; ?>
    <?php paste_form_render($languages, $form, $error); ?>
    <?php if ($stored !== null) : ?>
    <section class="box" aria-labelledby="stored-version">
        <h2 id="stored-version" data-i18n="stored_version">Stored version</h2>
        <dl class="paste-meta">
            <div><dt data-i18n="topic:">Topic:</dt><dd><?php echo htmlspecialchars((string) $stored['topic'], ENT_QUOTES, 'UTF-8'); ?></dd></div>
            <div><dt data-i18n="language:">Language:</dt><dd><?php echo htmlspecialchars((string) $stored['language'], ENT_QUOTES, 'UTF-8'); ?></dd></div>
            <div><dt data-i18n="visibility_label">Visibility:</dt><dd data-i18n="visibility_<?php echo $stored['visibility']; ?>"><?php echo ucfirst((string) $stored['visibility']); ?></dd></div>
        </dl>
        <div class="code-view no-line-numbers">
            <pre class="code-content" tabindex="0" role="group" aria-labelledby="stored-version"><code><?php echo htmlspecialchars((string) $stored['text'], ENT_QUOTES, 'UTF-8'); ?></code></pre>
        </div>
    </section>
    <?php endif; ?>
    <?php
    require __DIR__ . '/layout_footer.php';
    exit;
}
