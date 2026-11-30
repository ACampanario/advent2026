<?php
declare(strict_types=1);

namespace App\Service\Ai\Streaming;

/**
 * Writes Server-Sent Events to the PHP output and flushes them at once.
 *
 * Wire format: `event: <name>`, `data: <single-line JSON>`, blank line.
 * Keepalive: a `: keepalive` comment when nothing was written for a while.
 */
class SseEmitter
{
    /**
     * Time of the last write (microtime).
     *
     * @var float
     */
    private float $lastWrite;

    /**
     * Whether the client is gone (detected after a write).
     *
     * @var bool
     */
    private bool $aborted = false;

    /**
     * @param int $keepaliveSeconds Seconds without writes before a keepalive comment.
     */
    public function __construct(private int $keepaliveSeconds = 15)
    {
        $this->lastWrite = microtime(true);
    }

    /**
     * Closes every output buffer level, so each event reaches the web server on flush().
     *
     * @return void
     */
    public function open(): void
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $this->lastWrite = microtime(true);
    }

    /**
     * Writes one event.
     *
     * @param string $name Event name.
     * @param array<string, mixed> $data Event payload (encoded as one JSON line).
     * @return void
     */
    public function event(string $name, array $data): void
    {
        $json = (string)json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        $this->write("event: {$name}\ndata: {$json}\n\n");
    }

    /**
     * Writes a keepalive comment if nothing was written for `keepaliveSeconds`.
     *
     * @return void
     */
    public function keepalive(): void
    {
        if (microtime(true) - $this->lastWrite >= $this->keepaliveSeconds) {
            $this->write(": keepalive\n\n");
        }
    }

    /**
     * Whether the client closed the connection.
     *
     * PHP only notices a disconnect when it tries to send output, so this is updated after every write.
     *
     * @return bool
     */
    public function isAborted(): bool
    {
        return $this->aborted;
    }

    /**
     * Sends a chunk and checks the connection.
     *
     * @param string $chunk Raw SSE text.
     * @return void
     */
    private function write(string $chunk): void
    {
        if ($this->aborted) {
            return;
        }
        echo $chunk;
        flush();
        $this->lastWrite = microtime(true);
        if (connection_aborted() === 1) {
            $this->aborted = true;
        }
    }
}
