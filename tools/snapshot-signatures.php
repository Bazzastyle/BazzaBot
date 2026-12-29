#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Records the current signature of every generated Bot API method as the new
 * baseline (tests/Fixtures/method-signatures.json) used by check-signatures.php
 * and by SignatureCompatibilityTest.
 *
 * Run it deliberately, only after reviewing a signature change that was meant to
 * be released (a breaking change belongs in a major version):
 *
 *   php tools/snapshot-signatures.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/signature-support.php';

$snapshot = snapshotGeneratedMethods();
file_put_contents(
    signatureBaselinePath(),
    json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
);

fwrite(STDOUT, sprintf("Recorded %d method signatures in %s\n", count($snapshot), realpath(signatureBaselinePath())));
