<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/requirements.php
// Supported platform (HYG-12, CI-06). The doctor reports anything else, and the
// installer and the migrations refuse to run on it.
//
// Some PHP patch releases are excluded because of security or runtime bugs.
// composer.json, the guides and the CI matrix declare the same values, and
// tests/release_contract_test.php compares them.

const OPNG_PHP_REQUIREMENT = '>=8.3.36 <8.4.0 || >=8.4.27 <8.5.0 || >=8.5.12 <9.0.0';
const OPNG_PHP_EXTENSIONS = ['ctype', 'dom', 'gd', 'mbstring', 'mysqli', 'openssl'];
const OPNG_MYSQL_REQUIREMENT = '8.4';
const OPNG_MARIADB_REQUIREMENT = '11.0';

/**
 * Whether a PHP version string is inside the supported patch range.
 */
function opng_php_version_supported(string $version): bool
{
    foreach (explode(' || ', OPNG_PHP_REQUIREMENT) as $branch) {
        [$from, $before] = explode(' ', str_replace(['>=', '<'], '', $branch));
        if (version_compare($version, $from, '>=') && version_compare($version, $before, '<')) {
            return true;
        }
    }

    return false;
}

/**
 * Whether a database server is supported, given its mysqli::$server_info.
 */
function opng_database_supported(string $server_info): bool
{
    $is_mariadb = stripos($server_info, 'mariadb') !== false;

    return version_compare($server_info, $is_mariadb ? OPNG_MARIADB_REQUIREMENT : OPNG_MYSQL_REQUIREMENT, '>=');
}

function opng_database_requirement(): string
{
    return 'MySQL ' . OPNG_MYSQL_REQUIREMENT . ' or MariaDB ' . OPNG_MARIADB_REQUIREMENT . ', or later';
}
