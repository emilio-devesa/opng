<?php

// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Classic release contracts (F2).
 *
 * Pure PHP checks for the release tooling, docs and server configs, plus a
 * real build into a temporary directory that verifies the package contents,
 * exclusions and SHA-256 sums. The build uses PHP, zip and tar only; it does
 * not need Composer, Node or a database.
 */

$root = dirname(__DIR__);
$failures = [];

function expect_release(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
        return;
    }

    echo "PASS: {$message}\n";
}

foreach ([
    'tools/install.php',
    'tools/create_admin.php',
    'tools/restore.php',
    'tools/build_release.sh',
    'database/schema.sql',
    'docs/INSTALL-CLASSIC.md',
    'docs/UPGRADING.md',
    'docs/BACKUP-RESTORE.md',
    'docs/SECURITY.md',
    'deploy/apache/opng.conf',
    'deploy/apache/htaccess',
    'deploy/nginx/opng.conf',
    'deploy/php/opng.ini',
    '.github/workflows/ci-tests.yml',
    '.github/workflows/release.yml',
    '.github/workflows/container.yml',
    '.github/workflows/sources.yml',
] as $relative) {
    expect_release(
        is_file($root . '/' . $relative),
        "release file {$relative} exists",
        $failures
    );
}

// The supported platform has one declaration, and everything else must agree
// with it: otherwise nobody tests what the guides promise (CI-06, DOC-06).
require $root . '/src/includes/requirements.php';
require $root . '/src/includes/version.php';

/**
 * @param list<string> $files
 * @return list<string> every distinct first group of the pattern in the files
 */
function release_mentions(string $root, array $files, string $pattern): array
{
    $found = [];
    foreach ($files as $file) {
        preg_match_all($pattern, (string) file_get_contents("{$root}/{$file}"), $matches);
        $found = [...$found, ...$matches[1]];
    }
    $found = array_values(array_unique($found));
    sort($found);

    return $found;
}

/**
 * @param array<string> $problems
 */
function expect_release_none(array $problems, string $message, array &$failures): void
{
    expect_release($problems === [], $message . ($problems === [] ? '' : ': ' . implode(', ', $problems)), $failures);
}

preg_match_all('/>=((\d+\.\d+)\.\d+)/', OPNG_PHP_REQUIREMENT, $php);
[, $php_minimums, $php_branches] = $php;
$workflows = ['.github/workflows/ci-tests.yml', '.github/workflows/release.yml', '.github/workflows/container.yml'];
$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 16, JSON_THROW_ON_ERROR);
$extensions = array_keys(array_filter(
    $composer['require'],
    static fn (string $package): bool => str_starts_with($package, 'ext-'),
    ARRAY_FILTER_USE_KEY
));
sort($extensions);
expect_release(
    $composer['require']['php'] === OPNG_PHP_REQUIREMENT
    && $extensions === array_map(static fn (string $name): string => "ext-{$name}", OPNG_PHP_EXTENSIONS),
    'composer.json requires the PHP patches and extensions that the application checks',
    $failures
);
expect_release(
    release_mentions($root, $workflows, '/^\s+php: \[(.+)\]$/m') === ["'" . implode("', '", $php_branches) . "'"]
    && array_diff(release_mentions($root, $workflows, "/php-version: '([^']+)'/"), $php_branches) === [],
    'CI runs on every supported PHP branch and on no other',
    $failures
);
expect_release(
    release_mentions(
        $root,
        [...$workflows, 'deploy/apple-container/start.sh', 'tests/deployment_http_test.sh'],
        '/\b((?:mysql|mariadb):\d[\d.]*)/'
    ) === ['mariadb:' . (int) OPNG_MARIADB_REQUIREMENT, 'mysql:' . OPNG_MYSQL_REQUIREMENT],
    'CI and the container scripts use the oldest supported database versions',
    $failures
);
$base_image = release_mentions(
    $root,
    ['deploy/apple-container/Containerfile'],
    '/^FROM php:(\d+\.\d+\.\d+)-fpm-alpine@sha256:[0-9a-f]{64} AS app$/m'
);
expect_release(
    count($base_image) === 1 && opng_php_version_supported($base_image[0])
    && preg_match(
        '#package-ecosystem: docker\s+directory: /deploy/apple-container\s#',
        (string) file_get_contents($root . '/.github/dependabot.yml')
    ) === 1,
    'the image pins a supported PHP version by digest, and Dependabot updates it',
    $failures
);
foreach (['README.md', 'docs/INSTALL-CLASSIC.md'] as $guide) {
    preg_match('/^## [^\n]*Requirements$(.*?)^##/ms', (string) file_get_contents("{$root}/{$guide}"), $section);
    $promised = [
        ...$php_minimums,
        ...array_map(static fn (string $name): string => "`{$name}`", OPNG_PHP_EXTENSIONS),
        'MySQL ' . OPNG_MYSQL_REQUIREMENT,
        'MariaDB ' . (int) OPNG_MARIADB_REQUIREMENT,
    ];
    $missing = array_filter(
        $promised,
        static fn (string $item): bool => !str_contains(str_replace('**', '', $section[1] ?? ''), $item)
    );
    expect_release_none($missing, "{$guide} lists the supported platform", $failures);
}
$guides = ['README.md', 'CONTRIBUTING.md', 'docs/INSTALL-CLASSIC.md', 'docs/APPLE-CONTAINER.md',
    'docs/ARCHITECTURE.md', 'docs/BACKUP-RESTORE.md', 'docs/SECURITY.md'];
$stale = release_mentions($root, $guides, '/\b(PHP (?:[57]\.\d|8\.[0-2])|MySQL (?:5\.\d|8\.0)|MariaDB 10|MAMP)\b/');
expect_release_none($stale, 'no guide mentions an unsupported platform', $failures);

$released = ['README.md', 'docs/APPLE-CONTAINER.md', 'deploy/apple-container/Containerfile',
    'deploy/apple-container/start.sh', 'deploy/apple-container/restore.sh', 'tools/build_release.sh'];
foreach ($released as $file) {
    expect_release(
        release_mentions(
            $root,
            [$file],
            '#(?:NG v|version:\*\* `|opng-app[:-]|/opng:|download/v|--version )(\d+\.\d+\.\d+)#'
        ) === [OPNG_VERSION],
        "{$file} names the version " . OPNG_VERSION,
        $failures
    );
}
$changelog = (string) file_get_contents($root . '/CHANGELOG.md');
expect_release(
    preg_match('/^## Version (\S+) \((?:unreleased|\d{4}-\d{2}-\d{2})\)$/m', $changelog, $latest) === 1
    && $latest[1] === OPNG_VERSION,
    'the changelog begins with the version ' . OPNG_VERSION,
    $failures
);

// The constants of the application share the prefix of its settings.
$code = [];
foreach (['src', 'tools'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}")) as $file) {
        if ($file->getExtension() === 'php' && !str_starts_with($file->getFilename(), 'config.')) {
            $code[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
}
$constants = release_mentions($root, $code, "/(?:define\(|const )'?(OPNG_\w+)/");
$settings = array_filter(
    release_mentions($root, $code, "/'(OPNG_[A-Z0-9_]+)'/"),
    // The doctor only looks for a leftover of the third one.
    static fn (string $name): bool => !str_starts_with($name, 'OPNG_TEST_')
        && !in_array($name, ['OPNG_SEED_PASSWORD', 'OPNG_INSTALL_DB_NAME'], true)
        && (!in_array($name, $constants, true) || str_starts_with($name, 'OPNG_SESSION_'))
);
expect_release(count($settings) > 40, 'the settings of the application can be found in its code', $failures);
expect_release_none(
    array_diff($settings, release_mentions($root, ['src/config.example.php'], '/\b(OPNG_[A-Z0-9_]+)\b/')),
    'src/config.example.php documents every setting',
    $failures
);

foreach (['install.php', 'create_admin.php', 'restore.php'] as $tool) {
    $source = file_get_contents($root . '/tools/' . $tool);
    expect_release(
        is_string($source) && str_contains($source, "PHP_SAPI !== 'cli'"),
        "tools/{$tool} refuses web execution",
        $failures
    );
}

$install_wrapper = file_get_contents($root . '/tools/install.php');
expect_release(
    is_string($install_wrapper)
    && str_contains($install_wrapper, "require __DIR__ . '/../src/install.php'"),
    'tools/install.php delegates to the canonical installer',
    $failures
);

$create_admin = file_get_contents($root . '/tools/create_admin.php');
expect_release(
    is_string($create_admin)
    && str_contains($create_admin, '--if-empty')
    && str_contains($create_admin, '--print-sql')
    && str_contains($create_admin, 'OPNG_ADMIN_PASSWORD')
    && str_contains($create_admin, 'An administrator already exists')
    && str_contains($create_admin, 'password_validation_error')
    && str_contains($create_admin, '--allow-argv-password')
    && str_contains($create_admin, 'is rejected because argv is visible')
    && str_contains($create_admin, 'reusable password hash')
    && !str_contains($create_admin, 'shell_exec(\'stty echo\')'),
    'create_admin supports safe unattended provisioning and SQL fallback',
    $failures
);

$restore = file_get_contents($root . '/tools/restore.php');
expect_release(
    is_string($restore)
    && str_contains($restore, '--allow-database-statements')
    && str_contains($restore, 'CREATE\\s+DATABASE')
    && str_contains($restore, 'external_backup_stream_checksum(')
    && str_contains($restore, 'Type RESTORE to continue')
    && str_contains($restore, 'OPNG_MYSQL_CLIENT')
    && str_contains($restore, 'chmod($temporary_options, 0600)')
    && !str_contains($restore, '--password='),
    'restore verifies checksums, rejects database statements and never puts the password in argv',
    $failures
);

$build = file_get_contents($root . '/tools/build_release.sh');
expect_release(
    is_string($build)
    && str_contains($build, 'opng-${version}-classic.zip')
    && str_contains($build, 'opng-${version}-classic.tar.gz')
    && str_contains($build, 'src/config.php must never be packaged')
    && str_contains($build, 'SHA256SUMS')
    && str_contains($build, 'rm -f "$stage/tools/seed.php"')
    && is_executable($root . '/tools/build_release.sh'),
    'the release builder produces archives, excludes secrets and is executable',
    $failures
);

$apache = file_get_contents($root . '/deploy/apache/opng.conf');
expect_release(
    is_string($apache)
    && str_contains($apache, 'DocumentRoot /var/www/opng/src')
    && str_contains($apache, 'AllowOverride All')
    && str_contains($apache, 'Options -Indexes')
    && str_contains($apache, 'Require all denied')
    && str_contains($apache, 'LimitRequestBody 4194304')
    && str_contains($apache, 'Strict-Transport-Security')
    && str_contains($apache, 'proxy:unix:'),
    'the Apache example hardens the document root, body size and headers',
    $failures
);
$apache_htaccess = file_get_contents($root . '/deploy/apache/htaccess');
expect_release(
    is_string($apache_htaccess)
    && str_contains($apache_htaccess, 'includes')
    && str_contains($apache_htaccess, 'config\\.php')
    && str_contains($apache_htaccess, 'tests|tools|database|deploy|docs')
    && str_contains($apache_htaccess, 'Options -Indexes'),
    'the deployable htaccess denies internal paths',
    $failures
);

$nginx = file_get_contents($root . '/deploy/nginx/opng.conf');
expect_release(
    is_string($nginx)
    && str_contains($nginx, 'client_max_body_size 4m')
    && str_contains($nginx, 'location ^~ /includes/')
    && str_contains($nginx, 'location = /install.php')
    && str_contains($nginx, 'well-known')
    && str_contains($nginx, 'fastcgi_pass')
    && str_contains($nginx, 'healthz.php'),
    'the Nginx example denies internal paths and documents the health endpoint',
    $failures
);

$schema = file_get_contents($root . '/database/schema.sql');
expect_release(
    is_string($schema)
    && str_contains($schema, "INSERT IGNORE INTO schema_migrations (version) VALUES")
    && str_contains($schema, "('0004_entry_threads')")
    && str_contains($schema, 'CONSTRAINT fk_entries_parent'),
    'the canonical schema records every migration for the phpMyAdmin path',
    $failures
);

$release_workflow = file_get_contents($root . '/.github/workflows/release.yml');
expect_release(
    is_string($release_workflow)
    && str_contains($release_workflow, "tags:")
    && str_contains($release_workflow, "'v*'")
    && str_contains($release_workflow, 'tools/build_release.sh')
    && str_contains($release_workflow, 'SHA256SUMS')
    && str_contains($release_workflow, 'gh release create')
    && str_contains($release_workflow, 'mysql:8.4')
    && str_contains($release_workflow, 'OPNG_DB_USER: opng_runtime')
    && str_contains($release_workflow, 'tools/create_admin.php')
    && str_contains($release_workflow, 'healthz.php')
    && str_contains($release_workflow, "find /tmp/opng-smoke -mindepth 1 -maxdepth 1 -type d -name 'opng-*'")
    && str_contains($release_workflow, 'test -n "$package"'),
    'the release workflow tests, smoke-tests and publishes checksummed artifacts',
    $failures
);

$ci_tests_workflow = file_get_contents($root . '/.github/workflows/ci-tests.yml');
$ci_workflow = file_get_contents($root . '/.github/workflows/ci.yml');
expect_release(
    is_string($ci_tests_workflow)
    && str_contains($ci_tests_workflow, 'workflow_call:')
    && str_contains($ci_tests_workflow, 'database-mariadb:')
    && str_contains($ci_tests_workflow, 'accessibility:')
    && str_contains($ci_tests_workflow, 'php tests/release_contract_test.php')
    && str_contains($ci_tests_workflow, 'php tests/schema_drift_test.php')
    && str_contains($ci_tests_workflow, 'php tests/api_contract_test.php')
    && is_string($ci_workflow)
    && str_contains($ci_workflow, 'uses: ./.github/workflows/ci-tests.yml')
    && is_string($release_workflow)
    && str_contains($release_workflow, 'uses: ./.github/workflows/ci-tests.yml')
    && str_contains($release_workflow, 'needs: ci'),
    'the release workflow reuses the full CI suite before publishing',
    $failures
);

// CI-03: one pipeline publishes, and only after every other job has passed.
$workflow_job = static function (string $workflow, string $job): string {
    $found = preg_match('/^  ' . preg_quote($job, '/') . ':\n(?:(?:    .*)?\n)+/m', $workflow, $match);

    return $found === 1 ? $match[0] : '';
};
$container_workflow = file_get_contents($root . '/.github/workflows/container.yml');
$publish_job = is_string($release_workflow) ? $workflow_job($release_workflow, 'publish') : '';
expect_release(
    is_string($release_workflow)
    && is_string($container_workflow)
    && str_contains($workflow_job($release_workflow, 'ci'), 'needs: version')
    && str_contains($workflow_job($release_workflow, 'classic'), 'needs: ci')
    && str_contains($workflow_job($release_workflow, 'container'), 'needs: classic')
    && str_contains($workflow_job($release_workflow, 'container'), 'uses: ./.github/workflows/container.yml')
    && str_contains($publish_job, 'needs: [classic, container, sources]')
    && preg_match('/^on:\n  workflow_call:\n\n/m', $container_workflow) === 1,
    'the image and the GitHub Release wait for the tests and for each other',
    $failures
);
// OPS-10: the source code of the GPL programs is published with the image.
$sources_workflow = (string) file_get_contents($root . '/.github/workflows/sources.yml');
expect_release(
    is_string($release_workflow)
    && str_contains($workflow_job($release_workflow, 'sources'), 'needs: [version, container]')
    && str_contains($workflow_job($release_workflow, 'sources'), 'uses: ./.github/workflows/sources.yml')
    && str_contains($publish_job, 'SHA256SUMS-sources')
    && str_contains($sources_workflow, 'sh deploy/apple-container/sources.sh')
    && str_contains($sources_workflow, 'name: release-sources')
    && !str_contains($sources_workflow, ': write'),
    'every release includes the source code of the GPL programs of the image',
    $failures
);
expect_release(
    str_contains($publish_job, ':latest')
    && str_contains($publish_job, "steps.newest.outputs.value == 'true'")
    && is_string($container_workflow)
    && str_contains($container_workflow, 'flavor: latest=false')
    && !str_contains($container_workflow, 'value=latest'),
    'only the publish job moves latest, and never backwards',
    $failures
);

// Every first-party code file names its license; NOTICE covers the rest (DOC-07).
$without_license = [];
foreach (['src', 'tools', 'tests', 'deploy', 'database'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        if (
            preg_match('/\.(?:php|m?js|css|sh|py|sql)$|Containerfile$/', $path) === 1
            && !in_array($path, ['src/config.php'], true)
            && !str_starts_with($path, 'src/assets/vendor/')
            && !str_starts_with($path, 'database/migrations/')
            && !str_contains((string) file_get_contents($file->getPathname(), false, null, 0, 200), 'SPDX-License-Identifier: GPL-2.0-or-later')
        ) {
            $without_license[] = $path;
        }
    }
}
expect_release($without_license === [], 'every code file names its license: ' . implode(', ', $without_license), $failures);
$notice = (string) file_get_contents($root . '/NOTICE');
$vendor_build = (string) file_get_contents($root . '/tools/build_vendor.sh');
foreach (['highlight.js' => 'Highlight.js', 'qrcode-generator' => 'qrcode-generator'] as $package => $name) {
    expect_release(
        preg_match('/' . preg_quote($package, '/') . '@([\d.]+)/', $vendor_build, $bundled) === 1
        && str_contains($notice, "{$name} {$bundled[1]}")
        && str_contains($notice, "{$package}-{$bundled[1]}.tgz"),
        "NOTICE names the bundled version of {$package} and its source",
        $failures
    );
}

// CI-05: a tag of a third-party action can be moved; a commit cannot.
$unpinned = [];
foreach (glob($root . '/.github/workflows/*.yml') ?: [] as $workflow_path) {
    $workflow_source = (string) file_get_contents($workflow_path);
    preg_match_all('/uses:\s*(\S+)/', $workflow_source, $uses);
    foreach ($uses[1] as $reference) {
        if (!str_starts_with($reference, './') && preg_match('/@[0-9a-f]{40}$/', $reference) !== 1) {
            $unpinned[] = basename($workflow_path) . ' ' . $reference;
        }
    }
}
expect_release(
    $unpinned === [],
    'every external action is pinned to a commit' . ($unpinned === [] ? '' : ': ' . implode(', ', $unpinned)),
    $failures
);
expect_release(
    is_string($release_workflow)
    && preg_match('/^permissions:\n  contents: read\n\n/m', $release_workflow) === 1
    && is_string($ci_tests_workflow)
    && !str_contains($ci_tests_workflow, ': write')
    && is_string($ci_workflow)
    && !str_contains($ci_workflow, ': write'),
    'only the publishing jobs receive write permissions',
    $failures
);

expect_release(
    is_string($container_workflow)
    && str_contains($container_workflow, 'linux/arm64')
    && str_contains($container_workflow, 'ghcr.io')
    && str_contains($container_workflow, 'deploy/apple-container/Containerfile')
    && str_contains($container_workflow, 'sbom'),
    'the container workflow builds and publishes the arm64 image with an SBOM',
    $failures
);

foreach ([
    'docs/INSTALL-CLASSIC.md' => ['tools/install.php', 'tools/create_admin.php', 'phpMyAdmin', 'OPNG_FORCE_HTTPS'],
    'docs/UPGRADING.md' => ['tools/backup.php', 'tools/migrate.php', '0004_entry_threads', 'Rollback'],
    'docs/BACKUP-RESTORE.md' => ['CREATE DATABASE', 'tools/restore.php', 'checksum'],
    'docs/SECURITY.md' => ['tools/doctor.php', 'OPNG_TRUSTED_PROXIES', 'Reporting a vulnerability'],
] as $doc => $needles) {
    $contents = file_get_contents($root . '/' . $doc);
    foreach ($needles as $needle) {
        expect_release(
            is_string($contents) && str_contains($contents, $needle),
            "{$doc} documents '{$needle}'",
            $failures
        );
    }
}

// The bundled libraries change between versions, so an upgrade copies them too (DOC-03).
$upgrade_guide = (string) file_get_contents($root . '/docs/UPGRADING.md');
expect_release(
    preg_match('/^rsync (?:.*\\\\\n)+.*$/m', $upgrade_guide, $copy_command) === 1
    && preg_match_all("/--exclude '([^']+)'/", $copy_command[0], $preserved) > 0
    && $preserved[1] === ['src/config.php'],
    'the upgrade guide replaces every file except src/config.php',
    $failures
);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}

foreach (['zip', 'tar', 'bash', 'git'] as $command) {
    $path = shell_exec('command -v ' . escapeshellarg($command) . ' 2>/dev/null');
    if (!is_string($path) || trim($path) === '') {
        fwrite(STDERR, "SKIP: {$command} is not available; skipping the archive build check.\n");
        exit(0);
    }
}

/**
 * @param list<string> $command
 * @return array{int, string} exit code and combined output
 */
function release_run(array $command, string $directory): array
{
    $environment = getenv();
    $environment['PATH'] = dirname(PHP_BINARY) . ':' . ($environment['PATH'] ?? '');
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $directory, $environment);
    if (!is_resource($process)) {
        fwrite(STDERR, "FAIL: {$command[0]} could not be started.\n");
        exit(1);
    }
    $output = (string) stream_get_contents($pipes[1]);

    return [proc_close($process), $output];
}

// The builder packages the last commit (HYG-20): commit a copy of this tree.
$temporary = sys_get_temp_dir() . '/opng-release-' . bin2hex(random_bytes(4));
$source = $temporary . '/source';
[$code, $files] = release_run(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $root);
if ($code !== 0) {
    fwrite(STDERR, "SKIP: this is not a Git checkout; skipping the archive build check.\n");
    exit(0);
}
foreach (explode("\0", rtrim($files, "\0")) as $file) {
    if (!is_file("{$root}/{$file}")) {
        continue;
    }
    if (!is_dir(dirname("{$source}/{$file}"))) {
        mkdir(dirname("{$source}/{$file}"), 0755, true);
    }
    copy("{$root}/{$file}", "{$source}/{$file}");
}
foreach ([
    ['git', 'init', '--quiet'],
    ['git', 'add', '--all'],
    ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false',
        'commit', '--quiet', '--message', 'fixture'],
] as $command) {
    [$code, $output] = release_run($command, $source);
    if ($code !== 0) {
        fwrite(STDERR, "FAIL: the fixture repository could not be created: {$output}\n");
        exit(1);
    }
}

$version = '0.0.0-test';
$build_command = ['bash', $source . '/tools/build_release.sh', '--version', $version, '--output', $temporary];
file_put_contents($source . '/src/draft.php', "<?php\n");
[$code, $output] = release_run($build_command, $source);
expect_release(
    $code === 1 && str_contains($output, 'src/draft.php') && !is_file("{$temporary}/opng-{$version}-classic.zip"),
    'the builder stops and names the files that are not committed',
    $failures
);
unlink($source . '/src/draft.php');

// Ignored files do not stop it, and never reach the package.
file_put_contents($source . '/src/config.php', "<?php\n");
file_put_contents($source . '/database/dump.log', 'private');
[$code, $output] = release_run($build_command, $source);
if ($code !== 0) {
    fwrite(STDERR, "FAIL: the release builder failed:\n{$output}\n");
    exit(1);
}

$zip_path = $temporary . '/opng-' . $version . '-classic.zip';
$tar_path = $temporary . '/opng-' . $version . '-classic.tar.gz';
$sums_path = $temporary . '/SHA256SUMS';
foreach ([$zip_path, $tar_path, $sums_path] as $artifact) {
    expect_release(is_file($artifact) && filesize($artifact) > 0, basename($artifact) . ' was built', $failures);
}

$sums = is_file($sums_path) ? file_get_contents($sums_path) : '';
if (is_string($sums)) {
    foreach ([$zip_path, $tar_path] as $artifact) {
        $basename = basename($artifact);
        $expected = hash_file('sha256', $artifact);
        expect_release(
            is_string($expected)
            && preg_match('/^' . preg_quote($expected, '/') . '\s+' . preg_quote($basename, '/') . '$/m', $sums) === 1,
            $basename . ' matches the published SHA-256 sum',
            $failures
        );
    }
}

$zip_listing = shell_exec('unzip -Z1 ' . escapeshellarg($zip_path) . ' 2>/dev/null');
$tar_listing = shell_exec('tar -tzf ' . escapeshellarg($tar_path) . ' 2>/dev/null');
expect_release(
    is_string($zip_listing) && str_contains($zip_listing, 'opng-' . $version . '/src/config.example.php'),
    'the zip contains the configuration template',
    $failures
);
expect_release(
    is_string($tar_listing) && str_contains($tar_listing, 'opng-' . $version . '/database/schema.sql'),
    'the tarball contains the canonical schema',
    $failures
);
foreach (['README.md', 'CHANGELOG.md', 'LICENSE', 'NOTICE', 'SHA256SUMS', 'tools/install.php', 'docs/INSTALL-CLASSIC.md', 'deploy/apache/opng.conf', 'deploy/nginx/opng.conf'] as $required) {
    expect_release(
        is_string($zip_listing)
        && str_contains($zip_listing, 'opng-' . $version . '/' . $required),
        "the package includes {$required}",
        $failures
    );
}
foreach (['/tests/', '/.github/', '/composer.json', '/composer.lock', '/phpstan.neon', '/screenshots/', '/src/config.php', '/database/dump.log', '/.git/', '/tools/seed.php', '/tools/a11y_check.mjs', '/tools/build_', '/deploy/apple-container/'] as $excluded) {
    expect_release(
        is_string($zip_listing) && !str_contains($zip_listing, $excluded),
        "the package excludes {$excluded}",
        $failures
    );
}

shell_exec('rm -rf ' . escapeshellarg($temporary));

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: {$failure}\n");
}
if ($failures !== []) {
    exit(1);
}

echo "Release contracts passed: tools, docs, server configs, packaged contents and checksums.\n";
