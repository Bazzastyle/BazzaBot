<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Exception;

use Bazzastyle\BazzaBot\Http\TelegramResponse;

/**
 * Thrown when Telegram responds with {"ok": false, ...}.
 */
class TelegramApiException extends BazzabotException
{
    /**
     * @param TelegramResponse $response The failed response.
     * @param string $method Bot API method that was called.
     * @param array<string, mixed> $params Parameters sent with the call, kept for context.
     */
    public function __construct(
        private readonly TelegramResponse $response,
        private readonly string $method,
        private readonly array $params = [],
    ) {
        parent::__construct(
            sprintf(
                'Telegram API error on "%s": [%d] %s',
                $method,
                $response->errorCode ?? 0,
                $response->description ?? 'unknown error',
            ),
            $response->errorCode ?? 0,
        );
    }

    /**
     * Returns the failed Telegram response.
     *
     * @return TelegramResponse The failed response.
     */
    public function getResponse(): TelegramResponse
    {
        return $this->response;
    }

    /**
     * Returns the Bot API method that failed.
     *
     * @return string The Bot API method name.
     */
    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * Returns the parameters sent with the failed call.
     *
     * @return array<string, mixed>
     */
    public function getParams(): array
    {
        return $this->params;
    }
}
