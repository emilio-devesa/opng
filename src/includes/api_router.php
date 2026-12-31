<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once __DIR__ . '/api_listing.php';
require_once __DIR__ . '/api_tokens.php';
require_once __DIR__ . '/entry_access.php';
require_once __DIR__ . '/pagination_cursor.php';
require_once __DIR__ . '/ratelimit.php';
require_once __DIR__ . '/topic_search.php';

/**
 * Shared implementation for the read-only API entry points.
 *
 * v1 keeps the original OFFSET contract. v2 uses opaque cursors and rejects
 * OFFSET. Both versions share bearer authentication, the read scope, the
 * per-token rate limit, the public visibility filter and the detail route.
 *
 * @param array<string, mixed> $payload
 */
function api_respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function api_error(int $status, string $code, string $message): never
{
    api_respond($status, [
        'error' => [
            'code' => $code,
            'message' => $message,
            'request_id' => opng_request_id(),
        ],
    ]);
}

/**
 * @return array{
 *     entries: list<array{id: string, topic: string, language: string, author: string, date: string}>,
 *     has_more: bool
 * }
 */
function api_listing_rows(mysqli_result $result, int $limit): array
{
    $entries = [];
    $has_more = false;
    while ($row = $result->fetch_assoc()) {
        if (count($entries) === $limit) {
            $has_more = true;
            break;
        }
        $entries[] = [
            'id' => (string) $row['id'],
            'topic' => (string) $row['topic'],
            'language' => (string) $row['language'],
            'author' => (string) ($row['author_label'] ?? 'Guest'),
            'date' => (string) $row['date'],
        ];
    }

    return ['entries' => $entries, 'has_more' => $has_more];
}

/**
 * @param array{sql: string, params: list<string>}|null $search from topic_search_filter()
 */
function api_list_entries_v1(mysqli $db, int $limit_value, ?array $search): never
{
    $offset_value = http_positive_integer($_GET['offset'] ?? null) ?? 0;
    if ($offset_value > 10000) {
        api_error(400, 'invalid_offset', 'The offset is too large.');
    }

    $conditions = [entry_public_filter_sql('entries')];
    $params = [$limit_value, $offset_value];
    $types = 'ii';
    if ($search !== null) {
        $conditions[] = $search['sql'];
        array_unshift($params, ...$search['params']);
        $types = str_repeat('s', count($search['params'])) . $types;
    }

    $stmt = $db->prepare(
        'SELECT id, topic, language, date, author_label
         FROM entries
         WHERE ' . implode(' AND ', $conditions) . '
         ORDER BY date DESC, id DESC
         LIMIT ? OFFSET ?'
    );
    if (!$stmt) {
        throw new RuntimeException('API listing statement could not be prepared.');
    }
    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        throw new RuntimeException('API listing query failed.');
    }
    $result = $stmt->get_result();
    if (!$result instanceof mysqli_result) {
        $stmt->close();
        throw new RuntimeException('API listing query did not return a result set.');
    }
    $rows = api_listing_rows($result, $limit_value);
    $result->free();
    $stmt->close();

    api_respond(200, [
        'data' => $rows['entries'],
        'meta' => [
            'count' => count($rows['entries']),
            'limit' => $limit_value,
            'offset' => $offset_value,
        ],
    ]);
}

/**
 * @param array{sql: string, params: list<string>}|null $search from topic_search_filter()
 */
function api_list_entries_v2(mysqli $db, int $limit_value, ?array $search): never
{
    if (array_key_exists('offset', $_GET)) {
        api_error(400, 'invalid_pagination', 'API v2 uses cursor pagination; offset is not supported.');
    }

    $cursor = null;
    if (array_key_exists('cursor', $_GET)) {
        $cursor_value = http_string_parameter($_GET, 'cursor', 2048);
        $cursor = $cursor_value === null ? null : decode_entry_cursor($cursor_value);
        if ($cursor === null) {
            api_error(400, 'invalid_cursor', 'The cursor is invalid.');
        }
    }

    $query = api_v2_listing_query($search, $cursor, $limit_value);
    $stmt = $db->prepare($query['sql']);
    if (!$stmt) {
        throw new RuntimeException('API listing statement could not be prepared.');
    }
    $stmt->bind_param($query['types'], ...$query['params']);
    if (!$stmt->execute()) {
        throw new RuntimeException('API listing query failed.');
    }
    $result = $stmt->get_result();
    if (!$result instanceof mysqli_result) {
        $stmt->close();
        throw new RuntimeException('API listing query did not return a result set.');
    }
    $rows = api_listing_rows($result, $limit_value);
    $result->free();
    $stmt->close();

    $next_cursor = null;
    if ($rows['has_more'] && $rows['entries'] !== []) {
        $last = $rows['entries'][count($rows['entries']) - 1];
        $next_cursor = encode_entry_cursor(['id' => $last['id'], 'date' => $last['date']]);
    }

    api_respond(200, [
        'data' => $rows['entries'],
        'meta' => [
            'count' => count($rows['entries']),
            'limit' => $limit_value,
            'next_cursor' => $next_cursor,
        ],
    ]);
}

function api_show_entry(mysqli $db, string $entry_id): never
{
    if (!http_valid_entry_id($entry_id)) {
        api_error(404, 'not_found', 'Entry not found.');
    }

    $stmt = $db->prepare(
        'SELECT id, topic, language, date, author_label, text
         FROM entries
         WHERE id = ? AND ' . entry_api_content_filter_sql() . ' LIMIT 1'
    );
    if (!$stmt) {
        throw new RuntimeException('API entry statement could not be prepared.');
    }
    $stmt->bind_param('s', $entry_id);
    if (!$stmt->execute()) {
        throw new RuntimeException('API entry query failed.');
    }
    $result = $stmt->get_result();
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $stmt->close();

    if (!is_array($row)) {
        api_error(404, 'not_found', 'Entry not found.');
    }

    api_respond(200, [
        'data' => [
            'id' => (string) $row['id'],
            'topic' => (string) $row['topic'],
            'language' => (string) $row['language'],
            'author' => (string) ($row['author_label'] ?? 'Guest'),
            'date' => (string) $row['date'],
            'text' => (string) $row['text'],
        ],
    ]);
}

function api_handle_request(string $version): never
{
    if (!in_array($version, ['v1', 'v2'], true)) {
        throw new InvalidArgumentException('Unsupported API version.');
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private, max-age=0');
    header('X-Content-Type-Options: nosniff');
    opng_send_request_id_header();

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        api_error(405, 'method_not_allowed', 'Only GET requests are supported.');
    }

    $db = database_connect();
    if (!$db) {
        api_error(503, 'database_unavailable', 'The service is temporarily unavailable.');
    }

    $token = api_token_bearer_from_server();
    $identity = api_token_authenticate($db, $token);
    if ($identity === null) {
        header('WWW-Authenticate: Bearer realm="opng-api"');
        $db->close();
        api_error(401, 'invalid_token', 'A valid bearer token is required.');
    }
    if (!api_token_scope_allows($identity['scopes'], 'read')) {
        $db->close();
        api_error(403, 'insufficient_scope', 'This token does not grant the read scope.');
    }

    // Both API versions share the per-token budget, so a client cannot double
    // its allowance by switching versions.
    $limit_result = rate_limit_hit($db, 'api_v1', 'token:' . $identity['token_id'], 120, 60);
    if ($limit_result === RateLimitResult::Unavailable) {
        opng_observe_rate_limit('api_v1', 'unavailable', ['token_id' => $identity['token_id']]);
        $db->close();
        api_error(503, 'rate_limit_unavailable', 'The service is temporarily unavailable.');
    }
    if ($limit_result === RateLimitResult::Limited) {
        opng_observe_rate_limit('api_v1', 'limited', ['token_id' => $identity['token_id']]);
        header('Retry-After: 60');
        $db->close();
        api_error(429, 'rate_limited', 'Too many requests.');
    }

    // Record the admitted use only after scope and rate-limit admission. The
    // helper throttles repeated updates, so read traffic does not write on
    // every request.
    api_token_touch($db, (int) $identity['token_id']);

    $uri_path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $uri_path = is_string($uri_path) ? $uri_path : '';
    $marker = '/api/' . $version;
    $marker_position = strpos($uri_path, $marker);
    if ($marker_position === false) {
        $db->close();
        api_error(404, 'not_found', 'Unknown API route.');
    }
    $route = substr($uri_path, $marker_position + strlen($marker));
    $route = trim((string) $route, '/');
    $segments = $route === '' ? [] : explode('/', $route);

    try {
        if ($segments === [] || $segments === ['me']) {
            api_respond(200, [
                'data' => [
                    'username' => $identity['username'],
                    'role' => $identity['role'],
                    'scopes' => array_values(array_filter(explode(',', $identity['scopes']))),
                ],
            ]);
        }

        if ($segments[0] !== 'entries' || count($segments) > 2) {
            api_error(404, 'not_found', 'Unknown API route.');
        }

        if (count($segments) === 1) {
            $limit_value = http_positive_integer($_GET['limit'] ?? null) ?? 20;
            $limit_value = min($limit_value, 100);
            $topic_filter = http_string_parameter($_GET, 'topic', OPNG_MAX_SEARCH_QUERY_BYTES);
            $search = null;
            if ($topic_filter !== null && $topic_filter !== '') {
                $search = topic_search_filter($db, $topic_filter);
                if ($search === null) {
                    api_error(400, 'invalid_topic', 'The topic filter is invalid.');
                }
            }

            if ($version === 'v2') {
                api_list_entries_v2($db, $limit_value, $search);
            }
            api_list_entries_v1($db, $limit_value, $search);
        }

        api_show_entry($db, $segments[1]);
    } catch (mysqli_sql_exception | RuntimeException $exception) {
        opng_log_exception('api_' . $version . '_request_failed', $exception, [
            'token_id' => $identity['token_id'],
            'route' => $route,
            'version' => $version,
        ]);
        $db->close();
        api_error(500, 'internal_error', 'The request could not be completed.');
    }
}
