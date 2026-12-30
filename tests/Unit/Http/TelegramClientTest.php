<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Exception\RateLimitExceededException;
use Bazzastyle\BazzaBot\Http\{InputFile, TelegramClient};
use Bazzastyle\BazzaBot\Tests\Support\{FakeTelegramServer, RecordingLogger, RecordingRateLimiter};
use Bazzastyle\BazzaBot\Types\{InlineKeyboardButton, InlineKeyboardMarkup, Message};
use PHPUnit\Framework\TestCase;

/**
 * Exercises the real HTTP code path (curl, multipart encoding, retries, rate
 * limiter hooks) against a local fake Telegram server: no mocks of curl, no network.
 */
final class TelegramClientTest extends TestCase
{
    private const TOKEN = '123456:SECRET-TOKEN-VALUE';

    private static FakeTelegramServer $server;

    private RecordingLogger $logger;
    private RecordingRateLimiter $limiter;

    public static function setUpBeforeClass(): void
    {
        self::$server = FakeTelegramServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->waitIdle();
        self::$server->stop();
    }

    protected function setUp(): void
    {
        self::$server->waitIdle();
        self::$server->reset();
        $this->logger = new RecordingLogger();
        $this->limiter = new RecordingRateLimiter();
    }

    public function testSuccessfulCallReturnsTheDecodedResponse(): void
    {
        self::$server->enqueueOk('getMe', ['id' => 1, 'is_bot' => true]);

        $response = $this->client()->call('getMe');

        self::assertTrue($response->ok);
        self::assertSame(1, $response->result->id);
        self::assertCount(1, self::$server->requests('getMe'));
        self::assertSame(self::TOKEN, self::$server->requests('getMe')[0]['token'], 'the token goes in the URL path');
    }

    public function testParametersAreEncodedForMultipart(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tgfw_doc_');
        file_put_contents($file, 'file-content');

        try {
            $this->client()->call('sendDocument', [
                'chat_id' => 5,
                'caption' => 'hi',
                'disable_notification' => true,
                'protect_content' => false,
                'skipped' => null,
                'reply_markup' => new InlineKeyboardMarkup(inline_keyboard: [[new InlineKeyboardButton(text: 'Go', callback_data: 'go')]]),
                'entities' => [['type' => 'bold', 'offset' => 0, 'length' => 2]],
                'document' => new InputFile($file, 'report.txt'),
            ]);
        } finally {
            unlink($file);
        }

        $request = self::$server->requests('sendDocument')[0];
        self::assertSame('5', $request['post']['chat_id']);
        self::assertSame('1', $request['post']['disable_notification']);
        self::assertSame('0', $request['post']['protect_content']);
        self::assertArrayNotHasKey('skipped', $request['post'], 'null parameters are omitted');
        self::assertSame(
            [[['text' => 'Go', 'callback_data' => 'go']]],
            json_decode($request['post']['reply_markup'], true)['inline_keyboard'],
            'Types objects are serialized to JSON',
        );
        self::assertSame([['type' => 'bold', 'offset' => 0, 'length' => 2]], json_decode($request['post']['entities'], true));
        self::assertSame('report.txt', $request['files']['document']['name']);
        self::assertSame('file-content', $request['files']['document']['content']);
    }

    public function testTypedMethodsSendNamedArgumentsAndTheResultCanBeTyped(): void
    {
        self::$server->enqueueOk('sendMessage', ['message_id' => 9, 'date' => 1, 'chat' => ['id' => 5, 'type' => 'private'], 'text' => 'hi']);

        $response = $this->client()->sendMessage(chat_id: 5, text: 'hi', parse_mode: 'HTML');

        $post = self::$server->requests('sendMessage')[0]['post'];
        // Key order follows the generated parameter order (text first), so compare without order.
        self::assertEquals(['chat_id' => '5', 'text' => 'hi', 'parse_mode' => 'HTML'], $post);
        self::assertSame(9, $response->resultAs(Message::class)->message_id);
    }

    public function testAnApiErrorIsReturnedNotThrownAndNotRetried(): void
    {
        self::$server->enqueueError('sendMessage', 400, 'Bad Request: chat not found');

        $response = $this->client()->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);

        self::assertFalse($response->ok);
        self::assertSame(400, $response->errorCode);
        self::assertSame('Bad Request: chat not found', $response->description);
        self::assertCount(1, self::$server->requests('sendMessage'), 'a 400 is final: no retry');
        self::assertContains('Telegram API returned an error', $this->logger->messages('warning'));
    }

    public function testRateLimitedCallIsRetriedAndThenSucceeds(): void
    {
        self::$server->enqueueError('sendMessage', 429, 'Too Many Requests: retry after 0', ['retry_after' => 0]);
        self::$server->enqueueOk('sendMessage', ['message_id' => 1]);

        $response = $this->client()->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);

        self::assertTrue($response->ok);
        self::assertCount(2, self::$server->requests('sendMessage'));
        self::assertSame([429, null], array_column($this->limiter->responses, 'errorCode'), 'the limiter is told about every answer');
        self::assertContains('Telegram rate limit hit, retrying', $this->logger->messages('warning'));
    }

    public function testRateLimitExceededAfterTheRetryBudgetThrows(): void
    {
        for ($i = 0; $i < 3; $i++) {
            self::$server->enqueueError('sendMessage', 429, 'Too Many Requests', ['retry_after' => 0]);
        }

        try {
            $this->client(maxRetries: 2)->call('sendMessage', ['chat_id' => 77, 'text' => 'x']);
            self::fail('RateLimitExceededException expected');
        } catch (RateLimitExceededException $e) {
            self::assertSame(77, $e->getChatId());
            self::assertSame(3, $e->getAttempts());
        }

        self::assertCount(3, self::$server->requests('sendMessage'), '1 attempt + 2 retries');
    }

    public function testRateLimitedCallWithoutAChatIsRetriedToo(): void
    {
        self::$server->enqueueError('getMe', 429, 'Too Many Requests', ['retry_after' => 0]);

        self::assertTrue($this->client()->call('getMe')->ok);
        self::assertCount(2, self::$server->requests('getMe'));
    }

    public function testNetworkErrorIsRetriedThenReturnedAsAFailedResponse(): void
    {
        $client = $this->client(endpoint: $this->deadEndpoint(), maxRetries: 1);

        $response = $client->call('getMe');

        self::assertFalse($response->ok);
        self::assertNotNull($response->description);
        self::assertCount(2, $this->logger->messages('error'), 'one error per attempt');
        self::assertCount(2, $this->limiter->acquired, 'every attempt goes through the rate limiter');
    }

    public function testATimeoutIsReportedAsAFailedResponse(): void
    {
        self::$server->enqueueOk('getMe', true, delayMs: 2500);

        $response = $this->client(timeoutSeconds: 1, maxRetries: 0)->call('getMe');

        self::assertFalse($response->ok);
        self::assertStringContainsStringIgnoringCase('timed out', (string) $response->description);
    }

    public function testLongPollingRequestsAreGivenMoreTimeThanTheLongPollItself(): void
    {
        // The server holds getUpdates for 1.5 s, longer than the client's own 1 s timeout, exactly as a
        // long poll does. The request must still succeed: it is allowed to last as long as the poll plus a margin.
        self::$server->enqueueOk('getUpdates', [], delayMs: 1500);

        $response = $this->client(timeoutSeconds: 1, maxRetries: 0)->getUpdates(timeout: 1);

        self::assertTrue($response->ok, (string) $response->description);
    }

    public function testOrdinaryRequestsKeepTheConfiguredTimeoutEvenWithATimeoutParameter(): void
    {
        self::$server->enqueueOk('sendPoll', true, delayMs: 1500);

        $response = $this->client(timeoutSeconds: 1, maxRetries: 0)->call('sendPoll', ['chat_id' => 1, 'timeout' => 30]);

        self::assertFalse($response->ok, 'only getUpdates has long-poll semantics');
        self::assertStringContainsStringIgnoringCase('timed out', (string) $response->description);
    }

    public function testTheTokenNeverAppearsInTheLogs(): void
    {
        self::$server->enqueueError('sendMessage', 400, 'Bad Request');
        $this->client()->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);
        $this->client(endpoint: $this->deadEndpoint(), maxRetries: 0)->call('getMe');

        self::assertGreaterThan(0, count($this->logger->records));
        self::assertStringNotContainsString('SECRET-TOKEN-VALUE', $this->logger->dump());
    }

    public function testAMalformedBodyBecomesAFailedResponse(): void
    {
        self::$server->enqueue('getMe', 'this is not json');

        $response = $this->client()->call('getMe');

        self::assertFalse($response->ok);
        self::assertSame('Malformed JSON response from Telegram', $response->description);
    }

    public function testAServerErrorWithAnHtmlBodyDoesNotCrash(): void
    {
        // The same failure on every attempt: the client retries, then hands back the failed response.
        for ($i = 0; $i < 3; $i++) {
            self::$server->enqueue('getMe', '<html>502 Bad Gateway</html>', 502);
        }

        $response = $this->client()->call('getMe');

        self::assertFalse($response->ok);
        self::assertSame('Malformed JSON response from Telegram', $response->description);
    }

    public function testRateLimiterReceivesTheChatAndWhetherItIsAGroup(): void
    {
        $client = $this->client();
        $client->call('sendMessage', ['chat_id' => 5, 'text' => 'x']);
        $client->call('sendMessage', ['chat_id' => -1001234, 'text' => 'x']);
        $client->call('sendMessage', ['chat_id' => '@channel', 'text' => 'x']);
        $client->call('getMe');

        self::assertSame(
            [
                ['chatId' => 5, 'isGroup' => false],
                ['chatId' => -1001234, 'isGroup' => true],
                ['chatId' => '@channel', 'isGroup' => false],
                ['chatId' => null, 'isGroup' => false],
            ],
            $this->limiter->acquired,
        );
    }

    public function testMagicCallReachesMethodsThatAreNotGeneratedYet(): void
    {
        $this->client()->someBrandNewMethod(['chat_id' => 3, 'flag' => true]);

        $request = self::$server->requests('someBrandNewMethod')[0];
        self::assertSame(['chat_id' => '3', 'flag' => '1'], $request['post']);
    }

    public function testMagicCallAcceptsNamedArguments(): void
    {
        $this->client()->someBrandNewMethod(chat_id: 3, flag: true, skipped: null, text: 'hi');

        $request = self::$server->requests('someBrandNewMethod')[0];
        self::assertSame(['chat_id' => '3', 'flag' => '1', 'text' => 'hi'], $request['post'], 'nulls are dropped, like on the generated methods');
    }

    public function testMagicCallRejectsPositionalArguments(): void
    {
        $this->expectException(\BadMethodCallException::class);

        $this->client()->someBrandNewMethod(1, 2);
    }

    public function testMagicCallRejectsMixingPositionalAndNamedArguments(): void
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('every argument must be named');

        $this->client()->someBrandNewMethod(1, text: 'x');
    }

    public function testCallManyRunsRequestsConcurrentlyAndKeepsResultsByKey(): void
    {
        foreach (['m1', 'm2', 'm3', 'm4'] as $method) {
            self::$server->enqueueOk($method, $method . '-result', delayMs: 400);
        }

        $responses = $this->client()->callMany([
            'a' => ['method' => 'm1'],
            'b' => ['method' => 'm2', 'params' => ['chat_id' => 10]],
            'c' => ['method' => 'm3'],
            'd' => ['method' => 'm4'],
        ]);

        self::assertSame(['a', 'b', 'c', 'd'], array_keys($responses));
        self::assertSame('m2-result', $responses['b']->result);
        self::assertGreaterThanOrEqual(2, self::$server->maxConcurrency(), 'the requests must overlap in time');
        self::assertContains(10, array_column($this->limiter->acquired, 'chatId'), 'bulk requests are paced by the limiter too');
    }

    public function testCallManyReportsFailuresPerRequest(): void
    {
        self::$server->enqueueError('bad', 400, 'Bad Request');
        self::$server->enqueueOk('good', 'fine');

        $responses = $this->client()->callMany([
            'one' => ['method' => 'bad'],
            'two' => ['method' => 'good'],
        ]);

        self::assertFalse($responses['one']->ok);
        self::assertSame('Bad Request', $responses['one']->description);
        self::assertTrue($responses['two']->ok);
        self::assertContains('Telegram API returned an error (bulk)', $this->logger->messages('warning'));
    }

    public function testCallManyReportsNetworkFailuresAsFailedResponses(): void
    {
        $responses = $this->client(endpoint: $this->deadEndpoint())->callMany(['x' => ['method' => 'getMe']]);

        self::assertFalse($responses['x']->ok);
        self::assertNotNull($responses['x']->description);
    }

    public function testCallManyRetriesOnlyTheRequestsThatGotAServerError(): void
    {
        self::$server->enqueueError('flaky', 500, 'Internal Server Error');
        self::$server->enqueueOk('flaky', 'second-time');
        self::$server->enqueue('gateway', '<html>502 Bad Gateway</html>', 502);
        self::$server->enqueueOk('gateway', 'after-502');
        self::$server->enqueueOk('good', 'fine');
        self::$server->enqueueError('bad', 400, 'Bad Request');

        $responses = $this->client()->callMany([
            'a' => ['method' => 'flaky'],
            'b' => ['method' => 'good'],
            'c' => ['method' => 'gateway'],
            'd' => ['method' => 'bad'],
        ]);

        self::assertSame('second-time', $responses['a']->result);
        self::assertSame('fine', $responses['b']->result);
        self::assertSame('after-502', $responses['c']->result);
        self::assertFalse($responses['d']->ok);
        self::assertCount(2, self::$server->requests('flaky'));
        self::assertCount(2, self::$server->requests('gateway'));
        self::assertCount(1, self::$server->requests('good'), 'a successful request is never repeated');
        self::assertCount(1, self::$server->requests('bad'), 'a 4xx is not retried');
        self::assertContains('Telegram request failed (bulk), retrying', $this->logger->messages('warning'));
    }

    public function testCallManyGivesUpAfterTheRetryBudgetAndReturnsTheFailure(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::$server->enqueueError('down', 503, 'Service Unavailable');
        }

        $responses = $this->client(maxRetries: 2)->callMany(['x' => ['method' => 'down']]);

        self::assertFalse($responses['x']->ok);
        self::assertSame(503, $responses['x']->errorCode);
        self::assertCount(3, self::$server->requests('down'), 'one attempt plus two retries');
    }

    public function testCallManyDoesNotRetryServerErrorsWhenDisabled(): void
    {
        self::$server->enqueueError('flaky', 500, 'Internal Server Error');
        self::$server->enqueueOk('flaky');

        $responses = $this->client(retryServerErrors: false)->callMany(['x' => ['method' => 'flaky']]);

        self::assertFalse($responses['x']->ok);
        self::assertCount(1, self::$server->requests('flaky'));
    }

    public function testBroadcastRetriesServerErrorsToo(): void
    {
        self::$server->enqueueError('sendMessage', 500, 'Internal Server Error');

        $results = iterator_to_array($this->client()->broadcast('sendMessage', [11], ['text' => 'news']));

        self::assertTrue($results[11]->ok);
        self::assertCount(2, self::$server->requests('sendMessage'));
    }

    public function testBroadcastSendsTheSameMessageToEveryChat(): void
    {
        $results = iterator_to_array($this->client()->broadcast('sendMessage', [11, 22, 33], ['text' => 'news']));

        // PHP turns numeric-string array keys into integers.
        self::assertSame(['11', '22', '33'], array_map('strval', array_keys($results)));
        foreach ($results as $response) {
            self::assertTrue($response->ok);
        }

        $posts = array_column(self::$server->requests('sendMessage'), 'post');
        self::assertEqualsCanonicalizing(['11', '22', '33'], array_column($posts, 'chat_id'));
        self::assertSame(['news'], array_values(array_unique(array_column($posts, 'text'))));
    }

    private function client(
        ?string $endpoint = null,
        int $timeoutSeconds = 5,
        int $maxRetries = 2,
        bool $retryServerErrors = true,
    ): TelegramClient {
        return new TelegramClient(
            self::TOKEN,
            $this->limiter,
            $this->logger,
            $endpoint ?? self::$server->baseUrl,
            $timeoutSeconds,
            2,
            $maxRetries,
            retryServerErrors: $retryServerErrors,
        );
    }

    /** An endpoint where nothing listens, to provoke connection errors. */
    private function deadEndpoint(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
        fclose($probe);

        return 'http://127.0.0.1:' . $port . '/bot';
    }
}
