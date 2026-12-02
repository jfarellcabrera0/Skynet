# Laya decision engine (laya-serve, TypeSafe Jev /v1/systemone wire protocol).
# CPU-only on purpose: it is a ~400M encoder (tens of ms per decision) and the
# GPU is reserved for the brain, STT and TTS.
FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    USE_TF=0

RUN apt-get update \
    && apt-get install -y --no-install-recommends curl \
    && rm -rf /var/lib/apt/lists/*

RUN pip install torch==2.9.1 --index-url https://download.pytorch.org/whl/cpu \
    && pip install "laya[serve]==0.5.6"

EXPOSE 8000
HEALTHCHECK --interval=15s --timeout=5s --start-period=120s --retries=5 \
    CMD curl -fsS http://127.0.0.1:8000/health || exit 1

CMD ["laya-serve"]
