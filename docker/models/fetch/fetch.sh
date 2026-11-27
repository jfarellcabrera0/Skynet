#!/bin/sh
# Download model weights into /models (the MODELS_DIR bind mount).
#   fetch                 -> brain stt tts decision
#   fetch brain stt       -> only the listed targets
#   fetch tts-python      -> the optional PyTorch TTS checkpoint
# GGUF/ggml files go to /models/gguf; transformers checkpoints to the HF cache
# under /models/hf so the serving containers can load them with HF_HUB_OFFLINE=1.
set -eu

export HF_HOME=/models/hf
mkdir -p /models/gguf /models/hf

targets="${*:-brain stt tts decision}"

for target in $targets; do
    echo "==> $target"
    case "$target" in
        brain) hf download "${BRAIN_REPO:?}" "${BRAIN_FILE:?}" --local-dir /models/gguf ;;
        stt) hf download "${WHISPER_REPO:?}" "${WHISPER_FILE:?}" --local-dir /models/gguf ;;
        tts) hf download "${TTS_REPO:?}" "${TTS_FILE:?}" "${TTS_MMPROJ:?}" --local-dir /models/gguf ;;
        decision)
            hf download convaiinnovations/laya
            hf download convaiinnovations/laya-multilingual
            ;;
        tts-python) hf download "${TTS_PY_MODEL:?}" ;;
        *) echo "unknown target: $target (expected brain, stt, tts, decision, tts-python)" >&2; exit 1 ;;
    esac
done

echo "done. contents of /models/gguf:"
ls -lh /models/gguf
