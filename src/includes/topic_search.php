<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once __DIR__ . '/db.php';

const OPNG_MAX_SEARCH_QUERY_BYTES = 255;

// Words that InnoDB leaves out of its full-text indexes. Both engines ship this
// list, and reading it from information_schema needs the PROCESS privilege.
const OPNG_SEARCH_STOPWORDS = "'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from',
    'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'und', 'was', 'what', 'when',
    'where', 'who', 'will', 'with', 'www'";

/**
 * Condition that finds entries by topic.
 *
 * Every word must match the beginning of a word of the topic. A word that the
 * database does not index would never match, so it is left out and returned in
 * `ignored` for the page to say so. When no word is left, `prefix` is true and
 * the condition finds the topics that begin with the query (UX-16).
 *
 * @return array{sql: string, params: list<string>, ignored: list<string>, prefix: bool}|null
 *     null when the query is too long or is not UTF-8
 */
function topic_search_filter(mysqli $db, string $query): ?array
{
    if (strlen($query) > OPNG_MAX_SEARCH_QUERY_BYTES || !mb_check_encoding($query, 'UTF-8')) {
        return null;
    }

    // What InnoDB takes as a word: letters, marks, digits and underscores, up to
    // U+FFFF.
    $words = preg_split('/(?:[^\p{L}\p{M}\p{N}_]|[^\x{0}-\x{FFFF}])+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $searched = $ignored = [];
    if ($words !== []) {
        // The server decides, with its own limits and collation.
        $is_indexed = 'CHAR_LENGTH(?) BETWEEN @@innodb_ft_min_token_size AND @@innodb_ft_max_token_size'
            . ' AND ? NOT IN (' . OPNG_SEARCH_STOPWORDS . ')';
        $stmt = $db->prepare('SELECT ' . implode(', ', array_fill(0, count($words), $is_indexed)));
        $stmt->execute(array_merge(...array_map(static fn (string $word): array => [$word, $word], $words)));
        $indexed = $stmt->get_result()->fetch_row();
        $stmt->close();
        foreach ($words as $position => $word) {
            if ($indexed[$position]) {
                $searched[] = $word;
            } else {
                $ignored[] = $word;
            }
        }
    }

    return $searched === []
        ? ['sql' => 'entries.topic LIKE ?', 'params' => [db_like_prefix($query)], 'ignored' => $ignored, 'prefix' => true]
        : [
            'sql' => 'MATCH(entries.topic) AGAINST (? IN BOOLEAN MODE)',
            'params' => ['+' . implode('* +', $searched) . '*'],
            'ignored' => $ignored,
            'prefix' => false,
        ];
}

/**
 * Tell the visitor how the query was read when it was not taken literally.
 *
 * @param array{ignored: list<string>, prefix: bool} $search
 */
function topic_search_notice_render(array $search, string $query): void
{
    if (!$search['prefix'] && $search['ignored'] === []) {
        return;
    }
    [$key, $text, $words] = $search['prefix']
        ? ['search_prefix', 'Showing the topics that begin with:', $query]
        : ['search_ignored', 'Not searched, too short or too common:', implode(', ', array_unique($search['ignored']))];
    ?>
    <p class="form-help search-notice" role="status"><span data-i18n="<?php echo $key; ?>"><?php echo $text; ?></span> <?php echo htmlspecialchars($words, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php
}
