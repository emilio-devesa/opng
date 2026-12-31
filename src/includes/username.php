<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/username.php
// Names that a visitor must not register (SEC-48).

// The listing signs anonymous pastes as "Guest" in the visitor's language. The
// other names pass for the people who run the site.
const OPNG_RESERVED_USERNAMES = [
    'guest', 'invitado', 'gast', 'invité', 'visitante', '访客', 'anonymous',
    'admin', 'administrator', 'moderator', 'opng', 'root', 'staff', 'support', 'system',
];

/**
 * Whether a name is reserved. The database compares it with the collation of
 * the unique index on users.username, so case, accents and full-width letters
 * do not make a different name.
 */
function username_is_reserved(mysqli $db, string $username): bool
{
    $names = implode(',', array_fill(0, count(OPNG_RESERVED_USERNAMES), '?'));
    $stmt = $db->prepare("SELECT ? COLLATE utf8mb4_unicode_ci IN ({$names}) AS reserved");
    if (!$stmt) {
        throw new RuntimeException('Reserved name query could not be prepared.');
    }
    $stmt->execute([$username, ...OPNG_RESERVED_USERNAMES]);
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return is_array($row) && (int) $row['reserved'] === 1;
}
