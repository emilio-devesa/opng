<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// includes/cli.php
// Arguments of the command line tools. A tool reads them before it loads the
// configuration, so a request for help or a misspelled option never runs the
// task (OPS-05).

/**
 * @return list<string>
 */
function cli_arguments(): array
{
    // PHP 8.5 may report register_argc_argv=Off while the CLI still defines
    // $argv; $_SERVER['argv'] is available in every CLI invocation.
    return array_values(array_slice($_SERVER['argv'] ?? [], 1));
}

/**
 * End the tool because of an argument that it does not take.
 */
function cli_reject(string $argument, string $usage): never
{
    if ($argument === '--help' || $argument === '-h') {
        echo "Usage: {$usage}\n";
        exit(0);
    }

    fwrite(STDERR, "Unknown option: {$argument}\nUsage: {$usage}\n");
    exit(2);
}
