<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/public_url.php';

function password_reset_simulation_enabled(): bool
{
    if (getenv('OPNG_DEV_RESET') !== '1') {
        return false;
    }

    $remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
    $request_host = $_SERVER['HTTP_HOST'] ?? '';
    if (!is_string($remote_addr) || !is_string($request_host)) {
        return false;
    }

    $host = parse_url('http://' . $request_host, PHP_URL_HOST);

    return in_array($remote_addr, ['127.0.0.1', '::1'], true)
        && is_string($host)
        && in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
}

function password_reset_token_hash(string $token): ?string
{
    if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        return null;
    }

    return hash('sha256', $token);
}

/**
 * Whether this installation can deliver a reset link to the account owner.
 * Real delivery requires a canonical OPNG_PUBLIC_URL and a request Host that
 * matches it (or an OPNG_TRUSTED_HOSTS entry), so a forged Host header cannot
 * redirect the link. The local development simulation counts as available
 * because it renders the link on localhost only.
 */
function password_reset_available(): bool
{
    if (password_reset_simulation_enabled()) {
        return true;
    }

    return opng_public_url() !== null
        && opng_request_host_allowed()
        && opng_mail_is_deliverable()
        && opng_mail_validate_config() === [];
}

/**
 * Absolute base URL used in recovery mail. OPNG_PUBLIC_URL is authoritative
 * and is never derived from the request Host. Returns null when it is missing
 * or invalid.
 */
function password_reset_public_base_url(): ?string
{
    return opng_public_url();
}

/**
 * Build the absolute reset link for one clear token, or null when no canonical
 * public URL is configured.
 */
function password_reset_link(string $token): ?string
{
    $base = password_reset_public_base_url();
    if ($base === null) {
        return null;
    }

    return $base . '/auth/reset_password.php?token=' . rawurlencode($token);
}
const OPNG_RESET_SESSION_TTL = 600;

/**
 * Store the validated token hash for the current browser session.
 */
function password_reset_session_store(string $token_hash): void
{
    $_SESSION['opng_reset'] = [
        'token_hash' => $token_hash,
        'expires' => time() + OPNG_RESET_SESSION_TTL,
    ];
}

/**
 * @return array{token_hash: string, expires: int}|null
 */
function password_reset_session_get(): ?array
{
    $reset = $_SESSION['opng_reset'] ?? null;
    if (!is_array($reset)) {
        return null;
    }

    $token_hash = $reset['token_hash'] ?? null;
    $expires = $reset['expires'] ?? null;
    if (!is_string($token_hash) || !is_int($expires) || $expires < time()) {
        password_reset_session_clear();
        return null;
    }

    return ['token_hash' => $token_hash, 'expires' => $expires];
}

function password_reset_session_clear(): void
{
    unset($_SESSION['opng_reset']);
}
