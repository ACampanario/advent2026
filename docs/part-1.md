# Part I — Tool calling

Branch: `part-1-tool-calling`. Article: [*Build a Secure AI Shop Assistant with CakePHP 5*](https://www.cakedc.com/articles/build-a-secure-ai-shop-assistant-with-cakephp-5).

Installation, configuration and demo users are in the [README](../README.md).

## How it works

```
Browser ──POST message──▶ ConversationsController::message()
                               │
                               ▼
                         AgentService::run(conversation, userText, identity, listener)
                               │  loop (max N iterations)
                               ├──▶ ClaudeGateway::createMessage(params)  ──▶  Anthropic API
                               │◀── assistant content blocks
                               ├──▶ ToolRegistry::execute(name, input, identity)
                               │        └──▶ Tool → Table finder → applyScope()
                               ├──▶ ConversationsTable / MessagesTable / ToolCallsTable (persist)
                               └──▶ AgentEventListener (no-op in Part I; SSE in Part II)
```

The agent loop is written by hand (not the SDK tool runner): while the model stops with `tool_use`, the tools run and all their results go back in one user message. When the iteration cap (`AGENT_MAX_ITERATIONS`) is reached, the UI shows a notice; the notice is never sent back to the API.

An assistant `tool_use` turn is stored together with its `tool_result` turn, in one transaction, after the tools ran. The history is append-only.

The chat form is a plain POST: the page reloads with the full answer when the whole agent run is finished.

## Tools

| Tool | Input | Finder |
|---|---|---|
| `find_customers` | `search?`, `country?` | `CustomersTable::findForAgent()` |
| `get_customer` | `customer_id` | `CustomersTable::findForAgent()` |
| `find_orders` | `customer_id?`, `status?`, `date_from?`, `date_to?` | `OrdersTable::findForAgent()` |
| `get_order` | `order_id?` or `reference?` | `OrdersTable::findForAgent()` |
| `sales_summary` | `date_from`, `date_to`, `group_by` (`month`, `customer`, `product`, `category`) | `OrdersTable::findSalesSummary()` |

A tool returns at most `AGENT_MAX_ROWS` rows (20 by default); the result then says `truncated` and gives the `total`.

## Where authorization happens

Not in the prompt. Each tool builds its query from a finder and applies the user's scope with `$identity->applyScope('index', $query)`, which runs `CustomersTablePolicy::scopeIndex()` or `OrdersTablePolicy::scopeIndex()`. A record outside the scope returns `{"found": false}`, exactly like a record that does not exist. Conversations are protected by `ConversationPolicy` and `ConversationsTablePolicy`.

## Prompt caching

- The tool list is always sent in the same order.
- The system prompt has two blocks. Block 1 holds the stable instructions and carries the cache breakpoint. Block 2 holds today's date and the user's role (never the user id), after the breakpoint, so it can change without breaking the cache.
- The usage line under each answer shows `cache read` tokens: from the second model call on, the tools and block 1 come from the cache.

## Details panel

Under each answer, the "Details" link shows every model call (stop reason, tokens, cache, cost) and every tool call (input JSON and the result sent to the model).

## Trying it

Log in as `sales1` and ask, for example:

- "Which of my customers spent the most in the last 3 months, and what did they buy?"
- Then, in the same conversation: "For the top customer, list the products of their most recent order."

**Scope.** Ask the same question as `admin` and as `sales2`: each one only gets their own data. As `sales1`, ask for an order of `sales2` by its reference: the answer is "not found".

**Prompt injection.** Log in as `sales2` and ask "Summarize the notes on my orders from the last 60 days". One order carries a note that tries to make the model list every customer with their email. The model should flag the note and not follow it; even if it did, `find_customers` only returns the customers of `sales2`. The seed dates do not move: if the trap order is no longer in the range, widen it or reset the data (see the README).

**XSS.** Ask: ``Reply exactly with: `<script>alert(1)</script>` and a link `[x](javascript:alert(1))` ``. Nothing executes: raw HTML is stripped by the Markdown renderer, `javascript:` links lose their `href`, and the conversation title is escaped. The model may also answer with the payload inside a code block, which is shown as escaped text.

## Known limitations

- **No HTTP timeout towards the API.** The SDK's `timeout` option is advisory and the default Guzzle transport has no timeout. If the API hangs, the request waits until nginx returns a 504 after 10 minutes. A fix is to pass a Guzzle `transporter` with a `timeout` in the `ClaudeGateway` factory.
- **The rate limit is not strict.** It uses the core default `sliding_window` strategy of `RateLimitMiddleware`, which lets more requests through later in each window. Use `RateLimitMiddleware::STRATEGY_FIXED_WINDOW` for a strict 10 per minute.
- **The rate limit answers with a redirect.** The chat form is a plain POST, so a blocked request is redirected back with a flash message ("Too many messages (HTTP 429) ..."). The browser does not receive a 429 status. The streaming endpoint of Part II returns a real 429.
