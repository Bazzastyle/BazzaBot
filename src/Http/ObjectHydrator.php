<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

use Bazzastyle\BazzaBot\Exception\HydrationException;

/**
 * Turns a decoded Telegram payload (stdClass) into one of the Types value objects
 * (Message, User, Chat, ...), so that what you receive is typed like what you send.
 *
 * Fields that map to a concrete Types class are hydrated recursively. Fields that
 * cannot be resolved to one are kept as plain associative arrays, which every
 * Types constructor accepts as an alternative:
 *  - abstract Types (interfaces such as MessageOrigin or ChatMember), because the
 *    concrete class depends on a discriminator the hydrator does not interpret;
 *  - lists (e.g. Message::$entities), whose element type is not declared.
 * Keys the Types class does not know (fields added by a newer Bot API) are ignored.
 */
final class ObjectHydrator
{
    private function __construct()
    {
    }

    /**
     * Builds an instance of $class from a decoded payload.
     *
     * @template T of object
     * @param class-string<T> $class Concrete class to build, usually one in Bazzastyle\BazzaBot\Types.
     * @param \stdClass|array<string, mixed> $data Decoded payload, as an object or an associative array.
     * @return T The hydrated object.
     * @throws HydrationException If a required field is missing or a field has an unexpected type.
     */
    public static function hydrate(string $class, \stdClass|array $data): object
    {
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if (!$reflection->isInstantiable() || $constructor === null) {
            throw new HydrationException(sprintf('%s cannot be hydrated: it is not an instantiable class with a constructor', $class));
        }

        $values = is_array($data) ? $data : get_object_vars($data);
        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (!array_key_exists($name, $values)) {
                if (!$parameter->isOptional()) {
                    throw new HydrationException(sprintf('%s: required field "%s" is missing', self::shortName($class), $name));
                }
                continue;
            }

            $arguments[$name] = self::convert($values[$name], $parameter->getType());
        }

        try {
            return $reflection->newInstanceArgs($arguments);
        } catch (\TypeError $e) {
            throw new HydrationException(sprintf('%s: %s', self::shortName($class), $e->getMessage()), 0, $e);
        }
    }

    /**
     * Hydrates every element of a list.
     *
     * @template T of object
     * @param class-string<T> $class Concrete class of each element.
     * @param array<int, mixed> $items Decoded payloads.
     * @return array<int, T> The hydrated objects, in the same order.
     * @throws HydrationException If an element is not an object or cannot be hydrated.
     */
    public static function hydrateList(string $class, array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!$item instanceof \stdClass && !is_array($item)) {
                throw new HydrationException(sprintf('Expected a list of %s objects, found %s', self::shortName($class), get_debug_type($item)));
            }
            $out[] = self::hydrate($class, $item);
        }

        return $out;
    }

    /**
     * Converts one field value according to the declared type of the constructor parameter.
     *
     * @param mixed $value Decoded value.
     * @param \ReflectionType|null $type Declared parameter type.
     * @return mixed The hydrated object, a plain array, or the scalar unchanged.
     * @throws HydrationException If a nested object cannot be hydrated.
     */
    private static function convert(mixed $value, ?\ReflectionType $type): mixed
    {
        if (!$value instanceof \stdClass && !is_array($value)) {
            return $value;
        }

        if ($value instanceof \stdClass) {
            $candidates = self::concreteClasses($type);
            if (count($candidates) === 1) {
                return self::hydrate($candidates[0], $value);
            }
        }

        return self::toArray($value);
    }

    /**
     * Lists the instantiable classes a parameter type accepts (interfaces and abstract types excluded).
     *
     * @param \ReflectionType|null $type Declared parameter type.
     * @return array<int, class-string> Zero, one or several classes; hydration only proceeds with exactly one.
     */
    private static function concreteClasses(?\ReflectionType $type): array
    {
        $members = match (true) {
            $type instanceof \ReflectionNamedType => [$type],
            $type instanceof \ReflectionUnionType => $type->getTypes(),
            default => [],
        };

        $classes = [];
        foreach ($members as $member) {
            if ($member instanceof \ReflectionNamedType && !$member->isBuiltin() && class_exists($member->getName())
                && (new \ReflectionClass($member->getName()))->isInstantiable()) {
                $classes[] = $member->getName();
            }
        }

        return $classes;
    }

    /**
     * Recursively converts objects into associative arrays.
     *
     * @param \stdClass|array<mixed> $value Decoded value.
     * @return array<mixed>
     */
    private static function toArray(\stdClass|array $value): array
    {
        $out = [];
        foreach ((array) $value as $key => $item) {
            $out[$key] = $item instanceof \stdClass || is_array($item) ? self::toArray($item) : $item;
        }

        return $out;
    }

    /**
     * Returns the class name without its namespace, for readable error messages.
     *
     * @param string $class Fully qualified class name.
     * @return string The short class name.
     */
    private static function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
