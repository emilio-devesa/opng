<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once(__DIR__ . '/http_input.php');
require_once(__DIR__ . '/session.php');

/**
 * Return the authenticated account's role from the session.
 *
 * db_connect() has already validated the session against users.session_version,
 * so no extra query (and no locking read) is needed here. Public pages that use
 * this helper therefore do not hit `users` just to read the role.
 */
function refresh_account_role(mysqli $db): ?string
{
    if (!isset($_SESSION['user_id'])) {
        unset($_SESSION['role']);
        return null;
    }

    $role = $_SESSION['role'] ?? null;
    if (!is_string($role) || ($role !== 'admin' && $role !== 'user')) {
        return null;
    }

    return $role;
}

/**
 * Identity of the current visitor: guests have no id.
 *
 * It needs an open connection because db_connect() is what revokes a stale
 * session. Reading $_SESSION before that point would keep a revoked identity
 * for one more request (SEC-35).
 *
 * @return array{id: int|null, role: string}
 */
function current_viewer(mysqli $db): array
{
    $role = refresh_account_role($db);
    $id = $role === null ? null : http_positive_integer($_SESSION['user_id'] ?? null);

    return $id === null ? ['id' => null, 'role' => 'guest'] : ['id' => $id, 'role' => $role];
}
