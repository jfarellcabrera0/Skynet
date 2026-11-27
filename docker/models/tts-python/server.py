"""Minimal HTTP API around Qwen3-TTS (qwen-tts package).

Endpoints:
  GET  /health            model, device, load state
  GET  /v1/voices         supported speakers and languages of the loaded model
  POST /v1/audio/speech   {input, voice, language?, instruct?} -> audio/wav

The model is loaded once at startup from the local Hugging Face cache
(HF_HUB_OFFLINE=1 in compose). The container runs on an internal Docker
network, so nothing it receives can leave the machine.

Timing is reported in response headers so clients can compute metrics:
  X-Synthesis-Ms   wall time spent in generate (ms)
  X-Audio-Seconds  duration of the returned audio (s)
  X-Sample-Rate    sample rate of the returned audio (Hz)
"""

from __future__ import annotations

import io
import logging
import os
import threading
import time
from contextlib import asynccontextmanager
from typing import Any

import soundfile as sf
import torch
from fastapi import FastAPI, HTTPException
from fastapi.responses import Response
from pydantic import BaseModel, Field

log = logging.getLogger("tts")
logging.basicConfig(level=os.environ.get("TTS_LOG_LEVEL", "INFO"))

MODEL_ID = os.environ.get("TTS_MODEL", "Qwen/Qwen3-TTS-12Hz-0.6B-CustomVoice")
DEVICE = os.environ.get("TTS_DEVICE", "cuda:0" if torch.cuda.is_available() else "cpu")
DTYPE = torch.bfloat16 if DEVICE.startswith("cuda") else torch.float32
DEFAULT_VOICE = os.environ.get("TTS_DEFAULT_VOICE", "serena")
DEFAULT_LANGUAGE = os.environ.get("TTS_DEFAULT_LANGUAGE", "spanish")
MAX_INPUT_CHARS = int(os.environ.get("TTS_MAX_INPUT_CHARS", "2000"))

state: dict[str, Any] = {"model": None, "load_seconds": None, "error": None}
# generate() is not safe to run concurrently on one model instance.
generate_lock = threading.Lock()


def local_model_dir(model_id: str) -> str:
    """Resolve a repo id to its snapshot in the local HF cache.

    qwen-tts loads its processor with `fix_mistral_regex=True`, and transformers
    then calls the Hub `model_info` API for any non-local path. Handing it a
    local directory skips that call, so loading needs no network at all.
    """
    if os.path.isdir(model_id):
        return model_id

    from huggingface_hub import snapshot_download

    return snapshot_download(model_id, local_files_only=True)


def load_model() -> None:
    from qwen_tts import Qwen3TTSModel

    started = time.perf_counter()
    try:
        state["model"] = Qwen3TTSModel.from_pretrained(
            local_model_dir(MODEL_ID),
            device_map=DEVICE,
            dtype=DTYPE,
            attn_implementation="sdpa",
        )
        state["load_seconds"] = round(time.perf_counter() - started, 2)
        log.info("loaded %s on %s in %.1fs", MODEL_ID, DEVICE, state["load_seconds"])
    except Exception as exc:  # surfaced through /health instead of crashing the container
        state["error"] = f"{type(exc).__name__}: {exc}"
        log.exception("failed to load %s", MODEL_ID)


@asynccontextmanager
async def lifespan(_: FastAPI):
    load_model()
    yield


app = FastAPI(title="skynet-tts", lifespan=lifespan)


class SpeechRequest(BaseModel):
    input: str = Field(min_length=1)
    voice: str | None = None
    language: str | None = None
    instruct: str | None = None


def require_model():
    if state["model"] is None:
        raise HTTPException(status_code=503, detail=state["error"] or "model_loading")

    return state["model"]


@app.get("/health")
def health() -> dict[str, Any]:
    gpu = None
    if DEVICE.startswith("cuda") and torch.cuda.is_available():
        gpu = {
            "name": torch.cuda.get_device_name(0),
            "allocated_mb": round(torch.cuda.memory_allocated(0) / 2**20),
            "reserved_mb": round(torch.cuda.memory_reserved(0) / 2**20),
        }
    if state["model"] is None:
        status = "error" if state["error"] else "loading"
    else:
        status = "ok"

    body = {
        "status": status,
        "model": MODEL_ID,
        "device": DEVICE,
        "load_seconds": state["load_seconds"],
        "error": state["error"],
        "gpu": gpu,
    }
    if status != "ok":
        raise HTTPException(status_code=503, detail=body)

    return body


@app.get("/v1/voices")
def voices() -> dict[str, Any]:
    model = require_model()

    return {
        "voices": model.get_supported_speakers() or [],
        "languages": model.get_supported_languages() or [],
        "default_voice": DEFAULT_VOICE,
        "default_language": DEFAULT_LANGUAGE,
        # The 0.6B checkpoints silently ignore instructions.
        "supports_instruct": "0.6B" not in MODEL_ID,
    }


@app.post("/v1/audio/speech")
def speech(req: SpeechRequest) -> Response:
    model = require_model()
    if len(req.input) > MAX_INPUT_CHARS:
        raise HTTPException(status_code=422, detail=f"input exceeds {MAX_INPUT_CHARS} chars")

    try:
        with generate_lock:
            started = time.perf_counter()
            wavs, sample_rate = model.generate_custom_voice(
                text=req.input,
                speaker=req.voice or DEFAULT_VOICE,
                language=req.language or DEFAULT_LANGUAGE,
                instruct=req.instruct,
            )
            synthesis_ms = (time.perf_counter() - started) * 1000
    except ValueError as exc:  # unsupported speaker or language
        raise HTTPException(status_code=422, detail=str(exc)) from exc

    audio = wavs[0]
    buf = io.BytesIO()
    sf.write(buf, audio, sample_rate, format="WAV", subtype="PCM_16")

    return Response(
        content=buf.getvalue(),
        media_type="audio/wav",
        headers={
            "X-Synthesis-Ms": f"{synthesis_ms:.1f}",
            "X-Audio-Seconds": f"{len(audio) / sample_rate:.3f}",
            "X-Sample-Rate": str(sample_rate),
        },
    )
