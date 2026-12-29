#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Reverts the modified PHP files whose only difference from HEAD is comments or whitespace.
 *
 *   php tools/discard-comment-only-changes.php
 *
 * Run from inside a git work tree right after tools/generate-api.php: the Telegram spec often
 * reworks the wording of descriptions, which the generators copy into docblocks. Such a change
 * alters no behaviour, so it is not worth a pull request. Files whose code tokens differ, and
 * files that are new or deleted, are left alone. The comparison ignores comments, docblocks and
 * whitespace; anything else (a type, a name, a constant) counts as a real change.
 *
 * Prints the reverted files and the files kept; exits 0 whenever the run itself worked.
 */

/**
 * Returns the code tokens of a PHP source, without comments, docblocks and whitespace.
 *
 * @param string $source PHP source code.
 * @return list<string> Token texts (with their ids), in order.
 */
function codeTokens(string $source): array
{
    $tokens = [];
    foreach (\PhpToken::tokenize($source) as $token) {
        if ($token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE])) {
            continue;
        }
        $tokens[] = $token->id . ':' . $token->text;
    }

    return $tokens;
}

/**
 * Runs a git command and returns its output lines.
 *
 * @param list<string> $args Arguments after "git".
 * @return list<string> Output lines; the script stops if git fails.
 */
function git(array $args): array
{
    $command = 'git ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($command, $lines, $status);
    if ($status !== 0) {
        fwrite(STDERR, "git failed ({$status}): " . implode("\n", $lines) . "\n");
        exit(2);
    }

    return array_values($lines);
}

$root = git(['rev-parse', '--show-toplevel'])[0];
chdir($root);

$reverted = [];
$kept = [];
foreach (git(['diff', '--name-only', '--diff-filter=M', 'HEAD', '--', '*.php']) as $path) {
    $old = implode("\n", git(['show', 'HEAD:' . $path]));
    $new = file_get_contents($path);
    if ($new === false) {
        continue;
    }

    if (codeTokens($old) === codeTokens($new)) {
        git(['checkout', 'HEAD', '--', $path]);
        $reverted[] = $path;
    } else {
        $kept[] = $path;
    }
}

printf("Comment-only changes reverted: %d file(s)\n", count($reverted));
printf("Real changes kept: %d file(s)\n", count($kept));
foreach ($kept as $path) {
    echo "  kept: {$path}\n";
}
