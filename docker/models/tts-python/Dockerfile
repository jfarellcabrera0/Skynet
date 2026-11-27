# Qwen3-TTS behind a small HTTP API (see server.py).
# CUDA 12.8 wheels are the minimum that ship Blackwell (sm_120) kernels.
FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

RUN apt-get update \
    && apt-get install -y --no-install-recommends sox libsndfile1 curl \
    && rm -rf /var/lib/apt/lists/*

RUN pip install torch==2.9.1 torchaudio==2.9.1 --index-url https://download.pytorch.org/whl/cu128

WORKDIR /app
COPY requirements.txt .
RUN grep -v '^qwen-tts' requirements.txt > /tmp/deps.txt \
    && pip install -r /tmp/deps.txt \
    && pip install --no-deps "$(grep '^qwen-tts' requirements.txt)"

COPY server.py .

EXPOSE 8080
HEALTHCHECK --interval=15s --timeout=5s --start-period=180s --retries=5 \
    CMD curl -fsS http://127.0.0.1:8080/health || exit 1

CMD ["uvicorn", "server:app", "--host", "0.0.0.0", "--port", "8080"]
