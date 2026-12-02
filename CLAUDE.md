# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

Skynet is a single-user, privacy-first personal assistant. It runs on Laravel 13 (PHP 8.3), with Vue 3, TypeScript and Inertia on the frontend. A local Ollama LLM (`qwen2.5:14b` by default) drives tool calling over Gmail, Calendar, Amazon tracking emails, web search, an Obsidian vault, long-term memory and OpenCode status. Voice STT (whisper.wasm) and TTS (piper) run in the browser. **The core invariant: email, calendar and conversation content never goes to a third-party AI API.** Web search sends only the isolated query. Keep new features consistent with this. `spec-asistente-personal.md` (Spanish) is the original spec and roadmap. Code comments refer to its phases ("Fase N") and to decision IDs (D2, R-5, …).

Tool names, tool descriptions and user-facing strings are in Spanish. Code and comments are in English.

## Commands

```bash
composer setup                 # install, .env, key, migrate, npm install + build
composer dev                   # php artisan dev (all dev processes)
docker compose up -d mysql     # local MySQL 8.4 (skynet/skynet)
bash scripts/download-models.sh  # voice models into public/models (gitignored); needed for /voice

composer ci:check              # what CI runs: eslint, prettier, vue-tsc, then `composer test`
composer test                  # config:clear + pint --test + phpstan + php artisan test
composer lint                  # pint fix
composer types:check           # phpstan (level 7, with baseline)
npm run lint / npm run format / npm run types:check
```

Tests:

```bash
php artisan test                                   # all PHP suites (Pest)
php artisan test --testsuite=Unit                  # Unit | Feature | Live | Eval
php artisan test tests/Unit/ToolRegistryTest.php   # single file
php artisan test --filter="exposes consultar_estado_opencode"   # single test
npm test                                           # vitest (resources/js/**/*.spec.ts, happy-dom)
npx vitest run resources/js/lib/voice/__tests__/useVoiceChat.spec.ts
```

- PHP tests use in-memory SQLite and the sync queue (`phpunit.xml`), so you don't need MySQL. Feature and Eval tests use `RefreshDatabase`.
- **`tests/Eval` runs against live Ollama and is skipped unless `OLLAMA_EVAL=1`** and the model is pulled. The gate requires 8 of 10 cases to pass. Each case is a file in `tests/Eval/Cases/` that returns an `EvalCase` (prompt, expected tool, argument-semantics closure). The eval harness owns the retry ladder (rung 2 = one stricter retry).
- **`tests/Live` calls real Google APIs and is skipped unless `GOOGLE_OAUTH_LIVE=1`.**
- `php artisan ollama:gate` checks that the local Ollama supports native tool calling.
- **`tests/Eval/Routing` runs against live Laya and is skipped unless `LAYA_EVAL=1`** (set `DECISION_URL`). `php artisan routing:try --raw "…"` routes one message and prints Laya's probabilities.
- Tests leave routing off (`TOOL_ROUTING=false` in `phpunit.xml`). Routing tests turn it on and bind `Tests\Support\FakeDecisionEngine`.
- Inside the `skynet-app` container, run tests with `docker exec skynet-app php artisan test`. `phpunit.xml` pins its settings with `<server force="true">`, so the container's environment (`DB_CONNECTION=mysql`, service URLs) can't leak into tests. Pin a new setting the same way: an `<env>` entry loses to a variable the process already has.

## Architecture

### Chat turn flow

`POST /chat` (in `routes/api.php`; the API prefix is empty, so there's no `/api`) goes to `ChatController` and then `ChatOrchestrator::handle()`:

1. It resolves the single owner (`User::query()->first()`; the app is single-tenant everywhere) and loads the persisted thread for `session_id` through `ConversationService`. Without a `session_id`, it uses the `'default'` session.
2. It builds the system prompt fresh on every request. The prompt holds the current datetime in `app.assistant_timezone` and preferences recalled from `MemoryService` (embeddings). It also carries the Obsidian follow-up flow: after an answer, ask "¿Quieres saber algo más?", then offer `guardar_nota`.
3. `ToolRouter` asks Laya (1–2 calls, about 250–350 ms) which branch of the routing tree the message needs, and only those tools go to the brain, plus the `mas_herramientas` escape hatch that unlocks every tool. If Laya is unsure or down, every tool is sent. See `docs/tool-routing.md`.
4. It loops up to `ollama.max_tool_iterations` times. Each pass calls `OllamaClient::chat()` with the routed definitions, validates the arguments against the tool's JSON schema (required fields and top-level types), runs the tool, and appends a `role: tool` message.
   - Unknown tools, invalid arguments and exceptions go back to the model as tool errors so it can recover. They never become HTTP errors.
   - Each tool result is truncated to `ollama.tool_result_char_cap` to protect `num_ctx`, which is kept low (4096) for 12 GB of VRAM.
   - If the model leaks a tool call into the reply text (`_icall_ {...}` or a bare `{"name": ...}`), the orchestrator retries **once** on the first iteration with a strict instruction.
   - If the cap is reached, it throws `ChatLoopExhaustedException` (HTTP 500 `max_iterations`). If Ollama is down, the endpoint returns HTTP 502 `ollama_unreachable`.
5. It persists the user and assistant messages, the latter with the tool trace and its route leaves (`messages.route`, used to route follow-ups). It returns `ChatTurnResult`: the reply, the tool calls, the last 10 history items and the session id. `GET /chat/history` returns the same shape.

### Adding a tool

A tool is one class in `app/Tools/` that implements `Contracts\Tool` (`name`, `description`, `schema`, `execute`) and `Contracts\Routable` (`routes()`, its place in the routing tree), plus one `register()` line in the `ToolRegistry` singleton in `AppServiceProvider`. The orchestrator stays untouched. **Routing is required:** follow `docs/tool-routing.md` (pick a domain and leaf, add short keyword criteria to `config/routing.php` for a new leaf, run `php artisan routing:tree`, add cases to `tests/Eval/Routing/cases.php`). `RoutingTreeTest` fails for a tool without a valid route. Conventions in the existing tools:
- When an external dependency is unavailable, `execute()` returns a structured error (for example `['error' => 'opencode_unavailable']`) instead of throwing, so the conversation keeps going.
- Cap list sizes and string lengths with config values.
- Implement `Contracts\DescribesOutput` (`outputSchema()`, built with `App\Tools\Schema`: what a successful `execute()` returns) and `Contracts\DescribesCall` (`describe($args)`: one Spanish line in functional terms; effect tools get it through `DeclaresEffect`). Workflows wire step outputs into later arguments with the output schema and show `describe()` to the user. A tool that writes anything, even only Skynet's own data, must declare its effect, because a dry run (`ToolDryRun`) executes read-only tools for real. `ToolContractsTest` checks both contracts and real outputs.
- If the tool takes arguments, implement `Contracts\HasExampleArguments` so the model lab's Tools tab can pre-fill its form. Keep dates relative to today and make written values clearly test data. Skip it when the input is an id from an earlier result. `ToolLabEndpointTest` checks that every example still fits its schema.
- Usually add an Eval case and a `tests/Feature/**/…WiringTest.php` that asserts the binding and the registration.

### Workflows

Saved and planned workflows are graphs (`app/Workflows/`, full guide in `docs/workflows.md`). Steps reference parameters, earlier results and run-time dates; conditions and capped loops are deterministic. `GraphValidator` checks a graph against tool schemas and declared outputs without running it. `WorkflowEngine` runs it under `StepPolicy`: argument checks, retries for reads only, effects at most once, and per-step approval for external calls built from run-time data. Every run is logged in `workflow_runs`.

`planificar_flujo` (always offered, except on plain chat) plans multi-step requests with Laya and the brain, validates and dry-runs them, and stores a pending `WorkflowPlan`. `aprobar_plan` runs and saves it on the owner's clear yes; each external step of that first run still goes through the approval gate. Graph-caused failures come back with a repair plan. The memory tables (`workflow_runs`, `workflow_plans`, `workflow_versions`) are never deleted.

### External-service seams (important for testing)

Every external dependency sits behind an interface that's bound in `AppServiceProvider`. Tests swap in fakes from `tests/Support/`:
- **Google (`GoogleOAuthClient`, `CalendarEventsReader`, `GmailMessagesReader`)** uses `google/apiclient`. Its internal Guzzle client **bypasses `Http::fake()`**, so you must bind a fake implementation in the container.
- **Web (`WebKnowledgeReader`)** is `FallbackWebKnowledgeReader` (DuckDuckGo first, then Wikipedia). **Embeddings (`EmbeddingProvider`)** go to Ollama `/api/embed`. **OpenCode (`OpencodeStatusReader`)** is a local HTTP server. All three use Laravel `Http`, so `Http::fake()` works. The fakes also keep test runs offline with no network egress.

Follow the same pattern for a new integration: an interface, an `Http…` or `Apiclient…` adapter, a binding in `AppServiceProvider`, and a fake in `tests/Support`.

### Background processing

There is no Console Kernel. The schedule lives in `bootstrap/app.php`. Every 15 minutes it dispatches `CheckForNotifications` (which runs the `app/Notifications/Rules/*` rules for Calendar and Amazon status changes) and `IndexObsidianNotes` (an incremental, hash-based re-embedding of the vault into `notes_index`; you can also run it by hand with `php artisan notes:index`). Delivery needs `schedule:work`, `queue:work` (the queue uses the database driver) and `reverb:start` running together. Reverb needs the `websockets` PECL extension. Notifications are broadcast (`NotificationCreated`) to `resources/js/echo.ts` and `NotificationToasts.vue`.

### Frontend

These are Inertia pages in `resources/js/pages/`: `Chat.vue`, `VoiceChat.vue` (`/voice`), `Connect.vue` (Google OAuth status) and `Welcome.vue`. Logic lives in composables under `resources/js/lib/`:
- `voice/` holds `useVoiceChat`, the whisper and piper adapters and the wake-word detector. Fake engines exist for tests.
- `assistant/` holds the state mapping for the canvas orb.
- `markdown/` holds the renderer: marked, then DOMPurify, then highlight.js. Assistant output must always go through it.

Wayfinder generates `resources/js/{actions,routes,wayfinder}`. Those directories are gitignored, so don't edit them. Pages run under SSR, so guard any `window` or `localStorage` access (past bugs came from this). The Vite dev server proxies `/models` to Laravel because onnxruntime-web resolves model paths against the module origin. Open the app at the Laravel URL (`:8000`) with `npm run dev` running.

## Gotchas

- **Rotating `APP_KEY` breaks the stored Google tokens.** They use the `encrypted` cast. Back up `.env`, rotate the key, then reconnect through `/connect`.
- `main_obsidian/` (the default `NOTES_VAULT_PATH`) is personal data and gitignored. Never commit vault contents. `NotesPrivacyTest` asserts that the vault is gitignored, and `guardar_nota` writes only inside the vault. Tests point `notes.vault_path` at a temp directory under `storage/framework/testing`, never at the real vault.
- `@mintplex-labs/piper-tts-web` is patched with patch-package (`patches/`). `npm install` reapplies the patch.
- When you send tool parameters to Ollama, empty `properties` must encode as `{}` (an `stdClass` or an `(object)` cast), not `[]`, because Ollama's Go decoder rejects arrays.
- Commits follow Conventional Commits with scopes (`feat(tools): …`, `fix(voice): …`). Work lands through PRs into `main`.
