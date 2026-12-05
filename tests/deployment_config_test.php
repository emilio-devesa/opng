<?php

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

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: {$failure}\n");
}
if ($failures !== []) {
    exit(1);
}

echo "Deployment configuration contracts passed: Apache denies internal paths, root fallback exists, and Nginx denies development material.\n";
