<?php
/**
 * End-to-end regression test for the backup, restore and migrate CLI tools
 * (SEC-42, SEC-43, ROB-25, ROB-28).
 *
 * Runs the real tools from an isolated copy of the application, with the DML
 * runtime account and the separate migration account described in the
 * documentation. Every rejected restore must leave the target database as it
 * was, and no run may leave credentials or decrypted dumps behind.
 *
 * Opt-in only: requires OPNG_TEST_ALLOW_DATABASE_FIXTURES=1 and an account that
 * can create and drop databases and users. Never point it at production.
 */

require __DIR__ . '/../src/includes/schema.php';

function restore_tool_fail(string $message): never
{
    throw new RuntimeException($message);
}

function restore_tool_assert(bool $condition, string $message): void
{
    if (!$condition) {
        restore_tool_fail($message);
    }
    echo "PASS: {$message}\n";
}

function restore_tool_copy(string $source, string $target): void
{
    mkdir($target, 0700, true);
    foreach (scandir($source) ?: [] as $name) {
        // Never read a developer's real configuration.
        if ($name === '.' || $name === '..' || $name === 'config.php') {
            continue;
        }
        is_dir("{$source}/{$name}")
            ? restore_tool_copy("{$source}/{$name}", "{$target}/{$name}")
            : copy("{$source}/{$name}", "{$target}/{$name}");
    }
}

function restore_tool_remove(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                restore_tool_remove("{$path}/{$name}");
            }
        }
        rmdir($path);
    } else {
        unlink($path);
    }
}

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 * @return array{code: int, out: string, err: string}
 */
function restore_tool_run(array $command, array $environment, string $input = ''): array
{
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $environment);
    if (!is_resource($process)) {
        restore_tool_fail('a tool could not be started');
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
}

if (getenv('OPNG_TEST_ALLOW_DATABASE_FIXTURES') !== '1') {
    require_once __DIR__ . '/fixture_skip.php';
    fixture_skip('set OPNG_TEST_ALLOW_DATABASE_FIXTURES=1 to run the restore tool test.');
}

$host = getenv('OPNG_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('OPNG_TEST_DB_PORT') ?: 3306);
$user = getenv('OPNG_TEST_DB_USER') ?: '';
$password = getenv('OPNG_TEST_DB_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "FAIL: set OPNG_TEST_DB_USER (and OPNG_TEST_DB_PASS) to run the restore tool test.\n");
    exit(1);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$suffix = bin2hex(random_bytes(4));
$database = "opng_restore_{$suffix}";
$runtime_user = "opng_rt_{$suffix}";
$migration_user = "opng_mg_{$suffix}";
$partial_user = "opng_pt_{$suffix}";
$runtime_password = bin2hex(random_bytes(12)) . 'A!';
// Option files treat "#" as a comment, strip spaces and expand backslashes.
$migration_password = ' ab#cd "e\\f\'; g=' . bin2hex(random_bytes(8)) . 'Z! ';
$directory = sys_get_temp_dir() . "/opng_restore_tool_{$suffix}";
$app = "{$directory}/app";
$temporary = "{$directory}/tmp";
$exit_code = 0;
$admin = null;

try {
    mkdir($directory, 0700);
    mkdir($temporary, 0700);
    mkdir("{$directory}/home", 0700);
    foreach (['src', 'tools', 'database'] as $part) {
        restore_tool_copy(dirname(__DIR__) . "/{$part}", "{$app}/{$part}");
    }
    copy("{$app}/src/config.example.php", "{$app}/src/config.php");
    // A personal option file must not redirect a restore to another server.
    // The second group is the documented setting for a MariaDB client that
    // connects to MySQL's self-signed certificate; MySQL's client ignores it.
    file_put_contents(
        "{$directory}/home/.my.cnf",
        "[client]\nhost=192.0.2.1\nuser=somebody\n\n[client-mariadb]\ndisable-ssl-verify-server-cert\n"
    );

    $admin = new mysqli($host, $user, $password, null, $port);
    $admin->set_charset('utf8mb4');
    $admin->query("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    foreach (
        [
        [$runtime_user, $runtime_password, 'SELECT, INSERT, UPDATE, DELETE'],
        [$partial_user, $runtime_password, 'SELECT, INSERT, UPDATE, DELETE, CREATE, REFERENCES'],
        [
            $migration_user,
            $migration_password,
            'SELECT, INSERT, UPDATE, CREATE, ALTER, INDEX, DROP, REFERENCES',
        ],
        ] as [$account, $secret, $grants]
    ) {
        $admin->query("CREATE USER '{$account}'@'%' IDENTIFIED BY '" . $admin->real_escape_string($secret) . "'");
        $admin->query("GRANT {$grants} ON `{$database}`.* TO '{$account}'@'%'");
    }
    $admin->select_db($database);
    foreach (schema_split_sql((string) file_get_contents("{$app}/database/schema.sql")) as $statement) {
        $admin->query($statement);
    }
    $admin->query("INSERT INTO entries (id, language, topic, text) VALUES ('kept', 'text', 'in the dump', 'ñ ''quoted''')");

    $key = base64_encode(random_bytes(32));
    $runtime = [
        'PATH' => (string) getenv('PATH'),
        'HOME' => "{$directory}/home",
        'TMPDIR' => $temporary,
        'OPNG_DB_HOST' => "{$host}:{$port}",
        'OPNG_DB_NAME' => $database,
        'OPNG_DB_USER' => $runtime_user,
        'OPNG_DB_PASS' => $runtime_password,
    ];
    $migration = $runtime + [
        'OPNG_INSTALL_DB_HOST' => $host,
        'OPNG_INSTALL_DB_PORT' => (string) $port,
        'OPNG_INSTALL_DB_USER' => $migration_user,
        'OPNG_INSTALL_DB_PASS' => $migration_password,
    ];
    $php = static fn (string $tool, string ...$arguments): array => [PHP_BINARY, "{$app}/tools/{$tool}", ...$arguments];

    $plain = "{$directory}/backup.sql";
    touch($plain);
    chmod($plain, 0644);
    $result = restore_tool_run($php('backup.php', $plain), $runtime);
    clearstatcache();
    restore_tool_assert($result['code'] === 0, 'tools/backup.php runs with the DML runtime account');
    restore_tool_assert(
        (fileperms($plain) & 0777) === 0600,
        'the dump is only readable by its owner, even when the destination existed with a wider mode'
    );
    file_put_contents("{$plain}.sha256", hash_file('sha256', $plain) . "  backup.sql\n");

    $result = restore_tool_run(
        $php('backup_external.php'),
        $runtime + ['OPNG_BACKUP_TARGET' => 'local', 'OPNG_BACKUP_DIR' => $directory, 'OPNG_BACKUP_KEY' => $key]
    );
    $encrypted = (glob("{$directory}/opng-*.enc") ?: [''])[0];
    restore_tool_assert(
        $result['code'] === 0 && is_file($encrypted) && is_file("{$encrypted}.sha256"),
        'tools/backup_external.php writes an encrypted backup and its sidecar'
    );
    $truncated = "{$directory}/truncated.enc";
    file_put_contents($truncated, substr((string) file_get_contents($encrypted), 0, -9));
    file_put_contents("{$directory}/wrong.sha256", str_repeat('0', 64) . "  backup.sql\n");

    // From here on the database differs from the dump: "sentinel" exists only
    // in the live database and must survive every rejected restore.
    $admin->query("INSERT INTO entries (id, language, topic, text) VALUES ('sentinel', 'text', 'live', 'live')");
    $ids = static function () use ($admin): string {
        $result = $admin->query('SELECT GROUP_CONCAT(id ORDER BY id) FROM entries');
        return (string) ($result->fetch_row()[0] ?? '');
    };
    $tables = static function () use ($admin): array {
        return array_column($admin->query('SHOW TABLES')->fetch_all(), 0);
    };
    $all_tables = $tables();

    foreach (
        [
        'a DML-only account' => [
            ["--file={$plain}"], $runtime, 'OPNG_INSTALL_DB_USER',
        ],
        'an encrypted backup without its key' => [
            ["--file={$encrypted}"], $migration, 'OPNG_BACKUP_KEY',
        ],
        'an encrypted backup with the wrong key' => [
            ["--file={$encrypted}"],
            $migration + ['OPNG_BACKUP_KEY' => base64_encode(random_bytes(32))],
            'could not be decrypted',
        ],
        'a truncated encrypted backup' => [
            ["--file={$truncated}"], $migration + ['OPNG_BACKUP_KEY' => $key], 'truncated',
        ],
        'a plain dump with another checksum' => [
            ["--file={$plain}", "--checksum={$directory}/wrong.sha256"], $migration, 'checksum does not match',
        ],
        'an encrypted dump with another checksum' => [
            ["--file={$encrypted}", "--checksum={$directory}/wrong.sha256"],
            $migration + ['OPNG_BACKUP_KEY' => $key],
            'checksum does not match',
        ],
        ] as $label => [$arguments, $environment, $expected]
    ) {
        $result = restore_tool_run($php('restore.php', '--force', ...$arguments), $environment);
        restore_tool_assert(
            $result['code'] === 1 && str_contains($result['err'], $expected),
            "{$label} is rejected with an actionable message"
        );
        if ($ids() !== 'kept,sentinel' || $tables() !== $all_tables) {
            restore_tool_fail("{$label} changed the target database");
        }
    }
    echo "PASS: rejected restores leave the target database unchanged\n";

    $result = restore_tool_run(
        $php('restore.php', "--file={$plain}"),
        $migration,
        "no\n"
    );
    restore_tool_assert(
        $result['code'] === 1 && $ids() === 'kept,sentinel',
        'anything other than RESTORE cancels an interactive restore'
    );

    $result = restore_tool_run(
        $php('restore.php', '--force', "--file={$plain}"),
        ['OPNG_INSTALL_DB_USER' => $partial_user, 'OPNG_INSTALL_DB_PASS' => $runtime_password] + $migration
    );
    $probe = array_values(array_diff($tables(), $all_tables));
    restore_tool_assert(
        $result['code'] === 1 && $ids() === 'kept,sentinel' && count($probe) === 1
        && str_contains($result['err'], $probe[0]),
        'an account that can create but not drop tables is told which empty table to remove'
    );
    $admin->query("DROP TABLE `{$probe[0]}`");

    $result = restore_tool_run(
        $php('restore.php', '--force', "--file={$encrypted}", "--checksum={$encrypted}.sha256"),
        $migration + ['OPNG_BACKUP_KEY' => $key]
    );
    if ($result['code'] !== 0) {
        fwrite(STDERR, $result['err']);
    }
    restore_tool_assert(
        $result['code'] === 0 && $ids() === 'kept' && $tables() === $all_tables,
        'an encrypted backup is verified against its sidecar and restored with the migration account'
    );
    $text = $admin->query("SELECT text FROM entries WHERE id = 'kept'")->fetch_row()[0] ?? null;
    restore_tool_assert($text === "ñ 'quoted'", 'the restored text is identical');

    $admin->query("INSERT INTO entries (id, language, topic, text) VALUES ('sentinel', 'text', 'live', 'live')");
    $result = restore_tool_run(
        $php('restore.php', "--file={$plain}", "--checksum={$plain}.sha256"),
        $migration,
        "RESTORE\n"
    );
    restore_tool_assert(
        $result['code'] === 0 && $ids() === 'kept',
        'a plain backup is restored after typing RESTORE'
    );

    restore_tool_assert(
        array_diff(scandir($temporary) ?: [], ['.', '..']) === [],
        'successful and rejected restores leave no credentials or decrypted dumps behind'
    );

    // An older schema: the runtime account cannot migrate, the migration
    // account selected by the environment can.
    $admin->query('DELETE FROM schema_migrations');
    $result = restore_tool_run($php('migrate.php'), $runtime);
    restore_tool_assert(
        $result['code'] === 1 && str_contains($result['err'], 'OPNG_INSTALL_DB_USER'),
        'tools/migrate.php explains which account is missing'
    );
    foreach (schema_split_sql((string) file_get_contents("{$app}/database/schema.sql")) as $statement) {
        if (str_starts_with($statement, 'INSERT INTO schema_migrations') || str_starts_with($statement, 'INSERT IGNORE INTO schema_migrations')) {
            $admin->query($statement);
        }
    }
    $result = restore_tool_run($php('migrate.php'), $migration);
    restore_tool_assert(
        $result['code'] === 0,
        'tools/migrate.php runs with the migration account'
    );
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
    $exit_code = 1;
} finally {
    if ($admin instanceof mysqli) {
        $admin->query("DROP DATABASE IF EXISTS `{$database}`");
        foreach ([$runtime_user, $partial_user, $migration_user] as $account) {
            $admin->query("DROP USER IF EXISTS '{$account}'@'%'");
        }
        $admin->close();
    }
    if (is_dir($directory)) {
        restore_tool_remove($directory);
    }
}

if ($exit_code === 0) {
    echo "Restore tool contracts passed: accounts, encryption, checksums and cleanup.\n";
}
exit($exit_code);
