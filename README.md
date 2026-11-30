# Shop Assistant — AI Agents in CakePHP 5

## 1. What this is

A small CakePHP 5 application where a logged-in sales user chats with Claude about shop data: customers, orders, products and sales. Claude answers by calling a set of read-only **tools**. Each tool is a thin wrapper around a Table finder, and every finder goes through the user's Authorization scope. The model never sees data the user is not allowed to see.

This repository is the companion code of a series of articles:

- [*Build a Secure AI Shop Assistant with CakePHP 5*](https://www.cakedc.com/articles/build-a-secure-ai-shop-assistant-with-cakephp-5): the agent loop, the tools and the authorization boundary.
- *AI Agents in CakePHP 5, Part II: Streaming with Server-Sent Events* ([LINK: article part II]): the same agent, with the answer streamed to the browser while it is written.

This README covers what both parts share: installation, configuration, demo users and the overall architecture. Each part has its own document.

## 2. Parts

| Part | Branch | Document | What it adds |
|---|---|---|---|
| I. Tool calling | `part-1-tool-calling` | [docs/part-1.md](docs/part-1.md) | Manual agent loop, read-only tools, authorization scope, prompt caching, Details panel. |
| II. Streaming (SSE) | `part-2-streaming-sse` | [docs/part-2.md](docs/part-2.md) | `POST /conversations/stream`: live thinking, tool activity and text, Stop button. Part I still works. |

Part II is built on top of Part I, so its branch contains both.

## 3. Requirements

You can run the project in two ways. Both need an Anthropic API key ([console.anthropic.com](https://console.anthropic.com/)).

**Option A: with DDEV (recommended)**

- [DDEV](https://ddev.com/get-started/) (PHP, Composer and PostgreSQL run inside DDEV; nothing to install on the host).
- A Docker provider supported by DDEV (Docker Desktop, OrbStack, Colima, Docker CE, ...).

**Option B: without DDEV (`bin/cake server`)**

- PHP 8.2 or newer with the `intl`, `mbstring` and `pdo_pgsql` extensions.
- [Composer](https://getcomposer.org/) 2.
- PostgreSQL (tested with 18) and an empty database for the app.

## 4. Installation

```bash
git clone git@github.com:ACampanario/advent2026.git
cd advent2026
git checkout part-2-streaming-sse   # or part-1-tool-calling for Part I only
```

### Option A: with DDEV

```bash
ddev start
ddev composer install
```

`ddev start` creates `config/.env` from `config/.env.example` with the DDEV database settings. Do not copy `config/.env.example` over it. Edit `config/.env` and set your key:

```bash
export ANTHROPIC_API_KEY="sk-ant-..."
```

Create the schema and load the demo data:

```bash
ddev exec bin/cake migrations migrate
ddev exec bin/cake seeds run -q
```

Open <https://cakephp-ai-agents.ddev.site> and pick a profile.

### Option B: without DDEV (`bin/cake server`)

```bash
composer install
cp config/.env.example config/.env
```

Edit `config/.env` and set at least these values:

```bash
export APP_NAME="cakephp-ai-agents"
export APP_FULL_BASE_URL="http://localhost:8765"
export SECURITY_SALT="<a long random string>"
export DATABASE_URL="postgres://<user>:<password>@localhost:5432/<database>?encoding=utf8"
export ANTHROPIC_API_KEY="sk-ant-..."
```

- `APP_FULL_BASE_URL` must match the URL you open in the browser. With the default `https://example.com`, redirects go to that domain.
- `SECURITY_SALT` must be a real value. The `__SALT__` placeholder in the example file overrides the salt that `composer install` writes to `config/app_local.php`. You can generate one with `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`.
- `DATABASE_URL` is commented out in the example file. Without it, the app uses the connection in `config/app_local.php` (`localhost`, user `my_app`).

Create the schema, load the demo data and start the built-in server:

```bash
bin/cake migrations migrate
bin/cake seeds run -q
bin/cake server -p 8765
```

Open <http://localhost:8765> and pick a profile.

> `bin/cake server` is a single PHP process: it reads `config/.env` once. Restart it after you change `config/.env`.

> With cakephp/migrations 5.2 seeds have their own command: `bin/cake seeds run`. The older `bin/cake migrations seed` no longer exists.

## 5. Configuration

All settings live in `config/.env`. They are read once in `config/app.php` (keys `Anthropic` and `Agent`) and used only in the service factories of `Application::services()`.

| Variable | Default | Purpose |
|---|---|---|
| `ANTHROPIC_API_KEY` | (empty) | Your Anthropic API key. Required. |
| `ANTHROPIC_MODEL` | `claude-haiku-5-5` | Model used by the agent. |
| `ANTHROPIC_EFFORT` | `low` | Effort level sent to the API (`low`, `medium`, `high`). |
| `ANTHROPIC_MAX_TOKENS` | `8192` | Max output tokens per model call (Part I used `4096`; streaming allows longer answers). |
| `AGENT_MAX_ITERATIONS` | `8` | Max model calls per user message. When reached, the UI shows a notice. |
| `AGENT_MAX_ROWS` | `20` | Max rows a tool returns (the result says `truncated` and `total`). |
| `ANTHROPIC_PRICE_INPUT` | `0.10` | USD per million input tokens. |
| `ANTHROPIC_PRICE_OUTPUT` | `0.50` | USD per million output tokens. |
| `ANTHROPIC_PRICE_CACHE_READ` | `0.01` | USD per million cache-read tokens. |
| `ANTHROPIC_PRICE_CACHE_WRITE` | `0.125` | USD per million cache-write tokens. |
| `DEBUG_KIT_IGNORE_AUTHORIZATION` | `true` | Lets the DebugKit toolbar skip the authorization check. Development only. |

**Overriding with DDEV.** Variables set in DDEV's `web_environment` take precedence over `config/.env` (the `.env` loader does not overwrite existing variables):

```bash
ddev config --web-environment-add="ANTHROPIC_MODEL=claude-sonnet-5-5"
ddev restart
```

Do not set `APP_NAME` there: when `APP_NAME` already exists, `config/bootstrap.php` skips `config/.env` entirely.

**Switching model.** Change `ANTHROPIC_MODEL` and the four `ANTHROPIC_PRICE_*` values to match it. Haiku is the cheapest and is enough for this demo; Sonnet and Opus give better answers at a higher cost.

**Pricing note.** The cost shown in the UI is an estimate computed from the `ANTHROPIC_PRICE_*` values, using the standard rate card for requests up to 100K input tokens. Check the current prices on the Anthropic pricing page.

## 6. Demo users

| Profile | Role | Sees |
|---|---|---|
| `admin` | admin | All customers and orders. |
| `sales1` | sales | Only their own customers and those customers' orders. |
| `sales2` | sales | Only their own customers and those customers' orders. |

The login page is a **profile selector without passwords**. This is a shortcut for the demo only: never use it in a real application.

## 7. Architecture overview

```
Browser ──POST──▶ ConversationsController::message()   (Part I, form POST + redirect)
        ──POST──▶ ConversationsController::stream()    (Part II, Server-Sent Events)
                       │
                       ▼
                 AgentService::run(conversation, userText, identity, listener, stream)
                       ├──▶ ClaudeGateway::createMessage() / streamMessage() ──▶ Anthropic API
                       ├──▶ ToolRegistry::execute(name, input, identity)
                       │        └──▶ Tool → Table finder → $identity->applyScope('index', $query)
                       ├──▶ ConversationsTable / MessagesTable / ToolCallsTable (persist)
                       └──▶ AgentEventListener (no-op in Part I, SSE in Part II)
```

Both endpoints run the same agent loop. All AI code lives in `src/Service/Ai`. Two rules hold in both parts:

- **The security boundary is the authorization scope, not the prompt.** Tools are read-only and each one applies the user's scope through the Authorization Policies. A record outside the scope looks exactly like a record that does not exist.
- **The history is append-only.** `messages.content` stores the exact API content blocks (thinking blocks with their signature), so a conversation can be continued from either endpoint.

The details of each part are in [docs/part-1.md](docs/part-1.md) and [docs/part-2.md](docs/part-2.md).

## 8. Quality

```bash
ddev composer cs-check   # CakePHP coding standard
ddev composer cs-fix
ddev composer stan       # PHPStan level 6 on src/
```

Without DDEV, drop the `ddev` prefix: `composer cs-check`, `composer cs-fix`, `composer stan`.

## 9. Resetting data

Seed state is stored in the `cake_seeds` table, which a rollback does not touch, so reset it as well:

```bash
ddev exec bin/cake migrations rollback -t 0
ddev exec bin/cake migrations migrate
ddev exec bin/cake seeds reset      # asks for confirmation (y)
ddev exec bin/cake seeds run -q
```

Without DDEV, run the same `bin/cake` commands without `ddev exec`.

The demo orders are dated over the 12 months before the day you run the seeds, and the dates do not move afterwards. Questions such as "my orders from the last 30 days" find fewer orders as time passes; reset the data to bring them back.

## 10. Security notes

- Tools are read-only. Each one calls a single Table finder.
- Data access is limited by Authorization Policies applied inside each tool, not by the system prompt.
- The model's Markdown is rendered on the server with `league/commonmark` (`html_input: strip`, `allow_unsafe_links: false`). Everything else in the views is escaped with `h()`. While streaming, the browser shows the text as plain text only.
- Chat messages are rate limited: 10 per minute per user, shared by `POST /conversations/message` and `POST /conversations/stream`.
- Never commit `config/.env`: it contains your API key.
- The password-less profile selector is for the demo only.
- One order of `sales2` contains a note with a **deliberate prompt-injection attempt**. It is test data for the demo: do not remove it.
