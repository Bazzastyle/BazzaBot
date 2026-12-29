<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Http\TypeRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The registry is generated from the same spec as the Types and the methods. These checks fail when one of the
 * three is regenerated without the others, which would otherwise show up only as a wrong type at runtime.
 */
final class TypeRegistryTest extends TestCase
{
    private const TYPES = 'Bazzastyle\\BazzaBot\\Types\\';
    private const SCALARS = ['int', 'string', 'bool', 'float'];

    public function testEveryGeneratedMethodHasADescribedResult(): void
    {
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(\Bazzastyle\BazzaBot\Http\TelegramClient::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );
        $generated = array_filter($methods, static fn (string $m): bool => isset(TypeRegistry::METHOD_RESULTS[$m]));

        self::assertGreaterThan(190, count($generated), 'the registry lists the generated methods');
        foreach (array_keys(TypeRegistry::METHOD_RESULTS) as $method) {
            self::assertContains($method, $methods, "{$method} is in the registry but is not a TelegramClient method");
        }
    }

    public function testEveryResultTypeIsAScalarOrAnExistingType(): void
    {
        foreach (TypeRegistry::METHOD_RESULTS as $method => $types) {
            self::assertNotSame([], $types, $method);
            foreach ($types as $type) {
                $name = $this->innermost($type);
                self::assertTrue(
                    in_array($name, self::SCALARS, true) || $this->typeExists($name),
                    "{$method}() returns {$type}, which does not exist in Types",
                );
            }
        }
    }

    public function testEveryListedFieldIsAConstructorParameterOfItsClass(): void
    {
        foreach (TypeRegistry::FIELDS as $class => $fields) {
            self::assertTrue(class_exists(self::TYPES . $class), "{$class} is not a Types class");
            $parameters = array_map(
                static fn (\ReflectionParameter $p): string => $p->getName(),
                (new \ReflectionClass(self::TYPES . $class))->getConstructor()?->getParameters() ?? [],
            );

            foreach ($fields as $field => $type) {
                self::assertContains($field, $parameters, "{$class}::\${$field}");
                $name = $this->innermost($type);
                self::assertTrue($this->typeExists($name), "{$class}::\${$field} is {$type}, which does not exist in Types");
            }
        }
    }

    public function testDiscriminatedClassesImplementTheirAbstractType(): void
    {
        foreach (TypeRegistry::DISCRIMINATORS as $abstract => $info) {
            self::assertTrue(interface_exists(self::TYPES . $abstract), $abstract);
            self::assertNotSame([], $info['classes']);
            self::assertSame(count($info['classes']), count(array_unique($info['classes'])), "{$abstract}: two values map to one class");

            foreach ($info['classes'] as $value => $class) {
                self::assertTrue(class_exists(self::TYPES . $class), "{$abstract}: {$class}");
                self::assertContains(self::TYPES . $abstract, class_implements(self::TYPES . $class) ?: [], "{$class} does not implement {$abstract}");
                $parameters = array_map(
                    static fn (\ReflectionParameter $p): string => $p->getName(),
                    (new \ReflectionClass(self::TYPES . $class))->getConstructor()?->getParameters() ?? [],
                );
                self::assertContains($info['field'], $parameters, "{$class} has no \${$info['field']} (value {$value})");
            }
        }
    }

    public function testTheResponsesTheFrameworkReliesOnAreDescribed(): void
    {
        self::assertSame(['Message'], TypeRegistry::METHOD_RESULTS['sendMessage']);
        self::assertSame(['Message', 'bool'], TypeRegistry::METHOD_RESULTS['editMessageText']);
        self::assertSame(['bool'], TypeRegistry::METHOD_RESULTS['deleteMessage']);
        self::assertSame(['Array<ChatMember>'], TypeRegistry::METHOD_RESULTS['getChatAdministrators']);
        self::assertSame('status', TypeRegistry::DISCRIMINATORS['ChatMember']['field']);
        self::assertSame('Array<MessageEntity>', TypeRegistry::FIELDS['Message']['entities']);
    }

    private function innermost(string $type): string
    {
        while (str_starts_with($type, 'Array<')) {
            $type = substr($type, 6, -1);
        }

        return $type;
    }

    private function typeExists(string $name): bool
    {
        return class_exists(self::TYPES . $name) || interface_exists(self::TYPES . $name);
    }
}
