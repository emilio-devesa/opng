<?php

// SPDX-License-Identifier: GPL-2.0-or-later

require_once __DIR__ . '/../bootstrap.php';
session_start_secured();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: ../index.php", true, 303);
    exit;
}

if (!csrf_valid($_POST['csrf_token'] ?? null)) {
    opng_error_redirect('error_csrf', '../error.php');
}

$_SESSION = [];
$cookie_parameters = session_get_cookie_params();
if (ini_get('session.use_cookies')) {
    $cookie_removed = setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $cookie_parameters['path'],
        'domain' => $cookie_parameters['domain'],
        'secure' => $cookie_parameters['secure'],
        'httponly' => $cookie_parameters['httponly'],
        'samesite' => $cookie_parameters['samesite'],
    ]);
    if (!$cookie_removed) {
        error_log("OPNG logout.php: could not expire the session cookie");
    }
}

if (!session_destroy()) {
    error_log("OPNG logout.php: could not destroy the session");
    http_response_code(500);
    exit;
}

header("Location: ../index.php", true, 303);
exit;
