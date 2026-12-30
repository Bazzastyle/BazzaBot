<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

use Bazzastyle\BazzaBot\Exception\HydrationException;

/**
 * Turns a decoded Telegram payload (stdClass) into one of the Types value objects
 * (Message, User, Chat, ...), so that what you receive is typed like what you send.
 *
 * What gets typed, recursively:
 *  - nested concrete objects (Message::$chat becomes a Chat);
 *  - lists, including lists of lists (Message::$entities is a list of MessageEntity,
 *    InlineKeyboardMarkup::$inline_keyboard a list of lists of InlineKeyboardButton);
 *  - abstract types (MessageOrigin, ChatMember, ReactionType, ...), resolved to their concrete
 *    class through the discriminator field listed in TypeRegistry (type, status or source); the one
 *    exception is MaybeInaccessibleMessage, which the spec tells apart by date (0 = InaccessibleMessage,
 *    anything else = Message).
 *
 * What stays a plain associative array: an abstract value whose discriminator is missing or has a
 * value this version does not know (a subtype added by a newer Bot API), and abstract types the spec
 * gives no discriminator for (InlineQueryResult, InputMessageContent). Keys a Types class does not know are ignored.
 */
final class ObjectHydrator
{
    private const TYPES_NAMESPACE = 'Bazzastyle\\BazzaBot\\Types\\';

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
        $fieldSpecs = self::fieldSpecs($class);
        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (!array_key_exists($name, $values)) {
                if (!$parameter->isOptional()) {
                    throw new HydrationException(sprintf('%s: required field "%s" is missing', self::shortName($class), $name));
                }
                continue;
            }

            $arguments[$name] = isset($fieldSpecs[$name])
                ? self::fromSpec($fieldSpecs[$name], $values[$name])
                : self::convert($values[$name], $parameter->getType());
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
     * Hydrates a value described by Bot API return types, e.g. what sendMessage() or getChatAdministrators() returned.
     *
     * With several alternatives (editMessageText returns Message or true) the first one that fits the shape of
     * the value is used: an object becomes the first class type, a scalar must match a scalar alternative.
     *
     * @param array<int, string> $specs Spec type names: "Message", "bool", "Array<Update>", "ChatMember"...
     * @param mixed $value Decoded "result" payload.
     * @return mixed A Types object, a list of them, a scalar, or the value unchanged when no alternative fits.
     * @throws HydrationException If an object matches a class but cannot be hydrated into it.
     */
    public static function hydrateAs(array $specs, mixed $value): mixed
    {
        foreach ($specs as $spec) {
            if (self::fits($spec, $value)) {
                return self::fromSpec($spec, $value);
            }
        }

        return $value instanceof \stdClass || is_array($value) ? self::toArray($value) : $value;
    }

    /**
     * Tells whether a value has the shape a spec type describes.
     *
     * @param string $spec Spec type name.
     * @param mixed $value Decoded value.
     * @return bool True when the value can be hydrated as that type.
     */
    private static function fits(string $spec, mixed $value): bool
    {
        return match ($spec) {
            'bool' => is_bool($value),
            'int' => is_int($value),
            'float' => is_int($value) || is_float($value),
            'string' => is_string($value),
            default => str_starts_with($spec, 'Array<') ? is_array($value) : $value instanceof \stdClass,
        };
    }

    /**
     * Converts a value according to a spec type: a list (also nested), an abstract type or a concrete one.
     *
     * @param string $spec Spec type name, e.g. "Array<MessageEntity>", "ChatMember", "User".
     * @param mixed $value Decoded value.
     * @return mixed The hydrated value; plain arrays where the concrete class cannot be determined.
     * @throws HydrationException If an object matches a class but cannot be hydrated into it.
     */
    private static function fromSpec(string $spec, mixed $value): mixed
    {
        if (str_starts_with($spec, 'Array<') && str_ends_with($spec, '>')) {
            if (!is_array($value)) {
                return $value;
            }

            $inner = substr($spec, 6, -1);

            return array_map(static fn (mixed $item): mixed => self::fromSpec($inner, $item), array_values($value));
        }

        if (!$value instanceof \stdClass) {
            return is_array($value) ? self::toArray($value) : $value;
        }

        $class = self::resolveClass($spec, $value);

        return $class === null ? self::toArray($value) : self::hydrate($class, $value);
    }

    /**
     * Finds the concrete Types class for a spec type and an object, using the discriminator for abstract types.
     *
     * @param string $spec Spec type name.
     * @param \stdClass $value Decoded object.
     * @return class-string|null The class, or null when it is unknown (new subtype, no discriminator, not a Types class).
     */
    private static function resolveClass(string $spec, \stdClass $value): ?string
    {
        if ($spec === 'MaybeInaccessibleMessage') {
            // The spec gives this type no discriminator field, but says an inaccessible message has date 0.
            $date = $value->date ?? null;
            if (!is_int($date)) {
                return null;
            }
            $spec = $date === 0 ? 'InaccessibleMessage' : 'Message';
        }

        $discriminator = TypeRegistry::DISCRIMINATORS[$spec] ?? null;
        if ($discriminator !== null) {
            $key = $value->{$discriminator['field']} ?? null;
            $spec = is_string($key) ? ($discriminator['classes'][$key] ?? null) : null;
            if ($spec === null) {
                return null;
            }
        }

        $class = self::TYPES_NAMESPACE . $spec;

        return class_exists($class) && (new \ReflectionClass($class))->isInstantiable() ? $class : null;
    }

    /**
     * Returns the registry entries (field => spec type) of a Types class; other classes have none.
     *
     * @param class-string $class Class being hydrated.
     * @return array<string, string> Field name => spec type.
     */
    private static function fieldSpecs(string $class): array
    {
        if (!str_starts_with($class, self::TYPES_NAMESPACE)) {
            return [];
        }

        return TypeRegistry::FIELDS[substr($class, strlen(self::TYPES_NAMESPACE))] ?? [];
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
