<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

use Bazzastyle\BazzaBot\Http\{ObjectHydrator, TelegramResponse};
use Bazzastyle\BazzaBot\Types\Update;

/**
 * Describes the shape of what the hydrator builds from real-looking Telegram payloads, so that a change in
 * that shape (a list that stops being a list, an object that becomes an array) is visible and deliberate.
 *
 * Inputs: tests/Fixtures/telegram/updates/<name>.json (an update as Telegram delivers it) and
 * tests/Fixtures/telegram/responses/<method>[.<variant>].json (a full Bot API answer). The committed
 * expectation of each lives in tests/Fixtures/telegram/snapshots/. Regenerate with
 * `php tools/snapshot-hydration.php`, after deciding the version bump (see VERSIONING.md).
 */
final class HydrationSnapshot
{
    public const ROOT = __DIR__ . '/../Fixtures/telegram';

    /**
     * @return array<string, string> Snapshot path relative to the snapshots folder => its JSON text.
     */
    public static function generate(): array
    {
        $out = [];

        foreach (self::fixtures('updates') as $name => $file) {
            $update = ObjectHydrator::hydrate(Update::class, self::decode($file));
            $out['updates/' . $name . '.json'] = self::encode(self::normalise($update));
        }

        foreach (self::fixtures('responses') as $name => $file) {
            $method = explode('.', $name, 2)[0];
            $response = TelegramResponse::fromJson((string) file_get_contents($file), $method);
            $out['responses/' . $name . '.json'] = self::encode(self::normalise($response->value()));
        }

        return $out;
    }

    /**
     * @param string $folder "updates" or "responses".
     * @return array<string, string> Fixture name (file name without .json) => absolute path.
     */
    public static function fixtures(string $folder): array
    {
        $files = glob(self::ROOT . '/' . $folder . '/*.json') ?: [];
        sort($files);

        $out = [];
        foreach ($files as $file) {
            $out[basename($file, '.json')] = $file;
        }

        return $out;
    }

    /**
     * Turns a hydrated value into plain data: "@" holds the class, absent optional fields are left out.
     *
     * @param mixed $value Anything the hydrator can return.
     * @return mixed Scalars, lists and maps.
     */
    public static function normalise(mixed $value): mixed
    {
        if (is_object($value)) {
            $out = ['@' => (new \ReflectionClass($value))->getShortName()];
            $constructor = (new \ReflectionClass($value))->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $name = $parameter->getName();
                $field = $value->{$name} ?? null;
                if ($field !== null) {
                    $out[$name] = self::normalise($field);
                }
            }

            return $out;
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(self::normalise(...), $value);
            }

            // An abstract value the hydrator could not resolve (unknown discriminator) stays a plain array.
            return ['@' => 'array'] + array_map(self::normalise(...), $value);
        }

        return $value;
    }

    /**
     * @param string $file Absolute path of a JSON fixture.
     * @return \stdClass The decoded object.
     */
    private static function decode(string $file): \stdClass
    {
        $decoded = json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        assert($decoded instanceof \stdClass);

        return $decoded;
    }

    /**
     * @param mixed $data Plain data from normalise().
     * @return string Stable, readable JSON.
     */
    private static function encode(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
}
