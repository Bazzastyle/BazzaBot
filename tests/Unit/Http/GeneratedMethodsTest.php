<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Http\{InputFile, TelegramClient};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;

final class GeneratedMethodsTest extends TestCase
{
    public function testClientExposesAllGeneratedTelegramMethods(): void
    {
        $reflection = new ReflectionClass(TelegramClient::class);

        self::assertTrue($reflection->hasMethod('sendMessage'));
        self::assertTrue($reflection->hasMethod('sendPhoto'));
        self::assertTrue($reflection->hasMethod('getMe'));
        self::assertTrue($reflection->hasMethod('promoteChatMember'));
        self::assertGreaterThan(150, count($reflection->getMethods()));
    }

    public function testSendMessageHasExpectedRequiredAndOptionalParameters(): void
    {
        $params = self::parametersByName('sendMessage');

        // Since Bot API 10.5.0 chat_id is optional (ephemeral messages address the
        // recipient differently), so "text" is the only required parameter.
        self::assertSame(['text'], self::requiredParameterNames('sendMessage'));
        self::assertFalse($params['text']->isOptional());

        foreach (['chat_id', 'parse_mode'] as $optionalName) {
            self::assertArrayHasKey($optionalName, $params);
            self::assertTrue($params[$optionalName]->isOptional(), "{$optionalName} must be optional");
            self::assertTrue($params[$optionalName]->allowsNull(), "{$optionalName} must accept null");
        }
    }

    public function testSendPhotoAcceptsInputFileOrStringForThePhotoParameter(): void
    {
        $params = self::parametersByName('sendPhoto');

        self::assertArrayHasKey('photo', $params);
        self::assertFalse($params['photo']->isOptional());

        $type = $params['photo']->getType();
        self::assertInstanceOf(ReflectionUnionType::class, $type);

        $typeNames = array_map(
            static fn (ReflectionNamedType $t): string => $t->getName(),
            $type->getTypes(),
        );

        self::assertContains(InputFile::class, $typeNames);
        self::assertContains('string', $typeNames);
    }

    public function testGetMeHasNoParameters(): void
    {
        $method = new \ReflectionMethod(TelegramClient::class, 'getMe');

        self::assertCount(0, $method->getParameters());
    }

    /**
     * Looks parameters up by name: their position follows the order of the Telegram
     * spec, which changes between Bot API versions.
     *
     * @return array<string, \ReflectionParameter>
     */
    private static function parametersByName(string $method): array
    {
        $params = [];
        foreach ((new \ReflectionMethod(TelegramClient::class, $method))->getParameters() as $param) {
            $params[$param->getName()] = $param;
        }

        return $params;
    }

    /** @return array<int, string> */
    private static function requiredParameterNames(string $method): array
    {
        return array_keys(array_filter(
            self::parametersByName($method),
            static fn (\ReflectionParameter $p): bool => !$p->isOptional(),
        ));
    }
}
