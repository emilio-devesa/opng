<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

// Guard against double inclusion when the same checkout is reached through
// different Unicode normalization forms on macOS.
if (defined('OPNG_INSTRUMENTATION_LOADED')) {
    return;
}
define('OPNG_INSTRUMENTATION_LOADED', true);

// includes/instrumentation.php
// Opt-in measurement hooks for the phase 4 performance findings (P02).
//
// The hooks are inert unless OPNG_TEST_INSTRUMENT=1 and the process is a CLI
// or CLI-server SAPI. Events are appended as JSON lines to the file named by
// OPNG_TEST_INSTRUMENT_FILE. Only event names, timings and non-secret sizes are
// recorded; passwords, hashes and database credentials are never written.

function opng_instrumentation_enabled(): bool
{
    if (getenv('OPNG_TEST_INSTRUMENT') !== '1') {
        return false;
    }
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
        return false;
    }
    $file = getenv('OPNG_TEST_INSTRUMENT_FILE');

    return is_string($file) && $file !== '';
}

/**
 * Append one JSON-line event when instrumentation is enabled.
 *
 * @param array<string, int|float|string|bool|null> $data
 */
function opng_instrument_event(string $event, array $data = []): void
{
    if (!opng_instrumentation_enabled()) {
        return;
    }
    $file = getenv('OPNG_TEST_INSTRUMENT_FILE');
    if (!is_string($file) || $file === '') {
        return;
    }
    $record = ['event' => $event, 'time' => microtime(true)] + $data;
    $line = json_encode($record, JSON_UNESCAPED_SLASHES);
    if (is_string($line)) {
        file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}

/**
 * Mark the beginning of a database transaction.
 */
function opng_instrument_transaction_start(): void
{
    if (opng_instrumentation_enabled()) {
        $GLOBALS['opng_instrument_transaction_started_at'] = microtime(true);
    }
}

/**
 * Record the duration of a transaction that reached its outcome.
 */
function opng_instrument_transaction_end(string $outcome): void
{
    if (!opng_instrumentation_enabled()) {
        return;
    }
    $started = $GLOBALS['opng_instrument_transaction_started_at'] ?? null;
    if (!is_float($started)) {
        return;
    }
    unset($GLOBALS['opng_instrument_transaction_started_at']);
    opng_instrument_event('transaction', [
        'outcome' => $outcome,
        'duration_ms' => round((microtime(true) - $started) * 1000, 3),
    ]);
}
