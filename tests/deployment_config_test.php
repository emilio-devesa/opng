<?php

// SPDX-License-Identifier: GPL-2.0-or-later

$root = dirname(__DIR__);
$failures = [];

function contains_all(string $label, string $source, array $markers, array &$failures): void
{
    foreach ($markers as $marker) {
        if (!str_contains($source, $marker)) {
            $failures[] = "{$label} is missing: {$marker}";
        }
    }
}

$htaccess_path = $root . '/src/.htaccess';
$htaccess = is_file($htaccess_path) ? file_get_contents($htaccess_path) : false;
if (!is_string($htaccess)) {
    $failures[] = 'src/.htaccess is missing';
} else {
    contains_all('src/.htaccess', $htaccess, [
        'RewriteRule ^includes',
        'RewriteRule ^classes',
        'ErrorDocument 404 /404.php',
        'ErrorDocument 500 /500.php',
        'RewriteRule ^install\\.php$',
        'Strict-Transport-Security',
        'Cache-Control "public, max-age=31536000, immutable"',
        'Options -Indexes',
        "form-action 'self'",
        'Permissions-Policy',
        'Cross-Origin-Opener-Policy',
        'Cross-Origin-Resource-Policy',
    ], $failures);
}

$apache_path = $root . '/deploy/apache/htaccess';
$apache_htaccess = is_file($apache_path) ? file_get_contents($apache_path) : false;
if (!is_string($apache_htaccess)) {
    $failures[] = 'deploy/apache/htaccess is missing';
} else {
    contains_all('deploy/apache/htaccess', $apache_htaccess, [
        'RewriteRule ^classes',
        'ErrorDocument 404 /404.php',
        'ErrorDocument 500 /500.php',
        'Strict-Transport-Security',
        "form-action 'self'",
        'Permissions-Policy',
        'Cross-Origin-Opener-Policy',
        'Cross-Origin-Resource-Policy',
    ], $failures);
}

$root_htaccess_path = $root . '/.htaccess';
$root_htaccess = is_file($root_htaccess_path) ? file_get_contents($root_htaccess_path) : false;
if (!is_string($root_htaccess)) {
    $failures[] = 'The repository-root .htaccess fallback is missing';
} else {
    contains_all('Repository-root .htaccess', $root_htaccess, [
        'RewriteRule ^src',
        'Options -Indexes',
    ], $failures);
}

$nginx = file_get_contents($root . '/deploy/nginx/opng.conf');
if (!is_string($nginx)) {
    $failures[] = 'deploy/nginx/opng.conf is missing';
} else {
    contains_all('deploy/nginx/opng.conf', $nginx, [
        'location ^~ /includes/',
        'location ^~ /classes/',
        'location = /install.php',
        'location ^~ /api/v1/',
        'location ^~ /api/v2/',
        '$document_root/api/v2/index.php',
        'tests|tools|database|deploy|docs',
        'Strict-Transport-Security',
        "form-action 'self'",
        'Permissions-Policy',
        'Cross-Origin-Opener-Policy',
        'Cross-Origin-Resource-Policy',
    ], $failures);
}

$apple_nginx = file_get_contents($root . '/deploy/apple-container/nginx.conf');
if (!is_string($apple_nginx)) {
    $failures[] = 'deploy/apple-container/nginx.conf is missing';
} else {
    contains_all('deploy/apple-container/nginx.conf', $apple_nginx, [
        'location ^~ /classes/',
        'location ^~ /api/v1/',
        'location ^~ /api/v2/',
        '$document_root/api/v2/index.php',
        "form-action 'self'",
        'Permissions-Policy',
        'Cross-Origin-Opener-Policy',
        'Cross-Origin-Resource-Policy',
    ], $failures);
}

$layout_header = file_get_contents($root . '/src/includes/layout_header.php');
if (!is_string($layout_header)) {
    $failures[] = 'src/includes/layout_header.php is missing';
} else {
    contains_all('src/includes/layout_header.php', $layout_header, [
        "form-action 'self'",
        'Permissions-Policy',
        'Cross-Origin-Opener-Policy: same-origin',
        'Cross-Origin-Resource-Policy: same-origin',
    ], $failures);
}

$healthz = file_get_contents($root . '/src/healthz.php');
if (!is_string($healthz)) {
    $failures[] = 'src/healthz.php is missing';
} else {
    contains_all('src/healthz.php', $healthz, [
        'Permissions-Policy',
        'Cross-Origin-Opener-Policy: same-origin',
        'Cross-Origin-Resource-Policy: same-origin',
    ], $failures);
}

$readme = file_get_contents($root . '/README.md');
if (!is_string($readme) || !str_contains($readme, 'Use `src/` as the document root')) {
    $failures[] = 'README.md does not state the required document root';
}
if (
    !is_string($readme)
    || !str_contains($readme, 'deploy/php/opng.ini')
    || !str_contains($readme, 'deploy/nginx/gzip.conf')
) {
    $failures[] = 'README.md does not document the OPcache and gzip deployment files';
}

$php_ini_path = $root . '/deploy/php/opng.ini';
$php_ini = is_file($php_ini_path) ? file_get_contents($php_ini_path) : false;
if (!is_string($php_ini)) {
    $failures[] = 'deploy/php/opng.ini is missing';
} else {
    contains_all('deploy/php/opng.ini', $php_ini, [
        'opcache.enable = 1',
        'opcache.validate_timestamps = 0',
        'realpath_cache_size',
        'display_errors = Off',
        'max_execution_time = 60',
        'post_max_size = 4M',
    ], $failures);
}

$gzip_path = $root . '/deploy/nginx/gzip.conf';
$gzip = is_file($gzip_path) ? file_get_contents($gzip_path) : false;
if (!is_string($gzip)) {
    $failures[] = 'deploy/nginx/gzip.conf is missing';
} else {
    contains_all('deploy/nginx/gzip.conf', $gzip, [
        'gzip on;',
        'gzip_vary on;',
        'application/javascript',
        'application/json',
        'image/svg+xml',
    ], $failures);
}

// ROB-38/OPS-04: every server sends the same headers, once. The web server is
// their only source, so each profile must also drop the copy PHP sends.
$header_names = [
    'X-Content-Type-Options',
    'X-Frame-Options',
    'Referrer-Policy',
    'Content-Security-Policy',
    'Permissions-Policy',
    'Cross-Origin-Opener-Policy',
    'Cross-Origin-Resource-Policy',
    'Strict-Transport-Security',
];

/**
 * Header values of one profile outside per-file blocks, with Nginx map defaults
 * resolved. A header that is declared twice is reported as such.
 *
 * @param list<string> $names
 * @return array<string, string>
 */
function profile_headers(string $source, array $names): array
{
    $source = (string) preg_replace('/<Files\b.*?<\/Files>/s', '', $source);
    $values = [];
    foreach ($names as $name) {
        preg_match_all('/(?:Header always set|add_header)\s+' . preg_quote($name, '/') . '\s+(?:"([^"]*)"|(\$\w+))/', $source, $m);
        $value = count($m[0]) === 1 ? ($m[1][0] !== '' ? $m[1][0] : $m[2][0]) : count($m[0]) . ' declarations';
        if (str_starts_with($value, '$')) {
            $map = '/map \$uri ' . preg_quote($value, '/') . ' \{\s*default\s+(?|"([^"]*)"|([^";]+));/';
            $value = preg_match($map, $source, $default) === 1 ? $default[1] : "unknown {$value}";
        }
        $values[$name] = $value;
    }

    return $values;
}

$profiles = [
    'src/.htaccess' => 'Header onsuccess unset ',
    'deploy/apache/htaccess' => 'Header onsuccess unset ',
    'deploy/apache/opng.conf' => 'Header onsuccess unset ',
    'deploy/nginx/opng.conf' => 'fastcgi_hide_header ',
    'deploy/apple-container/nginx.conf' => 'fastcgi_hide_header ',
];
$reference = null;
foreach ($profiles as $profile => $hide) {
    $source = (string) file_get_contents($root . '/' . $profile);
    $headers = profile_headers($source, $header_names);
    $reference ??= $headers;
    foreach (array_keys(array_diff_assoc($headers, $reference)) as $name) {
        $failures[] = "{$profile} sends a different {$name}: {$headers[$name]}";
    }
    foreach (array_diff($header_names, ['Strict-Transport-Security']) as $name) {
        if (!str_contains($source, $hide . $name)) {
            $failures[] = "{$profile} would send {$name} twice: missing {$hide}{$name}";
        }
    }
    foreach (['reset_password.php' => 'no-referrer', 'healthz.php' => "default-src 'none'; frame-ancestors 'none'"] as $page => $value) {
        if (preg_match('/' . preg_quote($page, '/') . '[^}]*?' . preg_quote($value, '/') . '/s', $source) !== 1) {
            $failures[] = "{$profile} does not keep the stricter policy of {$page}";
        }
    }
}
foreach ($reference ?? [] as $name => $value) {
    if ($name !== 'Content-Security-Policy') {
        continue;
    }
    if (!is_string($layout_header) || !str_contains($layout_header, "{$name}: {$value}")) {
        $failures[] = "The shared layout sends a different {$name} than the web servers";
    }
}

$copy = (string) file_get_contents($root . '/deploy/apache/htaccess');
if (!is_string($htaccess) || !str_ends_with($copy, $htaccess)) {
    $failures[] = 'deploy/apache/htaccess is not a copy of src/.htaccess';
}

// In a virtual host the rewrite path keeps its leading slash; `^includes`
// would never match there.
$vhost = (string) file_get_contents($root . '/deploy/apache/opng.conf');
if (preg_match('/RewriteRule \^(?!\/)/', $vhost) === 1 || !str_contains($vhost, 'RewriteRule ^/includes')) {
    $failures[] = 'deploy/apache/opng.conf has rewrite rules that cannot match';
}
foreach (['deploy/nginx/opng.conf', 'deploy/apple-container/nginx.conf'] as $profile) {
    $source = (string) file_get_contents($root . '/' . $profile);
    if (preg_match('/location ~ \\\.php\$ \{\s*try_files \$uri \/404\.php;/', $source) !== 1) {
        $failures[] = "{$profile} sends missing scripts to PHP instead of the 404 page";
    }
}
if (!is_string($apple_nginx) || !str_contains($apple_nginx, 'gzip on;') || !str_contains($apple_nginx, 'gzip_vary on;')) {
    $failures[] = 'deploy/apple-container/nginx.conf serves static assets uncompressed';
}

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: {$failure}\n");
}
if ($failures !== []) {
    exit(1);
}

echo "Deployment configuration contracts passed: Apache denies internal paths, root fallback exists, and Nginx denies development material.\n";
