<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

/**
 * Finds the fields Telegram sent that the hydrated type has no parameter for (so ObjectHydrator drops them).
 */
final class UnmodelledFields
{
    /**
     * @param mixed $raw The decoded payload (stdClass, list or scalar).
     * @param mixed $hydrated What ObjectHydrator built from it.
     * @return list<string> Paths such as ".message.forward_date".
     */
    public static function find(mixed $raw, mixed $hydrated, string $path = ''): array
    {
        $found = [];

        if ($raw instanceof \stdClass && is_object($hydrated)) {
            $known = array_map(
                static fn(\ReflectionParameter $p): string => $p->getName(),
                (new \ReflectionClass($hydrated))->getConstructor()?->getParameters() ?? [],
            );
            foreach (get_object_vars($raw) as $key => $value) {
                if (!in_array($key, $known, true)) {
                    $found[] = $path . '.' . $key;
                    continue;
                }
                $found = [...$found, ...self::find($value, $hydrated->{$key} ?? null, $path . '.' . $key)];
            }
        } elseif (is_array($raw) && is_array($hydrated)) {
            foreach ($raw as $index => $value) {
                $found = [...$found, ...self::find($value, $hydrated[$index] ?? null, $path . '[]')];
            }
        }

        return array_values(array_unique($found));
    }
}
