# Local model stack

Every model Skynet uses runs on this machine in Docker. No prompt, audio or decision input leaves it.

| Service | Model | Engine | Device | Endpoint (inside the `models` network) |
|---|---|---|---|---|
| `brain` | [Qwen3.5-9B](https://huggingface.co/Qwen/Qwen3.5-9B) (Q6_K GGUF) | llama.cpp `llama-server` | GPU | `http://brain:8080/v1/chat/completions` (OpenAI-compatible, tool calling via `--jinja`) |
| `stt` | [Whisper large-v3](https://huggingface.co/openai/whisper-large-v3) (q5_0 ggml) | whisper.cpp `whisper-server` | GPU | `http://stt:8080/inference` (multipart `file`) |
| `tts` | [Qwen3-TTS 12Hz 1.7B Base](https://github.com/QwenLM/Qwen3-TTS) (Q8_0 GGUF) | llama.cpp `llama-server` | GPU | `http://tts:8080/v1/audio/speech` (`stream_format: "audio"` streams) |
| `decision` | [Laya](https://huggingface.co/convaiinnovations/laya) english + multilingual | `laya-serve` | CPU | `http://decision:8000/v1/systemone` |
| `tts-python` (optional) | Qwen3-TTS 0.6B CustomVoice | `qwen-tts` (PyTorch) | GPU | `http://tts-python:8080/v1/audio/speech` |

All four support Spanish: Qwen3.5 (201 languages), Whisper large-v3 (Spanish is one of its strongest languages), Qwen3-TTS (`es` is one of its 10 languages) and Laya through its `multilingual` checkpoint. The root Laya checkpoint is English-only, so `LAYA_DEFAULT_MODEL=multilingual` and the router picks it for Spanish input.

## Quick start

```bash
cp docker/models/.env.example docker/models/.env
docker compose -f docker/models/compose.yaml --profile fetch build fetch
docker compose -f docker/models/compose.yaml --profile fetch run --rm fetch          # ~20 GB, once
docker compose -f docker/models/compose.yaml up -d
docker compose -f docker/models/compose.yaml ps                                      # wait for (healthy)
```

`fetch` takes targets: `fetch brain`, `fetch stt tts`, `fetch tts-python`. Weights land in `docker/models/data/` (gitignored, configurable with `MODELS_DIR`).

Optional PyTorch TTS for comparison:

```bash
docker compose -f docker/models/compose.yaml --profile fetch run --rm fetch tts-python
docker compose -f docker/models/compose.yaml --profile tts-python up -d tts-python
```

Requirements: Docker with the NVIDIA runtime (Docker Desktop + WSL2 on Windows) and a driver for CUDA 12.8+ (Blackwell GPUs need it).

## Using it from the app

With the stack up, Laravel reaches it through the gateway (`.env`: `BRAIN_URL`, `STT_URL` and `TTS_URL`, all on `127.0.0.1:5190`):

- `POST /chat` with `message` sends the text straight to the brain. With a multipart `audio` file instead, the app transcribes it with Whisper first and runs the same turn on the transcript. The response adds `input` (`text`|`audio`) and `transcript`.
- `POST /tts` with `{text}` returns `audio/wav` from Qwen3-TTS. Markdown is flattened to speakable text first. Set `TTS_SPEAKER_REF` to a 3-30 s clip for a consistent cloned voice.
- `/chat` uses the mic button to send audio. `/voice` sends push-to-talk and post-wake-word audio to `/chat` and speaks replies with `/tts`. Wake-word detection itself still runs in the browser.
- `BRAIN_DRIVER=ollama` switches the brain back to Ollama. Memory recall and the notes index still embed through Ollama. Without it, chat still works and recall is skipped with a warning.

## Privacy model

- The serving containers are attached **only** to the `models` network, declared `internal: true`. They have no route to the internet: a `curl https://huggingface.co` from inside fails with `Could not resolve host`.
- `HF_HUB_OFFLINE=1` makes the Python services load from the local cache only. This matters: given a repo id, `qwen-tts` makes transformers call the Hub `model_info` API at load time. `tts-python/server.py` resolves the local snapshot path first so that call never happens.
- `fetch` is the only container with egress. It downloads weights and never sees user data.
- Because the network is internal, the services publish no host ports. Two containers bridge it to the host, both bound to `127.0.0.1`:
  - `gateway` (nginx, `:5190`) is what the Laravel app uses: `/brain/*`, `/stt/*` and `/tts/*` proxy to the matching service, streaming responses unbuffered. The decision engine isn't exposed yet.
  - `lab` (`:5180`) is the dev console in `tools/model-lab`.
- To call a service directly, go through the gateway (`curl http://127.0.0.1:5190/brain/health`) or use `docker compose exec <service> curl …`.

## Measured on an RTX 5060 Ti 16 GB + 64 GB RAM

| | Result |
|---|---|
| STT, 6 s of Spanish speech | 0.65 s (RTF ≈ 0.11) |
| TTS, ~6 s of Spanish speech, non-streaming | 1.4–2.4 s (RTF ≈ 0.3) |
| TTS streaming (`stream_format: "audio"`), ~6.7 s of speech | first audio in 85 ms, done in 1.8 s |
| `tts-python` (qwen-tts 0.6B, PyTorch, SDPA), ~7.4 s of speech | 17.8 s (RTF ≈ 2.4), no streaming |
| Brain decode / prefill (Qwen3.5-9B Q6_K, 32k ctx, fully on GPU) | 46–50 tok/s / 900–1600 tok/s |
| Brain tool call (433-token prompt, 78 tokens out), cold cache | 1.8 s |
| Previous brain (Qwen3.5-27B IQ4_XS, half on CPU) | 6.5–8.3 tok/s / 55–240 tok/s; same tool call 11–15 s |
| VRAM, all services idle / peak with STT, TTS and brain all used | ~8.7 / ~14.7 of 16.3 GB |

The brain runs entirely on the GPU. A dense model decodes at the speed it can read its weights, so a model that spills to the CPU (like the 27B, which `--fit` splits about half and half) is bandwidth-bound at single-digit tok/s. STT and TTS allocate their working buffers on the first request, so judge free VRAM after using every service, not at idle: about 1.5 GB is left at peak, so Q8_0 (+2 GB) does not fit. To try other options, change `BRAIN_REPO`/`BRAIN_FILE` (for example a Mixture-of-Experts model with `BRAIN_EXTRA_ARGS=--n-cpu-moe N`), run `fetch brain`, and `up -d brain`. Use the model lab to compare.

## Gotchas

- **The first request after a fresh container can take minutes.** The prebuilt kernels do not cover every GPU (Blackwell sm_120 here), so the CUDA driver JIT-compiles PTX on first use: whisper took ~136 s and the TTS ~14 s on the first call, then 0.65 s and 1.4 s. The `cuda-cache` volume keeps the compiled kernels, so this happens once per image version.
- **Start order matters for VRAM.** `brain` waits for `stt` and `tts` to be healthy so `--fit` sees what they left free. If you restart only STT/TTS with the brain running, they may not fit; restart the brain last.
- **Qwen3-TTS Base is a voice-cloning model.** llama.cpp recommends always sending a speaker reference (`speaker_ref_b64`, 3–30 s, plus `speaker_ref_text` for in-context cloning). Without one it still speaks, with a generic voice.
- **Qwen3.5 thinks by default.** Send `chat_template_kwargs: {"enable_thinking": false}` for fast answers. With `--reasoning-format deepseek` the thoughts come back in `reasoning_content`.
- `whisper-server` uses its own `/inference` route, not OpenAI's `/v1/audio/transcriptions`.
