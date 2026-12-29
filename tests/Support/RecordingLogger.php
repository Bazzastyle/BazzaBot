<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

use Psr\Log\AbstractLogger;

/** Test double: keeps every log entry so tests can assert on levels, messages and context. */
final class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{level: string, message: string, template: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $replace['{' . $key . '}'] = (string) $value;
            }
        }

        $this->records[] = [
            'level' => (string) $level,
            'message' => strtr((string) $message, $replace),
            'template' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * Returns the messages logged at a level, with {placeholders} already replaced like a real logger does.
     *
     * @return array<int, string>
     */
    public function messages(string $level): array
    {
        return array_values(array_map(
            static fn (array $r): string => $r['message'],
            array_filter($this->records, static fn (array $r): bool => $r['level'] === $level),
        ));
    }

    /** Returns everything logged, flattened to one string: handy to prove a secret never appears. */
    public function dump(): string
    {
        return json_encode($this->records, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
    }
}
