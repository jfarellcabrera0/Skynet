# Model lab

A dev console for the local model stack in [`docker/models`](../../docker/models/README.md). Use it to try each model by hand and compare their latency, throughput and resource use while you pick models and quants.

```bash
docker compose -f docker/models/compose.yaml up -d      # starts the stack and the lab
# open http://127.0.0.1:5180
```

## Tabs

| Tab | What it does | Metrics |
|---|---|---|
| Chat | Talks to the **real Skynet app** (`POST /chat`): orchestrator, tools, memory and saved sessions. Type a message (straight to the brain) or 🎤 record one (through the app's STT first). Each tool call shows its arguments, result and time. Optional: speak replies through the app's `/tts`. This is where to try new tools end to end. | turn time (lab → app → lab), the app's STT/brain/tool split, brain call count, TTS time |
| Brain | Streams a chat completion. Choose a Qwen3.5 card preset (thinking on or off), repeat a prompt N times to benchmark, or keep a conversation going. | TTFT, time to first answer token (after thinking), decode and prefill tok/s from llama-server, client-measured tok/s, prompt, cached and completion tokens, and p50/min/max over repeats |
| STT | Record from the mic or upload a file (resampled in the browser to 16 kHz mono WAV) and transcribe it with whisper.cpp. | latency, audio duration, RTF, × real time |
| TTS | Synthesize with llama-server Qwen3-TTS, streaming or not, with an optional reference voice for cloning. The optional `tts-python` engine is also available. | time to first audio byte, total, audio duration, RTF, chars/s |
| Decision | Send Laya typed questions (`choice`, `score`, `noul`) about a JSON state. Presets cover Spanish tool routing and email triage. | latency, checkpoint the router chose, input tokens, probabilities |
| Pipeline | Voice round trip: mic → STT → Laya route → brain → TTS. | per-stage and end-to-end latency |

The sidebar polls every 2 s. It shows GPU utilization, VRAM, temperature and power (`nvidia-smi`), the brain's llama-server averages, and CPU and RAM per container (Docker Engine API). Every run goes into a history table in the browser's `localStorage`, which you can export as JSON.

The Chat tab needs the app running: `docker compose --profile app up -d` from the repo root (see `docker/app/README.md`) or `composer dev`. The lab reaches it at `SKYNET_APP_URL`, which defaults to `http://host.docker.internal:${APP_PORT}`, and `APP_PORT` is set in `docker/models/.env`.

## How it fits

```
browser ──► lab (127.0.0.1:5180, networks: lab + models) ──► brain / stt / tts / decision (models network, internal, no egress)
```

The lab server (`server/`) is the only way in from the host. It times each call on its side, so the numbers leave out browser overhead. It is written in TypeScript and Node 24 runs it directly, with no runtime dependencies. The browser UI (`src/`) is Vue 3 and Vite. `shared/` holds the wire types and the pure metric helpers, which are unit-tested.

Mounting the Docker socket gives per-container CPU and RAM. The socket is root-equivalent on the Docker host, and the lab only binds to loopback. To drop container stats, remove that volume line in `compose.yaml`.

## Develop

```bash
cd tools/model-lab
npm install
npm run dev:server      # API on :5180 (set BRAIN_URL=… etc. to reach the services)
npm run dev             # UI on :5181 with HMR, proxies /api to :5180
npm run check           # typecheck + vitest + build (what CI runs)
```

The model services publish no host ports, so the easiest loop is `docker compose -f docker/models/compose.yaml up -d --build lab` after each change.
