<?php
declare(strict_types=1);

namespace App\Service\Ai;

/**
 * Receives agent progress events. No-op in Part I; Part II streams them over SSE.
 */
interface AgentEventListenerInterface
{
    /**
     * The conversation of this run (sent before the first model call).
     *
     * @param int $id Conversation id.
     * @param string $title Conversation title.
     * @return void
     */
    public function onConversation(int $id, string $title): void;

    /**
     * @param string $text Summarized thinking (a chunk while streaming).
     * @return void
     */
    public function onThinking(string $text): void;

    /**
     * @param string $text Answer text (a chunk while streaming).
     * @return void
     */
    public function onText(string $text): void;

    /**
     * @param string $name Tool name.
     * @param array<string, mixed> $input Tool input.
     * @return void
     */
    public function onToolStart(string $name, array $input): void;

    /**
     * @param string $name Tool name.
     * @param int $rows Rows returned.
     * @param bool $truncated Whether the rows were cut at the row cap.
     * @param bool $isError Whether the call failed.
     * @return void
     */
    public function onToolEnd(string $name, int $rows, bool $truncated, bool $isError): void;

    /**
     * End of the whole agent run (not called when the run was stopped).
     *
     * @param array{stopReason: string|null, iterations: int, notice: string|null, messageId: int|null, text: string, usage: array{input: int, output: int, cacheWrite: int, cacheRead: int}, costUsd: float} $summary Run summary.
     * @return void
     */
    public function onDone(array $summary): void;

    /**
     * @param string $message User-facing error message (with the technical detail).
     * @return void
     */
    public function onError(string $message): void;

    /**
     * Whether the run must stop now (the client is gone). Checked between stream events and tool calls.
     *
     * @return bool
     */
    public function shouldStop(): bool;
}
