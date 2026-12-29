<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Webhook;

use Bazzastyle\BazzaBot\Exception\{InvalidUpdateException, WebhookValidationException};
use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Update\Update;
use Psr\Log\LoggerInterface;

/**
 * Entry point for public/index.php in webhook mode: validates the request,
 * parses the update, and dispatches it through the Router. Only ever
 * responds with a plain HTTP status — no internal detail (stack trace,
 * error message) is ever exposed to the caller (Telegram).
 */
final class WebhookHandler
{
    /**
     * @param TelegramClient $client Client given to handlers.
     * @param Router $router Router that receives the update.
     * @param WebhookValidator $validator Request authenticity checks.
     * @param LoggerInterface $logger Logger for rejected and failed requests.
     * @param FailureTracker|null $failureTracker Bounds Telegram's redeliveries of an update whose handler
     *        failed. Null keeps the legacy behaviour: every handler failure answers 500, so Telegram
     *        redelivers the same update until it succeeds or expires.
     * @param UpdateDeduplicator|null $deduplicator Ignores an update_id that was already processed (or is being
     *        processed). Null processes every delivery.
     */
    public function __construct(
        private readonly TelegramClient $client,
        private readonly Router $router,
        private readonly WebhookValidator $validator,
        private readonly LoggerInterface $logger,
        private readonly ?FailureTracker $failureTracker = null,
        private readonly ?UpdateDeduplicator $deduplicator = null,
    ) {
    }

    /**
     * Validates, parses and dispatches one webhook request, then sets the HTTP status.
     *
     * Statuses: 200 handled, 401 failed validation, 400 invalid payload and 500 when a handler
     * threw. With a FailureTracker, a handler failure answers 500 only while the update is within
     * its retry budget; after that the update is logged as dropped and acknowledged with 200, so a
     * poisoned update cannot be redelivered forever. With an UpdateDeduplicator, an update_id that was
     * already processed (or is being processed right now) is acknowledged with 200 without running any handler.
     *
     * @param string|null $rawBody Raw body; defaults to reading php://input.
     * @param string|null $secretHeader Value of X-Telegram-Bot-Api-Secret-Token.
     * @param string|null $sourceIp Real source IP, for the optional allowlist.
     * @return int The HTTP status code that was sent.
     */
    public function handle(?string $rawBody = null, ?string $secretHeader = null, ?string $sourceIp = null): int
    {
        $update = null;

        try {
            $this->validator->validateSecretToken($secretHeader);
            $this->validator->validateSourceIp($sourceIp);

            $body = $rawBody ?? file_get_contents('php://input');
            if ($body === '' || $body === false) {
                throw new InvalidUpdateException('Empty request body');
            }

            $update = Update::fromJson($body);

            if ($this->deduplicator !== null && !$this->deduplicator->claim($update->updateId)) {
                $this->logger->info('Duplicate update ignored', ['update_id' => $update->updateId]);

                return $this->respond(200);
            }

            $context = new Context($update, $this->client, $this->logger);
            $this->router->dispatch($context);

            $this->failureTracker?->clear($update->updateId);
            $this->deduplicator?->complete($update->updateId);

            return $this->respond(200);
        } catch (WebhookValidationException $e) {
            $this->logger->warning('Webhook validation failed: {message}', ['message' => $e->getMessage()]);

            return $this->respond(401);
        } catch (InvalidUpdateException $e) {
            if ($update === null) {
                $this->logger->warning('Invalid update payload: {message}', ['message' => $e->getMessage()]);

                return $this->respond(400);
            }

            return $this->handleFailure($update, $e);
        } catch (\Throwable $e) {
            return $this->handleFailure($update, $e);
        }
    }

    /**
     * Logs a handler failure and decides between asking Telegram to retry (500) or dropping the update (200).
     *
     * @param Update|null $update The update being handled, or null if it could not be parsed.
     * @param \Throwable $e What the handler threw.
     * @return int The HTTP status code that was sent.
     */
    private function handleFailure(?Update $update, \Throwable $e): int
    {
        $context = [
            'message' => $e->getMessage(),
            'update_id' => $update?->updateId,
            'exception' => $e,
        ];

        if ($update === null || $this->failureTracker === null) {
            $this->logger->critical('Unhandled exception in webhook: {message}', $context);
            if ($update !== null) {
                $this->deduplicator?->release($update->updateId);
            }

            return $this->respond(500);
        }

        if ($this->failureTracker->recordFailure($update->updateId)) {
            $this->deduplicator?->release($update->updateId);
            $context['attempt'] = $this->failureTracker->failures($update->updateId);
            $context['max_retries'] = $this->failureTracker->getMaxRetries();
            $this->logger->critical('Unhandled exception in webhook, Telegram will retry: {message}', $context);

            return $this->respond(500);
        }

        $this->logger->critical('Update dropped after failing its retry budget: {message}', $context);
        $this->deduplicator?->complete($update->updateId);

        return $this->respond(200);
    }

    /**
     * Sets the HTTP status code, unless headers were already sent.
     *
     * @param int $statusCode HTTP status code to send.
     * @return int The same status code, so callers can return it directly.
     */
    private function respond(int $statusCode): int
    {
        if (!headers_sent()) {
            http_response_code($statusCode);
        }

        return $statusCode;
    }
}
