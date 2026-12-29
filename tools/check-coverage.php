#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Fails (exit status 1) when the statement coverage recorded in a PHPUnit Clover report is below a minimum.
 *
 *   vendor/bin/phpunit --coverage-clover build/clover.xml
 *   php tools/check-coverage.php build/clover.xml 80
 *
 * Prints the overall figure and the least covered files, so a drop is easy to trace.
 * Which files count is decided by the <source> section of phpunit.xml.dist.
 */

[, $report, $minimum] = $argv + [null, null, '0'];

if ($report === null || !is_file($report) || !is_numeric($minimum)) {
    fwrite(STDERR, "Usage: php tools/check-coverage.php <clover.xml> <minimum-percent>\n");
    exit(2);
}

$xml = simplexml_load_file($report);
if ($xml === false) {
    fwrite(STDERR, "Cannot parse {$report}\n");
    exit(2);
}

$total = 0;
$covered = 0;
$files = [];

foreach ($xml->xpath('//file') ?: [] as $file) {
    $metrics = $file->metrics;
    $statements = (int) $metrics['statements'];
    if ($statements === 0) {
        continue;
    }

    $hit = (int) $metrics['coveredstatements'];
    $total += $statements;
    $covered += $hit;
    $files[(string) $file['name']] = [$hit, $statements];
}

if ($total === 0) {
    fwrite(STDERR, "The report contains no statements: is a coverage driver enabled and <source> configured?\n");
    exit(2);
}

$percent = $covered / $total * 100;

uasort($files, static fn (array $a, array $b): int => $a[0] / $a[1] <=> $b[0] / $b[1]);

fwrite(STDOUT, sprintf("Statement coverage: %.2f%% (%d of %d), minimum %.2f%%\n", $percent, $covered, $total, (float) $minimum));
fwrite(STDOUT, "Least covered files:\n");
foreach (array_slice($files, 0, 5, true) as $name => [$hit, $statements]) {
    fwrite(STDOUT, sprintf("  %6.1f%%  %s\n", $hit / $statements * 100, basename(dirname($name)) . '/' . basename($name)));
}

if ($percent + 1e-9 < (float) $minimum) {
    fwrite(STDERR, sprintf("FAIL: coverage %.2f%% is below the required %.2f%%.\n", $percent, (float) $minimum));
    exit(1);
}

fwrite(STDOUT, "OK\n");
