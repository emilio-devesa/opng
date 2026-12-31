<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/public_url.php
// Canonical public URL and request-host validation (SEC-27).
//
// Password-reset links must never be derived from the client-supplied Host
// header. OPNG_PUBLIC_URL is the only source of the canonical base URL, and
// reset requests are accepted only when the request Host matches that URL or
// one of the explicit OPNG_TRUSTED_HOSTS entries.

/**
 * Whether a value is a usable absolute http(s) public URL.
 */
function opng_public_url_valid(mixed $url): bool
{
    if (!is_string($url)) {
        return false;
    }

    $url = rtrim(trim($url), '/');
    if ($url === '' || preg_match('/[\r\n]/', $url) === 1) {
        return false;
    }

    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }

    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    $host = parse_url($url, PHP_URL_HOST);

    return in_array($scheme, ['http', 'https'], true)
        && is_string($host)
        && $host !== '';
}

/**
 * Validated OPNG_PUBLIC_URL without a trailing slash, or null when missing or
 * invalid. Only absolute http(s) URLs are accepted.
 */
function opng_public_url(): ?string
{
    $configured = getenv('OPNG_PUBLIC_URL');
    if (!is_string($configured) || !opng_public_url_valid($configured)) {
        return null;
    }

    return rtrim(trim($configured), '/');
}

/**
 * Normalize a host[:port] value for exact comparison. Rejects CR/LF, paths,
 * credentials and malformed ports. Returns null for any invalid value.
 */
function opng_normalize_host(?string $host): ?string
{
    if ($host === null) {
        return null;
    }

    $host = trim($host);
    if ($host === '' || preg_match('/[\r\n\/\\\\@?#]/', $host) === 1) {
        return null;
    }

    if (preg_match('/\A(\[[0-9A-Fa-f:]+\]|[A-Za-z0-9._-]+)(?::([0-9]{1,5}))?\z/', $host, $matches) !== 1) {
        return null;
    }

    $name = strtolower($matches[1]);
    $port = $matches[2] ?? '';
    if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
        return null;
    }

    return $port === '' ? $name : $name . ':' . $port;
}

/**
 * Host[:port] of OPNG_PUBLIC_URL, normalized for comparison.
 */
function opng_public_url_host(): ?string
{
    $url = opng_public_url();
    if ($url === null) {
        return null;
    }

    $host = parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);
    if (!is_string($host) || $host === '') {
        return null;
    }

    return opng_normalize_host($host . (is_int($port) ? ':' . $port : ''));
}

/**
 * Exact hosts accepted for password-reset requests: the OPNG_PUBLIC_URL host
 * plus any comma-separated OPNG_TRUSTED_HOSTS entries.
 *
 * @return list<string>
 */
function opng_trusted_hosts(): array
{
    $hosts = [];
    $canonical = opng_public_url_host();
    if ($canonical !== null) {
        $hosts[] = $canonical;
    }

    $configured = getenv('OPNG_TRUSTED_HOSTS');
    if (is_string($configured) && trim($configured) !== '') {
        foreach (explode(',', $configured) as $candidate) {
            $normalized = opng_normalize_host($candidate);
            if ($normalized !== null) {
                $hosts[] = $normalized;
            }
        }
    }

    return array_values(array_unique($hosts));
}

/**
 * Whether the current request Host matches OPNG_PUBLIC_URL or an explicitly
 * trusted host. Missing or malformed hosts are rejected.
 */
function opng_request_host_allowed(): bool
{
    $request = $_SERVER['HTTP_HOST'] ?? null;
    $request_host = is_string($request) ? opng_normalize_host($request) : null;
    if ($request_host === null) {
        return false;
    }

    return in_array($request_host, opng_trusted_hosts(), true);
}
