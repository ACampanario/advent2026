# Part II — Streaming with Server-Sent Events

Branch: `part-2-streaming-sse` (built on top of Part I). Article: *AI Agents in CakePHP 5, Part II: Streaming with Server-Sent Events* ([LINK: article part II]).

Installation, configuration and demo users are in the [README](../README.md). The agent, the tools and the authorization boundary are the ones of [Part I](part-1.md).

## How it works

```
Browser                         CakePHP                                   Anthropic API
───────                         ───────                                   ─────────────
fetch() POST ──────────────▶ ConversationsController::stream()
/conversations/stream          ├─ validate, authorize, start conversation
(JSON + X-CSRF-Token)          ├─ close the session (release the lock)
                               └─ Response: text/event-stream
                                    CallbackStream
                                      └─ SseEmitter::open()
                                         AgentService::run(..., stream: true)
                                           ├─ ClaudeGateway::streamMessage() ──▶ messages stream
                                           │◀── thinking / text / tool_use events
◀── event: thinking / delta ───────────────┤  SseAgentEventListener → SseEmitter
◀── event: tool_start / tool_end ──────────├─ ToolRegistry::execute() (same tools as Part I)
                                           ├─ persist (same rows as Part I)
◀── event: done (server HTML) ─────────────┘
```

The agent loop is the same as in Part I. `AgentService::run()` takes a `stream` flag: with `true` it calls `ClaudeGateway::streamMessage()` instead of `createMessage()` and forwards each piece to the listener. The SDK's `MessageAccumulator` builds the final message from the stream, so the stored rows have exactly the same shape as a Part I run, and a conversation can be continued from either endpoint.

## Events

Each event is `event: <name>`, one line `data: <JSON>`, and a blank line.

| Event | `data` | When |
|---|---|---|
| `conversation` | `{"conversation_id": 7, "title": "..."}` | First event. The browser needs the id even if the user stops before `done`. |
| `thinking` | `{"text": "<chunk>"}` | Each chunk of the (summarized) thinking. |
| `delta` | `{"text": "<chunk>"}` | Each chunk of the answer, raw Markdown. |
| `tool_start` | `{"name": "find_orders", "input": {...}}` | Before a tool runs. |
| `tool_end` | `{"name": "find_orders", "rows": 12, "truncated": false, "is_error": false}` | After a tool runs. |
| `done` | `{"conversation_id", "message_id", "html", "notice", "stop_reason", "usage", "cost_usd"}` | End of the whole agent run. `html` is the server-rendered, sanitized answer; `notice` carries the iteration-cap, `max_tokens` or refusal notice. |
| `error` | `{"message": "..."}` | Any failure; the stream then ends. The message includes the technical detail (this demo is for developers). |
| `: keepalive` | (comment line) | After 15 seconds without writing anything. |

Validation errors (empty message: 400, foreign conversation: 403, rate limit: 429) are answered with a normal JSON response before the stream starts.

## Server side

- **Session released first.** PHP locks the session file for the whole request. The action reads what it needs, then calls `$this->request->getSession()->close()`, so the user can open other pages while an answer is streaming.
- **No buffering.** The response has `Content-Type: text/event-stream`, `Cache-Control: no-cache` and `X-Accel-Buffering: no`. `SseEmitter::open()` closes every PHP output buffer, and every event is followed by `flush()`.
- **Keepalive.** `SseEmitter::keepalive()` writes `: keepalive` when nothing was written for 15 seconds. It is checked on every event received from Claude and before and after each tool.
- **Stop and network cuts.** `ignore_user_abort(true)` keeps PHP running after the browser goes away, and `connection_aborted()` is checked after every write. When the client is gone, the loop stops at the next check and logs `run stopped by the client`. What is stored:
  - the user turn, with `messages.stopped = true`;
  - every model call that was complete, with its tool results;
  - never the model call that was cut mid-stream.
- **Errors after the headers.** Once streaming has started, an exception can no longer become an HTTP error page. The callback catches it, logs it and sends it as an `error` event.

## Browser side

`webroot/js/chat.js` (vanilla JavaScript, no build step):

- `fetch()` POST with an `AbortController`, then a `ReadableStream` reader with `TextDecoder` and a small SSE parser (EventSource cannot send a POST body).
- The button turns into a red **Stop** while the answer streams; Stop aborts the request.
- The thinking block opens while it streams and closes when the answer starts.
- Each tool shows "Running …" and then a badge with the number of rows (`truncated` in yellow, errors in red).
- The answer is shown as plain text (`textContent`) while it streams. On `done` it is replaced by the `html` from the server, sanitized by `MarkdownRenderer`. The browser never builds HTML from the deltas.
- Errors (`error` events, network errors, non-SSE responses such as the 429 JSON) are shown in a red alert, and Send is restored.
- Without `fetch` streaming support, the form falls back to the Part I POST to `/conversations/message`.

## Trying it

**Browser.** Log in as `sales1` and ask "Which of my customers spent the most in the last 3 months, and what did they buy?". You should see the thinking, then the tool badges, then the text, then the formatted answer and the usage line. Try also:

- a long question ("Give me a detailed report of every order this year, month by month") and press **Stop**: a "Stopped" note appears, and the next question in the same conversation works;
- while an answer streams, open `/conversations` in a second tab: it loads at once;
- the prompt-injection and XSS checks of [Part I](part-1.md#trying-it): same safe outcome through the stream.

## Troubleshooting: everything arrives at once

If the answer appears in one block at the end instead of word by word, something between PHP and the browser is buffering the response:

- **nginx.** `X-Accel-Buffering: no` turns off `fastcgi_buffering` for this response. If your nginx ignores the header (`fastcgi_ignore_headers X-Accel-Buffering`), set `fastcgi_buffering off;` for the route. In DDEV (nginx-fpm) no extra configuration was needed.
- **gzip.** Compression waits for enough data before it sends anything. Do not gzip `text/event-stream` (nginx `gzip_types`, Apache `mod_deflate`).
- **PHP output buffering.** `output_buffering` and `zlib.output_compression` must not hold the output. `SseEmitter::open()` closes the buffers opened at runtime, but `zlib.output_compression` must be `Off` in `php.ini`.
- **Apache with PHP-FPM.** `mod_proxy_fcgi` buffers by default; use `flushpackets=on` on the proxy.
- **Proxies and CDNs.** Some proxies and CDNs buffer whole responses. Check their streaming or "response buffering" settings.
- **HTTP/1.1 connection limit.** Browsers open at most 6 connections per host with HTTP/1.1. Each open stream uses one, so several tabs can block each other. HTTP/2 (which DDEV uses) multiplexes everything on one connection.

## Capacity

Each open stream keeps one PHP-FPM worker busy for the whole answer, often 10 to 60 seconds, mostly waiting for the API. With `pm.max_children = 5`, five users streaming at the same time use every worker and the sixth request waits. Size `pm.max_children` for the number of answers you expect at the same time. For long tasks, prefer a queue and a notification (or polling) instead of keeping a request open.

## Known limitations

- **The keepalive only runs when the loop gets control.** The SDK drops Claude's `ping` events, so the 15-second check happens on the next real event or around a tool. A single API wait of more than 15 seconds with no events at all sends no keepalive.
- **The "Details" panel is not built live.** It appears after a reload, from the database.
- The Part I limitations still apply: no HTTP timeout towards the API, and the rate limit uses a sliding window. On the stream route the rate limit answers with a real `429` JSON response, shown in the chat.
