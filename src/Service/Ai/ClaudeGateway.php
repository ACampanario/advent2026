<?php
declare(strict_types=1);

namespace App\Service\Ai;

use Anthropic\Client;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Anthropic\Messages\Message;
use RuntimeException;

/**
 * Thin wrapper around the official Anthropic SDK client.
 */
class ClaudeGateway
{
    /**
     * @param \Anthropic\Client $client SDK client (built in the DI container with the API key).
     */
    public function __construct(private Client $client)
    {
    }

    /**
     * Calls the Messages API with SDK named parameters (camelCase).
     *
     * @param array<string, mixed> $params Named parameters for `messages->create()`.
     * @return \Anthropic\Messages\Message
     */
    public function createMessage(array $params): Message
    {
        return $this->client->messages->create(...$params);
    }

    /**
     * Calls the Messages API in streaming mode.
     *
     * Every raw stream event is passed to `$onEvent`; the SDK accumulator builds the final
     * message, with the same shape `createMessage()` returns (thinking signatures included).
     * `$shouldStop` is checked after every event: when it returns true the stream is closed
     * (the HTTP connection to Anthropic is dropped) and null is returned, because an
     * incomplete turn must never be stored.
     *
     * @param array<string, mixed> $params Named parameters for `messages->createStream()`.
     * @param callable(object): void $onEvent Receives each raw stream event.
     * @param callable(): bool $shouldStop Returns true when the client is gone.
     * @return \Anthropic\Messages\Message|null The complete message, or null if stopped.
     * @throws \RuntimeException When the stream ends before `message_stop`.
     */
    public function streamMessage(array $params, callable $onEvent, callable $shouldStop): ?Message
    {
        $stream = $this->client->messages->createStream(...$params);
        $accumulator = MessageAccumulator::forMessages();

        try {
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
                $onEvent($event);
                if ($shouldStop()) {
                    return null;
                }
            }
        } finally {
            $stream->close();
        }

        if (!$accumulator->isComplete()) {
            throw new RuntimeException('The Claude stream ended before message_stop.');
        }

        $message = $accumulator->message();
        assert($message instanceof Message);

        return $message;
    }
}
