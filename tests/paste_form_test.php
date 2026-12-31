<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// The shared editor: what it renders for new entries, edits, replies and
// rejected submissions (UX-15, ROB-35).
session_save_path(sys_get_temp_dir());
session_start(['use_cookies' => false, 'cache_limiter' => '']);

$root = dirname(__DIR__);
require $root . '/src/includes/paste_form.php';

function form_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

/**
 * @param array<string, mixed> $form
 */
function form_document(array $form = [], string $error = ''): DOMXPath
{
    ob_start();
    paste_form_render(['Plaintext', 'Python'], $form, $error);
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><body><p id="form-error"></p>' . ob_get_clean());

    return new DOMXPath($document);
}

function form_value(DOMXPath $page, string $query): string
{
    return (string) $page->evaluate("string({$query})");
}

$forms = [
    'guest' => [[], null],
    'user' => [[], 7],
    'edit' => [['mode' => 'edit', 'id' => 'abc', 'revision' => 'r1', 'visibility' => 'unlisted', 'protected' => true], 7],
    'edit reply' => [['mode' => 'edit', 'id' => 'abc', 'revision' => 'r1', 'access' => false], 7],
    'reply' => [['mode' => 'reply', 'id' => 'abc', 'access' => false], null],
    'rejected' => [['visibility' => 'private', 'expiry' => '1w', 'retype_password' => true], null],
];
foreach ($forms as $name => [$form, $user_id]) {
    $_SESSION['user_id'] = $user_id;
    $page = form_document($form, $name === 'rejected' ? 'error_protection_password' : '');
    $ids = [];
    foreach ($page->query('//*[@id]') as $element) {
        $ids[] = $element->getAttribute('id');
    }
    $references = [];
    foreach ($page->query('//@for | //@aria-controls | //@aria-describedby | //@data-length-meter-for') as $reference) {
        array_push($references, ...explode(' ', $reference->nodeValue));
    }
    form_assert($ids === array_unique($ids), "{$name}: every id is unique");
    form_assert(array_diff($references, $ids) === [], "{$name}: labels, help and errors point to elements that exist");
    $fields = $page->query('//input[not(@type="hidden" or @type="checkbox")] | //select | //textarea');
    foreach ($fields as $field) {
        form_assert(
            $page->query('//label[@for="' . $field->getAttribute('id') . '"]')->length === 1,
            "{$name}: {$field->getAttribute('name')} has a label"
        );
    }
    $target = str_starts_with($name, 'edit') ? 'update.php' : 'submit.php';
    form_assert(form_value($page, '//form/@action') === $target, "{$name}: posts to {$target}");
    form_assert(form_value($page, '//input[@name="csrf_token"]/@value') === csrf_token(), "{$name}: carries the CSRF token");
    // submit.php asks guests, and only them, for a CAPTCHA (ROB-24).
    $captcha = $page->query('//input[@name="captcha_answer"]')->length;
    form_assert($captcha === ($user_id === null ? 1 : 0), "{$name}: shows the CAPTCHA only to guests");
    form_assert(
        $page->query('//script[contains(@src, "refresh-captcha.js?v=")]')->length === $captcha
            && $page->query('//script[contains(@src, "length-meter.js?v=")]')->length === 1
            && $page->query('//script[contains(@src, "field-help.js?v=")]')->length === 1,
        "{$name}: loads the scripts of its fields"
    );
    form_assert(
        ($page->query('//select[@name="visibility"]')->length === 1) === ($form['access'] ?? true)
            && ($page->query('//*[@data-i18n="reply_inherits_access"]')->length === 0) === ($form['access'] ?? true),
        "{$name}: offers the access options only where they can be chosen"
    );
}

$_SESSION['user_id'] = 7;
$page = form_document($forms['edit'][0]);
form_assert(
    form_value($page, '//input[@name="input_ID"]/@value') === 'abc'
        && form_value($page, '//input[@name="revision"]/@value') === 'r1'
        && form_value($page, '//select[@name="visibility"]/option[@selected]/@value') === 'unlisted'
        && form_value($page, '//select[@name="expiry"]/option[@selected]/@value') === 'keep',
    'an edit starts from the stored values and keeps the expiry'
);
form_assert(
    form_value($page, '//input[@name="remove_protection"][1]/@value') === 'no'
        && $page->query('//input[@name="remove_protection"][@type="checkbox"][not(@checked)]')->length === 1,
    'the protection stays unless its box is ticked'
);

// A visitor who asked for a private entry must not end up with a public one.
$_SESSION['user_id'] = null;
$page = form_document($forms['rejected'][0], 'error_private_requires_login');
form_assert(
    form_value($page, '//select[@name="visibility"]/option[@selected]/@value') === 'private'
        && form_value($page, '//select[@name="visibility"]/@aria-invalid') === 'true'
        && str_contains(form_value($page, '//select[@name="visibility"]/@aria-describedby'), 'form-error'),
    'a rejected private entry stays private and its error is announced with the field'
);
form_assert(
    form_value($page, '//input[@name="protection_password"]/@value') === ''
        && $page->query('//input[@name="protection_password"][@required]')->length === 1,
    'the password is not sent back, and the entry cannot be published without it by mistake'
);
$page = form_document();
form_assert(
    $page->query('//option[@value="private"]')->length === 0
        && form_value($page, '//a[@data-i18n="sign_in_new_tab"]/@href') === 'auth/login.php',
    'guests are not offered private entries, but a link to sign in'
);

foreach (["  indented\n", "\nstarts with a line break", "</textarea><script>&amp;"] as $text) {
    ob_start();
    paste_form_render(['Plaintext'], ['text' => $text]);
    preg_match('#<textarea[^>]*>(.*)</textarea>#sU', (string) ob_get_clean(), $match);
    // Browsers ignore one line break right after the opening tag.
    form_assert(
        html_entity_decode((string) preg_replace('/\A\n/', '', $match[1]), ENT_QUOTES, 'UTF-8') === $text,
        'the editor returns the exact text: ' . json_encode($text)
    );
}

$entry = [
    'language' => 'Python', 'topic' => 't', 'text' => 'x', 'depth' => 0,
    'visibility' => 'public', 'expires_at' => null, 'protection_hash' => null,
];
$reply = ['depth' => 1] + $entry;
foreach (['language' => 'C', 'topic' => 'u', 'text' => 'y'] as $field => $value) {
    form_assert(
        entry_revision([$field => $value] + $entry) !== entry_revision($entry)
            && entry_revision([$field => $value] + $reply) !== entry_revision($reply),
        "a different {$field} is a different revision"
    );
}
foreach (['visibility' => 'private', 'expires_at' => '2030-01-01 00:00:00', 'protection_hash' => 'h'] as $field => $value) {
    form_assert(
        entry_revision([$field => $value] + $entry) !== entry_revision($entry)
            && entry_revision([$field => $value] + $reply) === entry_revision($reply),
        "a different {$field} is a different revision of the thread, not of its replies"
    );
}

echo "Paste form tests passed.\n";
