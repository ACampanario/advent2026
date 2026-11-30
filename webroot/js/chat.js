// Shop Assistant: vanilla JS for the chat UI.
//
// Part II: the composer posts to /conversations/stream with fetch() and reads the
// Server-Sent Events from the response body (EventSource is GET only and cannot send
// the CSRF header). Streamed text is shown as plain text (textContent); the only HTML
// inserted is the sanitized server rendering sent in the `done` event.
document.addEventListener('DOMContentLoaded', () => {
    const messages = document.getElementById('chat-messages');
    const scrollDown = () => {
        if (messages) {
            messages.scrollTop = messages.scrollHeight;
        }
    };
    // Show the latest message.
    scrollDown();

    const form = document.querySelector('[data-chat-form]');
    if (!form || !messages || !window.fetch || !window.TextDecoder) {
        // No streaming support: the form stays a plain POST to the Part I endpoint.
        return;
    }
    const input = form.querySelector('[data-chat-input]');
    const button = form.querySelector('[data-chat-submit]');
    const conversationField = form.querySelector('input[name="conversation_id"]');
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    let controller = null;

    // Small DOM helper: element with classes and optional text (never HTML).
    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    };

    const formatUsage = (usage, cost) => {
        const n = (value) => Number(value).toLocaleString('en-US');
        return `in ${n(usage.input)} · out ${n(usage.output)} · cache write ${n(usage.cacheWrite)}`
            + ` · cache read ${n(usage.cacheRead)} · $${Number(cost).toFixed(5)}`;
    };

    const setBusy = (busy) => {
        input.readOnly = busy;
        button.textContent = busy ? button.dataset.stopText : button.dataset.sendText;
        button.classList.toggle('btn-primary', !busy);
        button.classList.toggle('btn-danger', busy);
    };

    // Same markup as the user bubble of templates/element/conversations/exchange.php.
    const addUserBubble = (text) => {
        const row = el('div', 'd-flex justify-content-end mb-2');
        row.appendChild(el('div', 'chat-bubble chat-bubble-user bg-primary text-white rounded-3 px-3 py-2 chat-user-text', text));
        messages.appendChild(row);
    };

    // Assistant bubble while streaming: thinking block, tool list, plain-text answer, footer.
    const addAssistantBubble = () => {
        const row = el('div', 'd-flex justify-content-start mb-4');
        const bubble = el('div', 'chat-bubble chat-bubble-assistant bg-white border rounded-3 px-3 py-2');

        const thinking = el('details', 'chat-thinking d-none mb-2');
        thinking.appendChild(el('summary', 'small text-muted', 'Thinking'));
        const thinkingText = el('div', 'chat-thinking-text small text-muted');
        thinking.appendChild(thinkingText);

        const tools = el('ul', 'chat-tools list-unstyled small mb-2 d-none');
        const answer = el('div', 'chat-answer chat-streaming');
        const footer = el('div', 'd-flex flex-wrap align-items-center gap-2');

        bubble.append(thinking, tools, answer, footer);
        row.appendChild(bubble);
        messages.appendChild(row);

        return {bubble, thinking, thinkingText, tools, answer, footer};
    };

    const addAlert = (view, className, text) => {
        view.bubble.insertBefore(el('div', `alert ${className} py-1 px-2 small mb-2`, text), view.footer);
    };

    // New chat: the server created the conversation; make the page point to it.
    const onConversation = (data) => {
        conversationField.value = data.conversation_id;
        history.replaceState(null, '', `${form.dataset.conversationsUrl}/${data.conversation_id}`);

        const title = document.querySelector('[data-chat-title]');
        if (title) {
            title.textContent = data.title;
        }
        const sidebar = document.querySelector('[data-chat-sidebar]');
        if (!sidebar || sidebar.querySelector(`[data-conversation-id="${data.conversation_id}"]`)) {
            return;
        }
        sidebar.querySelectorAll('.active').forEach((item) => item.classList.remove('active'));
        const link = el('a', 'list-group-item list-group-item-action active');
        link.href = `${form.dataset.conversationsUrl}/${data.conversation_id}`;
        link.dataset.conversationId = data.conversation_id;
        link.appendChild(el('div', 'text-truncate fw-semibold', data.title));
        link.appendChild(el('small', '', 'just now'));
        sidebar.prepend(link);
        document.querySelector('[data-chat-sidebar-empty]')?.remove();
    };

    const handlers = (view) => ({
        conversation: onConversation,
        thinking: (data) => {
            view.thinking.classList.remove('d-none');
            view.thinking.open = true;
            view.thinkingText.textContent += data.text;
        },
        delta: (data) => {
            // Collapse the thinking block when the answer starts.
            view.thinking.open = false;
            view.answer.textContent += data.text;
        },
        tool_start: (data) => {
            view.tools.classList.remove('d-none');
            const item = el('li', 'chat-tool chat-tool-running', `Running ${data.name}…`);
            item.dataset.tool = data.name;
            item.title = JSON.stringify(data.input);
            view.tools.appendChild(item);
        },
        tool_end: (data) => {
            const item = view.tools.querySelector(`.chat-tool-running[data-tool="${CSS.escape(data.name)}"]`)
                || view.tools.appendChild(el('li', 'chat-tool'));
            item.classList.remove('chat-tool-running');
            item.textContent = '';
            const badge = el(
                'span',
                `badge ${data.is_error ? 'text-bg-danger' : 'text-bg-secondary'} font-monospace`,
                `${data.name} → ${data.is_error ? 'error' : `${data.rows} rows`}`,
            );
            item.appendChild(badge);
            if (data.truncated) {
                item.appendChild(el('span', 'badge text-bg-warning ms-1', 'truncated'));
            }
        },
        done: (data) => {
            view.answer.classList.remove('chat-streaming');
            // Sanitized by MarkdownRenderer on the server (html_input: strip, no unsafe links).
            view.answer.innerHTML = data.html;
            if (data.notice) {
                addAlert(view, 'alert-warning', data.notice);
            }
            view.footer.appendChild(el('small', 'text-muted font-monospace', formatUsage(data.usage, data.cost_usd)));
        },
        error: (data) => {
            view.answer.classList.remove('chat-streaming');
            addAlert(view, 'alert-danger', data.message);
        },
    });

    // Minimal SSE parser: events are separated by a blank line; lines starting with ':' are comments.
    const dispatchBlock = (block, on) => {
        let name = 'message';
        const data = [];
        block.split('\n').forEach((line) => {
            if (line === '' || line.startsWith(':')) {
                return;
            }
            if (line.startsWith('event:')) {
                name = line.slice(6).trim();
            } else if (line.startsWith('data:')) {
                data.push(line.slice(5).trimStart());
            }
        });
        if (data.length > 0 && on[name]) {
            on[name](JSON.parse(data.join('\n')));
        }
        scrollDown();
    };

    // Non-SSE answer (400 validation, 403 policy, 429 rate limit, error page): show the detail.
    const responseError = async (response) => {
        const type = response.headers.get('Content-Type') || '';
        let detail = `${response.status} ${response.statusText}`.trim();
        if (type.includes('application/json')) {
            const body = await response.json().catch(() => ({}));
            if (body.message) {
                detail += `: ${body.message}`;
            }
        } else if (response.ok) {
            detail += ` (unexpected Content-Type: ${type || 'none'})`;
        }
        return `HTTP ${detail}`;
    };

    const send = async (text) => {
        controller = new AbortController();
        setBusy(true);
        addUserBubble(text);
        document.querySelector('[data-chat-empty]')?.remove();
        const view = addAssistantBubble();
        const on = handlers(view);
        scrollDown();

        try {
            const response = await fetch(form.dataset.streamUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'text/event-stream',
                    'X-CSRF-Token': csrfMeta ? csrfMeta.content : '',
                },
                body: JSON.stringify({
                    conversation_id: conversationField.value ? Number(conversationField.value) : null,
                    message: text,
                }),
                signal: controller.signal,
            });
            if (!response.ok || !(response.headers.get('Content-Type') || '').includes('text/event-stream')) {
                on.error({message: await responseError(response)});
                return;
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';
            while (true) {
                const {value, done} = await reader.read();
                if (done) {
                    break;
                }
                buffer += decoder.decode(value, {stream: true});
                let end;
                while ((end = buffer.indexOf('\n\n')) !== -1) {
                    dispatchBlock(buffer.slice(0, end), on);
                    buffer = buffer.slice(end + 2);
                }
            }
            if (view.answer.classList.contains('chat-streaming')) {
                // The stream ended without `done` or `error`.
                on.error({message: 'The stream ended before the answer was complete.'});
            }
        } catch (error) {
            view.answer.classList.remove('chat-streaming');
            if (error.name === 'AbortError') {
                view.bubble.insertBefore(el('div', 'chat-stopped small mb-2', 'Stopped'), view.footer);
            } else {
                addAlert(view, 'alert-danger', `Network error: ${error.message}`);
            }
        } finally {
            controller = null;
            setBusy(false);
            scrollDown();
        }
    };

    // While streaming the button is "Stop". Handled on click, before the browser validates the
    // (now empty) required textarea, which would block the submit event.
    button.addEventListener('click', (event) => {
        if (controller) {
            event.preventDefault();
            controller.abort();
        }
    });

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (controller) {
            return;
        }
        const text = input.value.trim();
        if (text === '') {
            return;
        }
        input.value = '';
        send(text);
    });
});
