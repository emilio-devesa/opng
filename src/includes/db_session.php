<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/db_session.php
// Settings that every database connection of the application shares.

/**
 * OPNG stores text as utf8mb4 and dates in UTC. NOW() and the column defaults
 * use the time zone of the session, which otherwise is the one of the server
 * (ROB-31).
 */
function db_configure_session(mysqli $db): void
{
    $db->set_charset('utf8mb4');
    $db->query("SET time_zone = '+00:00'");
}
