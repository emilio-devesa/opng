<?php

// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Command line options (OPS-05).
 *
 * `php tools/backup_external.php --help` made a real backup, and
 * `php tools/migrate.php --help` changed the schema. Nothing answers at the
 * database of this copy, so a tool that goes on to its task ends with code 1.
 */

$root = dirname(__DIR__);
$copy = sys_get_temp_dir() . '/opng-cli-' . bin2hex(random_bytes(6));
mkdir($copy, 0700);
exec('cp -R ' . escapeshellarg("{$root}/src") . ' ' . escapeshellarg("{$root}/tools") . ' ' . escapeshellarg($copy));
file_put_contents(
    "{$copy}/src/config.php",
    "<?php\n\$mysql_server = '127.0.0.1:1';\n\$mysql_username = \$mysql_password = \$mysql_dbname = 'none';\n"
);

$files = static function () use ($copy): string {
    exec('find ' . escapeshellarg($copy) . ' -type f | sort', $found);

    return implode("\n", $found);
};
$before = $files();
$failures = 0;
foreach (glob("{$copy}/tools/*.php") ?: [] as $path) {
    $tool = basename($path);
    foreach (['--help' => [0, 2], '--misspelled=yes' => [2]] as $option => $expected) {
        $output = [];
        exec(
            'cd ' . escapeshellarg($copy) . ' && ' . escapeshellarg(PHP_BINARY) . " tools/{$tool} {$option} 2>&1 </dev/null",
            $output,
            $code
        );
        $text = implode("\n", $output);
        $passed = in_array($code, $expected, true) && str_contains($text, "tools/{$tool}") && !str_contains($text, 'Fatal');
        $failures += $passed ? 0 : 1;
        echo ($passed ? 'PASS' : 'FAIL') . ": {$tool} {$option} shows the usage and ends"
            . ($passed ? '' : " (exit {$code}: {$text})") . "\n";
    }
}
if ($files() !== $before) {
    $failures++;
    echo "FAIL: a tool created or removed files\n";
}
exec('rm -rf ' . escapeshellarg($copy));

exit($failures === 0 ? 0 : 1);
