<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/ratelimit.php
// Persistent rate limiting in MySQL (S5/R8).
//
// The session counter in login.php can be bypassed by deleting the cookie, so
// we also keep a counter per IP (and per IP+account for login) in the
// `rate_limits` table. The key is stored hashed: neither IPs nor emails are
// kept in plain text.
//
// Usage:
//   $result = rate_limit_hit($db, 'login', rate_limit_client() . '|' . $email, 5, 600);
//   if ($result === RateLimitResult::Limited) { ... }      // 429
//   if ($result === RateLimitResult::Unavailable) { ... }  // 503
//
// `$limit` is the maximum number of attempts allowed within `$window`
// seconds. The result distinguishes a breached limit (`Limited`) from a database
// failure (`Unavailable`): a MySQL outage is never reported to the user as
// "too many attempts" (M14). Both cases deny the action (fail-closed) and log
// the error.

require_once __DIR__ . '/hashing.php';

enum RateLimitResult
{
    case Allowed;
    case Limited;
    case Unavailable;
}

/**
 * Parse OPNG_TRUSTED_PROXIES (comma-separated IPs or CIDR ranges).
 *
 * @return list<string>
 */
function trusted_proxy_ranges(): array
{
    $raw = getenv('OPNG_TRUSTED_PROXIES');
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    $ranges = [];
    foreach (explode(',', $raw) as $entry) {
        $entry = trim($entry);
        if ($entry === '') {
            continue;
        }

        if (str_contains($entry, '/')) {
            [$subnet, $bits] = explode('/', $entry, 2);
            if (
                filter_var($subnet, FILTER_VALIDATE_IP) !== false
                && ctype_digit($bits)
                && (int) $bits <= (strlen((string) inet_pton($subnet)) * 8)
            ) {
                $ranges[] = $subnet . '/' . $bits;
            }
            continue;
        }

        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            $ranges[] = $entry;
        }
    }

    return $ranges;
}

/**
 * @param list<string> $ranges
 */
function ip_in_ranges(string $ip, array $ranges): bool
{
    $ip_binary = ip_binary($ip);
    if ($ip_binary === null) {
        return false;
    }

    foreach ($ranges as $range) {
        [$subnet, $bits] = explode('/', $range, 2) + [1 => null];
        $subnet_binary = ip_binary($subnet);
        if ($subnet_binary === null || strlen($ip_binary) !== strlen($subnet_binary)) {
            continue;
        }

        // A mapped subnet (::ffff:192.0.2.0/120) counts its 96 prefix bits.
        $mapped = strlen($subnet_binary) === 4 && str_contains($subnet, ':');
        $bits = $bits === null ? strlen($subnet_binary) * 8 : (int) $bits - ($mapped ? 96 : 0);
        if ($bits < 0) {
            continue;
        }
        $whole_bytes = intdiv($bits, 8);
        $remaining_bits = $bits % 8;

        if ($whole_bytes > 0 && substr($ip_binary, 0, $whole_bytes) !== substr($subnet_binary, 0, $whole_bytes)) {
            continue;
        }
        if ($remaining_bits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining_bits)) & 0xFF;
        if (
            (ord($ip_binary[$whole_bytes]) & $mask)
            === (ord($subnet_binary[$whole_bytes]) & $mask)
        ) {
            return true;
        }
    }

    return false;
}

/**
 * Binary form of an address, so different spellings of it compare equal.
 * An IPv4 client that reaches a dual-stack socket (::ffff:192.0.2.1) is IPv4.
 */
function ip_binary(string $ip): ?string
{
    $binary = @inet_pton($ip);
    if ($binary === false) {
        return null;
    }

    return str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff") ? substr($binary, 12) : $binary;
}

/**
 * Rate-limit key for the client address.
 *
 * One IPv6 customer controls at least a /64, so all its addresses share a
 * budget; otherwise a new address would mean a new allowance (SEC-37).
 */
function rate_limit_client(): string
{
    $ip = client_ip();
    $binary = ip_binary($ip);
    if ($binary === null) {
        return $ip;
    }
    if (strlen($binary) === 4) {
        return (string) inet_ntop($binary);
    }

    return inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8)) . '/64';
}

function normalized_forwarded_ip(string $value): ?string
{
    $value = trim($value, " \t\"");
    if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
        return $value;
    }

    // Bracketed IPv6 with an optional port: [2001:db8::1]:443
    if (
        preg_match('/\A\[([0-9a-fA-F:.]+)\](?::\d+)?\z/', $value, $matches) === 1
        && filter_var($matches[1], FILTER_VALIDATE_IP) !== false
    ) {
        return $matches[1];
    }

    // IPv4 with a port: 198.51.100.7:443
    if (
        preg_match('/\A(\d{1,3}(?:\.\d{1,3}){3}):\d+\z/', $value, $matches) === 1
        && filter_var($matches[1], FILTER_VALIDATE_IP) !== false
    ) {
        return $matches[1];
    }

    return null;
}

/**
 * Client IP.
 *
 * Without OPNG_TRUSTED_PROXIES the forwarded headers are ignored (a client can
 * forge them). When the direct peer is a configured proxy, X-Forwarded-For is
 * walked from right to left and the first untrusted address is returned, so a
 * client cannot prepend a fake address to the chain.
 */
function client_ip(): string
{
    $remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
    $remote = is_string($remote_addr) && filter_var($remote_addr, FILTER_VALIDATE_IP) !== false
        ? $remote_addr
        : '0.0.0.0';

    $trusted_proxies = trusted_proxy_ranges();
    if ($trusted_proxies === [] || !ip_in_ranges($remote, $trusted_proxies)) {
        return $remote;
    }

    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
    if (!is_string($forwarded) || trim($forwarded) === '') {
        return $remote;
    }

    $candidates = array_reverse(explode(',', $forwarded));
    foreach ($candidates as $candidate) {
        $candidate_ip = normalized_forwarded_ip($candidate);
        if ($candidate_ip === null) {
            continue;
        }
        if (!ip_in_ranges($candidate_ip, $trusted_proxies)) {
            return $candidate_ip;
        }
    }

    return $remote;
}

/**
 * Hash a rate-limit key for one specific window.
 *
 * Including the window in the hash lets the table keep the current and the
 * previous bucket as separate rows without changing the primary key. The
 * sliding-window estimate then weighs both buckets (ROB-09). The digest is
 * keyed when OPNG_HASH_KEY is configured (SEC-21).
 */
function rate_limit_window_hash(string $key, int $window_start): string
{
    return opng_hash_identifier($key . '|' . $window_start);
}

/**
 * Weighted estimate for the sliding window.
 *
 * The previous bucket keeps the fraction of its window that still overlaps
 * the current one. At the start of a new window its weight is 1, so a burst
 * cannot double the allowed rate at the boundary; it decays linearly to 0.
 */
function rate_limit_estimate(int $current_hits, int $previous_hits, int $window_start, int $window, int $now): float
{
    if ($window < 1) {
        return 0.0;
    }

    $elapsed = max(0, min($window, $now - $window_start));
    $previous_weight = ($window - $elapsed) / $window;

    return $current_hits + ($previous_hits * $previous_weight);
}

/**
 * Read the current counter without recording a new attempt. Used to reject a
 * request before paying for bcrypt when the bucket is already exhausted.
 */
function rate_limit_status(mysqli $db, string $action, string $key, int $limit, int $window): RateLimitResult
{
    if ($limit < 1 || $window < 1 || $action === '' || strlen($action) > 32) {
        error_log('OPNG ratelimit.php: invalid rate-limit configuration');
        return RateLimitResult::Unavailable;
    }

    $now = time();
    $window_start = intdiv($now, $window) * $window;
    $previous_start = $window_start - $window;
    $current_hash = rate_limit_window_hash($key, $window_start);
    $previous_hash = rate_limit_window_hash($key, $previous_start);
    $stmt = null;

    try {
        $stmt = $db->prepare(
            'SELECT window_start, hits FROM rate_limits
             WHERE action = ? AND key_hash IN (?, ?)'
        );
        if (!$stmt) {
            error_log('OPNG ratelimit.php: ' . $db->error);
            return RateLimitResult::Unavailable;
        }
        $stmt->bind_param('sss', $action, $current_hash, $previous_hash);
        if (!$stmt->execute()) {
            error_log('OPNG ratelimit.php: ' . $stmt->error);
            return RateLimitResult::Unavailable;
        }
        $result = $stmt->get_result();
        if (!$result) {
            error_log('OPNG ratelimit.php: could not read the rate-limit counter');
            return RateLimitResult::Unavailable;
        }
        $current_hits = 0;
        $previous_hits = 0;
        while ($row = $result->fetch_assoc()) {
            if ((int) $row['window_start'] === $window_start) {
                $current_hits = (int) $row['hits'];
            } elseif ((int) $row['window_start'] === $previous_start) {
                $previous_hits = (int) $row['hits'];
            }
        }
        $result->free();

        $estimate = rate_limit_estimate($current_hits, $previous_hits, $window_start, $window, $now);

        return $estimate >= $limit ? RateLimitResult::Limited : RateLimitResult::Allowed;
    } catch (mysqli_sql_exception $exception) {
        error_log('OPNG ratelimit.php: ' . $exception->getMessage());
        return RateLimitResult::Unavailable;
    } finally {
        if ($stmt instanceof mysqli_stmt) {
            $stmt->close();
        }
    }
}

/**
 * Remove the current and previous counters for (action, key). Called after a
 * successful login so a legitimate user never accumulates failed-attempt
 * budget.
 */
function rate_limit_clear(mysqli $db, string $action, string $key, int $window = 600): bool
{
    if ($action === '' || strlen($action) > 32 || $window < 1) {
        return false;
    }

    try {
        $window_start = intdiv(time(), $window) * $window;
        $hashes = [
            rate_limit_window_hash($key, $window_start),
            rate_limit_window_hash($key, $window_start - $window),
        ];
        $stmt = $db->prepare(
            'DELETE FROM rate_limits WHERE action = ? AND key_hash IN (?, ?)'
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('sss', $action, $hashes[0], $hashes[1]);
        $deleted = $stmt->execute();
        $stmt->close();

        return $deleted;
    } catch (mysqli_sql_exception $exception) {
        error_log('OPNG ratelimit.php: ' . $exception->getMessage());
        return false;
    }
}

/**
 * Records an attempt for (action, key) and reports whether it is still within
 * the limit or the check could not be completed.
 */
function rate_limit_hit(mysqli $db, string $action, string $key, int $limit, int $window): RateLimitResult
{
    try {
        return record_rate_limit_hit($db, $action, $key, $limit, $window);
    } catch (mysqli_sql_exception $exception) {
        error_log('OPNG ratelimit.php: ' . $exception->getMessage());
        return RateLimitResult::Unavailable;
    }
}

function record_rate_limit_hit(mysqli $db, string $action, string $key, int $limit, int $window): RateLimitResult
{
    if ($limit < 1 || $window < 1 || $action === '' || strlen($action) > 32) {
        error_log('OPNG ratelimit.php: invalid rate-limit configuration');
        return RateLimitResult::Unavailable;
    }

    $now = time();
    $window_start = intdiv($now, $window) * $window;
    $previous_start = $window_start - $window;
    $key_hash = rate_limit_window_hash($key, $window_start);
    $previous_hash = rate_limit_window_hash($key, $previous_start);
    $stmt = null;

    try {
        // Record the hit and return the new counter in a single statement.
        // LAST_INSERT_ID(expr) exposes the updated value through insert_id;
        // this replaces the previous INSERT IGNORE + UPDATE + SELECT sequence.
        $stmt = $db->prepare(
            "INSERT INTO rate_limits (action, key_hash, window_start, hits)
             VALUES (?, ?, ?, LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE
                hits = LAST_INSERT_ID(hits + 1)"
        );
        if (!$stmt) {
            error_log('OPNG ratelimit.php: ' . $db->error);
            return RateLimitResult::Unavailable;
        }
        $stmt->bind_param('ssi', $action, $key_hash, $window_start);
        if (!$stmt->execute()) {
            error_log('OPNG ratelimit.php: ' . $stmt->error);
            return RateLimitResult::Unavailable;
        }
        $hits = (int) $db->insert_id;
        $stmt->close();
        $stmt = null;

        // Some MySQL/MariaDB drivers do not expose LAST_INSERT_ID(expr) when
        // the table has no AUTO_INCREMENT column. Fall back to a read.
        if ($hits < 1) {
            $stmt = $db->prepare(
                'SELECT hits FROM rate_limits WHERE action = ? AND key_hash = ? AND window_start = ?'
            );
            if (!$stmt) {
                error_log('OPNG ratelimit.php: ' . $db->error);
                return RateLimitResult::Unavailable;
            }
            $stmt->bind_param('ssi', $action, $key_hash, $window_start);
            if (!$stmt->execute()) {
                error_log('OPNG ratelimit.php: ' . $stmt->error);
                return RateLimitResult::Unavailable;
            }
            $result = $stmt->get_result();
            if (!$result) {
                error_log('OPNG ratelimit.php: could not read rate-limit count');
                return RateLimitResult::Unavailable;
            }
            $row = $result->fetch_assoc();
            $result->free();
            $stmt->close();
            $stmt = null;
            if (!$row) {
                error_log('OPNG ratelimit.php: rate-limit row disappeared');
                return RateLimitResult::Unavailable;
            }
            $hits = (int) $row['hits'];
        }

        // Include the weighted previous bucket so a burst at the window edge
        // cannot double the effective rate.
        $previous_hits = 0;
        $stmt = $db->prepare(
            'SELECT hits FROM rate_limits WHERE action = ? AND key_hash = ? AND window_start = ?'
        );
        if (!$stmt) {
            error_log('OPNG ratelimit.php: ' . $db->error);
            return RateLimitResult::Unavailable;
        }
        $stmt->bind_param('ssi', $action, $previous_hash, $previous_start);
        if (!$stmt->execute()) {
            error_log('OPNG ratelimit.php: ' . $stmt->error);
            return RateLimitResult::Unavailable;
        }
        $previous_result = $stmt->get_result();
        if (!$previous_result) {
            error_log('OPNG ratelimit.php: could not read the previous rate-limit bucket');
            return RateLimitResult::Unavailable;
        }
        $previous_row = $previous_result->fetch_assoc();
        $previous_result->free();
        $stmt->close();
        $stmt = null;
        if (is_array($previous_row)) {
            $previous_hits = (int) $previous_row['hits'];
        }

        // Cleanup of expired windows (1% of the calls).
        if (random_int(1, 100) === 1) {
            $threshold = time() - 86400;
            if (!$db->query("DELETE FROM rate_limits WHERE window_start < $threshold")) {
                error_log('OPNG ratelimit.php: failed to remove expired rate-limit rows: ' . $db->error);
            }
        }

        $estimate = rate_limit_estimate($hits, $previous_hits, $window_start, $window, $now);

        return $estimate > $limit ? RateLimitResult::Limited : RateLimitResult::Allowed;
    } finally {
        if ($stmt instanceof mysqli_stmt) {
            $stmt->close();
        }
    }
}
