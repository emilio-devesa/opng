<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// bootstrap.php
// Shared entry-point bootstrap (HYG-08).
//
// Every web entry point used to repeat the same require list in a fragile
// order. This file registers the class autoloader and loads the foundation
// function libraries once; entry points only require their domain modules.
//
// Existing code keeps using plain functions. The autoloader is for future
// classes under the Opng\ namespace, mapped to src/classes/ (or to the
// directory in OPNG_CLASSES_DIR when a test overrides it).
//
//     require_once __DIR__ . '/bootstrap.php';      // src/*.php
//     require_once __DIR__ . '/../bootstrap.php';   // src/admin, src/auth

/**
 * Hide PHP diagnostics from web visitors (SEC-31). The deployment profile
 * should also disable display_errors; this runtime guard covers hosts that do
 * not load deploy/php/opng.ini. CLI tools keep their configured value.
 */
function opng_harden_error_display(string $sapi = PHP_SAPI): void
{
    if ($sapi === 'cli') {
        return;
    }

    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

opng_harden_error_display();

if (!defined('OPNG_CLASSES_DIR')) {
    define('OPNG_CLASSES_DIR', __DIR__ . '/classes');
}

/**
 * Resolve an Opng\ class name to a file below OPNG_CLASSES_DIR.
 */
function opng_class_path(string $class): ?string
{
    $prefix = 'Opng\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return null;
    }

    $relative = substr($class, strlen($prefix));
    if ($relative === '' || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $relative) !== 1) {
        return null;
    }

    $path = rtrim(OPNG_CLASSES_DIR, '/\\')
        . '/'
        . str_replace('\\', '/', $relative)
        . '.php';

    return is_file($path) ? $path : null;
}

spl_autoload_register(static function (string $class): void {
    $path = opng_class_path($class);
    if ($path !== null) {
        require_once $path;
    }
});

// HEAD is a GET without the body, which PHP already leaves out (ROB-37).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

// Foundation libraries: constants, session helpers, input validation, shared
// messages, translations, logging, assets, CSRF, icons and the database
// helper. Domain modules (auth, captcha, backups, pagination, ...) stay in the
// entry points that need them.
require_once __DIR__ . '/includes/version.php';
require_once __DIR__ . '/includes/requirements.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/http_input.php';
require_once __DIR__ . '/includes/error_messages.php';
require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/includes/logging.php';
require_once __DIR__ . '/includes/assets.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/icons.php';
require_once __DIR__ . '/includes/hashing.php';
require_once __DIR__ . '/includes/db.php';

// Local configuration for classic installs. It is optional in CI and tests,
// where config.php does not exist. Load it before the entry point runs so
// putenv() values are available to feature checks that happen before the
// first database connection, such as mfa_key() on the enrollment page.
if (is_file(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}
