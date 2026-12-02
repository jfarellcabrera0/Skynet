# Skynet — Local, Privacy-First Personal AI Assistant

A personal conversational AI assistant that runs **100% on your own hardware**. It reads your Gmail and Calendar (read-only), tracks Amazon packages, searches the web, recalls an Obsidian knowledge base, remembers long-term preferences, and talks to you by voice — all processed locally via Ollama. **No email, calendar, or conversation content ever leaves your machine** or reaches a third-party AI API.

<img width="1098" height="1256" alt="image" src="https://github.com/user-attachments/assets/96c618f1-4470-4433-a091-bf305474e131" />


## Why it's private

- The LLM (Ollama, e.g. Qwen 2.5 14B) runs on your hardware.
- Speech-to-text (whisper.wasm) and text-to-speech (piper) run in the browser, fully local.
- Gmail/Calendar data is only processed locally; web search sends only the isolated query.
- Google OAuth tokens are stored encrypted (Laravel `encrypted` cast).

## Features

| Area | What it does |
|------|--------------|
| Chat | Natural-language, multi-turn conversation (stateful `POST /chat`), rendered as safe HTML (Markdown + DOMPurify) in an AEGIS-style HUD. |
| Gmail | `buscar_correos`, `leer_correo` — search and read mail (read-only). |
| Calendar | `listar_eventos_calendario` — upcoming events (read-only). |
| Amazon tracking | `extraer_tracking_amazon` — extract tracking from Amazon confirmation emails. |
| Web search | `buscar_web` — keyless search (DuckDuckGo/Wikipedia). |
| Knowledge base | `buscar_notas` + `guardar_nota` — recall and save notes to your Obsidian vault; the agent offers to save what you learned. |
| Long-term memory | `recordar_preferencia` — remembers preferences between sessions via local embeddings. |
| Voice | `/voice` — push-to-talk and hands-free wake-word ("Oye Skynet"/"Hola Skynet"), local whisper STT + piper TTS (Spanish). |
| Proactive notifications | Laravel Scheduler + queue + Reverb push for calendar/package/email events. |
| UI | AEGIS HUD theme: ember/cyan, animated orb reacting to state (idle/processing/listening/speaking), responsive, bounded-scroll chat box. |

## Tech stack

| Component | Tech |
|-----------|------|
| Backend | Laravel 13 (PHP 8.3) |
| Frontend | Vue 3 (TypeScript) + Inertia + Tailwind CSS v4 |
| LLM | Ollama (local), tool-calling via function definitions |
| Database | MySQL |
| Realtime | Laravel Reverb / Echo |
| STT / TTS | `@timur00kh/whisper.wasm` + `@mintplex-labs/piper-tts-web` (local) |
| Google APIs | Gmail + Calendar (read-only scopes) |

## Requirements

- PHP 8.3+, Composer, Node 20+, MySQL
- [Ollama](https://ollama.com) with a tool-calling model (e.g. `qwen2.5:14b`)
- A browser with WebAssembly support (for voice)
- A Google Cloud project with Gmail + Calendar APIs enabled (for Google features)

## Quick start

```bash
# 1. Install dependencies
composer install
npm install            # runs patch-package (piper-tts-web is patched)

# 2. Configure
cp .env.example .env
php artisan key:generate
#   ...set DB_*, OLLAMA*, GOOGLE_* (see Configuration)

# 3. Provision the local voice models (gitignored) — required for /voice
bash scripts/download-models.sh

# 4. Run
php artisan migrate --seed
php artisan serve      # http://localhost:8000
npm run dev            # Vite dev server (separate terminal)

# 5. Open /chat and /voice
```

> **Voice routing note:** `onnxruntime-web` resolves model paths relative to the JS module origin (the Vite dev server), so `npm run dev` must be running and the dev server proxies `/models` to Laravel. Access the app via the Laravel URL (`http://localhost:8000`).

## Google OAuth

Set `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, and `GOOGLE_REDIRECT_URI` in `.env`. In Google Cloud Console, add your redirect URI as an authorized redirect. Then open `/connect` to authorize (Gmail + Calendar read-only scopes). No OAuth verification is required while the project is in "Testing" mode with a single authorized user.

## Configuration

Key environment variables (see `.env.example`):

| Variable | Purpose |
|----------|---------|
| `OLLAMA_BASE_URL` | Ollama server URL |
| `OLLAMA_MODEL` | Model name (tool-calling) |
| `OLLAMA_EMBED_MODEL` | Embedding model for memory/notes (e.g. `nomic-embed-text`) |
| `GOOGLE_CLIENT_ID/SECRET/REDIRECT_URI` | Google OAuth |
| `NOTES_VAULT_PATH` | Your personal Obsidian vault, read-only for Skynet (default `main_obsidian/`) |
| `SKYNET_VAULT_PATH` | Skynet's own vault, the only one it writes: saved notes, daily notes (default `skynet_memory/`) |
| `NOTES_EXTRA_VAULTS` | More read-only vaults, as `name=/path;other=/path` |
| `REVERB_*` | Reverb (realtime notifications) |
| `PUSH_DRIVER`, `NTFY_*` | Push to the phone through self-hosted ntfy (`null` = off) |

## Push to the phone (ntfy)

Proactive notifications can also go to an Android phone through a self-hosted [ntfy](https://ntfy.sh) server. Use the **F-Droid** build of the ntfy app: it keeps its own connection to your server, with no Firebase.

```bash
docker compose --profile push up -d ntfy
docker exec -it skynet-ntfy ntfy user add --role=admin skynet   # asks for a password (used by the phone)
docker exec skynet-ntfy ntfy token add skynet                   # prints tk_…; put it in NTFY_TOKEN
```

Then set `PUSH_DRIVER=ntfy` and `NTFY_TOKEN` in `.env` and run `php artisan push:test`.

The server only listens on `127.0.0.1:2586`. To reach it from the phone over Tailscale, run `tailscale serve --bg --https=8443 http://127.0.0.1:2586` and set `NTFY_PUBLIC_URL` to the address it prints. In the app, add that server under Settings → Users with the `skynet` user, then subscribe to the `skynet` topic. Delivery needs `queue:work` running, because pushes are queued.

## Approvals for actions that affect others

Every tool declares an effect: read, internal (Skynet's own memory) or external (other people or services, such as `crear_evento`). Read and internal tools run on their own. An external action stops for your OK: Skynet tells you what it's about to do, and you answer in chat ("sí" / "no") or with the **Aprobar / Rechazar** buttons on the phone notification. Every external action, approved or not, goes into the append-only `action_audit` table.

- Buttons need the phone to reach the approval endpoint, and only it: `tailscale serve --bg --https=8445 --set-path=/approvals http://127.0.0.1:8010/approvals`, then set `APPROVALS_PUBLIC_URL=https://<your-pc>.<tailnet>.ts.net:8445`. Without it, approve in chat.
- Pre-approve calls that shouldn't ask with `APPROVALS_PREAPPROVED`, e.g. `crear_evento:calendario=primary`.
- `crear_evento` needs the `calendar.events` Google scope: connections made before it was added must reconnect at `/connect`.

## Travel times and "time to leave"

`planificar_ruta` ("¿a qué hora salgo para llegar a la oficina a las 9?") and the "time to leave" pushes for upcoming events with a location estimate trips from, in order: the median of **your own past trips** between the same places (from the place graph), a local **OpenTripPlanner**, or a rough distance-based guess. The push goes out a few minutes before you need to leave.

To add the planner (optional; routing runs entirely on the PC):

```bash
TMB_APP_ID=… TMB_APP_KEY=… bash scripts/transit/download-feeds.sh   # TMB is optional (free key at developer.tmb.cat)
docker compose --profile transit run --rm otp-build                  # builds the graph once (~6 GB RAM)
docker compose --profile transit up -d otp
```

Then set `OTP_BASE_URL=http://otp:8080` (from the app container). Re-run the download and build weekly to refresh timetables.

## Backups

Memory is append-only, so a dead disk is the only way to lose it. The `backup` service (started with the rest of `docker compose up -d`) writes a consistent MySQL dump and a tarball of Skynet's vault (with its git history) every night at `BACKUP_HOUR` (4 am) into `BACKUP_DIR` (default `./backups/`, gitignored; **point it at another disk**). Dailies older than `BACKUP_KEEP_DAYS` (30) are rotated out; the one from the 1st of each month is kept for good. `docker compose run --rm backup --now` takes one immediately.

To restore:

```bash
gzip -dc backups/skynet-db-YYYY-MM-DD.sql.gz | docker exec -i skynet-mysql mysql -uroot -proot skynet
tar -xzf backups/skynet-vault-YYYY-MM-DD.tar.gz -C skynet_memory
```

## Workflows

When a turn chains two or more tools successfully, Skynet offers: "¿Quieres que lo guarde como flujo para tenerlo siempre listo?" (folded into "¿Quieres saber algo más?" when that's asked too). Say yes and it saves the turn's tool calls as a recipe, with the values that should change as parameters (for example the destination). Each saved workflow becomes a tool, `flujo_<name>`: next time one call replays the whole chain, without re-planning. A workflow with an external step asks for approval once, as a whole. A Markdown copy lives in Skynet's vault under `Flujos/`. If a tool it uses disappears, the workflow is marked broken and stops being offered. At most `WORKFLOWS_MAX_TOOLS` (8) are exposed at once, most used first.

## Daily notes

Every night (03:30 by default, `DAILY_NOTE_HOUR`) Skynet writes yesterday's note into its own vault: `Daily/YYYY-MM-DD.md` with the day's events, places, trips, reminders sent and what you asked in chat, plus a short summary by the local brain (`DAILY_NOTE_SUMMARY=false` to skip it). Each place visited gets a `Lugares/<name>.md` note. Notes link back to the rows they came from in their frontmatter, and the vault is kept under local git (no remote), so a rewritten note never loses its previous text. Run `php artisan daily-note:write [YYYY-MM-DD]` to write one now.

### Notification budget

Pushes that can wait (reminders days ahead, package updates) are held during quiet hours (`PUSH_QUIET_HOURS`, default `23:00-08:00`) and stop going to the phone after `PUSH_DAILY_CAP` (20) a day; they still show in the app. An event starting within the hour and "time to leave" always go through (`PUSH_URGENT_TYPES`). Each push has a **No me sirve** button: every tap lowers that kind of notification's priority for 30 days, down to silent. The button goes through the same `/approvals` path as the approval buttons.

## Phone location (OwnTracks)

The Android [OwnTracks](https://owntracks.org) app posts each GPS fix to `POST /ingest/owntracks`. Fixes go into a temporary buffer that visit detection turns into places, visits and trips; raw points are then wiped.

1. Set `OWNTRACKS_PASSWORD` (and optionally `OWNTRACKS_USERNAME`, default `skynet`) in `.env`. With no password, the endpoint refuses everything.
2. Expose **only that path** to your tailnet, not the whole app: `tailscale serve --bg --https=8444 --set-path=/ingest/owntracks http://127.0.0.1:8010/ingest/owntracks` (use your `APP_PORT`).
3. (Optional) Name places automatically with a local geocoder: `docker compose --profile geo up -d nominatim` (the first import of Catalonia takes a while), then set `NOMINATIM_BASE_URL=http://nominatim:8080` (from the app container) or `http://127.0.0.1:8088` (from the host). Without it, name places in chat: "esto es el gimnasio".
4. In OwnTracks: Preferences → Connection → Mode **HTTP**, URL `https://<your-pc>.<tailnet>.ts.net:8444/ingest/owntracks`, and the username and password from step 1. Under Advanced, a locator interval of 120 s in move mode catches short stops.

## Android apps

The Android apps (`android/`) reach Skynet under `/mobile` only, over Tailscale. Each phone pairs once and then sends its own device token. There are two apps: the production app (chat, voice and settings) and the test lab, which can also run tools directly.

1. Expose **only that path** to your tailnet: `tailscale serve --bg --https=8446 --set-path=/mobile http://127.0.0.1:8010/mobile` (use your `APP_PORT`). Run it from PowerShell, because Git Bash rewrites the path.
2. Set `MOBILE_PUBLIC_URL=https://<your-pc>.<tailnet>.ts.net:8446` in `.env`.
3. Run `php artisan device:pair "My phone"` (add `--lab` for the test lab). Scan the QR code in the app within 10 minutes. The code works once. On a light terminal, add `--light`.
4. To add Google accounts from the phone (Ajustes → Cuentas de Google), add `https://<your-pc>.<tailnet>.ts.net:8446/mobile/google/callback` as an authorized redirect URI on your OAuth client in the Google Cloud console (the app shows the exact address). The first account is the primary one: Gmail and `crear_evento` use it. Extra accounts only add calendars, and you choose which calendars Skynet reads for each account.
5. The app's Ajustes tab also switches tools off everywhere and pre-approves external ones. These settings add to `.env` and never undo it. Ajustes also sets up OwnTracks in one tap (with `OWNTRACKS_PUBLIC_URL` set), subscribes the ntfy app (with `NTFY_PUBLIC_URL`), and shows what's connected on the PC.
6. The test lab's model tabs (Brain, STT, TTS, Decision, Pipeline, system stats) go through `/mobile/lab/*` to the model lab server at `LAB_URL` (default `http://127.0.0.1:5180`; the app container uses `http://host.docker.internal:5180`). The lab itself stays on loopback.
7. `php artisan device:list` shows the paired phones. `php artisan device:revoke <id>` cuts one off at once.

Only SHA-256 hashes of codes and tokens are stored. The mobile routes reuse the web app's controllers (`/mobile/chat`, `/mobile/chat/history`, `/mobile/tts`, and with `--lab`, `/mobile/tools`), so a turn from the phone is the same turn as one from the browser. Hands-free mode sends short clips to `/mobile/voice/wake`. Whisper checks them for one of the `VOICE_WAKE_WORDS` (Whisper spells "Skynet" several ways), and the clip is not stored.

## Voice models

The local STT/TTS models are **gitignored** (`public/models/`) and fetched once by:

```bash
bash scripts/download-models.sh
```

This downloads whisper `ggml-tiny.bin`, the piper Spanish voice, and the onnxruntime runtime (`.mjs` + `.wasm`). Run it after a fresh clone, or `/voice` will fail to load.

## Project structure

```
app/Tools/          Tool definitions (function calling)
app/Services/       ChatOrchestrator, ConversationService, Notes, Memory
routes/web.php      Inertia pages, /models serving, Google OAuth
routes/api.php      POST /chat, GET /chat/history
resources/js/pages/ Chat.vue, VoiceChat.vue (AEGIS HUD)
resources/js/lib/   voice (whisper/piper), assistant (orb), markdown
scripts/            download-models.sh (voice model provisioning)
```

## Known gotchas

### Rotating `APP_KEY`

Google OAuth tokens (`google_tokens.access_token` / `refresh_token`) are stored with Laravel's `encrypted` cast under `APP_KEY`. **Rotating `APP_KEY` bricks every stored token** with a loud `DecryptException`.

Before rotating:

```bash
cp .env .env.backup-$(date +%F)   # back up the current key
php artisan key:generate
```

Then reconnect Google via `/connect` to re-encrypt tokens under the new key.

### Voice models after fresh clone

Run `scripts/download-models.sh` or `/voice` (whisper/piper) will 404 on `/models/*`.
