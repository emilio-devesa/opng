<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once __DIR__ . '/entry_access.php';
require_once __DIR__ . '/pagination_cursor.php';

/**
 * Build the API v2 cursor listing query.
 *
 * v2 removes OFFSET: clients send back the opaque cursor returned in
 * meta.next_cursor. The ordering matches the v1 listing (date DESC, id DESC),
 * so both versions use the same (date, id) index.
 *
 * @param array{sql: string, params: list<string>}|null $search from topic_search_filter()
 * @param array{id: string, date: string}|null $cursor
 * @return array{sql: string, types: string, params: list<int|string>}
 */
function api_v2_listing_query(?array $search, ?array $cursor, int $limit): array
{
    $conditions = [entry_public_filter_sql('entries')];
    $params = [];
    $types = '';

    if ($search !== null) {
        $conditions[] = $search['sql'];
        array_push($params, ...$search['params']);
        $types .= str_repeat('s', count($search['params']));
    }

    if ($cursor !== null) {
        $condition = entry_cursor_condition($cursor, 'older');
        $conditions[] = $condition['sql'];
        array_push($params, ...$condition['params']);
        $types .= 'sss';
    }

    // Fetch one extra row so the caller can tell whether another page exists.
    $params[] = $limit + 1;
    $types .= 'i';

    return [
        'sql' => 'SELECT id, topic, language, date, author_label
                  FROM entries
                  WHERE ' . implode(' AND ', $conditions) . '
                  ORDER BY date DESC, id DESC
                  LIMIT ?',
        'types' => $types,
        'params' => $params,
    ];
}
