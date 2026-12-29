#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Convenience wrapper: regenerates src/Types/*.php, src/Http/GeneratedMethods.php and
 * src/Http/TypeRegistry.php from the current Telegram Bot API spec.
 * Run this whenever Telegram publishes a new Bot API version:
 *
 *   php tools/generate-api.php
 *
 * After regenerating it runs tools/check-signatures.php, which fails (exit status
 * 1) if the new signatures would break existing callers, e.g. reordered
 * parameters or a newly required one. The exit status is therefore also usable
 * as a CI gate.
 */

$typesExit = 0;
passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/generate-types.php'), $typesExit);

$methodsExit = 0;
passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/generate-methods.php'), $methodsExit);

$registryExit = 0;
if ($typesExit === 0) {
    passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/generate-registry.php'), $registryExit);
}

$signaturesExit = 0;
if ($typesExit === 0 && $methodsExit === 0 && $registryExit === 0) {
    passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/check-signatures.php'), $signaturesExit);
}

exit(max($typesExit, $methodsExit, $registryExit, $signaturesExit));
