<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

/**
 * Turns a real Telegram payload into a committable fixture: the structure stays exactly as Telegram sent it,
 * the identities and opaque identifiers are replaced by stable fake ones.
 *
 * Replaced: user/chat ids, names, usernames, bios, file ids, invite links, callback/inline/poll identifiers,
 * phone numbers, locations. Kept: every key, every type, message ids, dates, text, entities and everything
 * else that decides the shape of the payload. The same real value always maps to the same fake one within a
 * run, so references between objects (a reply to a message from the same user) stay consistent.
 *
 * After sanitising, {@see leaks()} checks that none of the original identities survives anywhere in the output.
 */
final class UpdateSanitizer
{
    private const NAME_KEYS = ['first_name', 'last_name', 'username', 'bio', 'phone_number', 'vcard', 'user_name'];

    private const OPAQUE_KEYS = [
        'file_id' => 'FILE_ID', 'file_unique_id' => 'FILE_UNIQUE_ID', 'chat_instance' => 'CHAT_INSTANCE',
        'inline_message_id' => 'INLINE_MESSAGE_ID', 'custom_emoji_id' => 'CUSTOM_EMOJI', 'invite_link_name' => 'LINK',
        'thumbnail_file_id' => 'FILE_ID', 'web_app_query_id' => 'WEBAPP', 'media_group_id' => 'MEDIA_GROUP',
        'business_connection_id' => 'BUSINESS', 'effect_id' => 'EFFECT', 'unique_gift_id' => 'GIFT',
    ];

    /** @var array<int, int> real id => fake id */
    private array $ids = [];

    /** @var array<string, string> real string => fake string */
    private array $strings = [];

    /** @var array<string, true> */
    private array $secrets = [];

    /** @var array<string, int> */
    private array $counters = [];

    /**
     * @param array<string, mixed> $update
     * @return array<string, mixed>
     */
    public function sanitize(array $update): array
    {
        $this->collect($update);

        return $this->walk($update, '');
    }

    /**
     * Original identities (ids, names, usernames, file ids...) that still appear in the output.
     *
     * @param array<string, mixed> $sanitized
     * @return list<string>
     */
    public function leaks(array $sanitized): array
    {
        $json = json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        $found = [];
        foreach (array_keys($this->secrets) as $secret) {
            $secret = (string) $secret;
            $present = ctype_digit(ltrim($secret, '-'))
                ? preg_match('/(?<![\d])' . preg_quote($secret, '/') . '(?![\d])/', $json) === 1
                : str_contains($json, $secret);
            if ($secret !== '' && $present) {
                $found[] = $secret;
            }
        }

        return $found;
    }

    /** @param array<mixed> $node */
    private function collect(array $node, string $key = ''): void
    {
        foreach ($node as $k => $value) {
            if (is_array($value)) {
                $this->collect($value, (string) $k);
                continue;
            }
            $k = (string) $k;
            if (in_array($k, self::NAME_KEYS, true) && is_string($value) && mb_strlen($value) >= 3) {
                $this->secrets[$value] = true;
            }
            if (($k === 'poll_id' || ($k === 'id' && isset($node['options']))) && is_string($value)) {
                $this->secrets[$value] = true;
            }
            if (isset(self::OPAQUE_KEYS[$k]) && is_string($value)) {
                $this->secrets[$value] = true;
            }
            if ($this->isIdentity($node) && $k === 'id' && is_int($value)) {
                $this->secrets[(string) $value] = true;
            }
            if ($this->isIdentity($node) && $k === 'title' && is_string($value) && mb_strlen($value) >= 3) {
                $this->secrets[$value] = true;
            }
            if (in_array($k, ['user_id', 'chat_id', 'sender_chat_id', 'user_chat_id'], true) && is_int($value)) {
                $this->secrets[(string) $value] = true;
            }
        }
    }

    /**
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private function walk(array $node, string $parent): array
    {
        $out = [];
        $identity = $this->isIdentity($node);
        $forwarded = isset($node['forward_origin']) || isset($node['forward_from']) || isset($node['forward_from_chat'])
            || isset($node['forward_sender_name']);
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $out[$key] = $this->walk($value, (string) $key);
                continue;
            }
            if (is_string($value) && in_array($key, ['text', 'caption'], true)) {
                $out[$key] = $this->text($value, $forwarded);
                continue;
            }
            $out[$key] = $this->scalar((string) $key, $value, $identity, $parent);
        }

        return $out;
    }

    /**
     * Text keeps its length (entity offsets stay valid). What a person wrote in the test chat stays; the text of a
     * forwarded message is somebody else's, so every letter and digit is masked; known identities are masked in all.
     */
    private function text(string $text, bool $forwarded): string
    {
        if ($forwarded) {
            return (string) preg_replace(['/\p{L}/u', '/\p{N}/u'], ['x', '0'], $text);
        }
        foreach (array_keys($this->secrets) as $secret) {
            $secret = (string) $secret;
            if ($secret === '') {
                continue;
            }
            $mask = (string) preg_replace(['/\p{L}/u', '/\p{N}/u'], ['x', '0'], $secret);
            $text = str_replace($secret, $mask, $text);
        }

        return $text;
    }

    private function scalar(string $key, mixed $value, bool $identity, string $parent): mixed
    {
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if ($key === 'id' && $identity && is_int($value)) {
            return $this->fakeId($value);
        }
        if (in_array($key, ['user_id', 'chat_id', 'sender_chat_id', 'user_chat_id'], true) && is_int($value)) {
            return $this->fakeId($value);
        }
        if (is_string($value) && isset(self::OPAQUE_KEYS[$key])) {
            return $this->fakeString($key, $value, self::OPAQUE_KEYS[$key]);
        }
        if (is_string($value) && in_array($key, self::NAME_KEYS, true)) {
            return $this->fakeString($key, $value, strtoupper($key));
        }
        if (is_string($value) && $key === 'invite_link') {
            return 'https://t.me/+' . substr(hash('sha256', $value), 0, 16);
        }
        if (is_string($value) && in_array($key, ['id', 'poll_id'], true)) {
            return $this->fakeString('id', $value, 'ID');
        }
        if (is_string($value) && $identity && $key === 'title') {
            return $this->fakeString($key, $value, 'CHAT');
        }
        if (in_array($key, ['latitude', 'longitude'], true) && is_float($value)) {
            return $key === 'latitude' ? 37.5 : 15.08;
        }

        return $value;
    }

    /** @param array<mixed> $node */
    private function isIdentity(array $node): bool
    {
        if (!isset($node['id']) || !is_int($node['id'])) {
            return false;
        }

        return isset($node['is_bot']) || isset($node['first_name']) || isset($node['title'])
            || (isset($node['type']) && in_array($node['type'], ['private', 'group', 'supergroup', 'channel'], true));
    }

    private function fakeId(int $real): int
    {
        if (isset($this->ids[$real])) {
            return $this->ids[$real];
        }
        $n = count($this->ids) + 1;
        $fake = match (true) {
            $real < -1_000_000_000_000 => -1_009_000_000_000 - $n,
            $real < 0 => -9_000_000 - $n,
            default => 1_000_000_000 + $n,
        };
        $this->ids[$real] = $fake;

        return $fake;
    }

    private function fakeString(string $key, string $real, string $label): string
    {
        $index = $key . "\0" . $real;
        if (!isset($this->strings[$index])) {
            $this->counters[$label] = ($this->counters[$label] ?? 0) + 1;
            $this->strings[$index] = $key === 'username'
                ? 'user_' . $this->counters[$label]
                : ucfirst(strtolower($label)) . $this->counters[$label];
        }

        return $this->strings[$index];
    }
}
