<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/entry_access.php
// Visibility, expiry and password protection for entries (10.5).
//
// Rules:
//   public    Listed and readable by anyone with the link.
//   unlisted  Readable by anyone with the link, never listed.
//   private   Readable only by the author and administrators.
//
// A protected entry additionally requires its password. Unlocking is stored in
// the session for the whole thread (root id) for a short period, so replies do
// not ask again. Replies inherit the parent's visibility, absolute expiry and
// protection hash; a reply can therefore never make a private thread public.

require_once __DIR__ . '/instrumentation.php';

const OPNG_ENTRY_VISIBILITIES = ['public', 'unlisted', 'private'];
const OPNG_ENTRY_UNLOCK_TTL = 1800;

/**
 * Defaults apply to absent fields only. A malformed field must never
 * silently turn a protected, private or expiring paste into a public one.
 * @param array<string, mixed> $input
 * @return array{visibility:string, expiry:string, password:string, remove:bool}|string error key on failure
 */
function entry_access_input(array $input, bool $editing = false): array|string
{
    $fields = $input + ['visibility' => 'public', 'expiry' => $editing ? 'keep' : 'never', 'protection_password' => ''];
    if (!is_string($fields['visibility']) || !entry_visibility_valid($fields['visibility'])) {
        return 'error_visibility_invalid';
    }
    if (
        !is_string($fields['expiry'])
        || (!isset(entry_expiry_options()[$fields['expiry']]) && !($editing && $fields['expiry'] === 'keep'))
    ) {
        return 'error_expiry_invalid';
    }
    $password = $fields['protection_password'];
    if (!is_string($password) || str_contains($password, "\0") || entry_protection_error($password) !== null) {
        return 'error_protection_password';
    }
    $remove = $input['remove_protection'] ?? 'no';
    if (!in_array($remove, ['yes', 'no'], true) || ($remove === 'yes' && $password !== '')) {
        return 'error_protection_password';
    }
    return ['visibility' => $fields['visibility'], 'expiry' => $fields['expiry'], 'password' => $password, 'remove' => $remove === 'yes'];
}

/**
 * Whether a visibility value is accepted by the schema.
 */
function entry_visibility_valid(mixed $visibility): bool
{
    return is_string($visibility) && in_array($visibility, OPNG_ENTRY_VISIBILITIES, true);
}

/**
 * Visibility choices offered by the create/edit forms.
 *
 * @return array<string, string> value => translation key
 */
function entry_visibility_options(): array
{
    return [
        'public' => 'visibility_public',
        'unlisted' => 'visibility_unlisted',
        'private' => 'visibility_private',
    ];
}

/**
 * Expiry choices offered by the create/edit forms.
 *
 * @return array<string, string> value => translation key
 */
function entry_expiry_options(): array
{
    return [
        'never' => 'expiry_never',
        '1h' => 'expiry_1h',
        '1d' => 'expiry_1d',
        '7d' => 'expiry_7d',
        '30d' => 'expiry_30d',
    ];
}

/**
 * Convert an expiry option to an absolute MySQL datetime, or null for "never".
 */
function entry_expiry_from_option(mixed $option, ?int $now = null): ?string
{
    if (!is_string($option) || !array_key_exists($option, entry_expiry_options())) {
        return null;
    }

    $seconds = match ($option) {
        '1h' => 3600,
        '1d' => 86400,
        '7d' => 604800,
        '30d' => 2592000,
        default => null,
    };
    if ($seconds === null) {
        return null;
    }

    return gmdate('Y-m-d H:i:s', ($now ?? time()) + $seconds);
}

/**
 * Days that an expired thread stays stored before tools/trash_purge.php deletes
 * it. Null keeps it for ever, which is the default (SEC-40).
 */
function expired_retention_days(): ?int
{
    $value = filter_var(getenv('OPNG_EXPIRED_RETENTION_DAYS'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 3650],
    ]);

    return $value === false ? null : $value;
}

/**
 * Tell the author what happens to the text after it expires.
 */
function entry_expiry_note_render(string $id): void
{
    $days = expired_retention_days();
    echo '<p id="' . $id . '" class="form-help field-note">';
    if ($days === null) {
        echo '<span data-i18n="expiry_note_kept">'
            . 'Once it expires nobody can open the entry, but its text stays stored on the server.</span>';
    } else {
        echo '<span data-i18n="expiry_note_deleted">'
            . 'Once it expires nobody can open the entry. Days until its text is deleted from the server:</span> '
            . $days;
    }
    echo '</p>';
}

/**
 * @param array<string, mixed> $entry
 */
function entry_is_deleted(array $entry): bool
{
    return is_string($entry['deleted_at'] ?? null) && $entry['deleted_at'] !== '';
}

/**
 * @param array<string, mixed> $entry
 */
function entry_is_expired(array $entry, ?int $now = null): bool
{
    $expiresAt = $entry['expires_at'] ?? null;
    if (!is_string($expiresAt) || $expiresAt === '') {
        return false;
    }

    try {
        return (new DateTimeImmutable($expiresAt, new DateTimeZone('UTC')))->getTimestamp() <= ($now ?? time());
    } catch (Exception) {
        return true;
    }
}

/**
 * SQL predicate for entries that may appear in the public listing.
 */
function entry_public_filter_sql(string $alias = 'entries'): string
{
    if (preg_match('/\A[a-z_][a-z0-9_]*\z/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid entry table alias.');
    }

    return "{$alias}.deleted_at IS NULL"
        . " AND ({$alias}.expires_at IS NULL OR {$alias}.expires_at > UTC_TIMESTAMP())"
        . " AND {$alias}.visibility = 'public'";
}

/**
 * SQL predicate for the listing as seen by the current viewer.
 *
 * Guests see public entries only. Signed-in users also see their own private
 * entries, while administrators see every visibility. Unlisted entries stay
 * out of the listing for everyone except administrators; they remain reachable
 * by link. Deleted and expired entries never appear.
 *
 * @return array{sql: string, params: list<int>}
 */
function entry_listing_filter_sql(string $alias, ?int $user_id, string $role): array
{
    if (preg_match('/\A[a-z_][a-z0-9_]*\z/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid entry table alias.');
    }

    $sql = "{$alias}.deleted_at IS NULL"
        . " AND ({$alias}.expires_at IS NULL OR {$alias}.expires_at > UTC_TIMESTAMP())";

    if ($role === 'admin' && $user_id !== null) {
        return ['sql' => $sql, 'params' => []];
    }

    if ($role === 'user' && $user_id !== null) {
        return [
            'sql' => $sql
                . " AND ({$alias}.visibility = 'public'"
                . " OR ({$alias}.visibility = 'private' AND {$alias}.user_id = ?))",
            'params' => [$user_id],
        ];
    }

    return ['sql' => $sql . " AND {$alias}.visibility = 'public'", 'params' => []];
}

/**
 * SQL predicate for the entries of a thread that the viewer could open by
 * link: the same rule as entry_visibility_allows() (SEC-47).
 *
 * @return array{sql: string, params: list<int>}
 */
function entry_reachable_filter_sql(string $alias, ?int $user_id, string $role): array
{
    if (preg_match('/\A[a-z_][a-z0-9_]*\z/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid entry table alias.');
    }

    $sql = "{$alias}.deleted_at IS NULL"
        . " AND ({$alias}.expires_at IS NULL OR {$alias}.expires_at > UTC_TIMESTAMP())";
    if ($role === 'admin') {
        return ['sql' => $sql, 'params' => []];
    }
    if ($user_id !== null) {
        return [
            'sql' => $sql . " AND ({$alias}.visibility <> 'private' OR {$alias}.user_id = ?)",
            'params' => [$user_id],
        ];
    }

    return ['sql' => $sql . " AND {$alias}.visibility <> 'private'", 'params' => []];
}

/**
 * SQL predicate for API detail. A read token does not unlock a paste.
 */
function entry_api_content_filter_sql(): string
{
    return entry_public_filter_sql('entries') . ' AND entries.protection_hash IS NULL';
}

/**
 * Whether the account may see this entry at all (before the password check).
 *
 * @param array<string, mixed> $entry
 */
function entry_visibility_allows(array $entry, ?int $userId, string $role): bool
{
    if ($role === 'admin') {
        return true;
    }
    $ownerId = isset($entry['user_id'])
        ? (int) $entry['user_id']
        : null;
    if ($userId !== null && $ownerId !== null && $userId === $ownerId) {
        return true;
    }

    return ($entry['visibility'] ?? 'public') !== 'private';
}

/**
 * @param array<string, mixed> $entry
 */
function entry_requires_unlock(array $entry): bool
{
    return is_string($entry['protection_hash'] ?? null) && $entry['protection_hash'] !== '';
}

/**
 * Root id used as the unlock key for a thread.
 *
 * @param array<string, mixed> $entry
 */
function entry_thread_root_id(array $entry): string
{
    $root = $entry['root_id'] ?? null;
    if (is_string($root) && $root !== '') {
        return $root;
    }

    return (string) ($entry['id'] ?? '');
}

/**
 * Rate-limit key for password attempts against a thread. The budget is shared
 * by every entry in the thread because a successful unlock reveals the whole
 * thread (SEC-29).
 */
function entry_unlock_rate_limit_key(string $rootId, string $client): string
{
    return $rootId . '|' . $client;
}

/**
 * Whether the current session already unlocked this thread.
 */
function entry_is_unlocked(string $rootId): bool
{
    $unlocked = $_SESSION['opng_unlocked'] ?? null;
    if (!is_array($unlocked) || !isset($unlocked[$rootId]) || !is_int($unlocked[$rootId])) {
        return false;
    }

    if ($unlocked[$rootId] < time()) {
        unset($_SESSION['opng_unlocked'][$rootId]);
        return false;
    }

    return true;
}

function entry_mark_unlocked(string $rootId): void
{
    if (!isset($_SESSION['opng_unlocked']) || !is_array($_SESSION['opng_unlocked'])) {
        $_SESSION['opng_unlocked'] = [];
    }
    $_SESSION['opng_unlocked'][$rootId] = time() + OPNG_ENTRY_UNLOCK_TTL;
}

function entry_clear_unlocked(): void
{
    unset($_SESSION['opng_unlocked']);
}

/**
 * Combined access decision for a loaded entry.
 *
 * @param array<string, mixed> $entry
 */
function entry_can_view(array $entry, ?int $userId, string $role): bool
{
    if (entry_is_deleted($entry) || entry_is_expired($entry)) {
        return false;
    }
    if (!entry_visibility_allows($entry, $userId, $role)) {
        return false;
    }
    if (entry_requires_unlock($entry) && !entry_is_unlocked(entry_thread_root_id($entry))) {
        return false;
    }

    return true;
}

/**
 * Values a reply must copy from its parent.
 *
 * @param array<string, mixed> $parent
 * @return array{visibility: string, expires_at: string|null, protection_hash: string|null}
 */
function entry_reply_inherited_fields(array $parent): array
{
    return [
        'visibility' => entry_visibility_valid($parent['visibility'] ?? null)
            ? (string) $parent['visibility']
            : 'public',
        'expires_at' => is_string($parent['expires_at'] ?? null) && $parent['expires_at'] !== ''
            ? $parent['expires_at']
            : null,
        'protection_hash' => is_string($parent['protection_hash'] ?? null) && $parent['protection_hash'] !== ''
            ? $parent['protection_hash']
            : null,
    ];
}

/**
 * Validate a protection password. An empty value means "no password".
 */
function entry_protection_error(?string $password): ?string
{
    if ($password === null || $password === '') {
        return null;
    }
    if (strlen($password) < 4) {
        return 'error_protection_password';
    }
    if (strlen($password) > 72) {
        return 'error_protection_password';
    }

    return null;
}

function entry_protection_hash(string $password): string
{
    // Argon2id is the preferred algorithm (10.5); PASSWORD_DEFAULT keeps older
    // PHP builds working, and password_verify() reads the stored algorithm.
    $argon2id = defined('PASSWORD_ARGON2ID');
    $algorithm = $argon2id ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    opng_instrument_event('protection_hash', [
        'algorithm' => $argon2id ? 'argon2id' : 'default',
        'password_bytes' => strlen($password),
    ]);

    return password_hash($password, $algorithm);
}

function entry_protection_verify(string $password, string $hash): bool
{
    return $hash !== '' && password_verify($password, $hash);
}
