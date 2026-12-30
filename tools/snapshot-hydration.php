#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Rewrites tests/Fixtures/telegram/snapshots/ from the fixtures in tests/Fixtures/telegram/.
 *
 *   php tools/snapshot-hydration.php
 *
 * The snapshots describe the shape of what ObjectHydrator returns. Changing one is a statement that the shape
 * of a returned value changed on purpose: decide the version first (a shape change is a breaking change, see
 * VERSIONING.md), write the CHANGELOG entry, then run this and commit the new snapshots with the change.
 */

use Bazzastyle\BazzaBot\Tests\Support\HydrationSnapshot;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$snapshots = $root . '/tests/Fixtures/telegram/snapshots';
$expected = HydrationSnapshot::generate();

$changed = 0;
foreach ($expected as $relative => $json) {
    $path = $snapshots . '/' . $relative;
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    if (!is_file($path) || file_get_contents($path) !== $json) {
        file_put_contents($path, $json);
        $changed++;
        echo "written: {$relative}\n";
    }
}

// Snapshots without a fixture any more.
foreach (glob($snapshots . '/*/*.json') ?: [] as $path) {
    $relative = substr($path, strlen($snapshots) + 1);
    if (!isset($expected[$relative])) {
        unlink($path);
        $changed++;
        echo "removed: {$relative}\n";
    }
}

printf("%d snapshot(s) up to date, %d changed\n", count($expected) - $changed, $changed);
