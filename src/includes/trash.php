<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/trash.php
// Soft deletion, restoration and scheduled purge (10.3).
//
// Deleting an entry moves the whole thread (root and every reply) to the trash.
// Storage and quota counters stay charged until the purge physically removes
// the rows, so a restore never needs to re-check quotas and an author cannot
// free quota by deleting and restoring repeatedly.
//
// The purge locks resources in the global order
// storage_counters -> users -> entries. It also deletes expired threads when
// OPNG_EXPIRED_RETENTION_DAYS is set.

require_once __DIR__ . '/entry_access.php';
require_once __DIR__ . '/pagination_cursor.php';
require_once __DIR__ . '/user_quota.php';
require_once __DIR__ . '/logging.php';
require_once __DIR__ . '/instrumentation.php';

const OPNG_TRASH_RETENTION_DAYS = 7;
const OPNG_TRASH_PURGE_BATCH = 500;

function trash_retention_days(): int
{
    $value = filter_var(getenv('OPNG_TRASH_RETENTION_DAYS'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 365],
    ]);

    return $value === false ? OPNG_TRASH_RETENTION_DAYS : (int) $value;
}

/**
 * Thread root for an entry. Must be called before the entry is deleted.
 */
function trash_thread_root_id(mysqli $db, string $entryId): ?string
{
    $stmt = $db->prepare('SELECT COALESCE(root_id, id) AS root_id FROM entries WHERE id = ?');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $entryId);
    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $stmt->close();

    return is_array($row) && is_string($row['root_id'] ?? null) && $row['root_id'] !== ''
        ? $row['root_id']
        : null;
}

/**
 * Move the whole thread to the trash. The caller owns the transaction and has
 * already locked the target entry and the owner account.
 *
 * @return int number of rows newly marked as deleted
 */
function trash_soft_delete_thread(mysqli $db, string $entryId, int $actorId, string $role): int
{
    $rootId = trash_thread_root_id($db, $entryId);
    if ($rootId === null) {
        return 0;
    }

    $stmt = $db->prepare(
        "UPDATE entries member
         LEFT JOIN entries root ON root.id = ?
         SET member.deleted_at = UTC_TIMESTAMP(), member.deleted_by = ?
         WHERE (member.id = ? OR member.root_id = ?) AND member.deleted_at IS NULL
           AND (? = 'admin' OR (? = 'user' AND root.user_id = ?))"
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('sissssi', $rootId, $actorId, $rootId, $rootId, $role, $role, $actorId);
    $stmt->execute();
    $updated = max(0, $stmt->affected_rows);
    $stmt->close();

    return $updated;
}

/**
 * Whether an author may restore a trashed thread. Threads that an
 * administrator removed stay in the trash until an administrator restores
 * them (SEC-32).
 *
 * @param array{user_id: int|null, deleted_by: int|null, ...} $thread
 */
function trash_author_can_restore(array $thread, int $userId): bool
{
    return $thread['user_id'] === $userId
        && ($thread['deleted_by'] === null || $thread['deleted_by'] === $userId);
}

/**
 * Restore the whole thread. With an author id, only when that author may do it;
 * null means that the caller is an administrator.
 *
 * @return int number of restored rows
 */
function trash_restore_thread(mysqli $db, string $entryId, ?int $authorId = null): int
{
    $db->begin_transaction();
    try {
        // Stabilize purge membership before reading even the thread root.
        if (global_quota_lock($db) === null) {
            throw new RuntimeException('Global storage counter is unavailable.');
        }
        $thread = trash_thread_for_restore($db, $entryId);
        $updated = 0;
        if ($thread !== null && ($authorId === null || trash_author_can_restore($thread, $authorId))) {
            $rootId = $thread['id'];
            $stmt = $db->prepare(
                'UPDATE entries SET deleted_at = NULL, deleted_by = NULL
                 WHERE (id = ? OR root_id = ?) AND deleted_at IS NOT NULL'
            );
            if (!$stmt) {
                throw new RuntimeException('Trash restore query could not be prepared.');
            }
            $stmt->bind_param('ss', $rootId, $rootId);
            $stmt->execute();
            $updated = max(0, $stmt->affected_rows);
            $stmt->close();
        }
        $db->commit();
        return $updated;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

/**
 * Load one trashed thread root with the number of replies and the owner.
 *
 * @return array{id: string, user_id: int|null, topic: string, deleted_at: string, deleted_by: int|null, entries: int}|null
 */
function trash_thread_for_restore(mysqli $db, string $entryId): ?array
{
    $rootId = trash_thread_root_id($db, $entryId);
    if ($rootId === null) {
        return null;
    }

    $stmt = $db->prepare(
        'SELECT root.id, root.user_id, root.topic, root.deleted_at, root.deleted_by,
                (SELECT COUNT(*) FROM entries child WHERE child.id = root.id OR child.root_id = root.id) AS entries
         FROM entries root
         WHERE root.id = ? AND root.deleted_at IS NOT NULL'
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $rootId);
    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    $stmt->close();

    if (!is_array($row)) {
        return null;
    }

    return [
        'id' => (string) $row['id'],
        'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
        'topic' => (string) ($row['topic'] ?? ''),
        'deleted_at' => (string) ($row['deleted_at'] ?? ''),
        'deleted_by' => $row['deleted_by'] !== null ? (int) $row['deleted_by'] : null,
        'entries' => (int) ($row['entries'] ?? 0),
    ];
}

/**
 * Page of trashed thread roots that the request asks for with ?cursor=, most
 * recent first and optionally restricted to one owner (UX-22).
 *
 * @return array{
 *   threads: list<array{id: string, user_id: int|null, topic: string, deleted_at: string, deleted_by: int|null, entries: int, username: string}>,
 *   next: string|null
 * } `next` is the cursor of the following page
 */
function trash_list_threads(mysqli $db, ?int $ownerId = null, int $limit = 50): array
{
    $cursor = null;
    if (array_key_exists('cursor', $_GET)) {
        $cursor = decode_entry_cursor(http_string_parameter($_GET, 'cursor', 2048, false));
        if ($cursor === null) {
            opng_error_redirect('error_invalid_cursor', '../error.php');
        }
    }
    $params = [];
    $sql = 'SELECT root.id, root.user_id, root.topic, root.deleted_at, root.deleted_by,
                   COALESCE(users.username, \'\') AS username,
                   (SELECT COUNT(*) FROM entries child WHERE child.id = root.id OR child.root_id = root.id) AS entries
            FROM entries root
            LEFT JOIN users ON users.id = root.user_id
            WHERE root.deleted_at IS NOT NULL
              AND (root.root_id = root.id OR root.root_id IS NULL)';
    if ($ownerId !== null) {
        $sql .= ' AND root.user_id = ?';
        $params[] = $ownerId;
    }
    if ($cursor !== null) {
        $older = admin_keyset_condition('root.deleted_at', 'root.id', $cursor, 'older');
        $sql .= ' AND ' . $older['sql'];
        array_push($params, ...$older['params']);
    }
    // One extra row tells whether there is another page.
    $sql .= ' ORDER BY root.deleted_at DESC, root.id DESC LIMIT ' . ($limit + 1);

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->get_result();
    $threads = [];
    while ($row = $result->fetch_assoc()) {
        $threads[] = [
            'id' => (string) $row['id'],
            'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'topic' => (string) ($row['topic'] ?? ''),
            'deleted_at' => (string) ($row['deleted_at'] ?? ''),
            'deleted_by' => $row['deleted_by'] !== null ? (int) $row['deleted_by'] : null,
            'entries' => (int) ($row['entries'] ?? 0),
            'username' => (string) ($row['username'] ?? ''),
        ];
    }
    $result->free();
    $stmt->close();

    $next = null;
    if (count($threads) > $limit) {
        array_pop($threads);
        $last = $threads[$limit - 1];
        $next = encode_entry_cursor(['id' => $last['id'], 'date' => $last['deleted_at']]);
    }

    return ['threads' => $threads, 'next' => $next];
}

/**
 * Lock every affected account in ascending id order.
 *
 * @param array<int, int> $accounts account id => stored bytes
 */
function trash_lock_accounts(mysqli $db, array $accounts): void
{
    if ($accounts === []) {
        return;
    }

    $ids = array_keys($accounts);
    sort($ids, SORT_NUMERIC);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $lock = $db->prepare(
        "SELECT id FROM users WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE"
    );
    if (!$lock) {
        throw new RuntimeException('Account lock query could not be prepared.');
    }
    $lock->bind_param(str_repeat('i', count($ids)), ...$ids);
    $lock->execute();
    $lock->get_result()->free();
    $lock->close();
}

/**
 * Deadlines of the scheduled purge: threads trashed longer than the retention
 * period and, when OPNG_EXPIRED_RETENTION_DAYS is set, threads that expired
 * longer ago than that (SEC-40).
 *
 * @return array<string, string> column with the date => UTC cutoff
 */
function trash_purge_cutoffs(?int $trashDays = null, int $marginDays = 0): array
{
    $cutoff = static fn (int $days): string => gmdate('Y-m-d H:i:s', time() - ($days + $marginDays) * 86400);
    $cutoffs = ['deleted_at' => $cutoff($trashDays ?? trash_retention_days())];
    $expiredDays = expired_retention_days();
    if ($expiredDays !== null) {
        $cutoffs['expires_at'] = $cutoff($expiredDays);
    }

    return $cutoffs;
}

/**
 * Condition for the roots of the threads that passed a deadline.
 */
function trash_overdue_filter_sql(string $column): string
{
    $sql = "{$column} IS NOT NULL AND {$column} < ? AND (root_id = id OR root_id IS NULL)";
    if ($column === 'expires_at') {
        // A thread expires as a whole: an entry that lives longer keeps it.
        $sql .= ' AND NOT EXISTS (
            SELECT 1 FROM entries member
            WHERE member.root_id = entries.id
              AND (member.expires_at IS NULL OR member.expires_at > entries.expires_at)
        )';
    }

    return $sql;
}

/**
 * Count the threads that the purge should have removed already.
 *
 * @param array<string, string> $cutoffs see trash_purge_cutoffs()
 */
function trash_count_overdue(mysqli $db, array $cutoffs): ?int
{
    $total = 0;
    foreach ($cutoffs as $column => $cutoff) {
        $stmt = $db->prepare('SELECT COUNT(*) AS total FROM entries WHERE ' . trash_overdue_filter_sql($column));
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $cutoff);
        $result = $stmt->execute() ? $stmt->get_result() : false;
        $row = $result ? $result->fetch_assoc() : null;
        if ($result instanceof mysqli_result) {
            $result->free();
        }
        $stmt->close();
        if (!is_array($row)) {
            return null;
        }
        $total += (int) ($row['total'] ?? 0);
    }

    return $total;
}

/**
 * Delete the rows of a thread and release their storage. The caller holds the
 * global counter lock in a transaction, so the thread cannot change meanwhile.
 *
 * @param string|null $column delete only the rows that have this date
 * @return array{entries: int, bytes: int}
 */
function trash_delete_rows(mysqli $db, string $rootId, ?string $column = null): array
{
    $where = '(id = ? OR root_id = ?)' . ($column === null ? '' : " AND {$column} IS NOT NULL");
    $stmt = $db->prepare(
        "SELECT user_id, COALESCE(SUM(OCTET_LENGTH(text)), 0) AS bytes, COUNT(*) AS entries
         FROM entries WHERE {$where} GROUP BY user_id"
    );
    if (!$stmt) {
        throw new RuntimeException('Thread aggregate query could not be prepared.');
    }
    $stmt->bind_param('ss', $rootId, $rootId);
    $result = $stmt->execute() ? $stmt->get_result() : false;
    if (!$result instanceof mysqli_result) {
        throw new RuntimeException('Thread aggregate result is unavailable.');
    }
    $accounts = [];
    $totalBytes = 0;
    $totalEntries = 0;
    while ($row = $result->fetch_assoc()) {
        $accountBytes = (int) ($row['bytes'] ?? 0);
        $totalBytes += $accountBytes;
        $totalEntries += (int) ($row['entries'] ?? 0);
        if ($row['user_id'] !== null) {
            $accounts[(int) $row['user_id']] = $accountBytes;
        }
    }
    $result->free();
    $stmt->close();

    // Lock accounts in ascending id order, after the global counter and before
    // the entries delete (ROB-15).
    trash_lock_accounts($db, $accounts);

    $delete = $db->prepare("DELETE FROM entries WHERE {$where}");
    if (!$delete) {
        throw new RuntimeException('Thread delete query could not be prepared.');
    }
    $delete->bind_param('ss', $rootId, $rootId);
    if (!$delete->execute()) {
        throw new RuntimeException('Thread delete failed.');
    }
    $delete->close();

    if (!global_quota_consume($db, -$totalBytes) || !global_entry_consume($db, -$totalEntries)) {
        throw new RuntimeException('Global counters could not be updated after the purge.');
    }
    foreach ($accounts as $accountId => $accountBytes) {
        if (!user_quota_consume($db, $accountId, -$accountBytes)) {
            throw new RuntimeException('Account counters could not be updated after the purge.');
        }
    }

    return ['entries' => $totalEntries, 'bytes' => $totalBytes];
}

/**
 * Delete the thread that passed a deadline first, in its own transaction.
 *
 * @return array{entries: int, bytes: int}|null null when none is left
 */
function trash_purge_next(mysqli $db, string $column, string $cutoff): ?array
{
    $db->begin_transaction();
    opng_instrument_transaction_start();
    try {
        // The global counter serializes purge and restore, so the thread that
        // is picked below stays the same until the commit.
        if (global_quota_lock($db) === null) {
            throw new RuntimeException('Global storage counter is unavailable.');
        }

        $stmt = $db->prepare(
            'SELECT id FROM entries WHERE ' . trash_overdue_filter_sql($column)
            . " ORDER BY {$column} ASC, id ASC LIMIT 1"
        );
        if (!$stmt) {
            throw new RuntimeException('Trash root query could not be prepared.');
        }
        $stmt->bind_param('s', $cutoff);
        $result = $stmt->execute() ? $stmt->get_result() : false;
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('Trash root result is unavailable.');
        }
        $root = $result->fetch_assoc();
        $result->free();
        $stmt->close();

        // A live row is never removed by the scheduled purge.
        $removed = is_array($root) ? trash_delete_rows($db, (string) $root['id'], $column) : null;
        $db->commit();
        opng_instrument_transaction_end('commit');

        return $removed;
    } catch (Throwable $exception) {
        try {
            $db->rollback();
        } catch (Throwable $rollbackException) {
            opng_log_exception('trash_purge_rollback_failed', $rollbackException);
        }
        opng_instrument_transaction_end('rollback');
        throw $exception;
    }
}

/**
 * Physically delete the threads that passed their deadline, in bounded batches.
 *
 * Each thread is removed in its own transaction after taking the global
 * counter and its accounts in the documented order. The run stops after
 * $batchSize threads or $maxSeconds, so a large backlog cannot hold the global
 * lock for the whole purge; the next run resumes with the remaining roots
 * (P03).
 *
 * @return array{purged: int, bytes: int, threads: int, remaining: int}
 */
function trash_purge_expired(
    mysqli $db,
    ?int $days = null,
    int $batchSize = OPNG_TRASH_PURGE_BATCH,
    int $maxSeconds = 20
): array {
    $cutoffs = trash_purge_cutoffs($days);
    $batchSize = max(1, min($batchSize, 5000));
    $maxSeconds = max(1, min($maxSeconds, 300));
    $started = time();
    $purged = 0;
    $bytes = 0;
    $threads = 0;

    foreach ($cutoffs as $column => $cutoff) {
        while ($threads < $batchSize && time() - $started < $maxSeconds) {
            $removed = trash_purge_next($db, $column, $cutoff);
            if ($removed === null) {
                break;
            }
            $purged += $removed['entries'];
            $bytes += $removed['bytes'];
            $threads++;
        }
    }

    return [
        'purged' => $purged,
        'bytes' => $bytes,
        'threads' => $threads,
        'remaining' => trash_count_overdue($db, $cutoffs) ?? 0,
    ];
}

/**
 * Permanently delete one thread now. Used by the administrator trash view.
 */
function trash_purge_thread(mysqli $db, string $entryId): bool
{
    $db->begin_transaction();
    try {
        if (global_quota_lock($db) === null) {
            throw new RuntimeException('Global storage counter is unavailable.');
        }
        $rootId = trash_thread_root_id($db, $entryId);
        if ($rootId === null) {
            $db->rollback();
            return false;
        }

        // Only trashed threads can be purged. Without this guard a crafted
        // request could permanently delete a live paste through the trash view.
        $check = $db->prepare(
            'SELECT deleted_at FROM entries WHERE id = ? AND deleted_at IS NOT NULL'
        );
        if (!$check) {
            throw new RuntimeException('Trash state query could not be prepared.');
        }
        $check->bind_param('s', $rootId);
        if (!$check->execute()) {
            $check->close();
            throw new RuntimeException('Trash state query failed.');
        }
        $checkResult = $check->get_result();
        $trashed = $checkResult ? $checkResult->fetch_assoc() : null;
        if ($checkResult instanceof mysqli_result) {
            $checkResult->free();
        }
        $check->close();
        if (!is_array($trashed)) {
            $db->rollback();
            return false;
        }

        trash_delete_rows($db, $rootId);
        $db->commit();
        return true;
    } catch (Throwable $exception) {
        try {
            $db->rollback();
        } catch (Throwable $rollbackException) {
            opng_log_exception('trash_purge_thread_rollback_failed', $rollbackException);
        }
        throw $exception;
    }
}
