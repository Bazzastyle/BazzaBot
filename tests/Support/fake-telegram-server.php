<?php

declare(strict_types=1);

/**
 * Event-loop HTTP server behind FakeTelegramServer. Usage: php fake-telegram-server.php <port> <state-dir>
 *
 * It answers POST /bot<token>/<method> with the next response queued for that method
 * (or {"ok":true,"result":true}) after the queued delay, and records every request.
 * Unlike PHP's built-in web server it is single-process but never blocks while a
 * response is "sleeping", so any number of requests are really served concurrently.
 *
 * State directory:
 *   queue_<method>.json  list of {status, body, delay_ms} still to be served
 *   events.log           one JSON object per line: request start/end with timestamps
 */

[, $port, $dir] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$errstr}\n");
    exit(1);
}
stream_set_blocking($server, false);

/** @var array<int, array{socket: resource, buffer: string, continued: bool, answered: bool}> $clients */
$clients = [];
/** @var array<int, array{due: float, id: string, method: string, status: int, body: string}> $pending */
$pending = [];

$log = static function (array $event) use ($dir): void {
    file_put_contents($dir . '/events.log', json_encode($event, JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
};

$pop = static function (string $method) use ($dir): ?array {
    $file = $dir . '/queue_' . $method . '.json';
    if (!is_file($file)) {
        return null;
    }
    $handle = fopen($file, 'c+');
    flock($handle, LOCK_EX);
    $queue = json_decode((string) stream_get_contents($handle), true);
    $next = null;
    if (is_array($queue) && $queue !== []) {
        $next = array_shift($queue);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($queue));
    }
    flock($handle, LOCK_UN);
    fclose($handle);

    return $next;
};

/**
 * Parses a multipart/form-data body into plain fields and uploaded files.
 *
 * @return array{0: array<string, string>, 1: array<string, array{name: string, size: int, content: string}>}
 */
$parseMultipart = static function (string $body, string $boundary): array {
    $fields = [];
    $files = [];
    foreach (explode('--' . $boundary, $body) as $part) {
        $part = ltrim($part, "\r\n");
        if ($part === '' || str_starts_with($part, '--')) {
            continue;
        }
        [$rawHeaders, $content] = array_pad(explode("\r\n\r\n", $part, 2), 2, '');
        $content = preg_replace('/\r\n$/', '', $content) ?? $content;
        if (!preg_match('/name="([^"]*)"/', $rawHeaders, $name)) {
            continue;
        }
        if (preg_match('/filename="([^"]*)"/', $rawHeaders, $file)) {
            $files[$name[1]] = ['name' => $file[1], 'size' => strlen($content), 'content' => $content];
        } else {
            $fields[$name[1]] = $content;
        }
    }

    return [$fields, $files];
};

/** Handles one complete request: records it and schedules the (possibly delayed) answer. */
$handle = static function (int $key, string $head, string $body) use (&$pending, $pop, $log, $parseMultipart): void {
    $lines = explode("\r\n", $head);
    preg_match('#^POST /bot([^/]+)/(\w+)#', $lines[0], $m);
    $headers = [];
    foreach (array_slice($lines, 1) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
    }

    $post = [];
    $files = [];
    $type = $headers['content-type'] ?? '';
    if (preg_match('/boundary=("?)([^";]+)\1/', $type, $b)) {
        [$post, $files] = $parseMultipart($body, $b[2]);
    } elseif (str_contains($type, 'x-www-form-urlencoded')) {
        parse_str($body, $post);
    }

    $token = $m[1] ?? '';
    $method = $m[2] ?? '';
    $id = uniqid('', true);
    $log(['type' => 'start', 'id' => $id, 'method' => $method, 'token' => $token, 'post' => $post, 'files' => $files, 'at' => microtime(true)]);

    $response = $pop($method) ?? ['status' => 200, 'body' => '{"ok":true,"result":true}', 'delay_ms' => 0];
    $pending[$key] = [
        'due' => microtime(true) + ((int) ($response['delay_ms'] ?? 0)) / 1000,
        'id' => $id,
        'method' => $method,
        'status' => (int) ($response['status'] ?? 200),
        'body' => (string) ($response['body'] ?? ''),
    ];
};

while (is_dir($dir)) { // the directory is removed by FakeTelegramServer::stop(): exit even if the parent died
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $write = $except = [];
    @stream_select($read, $write, $except, 0, 10_000);

    foreach ($read as $socket) {
        if ($socket === $server) {
            $accepted = @stream_socket_accept($server, 0);
            if ($accepted !== false) {
                stream_set_blocking($accepted, false);
                $clients[(int) $accepted] = ['socket' => $accepted, 'buffer' => '', 'continued' => false, 'answered' => false];
            }
            continue;
        }

        $key = (int) $socket;
        $chunk = fread($socket, 65536);
        if ($chunk === '' || $chunk === false) {
            if (feof($socket)) {
                unset($clients[$key]);
                fclose($socket);
            }
            continue;
        }

        $clients[$key]['buffer'] .= $chunk;
        $buffer = $clients[$key]['buffer'];
        $end = strpos($buffer, "\r\n\r\n");
        if ($end === false || $clients[$key]['answered']) {
            continue;
        }

        $head = substr($buffer, 0, $end);
        $length = preg_match('/^content-length:\s*(\d+)/mi', $head, $cl) ? (int) $cl[1] : 0;
        $body = substr($buffer, $end + 4);

        if (strlen($body) < $length) {
            if (!$clients[$key]['continued'] && preg_match('/^expect:\s*100-continue/mi', $head)) {
                fwrite($socket, "HTTP/1.1 100 Continue\r\n\r\n");
                $clients[$key]['continued'] = true;
            }
            continue;
        }

        $clients[$key]['answered'] = true;
        $handle($key, $head, substr($body, 0, $length));
    }

    $now = microtime(true);
    foreach ($pending as $key => $item) {
        if ($item['due'] > $now) {
            continue;
        }

        if (isset($clients[$key])) {
            $payload = "HTTP/1.1 {$item['status']} X\r\nContent-Type: application/json\r\nContent-Length: " . strlen($item['body'])
                . "\r\nConnection: close\r\n\r\n" . $item['body'];
            @fwrite($clients[$key]['socket'], $payload);
            @fclose($clients[$key]['socket']);
            unset($clients[$key]);
        }

        // Logged even if the client already gave up, so that waitIdle() can tell the server is free.
        $log(['type' => 'end', 'id' => $item['id'], 'method' => $item['method'], 'at' => microtime(true)]);
        unset($pending[$key]);
    }
}
