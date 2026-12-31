<?php
/**
 * Restore a portable SQL dump into the configured database (F2/F3).
 *
 * Usage (from the repository root or the artifact):
 *   php tools/restore.php --file=backup.sql [--checksum=backup.sql.sha256] [--force]
 *   php tools/restore.php --file=backup.enc [--checksum=backup.enc.sha256] [--force]
 *
 * - CLI only. The target database comes from src/config.php. A restore drops
 *   and creates tables, so set OPNG_INSTALL_DB_USER and OPNG_INSTALL_DB_PASS
 *   (and optionally _HOST and _PORT) to the migration account.
 * - Decrypts OPNGBK1 and OPNGBK2 backups with OPNG_BACKUP_KEY. The whole file
 *   is authenticated before the database is touched.
 * - Rejects dumps containing CREATE DATABASE or USE unless
 *   --allow-database-statements is passed; OPNG backups are portable.
 * - Verifies a .sha256 file when one is supplied. For an encrypted backup the
 *   digest covers the decrypted SQL, as written by tools/backup_external.php.
 * - Asks for interactive confirmation (type RESTORE) unless --force is used.
 * - Uses the system mysql/mariadb client and a temporary option file
 *   with 0600 permissions; the password is never passed in argv.
 * - Restoring is destructive for the tables included in the dump.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/includes/external_backup.php';
require __DIR__ . '/../src/includes/maintenance_db.php';

/**
 * @param list<string> $argv
 * @return array<string, string|bool>
 */
function restore_options(array $argv): array
{
    $options = [
        'file' => '',
        'checksum' => '',
        'force' => false,
        'allow-database-statements' => false,
        'help' => false,
    ];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--force') {
            $options['force'] = true;
        } elseif ($argument === '--allow-database-statements') {
            $options['allow-database-statements'] = true;
        } elseif ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
        } elseif (str_starts_with($argument, '--file=')) {
            $options['file'] = substr($argument, 7);
        } elseif (str_starts_with($argument, '--checksum=')) {
            $options['checksum'] = substr($argument, 11);
        } else {
            throw new InvalidArgumentException('Unknown argument: ' . $argument);
        }
    }

    return $options;
}

function restore_usage(): never
{
    fwrite(
        STDERR,
        "Usage:\n"
        . "  php tools/restore.php --file=backup.sql|backup.enc [--checksum=FILE.sha256] [--force]\n"
        . "Options: --allow-database-statements, --help\n"
        . "Environment: OPNG_INSTALL_DB_USER and OPNG_INSTALL_DB_PASS (migration account),\n"
        . "             OPNG_BACKUP_KEY (encrypted backups), OPNG_MYSQL_CLIENT (client path)\n"
    );
    exit(2);
}

/**
 * Quote a value for a MySQL/MariaDB option file. Unquoted values end at "#"
 * and lose surrounding spaces, and a backslash starts an escape sequence.
 */
function restore_option_value(string $value): string
{
    return '"' . strtr($value, [
        '\\' => '\\\\',
        '"' => '\\"',
        "\n" => '\\n',
        "\r" => '\\r',
        "\t" => '\\t',
    ]) . '"';
}

/**
 * Decrypt a backup into a private temporary file and return its stream.
 *
 * @param resource $input
 * @return resource
 */
function restore_decrypt($input)
{
    $plain = tmpfile();
    if ($plain === false) {
        throw new RuntimeException('Could not create a temporary file for the decrypted dump.');
    }
    // Keep no name on disk: an interrupted restore must not leave a plaintext
    // dump behind. Where an open file cannot be unlinked, tmpfile() removes it
    // when the stream is closed.
    @unlink((string) (stream_get_meta_data($plain)['uri'] ?? ''));
    external_backup_decrypt_stream($input, $plain);

    return $plain;
}

function restore_mysql_client(): ?string
{
    $configured = getenv('OPNG_MYSQL_CLIENT');
    if (is_string($configured) && $configured !== '') {
        return is_executable($configured) ? $configured : null;
    }

    $directories = [
        '/usr/bin/',
        '/usr/local/bin/',
        '/opt/homebrew/bin/',
        '/opt/homebrew/opt/mysql-client/bin/',
        '/Applications/MAMP/Library/bin/mysql80/bin/',
        '/Applications/MAMP/Library/bin/mysql57/bin/',
        '/Applications/MAMP/Library/bin/',
    ];
    foreach (['mysql', 'mariadb'] as $candidate) {
        $path = shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null');
        if (is_string($path) && trim($path) !== '') {
            return trim($path);
        }
        foreach ($directories as $directory) {
            if (is_executable($directory . $candidate)) {
                return $directory . $candidate;
            }
        }
    }

    return null;
}

// PHP 8.5 may report register_argc_argv=Off while the CLI still defines
// $argv; $_SERVER['argv'] is available in every CLI invocation.
$argv = $_SERVER['argv'] ?? [];

try {
    $options = restore_options($argv);
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . "\n");
    restore_usage();
}

if ($options['help'] === true) {
    restore_usage();
}

$file = trim((string) $options['file']);
$checksum_file = trim((string) $options['checksum']);
$force = (bool) $options['force'];
$allow_database_statements = (bool) $options['allow-database-statements'];
if ($file === '') {
    fwrite(STDERR, "ERROR: --file=backup.sql is required.\n");
    restore_usage();
}
if (!is_file($file) || !is_readable($file)) {
    fwrite(STDERR, "ERROR: the backup file is not readable.\n");
    exit(1);
}
$file_size = filesize($file);
if ($file_size === false || $file_size === 0) {
    fwrite(STDERR, "ERROR: the backup file is empty.\n");
    exit(1);
}

$exit_code = 1;
$temporary_options = null;
$dump = null;
try {
    $dump = fopen($file, 'rb');
    if ($dump === false) {
        throw new RuntimeException('The backup file could not be opened.');
    }
    $marker = fread($dump, strlen(OPNG_EXTERNAL_BACKUP_MAGIC));
    if ($marker === OPNG_EXTERNAL_BACKUP_MAGIC || $marker === OPNG_EXTERNAL_BACKUP_MAGIC_V1) {
        $encrypted_input = $dump;
        $dump = restore_decrypt($encrypted_input);
        fclose($encrypted_input);
        echo "Backup decrypted and authenticated.\n";
    }

    if ($checksum_file !== '') {
        if (!is_file($checksum_file) || !is_readable($checksum_file)) {
            throw new RuntimeException('The checksum file is not readable.');
        }
        $checksum_contents = file_get_contents($checksum_file);
        if (!is_string($checksum_contents) || preg_match('/\A\s*([a-f0-9]{64})\b/i', $checksum_contents, $matches) !== 1) {
            throw new RuntimeException('The checksum file does not contain a SHA-256 digest.');
        }
        $expected = strtolower($matches[1]);
        if (!hash_equals($expected, external_backup_stream_checksum($dump)['checksum'])) {
            throw new RuntimeException('The backup checksum does not match; refusing to restore.');
        }
        echo "Checksum verified.\n";
    }

    if (!$allow_database_statements) {
        rewind($dump);
        $line_number = 0;
        while (($line = fgets($dump)) !== false) {
            $line_number++;
            if (preg_match('/^\s*(?:CREATE\s+DATABASE|USE)\b/i', $line) === 1) {
                throw new RuntimeException(
                    'The dump contains CREATE DATABASE/USE at line ' . $line_number
                    . '; use --allow-database-statements only after reviewing it.'
                );
            }
        }
    }

    $target = (string) $mysql_dbname;
    if ($target === '') {
        throw new RuntimeException('The configured database name is empty.');
    }
    $settings = maintenance_db_settings(
        (string) $mysql_server,
        (string) $mysql_username,
        (string) $mysql_password
    );

    $client = restore_mysql_client();
    if ($client === null) {
        throw new RuntimeException('No mysql/mariadb client was found in PATH.');
    }

    if (!$force) {
        fwrite(STDOUT, "This will overwrite tables in '{$target}' on {$settings['host']}.\n");
        fwrite(STDOUT, 'Type RESTORE to continue: ');
        $confirmation = fgets(STDIN);
        if ($confirmation === false || trim($confirmation) !== 'RESTORE') {
            throw new RuntimeException('Restore cancelled.');
        }
    }

    $db = maintenance_db_connect($settings, $target);
    maintenance_db_assert_can_rebuild($db, $target, $settings['dedicated']);
    $db->close();

    $temporary_options = tempnam(sys_get_temp_dir(), 'opng-restore-');
    if ($temporary_options === false) {
        $temporary_options = null;
        throw new RuntimeException('Could not create a temporary client options file.');
    }
    chmod($temporary_options, 0600);
    $options_contents = "[client]\npassword=" . restore_option_value($settings['password']) . "\n";
    if (file_put_contents($temporary_options, $options_contents) !== strlen($options_contents)) {
        throw new RuntimeException('Could not write the temporary client options file.');
    }

    // Everything except the password is passed in argv: a personal ~/.my.cnf
    // is read after the options file and must not redirect the restore to a
    // different server or account.
    $command = [
        $client,
        '--defaults-extra-file=' . $temporary_options,
        '--host=' . $settings['host'],
        '--user=' . $settings['user'],
        '--database=' . $target,
    ];
    if ($settings['port'] !== null) {
        $command[] = '--port=' . $settings['port'];
    }
    if ($settings['socket'] !== null) {
        $command[] = '--socket=' . $settings['socket'];
    }

    // The client inherits the descriptor, so its offset must be at the start.
    if (!rewind($dump)) {
        throw new RuntimeException('The backup file could not be read from the start.');
    }
    $descriptors = [
        0 => $dump,
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('The mysql client could not be started.');
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $client_exit_code = proc_close($process);

    if (is_string($stdout) && trim($stdout) !== '') {
        fwrite(STDOUT, $stdout);
    }
    if ($client_exit_code !== 0) {
        $detail = is_string($stderr) && trim($stderr) !== '' ? trim($stderr) : 'unknown client error';
        if (str_contains($detail, 'ERROR 2026')) {
            $detail .= "\nThe client rejected the server certificate; see 'TLS errors' in docs/BACKUP-RESTORE.md.";
        }
        throw new RuntimeException('Restore failed (exit ' . $client_exit_code . '): ' . $detail);
    }

    echo "Restored '{$target}' from {$file}.\n";
    echo "Next: run `php tools/migrate.php` and `php tools/doctor.php`, then perform a smoke test.\n";
    $exit_code = 0;
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . "\n");
} finally {
    // exit() inside the try block would skip this cleanup and leave the
    // database password on disk (SEC-43).
    if (is_string($temporary_options) && is_file($temporary_options)) {
        unlink($temporary_options);
    }
    if (is_resource($dump)) {
        fclose($dump);
    }
}
exit($exit_code);
