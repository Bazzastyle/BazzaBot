#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Records real Telegram updates from a TEST bot, to turn them into fixtures.
 *
 *   TELEGRAM_TEST_TOKEN=... TELEGRAM_TEST_CHAT_ID=... php tools/capture-updates.php prepare
 *   TELEGRAM_TEST_TOKEN=... php tools/capture-updates.php record <raw-dir> [seconds]
 *   php tools/capture-updates.php sanitize <raw-dir> <out-dir>
 *
 * prepare   sends to the test chat the messages a person needs in order to act on them (a message to reply to or
 *           react to, a button, a non-anonymous poll).
 * record    long-polls getUpdates for the given seconds (default 300) and writes each update as <raw-dir>/NNN_<type>.json.
 *           It answers every inline query with one article, so that choosing it produces a chosen_inline_result
 *           (inline feedback must be enabled for the bot in BotFather).
 *           The raw files hold real identities: keep <raw-dir> OUTSIDE the repository.
 * sanitize  rewrites every raw file into <out-dir> with fake identities (see UpdateSanitizer) and fails if any
 *           original identity is still present.
 *
 * Use a throw-away test bot that has no webhook. Never a production token.
 */

use Bazzastyle\BazzaBot\Tests\Support\UpdateSanitizer;

require dirname(__DIR__) . '/vendor/autoload.php';

const ALLOWED = [
    'message', 'edited_message', 'channel_post', 'edited_channel_post', 'inline_query', 'chosen_inline_result',
    'callback_query', 'poll', 'poll_answer', 'my_chat_member', 'chat_member', 'chat_join_request',
    'message_reaction', 'message_reaction_count', 'chat_boost', 'removed_chat_boost',
];

function api(string $method, array $params = []): array
{
    $token = getenv('TELEGRAM_TEST_TOKEN') ?: fail('TELEGRAM_TEST_TOKEN is not set');
    $ch = curl_init("https://api.telegram.org/bot{$token}/{$method}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => json_encode($params),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    $body = (string) curl_exec($ch);
    $decoded = json_decode($body, true);

    return is_array($decoded) ? $decoded : fail("{$method}: unreadable answer");
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$mode = $argv[1] ?? '';

if ($mode === 'prepare') {
    $chat = getenv('TELEGRAM_TEST_CHAT_ID') ?: fail('TELEGRAM_TEST_CHAT_ID is not set');
    api('sendMessage', ['chat_id' => $chat, 'text' => 'Capture 1/3: reply to this message, react to it, edit nothing.']);
    api('sendMessage', ['chat_id' => $chat, 'text' => 'Capture 2/3: press the button.', 'reply_markup' => ['inline_keyboard' => [[
        ['text' => 'Press me', 'callback_data' => 'capture:press'],
    ]]]]);
    api('sendPoll', ['chat_id' => $chat, 'question' => 'Capture 3/3: vote, then retract', 'options' => [
        ['text' => 'One'], ['text' => 'Two'],
    ], 'is_anonymous' => false, 'allows_multiple_answers' => true]);
    echo "prepared\n";
    exit(0);
}

if ($mode === 'record') {
    $dir = $argv[2] ?? fail('usage: record <raw-dir> [seconds]');
    if (str_starts_with((string) realpath($dir) ?: $dir, dirname(__DIR__))) {
        fail('the raw directory must be outside the repository');
    }
    is_dir($dir) || mkdir($dir, 0700, true);
    $deadline = time() + (int) ($argv[3] ?? 300);
    $offset = 0;
    $n = count(glob($dir . '/*.json') ?: []);
    while (time() < $deadline) {
        $answer = api('getUpdates', ['offset' => $offset, 'timeout' => 25, 'allowed_updates' => ALLOWED]);
        foreach ($answer['result'] ?? [] as $update) {
            $offset = $update['update_id'] + 1;
            $type = array_keys(array_diff_key($update, ['update_id' => 1]))[0] ?? 'unknown';
            file_put_contents(sprintf('%s/%03d_%s.json', $dir, ++$n, $type), json_encode($update, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            echo "recorded {$type}\n";
            if ($type === 'inline_query') {
                // Without an answer there is nothing to choose, so no chosen_inline_result would ever arrive.
                api('answerInlineQuery', ['inline_query_id' => $update['inline_query']['id'], 'cache_time' => 0, 'results' => [[
                    'type' => 'article', 'id' => 'capture-1', 'title' => 'Capture result',
                    'input_message_content' => ['message_text' => 'Capture: inline result chosen'],
                ]]]);
            }
        }
    }
    exit(0);
}

if ($mode === 'sanitize') {
    [$raw, $out] = [$argv[2] ?? fail('usage: sanitize <raw-dir> <out-dir>'), $argv[3] ?? fail('usage: sanitize <raw-dir> <out-dir>')];
    is_dir($out) || mkdir($out, 0777, true);
    $sanitizer = new UpdateSanitizer();
    $bad = 0;
    foreach (glob($raw . '/*.json') ?: [] as $file) {
        $update = json_decode((string) file_get_contents($file), true);
        $clean = $sanitizer->sanitize($update);
        $clean['update_id'] = 100000000 + (int) preg_replace('/\D/', '', basename($file));
        $leaks = $sanitizer->leaks($clean);
        if ($leaks !== []) {
            fwrite(STDERR, basename($file) . ': ' . count($leaks) . " original value(s) still present\n");
            $bad++;
            continue;
        }
        file_put_contents($out . '/' . basename($file), json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }
    exit($bad === 0 ? 0 : 1);
}

fail('usage: capture-updates.php prepare | record <raw-dir> [seconds] | sanitize <raw-dir> <out-dir>');
