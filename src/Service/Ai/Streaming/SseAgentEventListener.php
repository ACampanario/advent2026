<?php
declare(strict_types=1);

namespace App\Service\Ai\Streaming;

use App\Service\Ai\AgentEventListenerInterface;
use App\Service\Ai\MarkdownRenderer;
use stdClass;

/**
 * Translates agent events into our own SSE events (raw Claude events are never forwarded).
 *
 * Events: `conversation`, `thinking`, `delta`, `tool_start`, `tool_end`, `done`, `error`.
 */
class SseAgentEventListener implements AgentEventListenerInterface
{
    /**
     * Conversation of the run (set by onConversation()).
     *
     * @var int|null
     */
    private ?int $conversationId = null;

    /**
     * Whether an `error` event was sent; the stream then ends without `done`.
     *
     * @var bool
     */
    private bool $failed = false;

    /**
     * @param \App\Service\Ai\Streaming\SseEmitter $emitter SSE writer.
     * @param \App\Service\Ai\MarkdownRenderer $markdown Renders the final answer (sanitized HTML).
     */
    public function __construct(
        private SseEmitter $emitter,
        private MarkdownRenderer $markdown,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function onConversation(int $id, string $title): void
    {
        $this->conversationId = $id;
        $this->emitter->event('conversation', ['conversation_id' => $id, 'title' => $title]);
    }

    /**
     * @inheritDoc
     */
    public function onThinking(string $text): void
    {
        $this->emitter->event('thinking', ['text' => $text]);
    }

    /**
     * @inheritDoc
     */
    public function onText(string $text): void
    {
        $this->emitter->event('delta', ['text' => $text]);
    }

    /**
     * @inheritDoc
     */
    public function onToolStart(string $name, array $input): void
    {
        // An empty input must stay a JSON object (`{}`), not a list.
        $this->emitter->event('tool_start', ['name' => $name, 'input' => $input === [] ? new stdClass() : $input]);
    }

    /**
     * @inheritDoc
     */
    public function onToolEnd(string $name, int $rows, bool $truncated, bool $isError): void
    {
        $this->emitter->event('tool_end', [
            'name' => $name,
            'rows' => $rows,
            'truncated' => $truncated,
            'is_error' => $isError,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function onDone(array $summary): void
    {
        if ($this->failed) {
            return;
        }
        $this->emitter->event('done', [
            'conversation_id' => $this->conversationId,
            'message_id' => $summary['messageId'],
            /** @see \App\Service\Ai\MarkdownRenderer::render() */
            'html' => $this->markdown->render($summary['text']),
            'notice' => $summary['notice'],
            'stop_reason' => $summary['stopReason'],
            'usage' => $summary['usage'],
            'cost_usd' => round($summary['costUsd'], 6),
        ]);
    }

    /**
     * @inheritDoc
     */
    public function onError(string $message): void
    {
        $this->failed = true;
        $this->emitter->event('error', ['message' => $message]);
    }

    /**
     * Gives the emitter a keepalive opportunity, then reports whether the client is gone.
     *
     * Called by the agent after every Claude stream event and before every tool call.
     *
     * @return bool
     */
    public function shouldStop(): bool
    {
        /** @see \App\Service\Ai\Streaming\SseEmitter::keepalive() */
        $this->emitter->keepalive();

        /** @see \App\Service\Ai\Streaming\SseEmitter::isAborted() */
        return $this->emitter->isAborted();
    }
}
