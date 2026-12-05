<?php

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
 * @param array{id: string, date: string}|null $cursor
 * @return array{sql: string, types: string, params: list<int|string>}
 */
function api_v2_listing_query(?string $topic_expression, ?array $cursor, int $limit): array
{
    $conditions = [entry_public_filter_sql('entries')];
    $params = [];
    $types = '';

    if ($topic_expression !== null) {
        $conditions[] = 'MATCH(entries.topic) AGAINST (? IN BOOLEAN MODE)';
        $params[] = $topic_expression;
        $types .= 's';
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
