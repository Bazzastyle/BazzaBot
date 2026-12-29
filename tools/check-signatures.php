#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Compares the generated method signatures with the recorded baseline and exits
 * with status 1 when a change would break existing callers (removed method or
 * parameter, reordered parameters, new required parameter, ...).
 *
 *   php tools/check-signatures.php
 *
 * Run it after every regeneration (tools/generate-api.php does it for you).
 * If the change is intentional, release it as a major version and record the new
 * baseline with tools/snapshot-signatures.php.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/signature-support.php';

$baselineFile = signatureBaselinePath();
if (!is_file($baselineFile)) {
    fwrite(STDERR, "No baseline found at {$baselineFile}: run tools/snapshot-signatures.php first.\n");
    exit(2);
}

/** @var array<string, array<string, mixed>> $baseline */
$baseline = json_decode((string) file_get_contents($baselineFile), true, 512, JSON_THROW_ON_ERROR);
$problems = findBreakingChanges($baseline, snapshotGeneratedMethods());

if ($problems === []) {
    fwrite(STDOUT, "OK: no breaking signature change against the recorded baseline.\n");
    exit(0);
}

fwrite(STDERR, sprintf("%d breaking signature change(s) detected:\n", count($problems)));
foreach ($problems as $problem) {
    fwrite(STDERR, "  - {$problem}\n");
}
fwrite(STDERR, "\nIf intentional: release as a major version, then run tools/snapshot-signatures.php.\n");
exit(1);
