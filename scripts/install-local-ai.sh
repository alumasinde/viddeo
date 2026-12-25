#!/usr/bin/env bash
# Installs the offline speech engines used by the "local" AI provider:
#   whisper.cpp (speech-to-text / auto-captions) and Piper (text-to-speech / voiceovers).
# Nothing here calls an external API at runtime; models are downloaded once.
# Usage: scripts/install-local-ai.sh [install-dir]   (default: $HOME/viddeo-ai)
set -euo pipefail

DIR="${1:-${VIDDEO_AI_DIR:-$HOME/viddeo-ai}}"
WHISPER_TAG="${WHISPER_TAG:-v1.7.4}"
WHISPER_MODEL="${WHISPER_MODEL_NAME:-base}"          # tiny | base | small (multilingual, includes Swahili)
PIPER_VERSION="${PIPER_VERSION:-2023.11.14-2}"
PIPER_VOICE="${PIPER_VOICE:-en/en_US/lessac/medium/en_US-lessac-medium}"

mkdir -p "$DIR"
cd "$DIR"

if ! command -v cmake >/dev/null; then
  echo "cmake not found; installing it with pip (user site)…"
  python3 -m pip install --user --quiet cmake
  export PATH="$HOME/.local/bin:$PATH"
fi

if [ ! -x whisper.cpp/build/bin/whisper-cli ]; then
  [ -d whisper.cpp ] || git clone --quiet --depth 1 --branch "$WHISPER_TAG" https://github.com/ggerganov/whisper.cpp.git
  cmake -S whisper.cpp -B whisper.cpp/build -DCMAKE_BUILD_TYPE=Release -DWHISPER_BUILD_TESTS=OFF -DWHISPER_BUILD_EXAMPLES=ON >/dev/null
  cmake --build whisper.cpp/build -j"$(nproc)" --config Release --target whisper-cli >/dev/null
fi
[ -f "whisper.cpp/models/ggml-$WHISPER_MODEL.bin" ] || bash whisper.cpp/models/download-ggml-model.sh "$WHISPER_MODEL" >/dev/null

if [ ! -x piper/piper ]; then
  curl -fsSL "https://github.com/rhasspy/piper/releases/download/$PIPER_VERSION/piper_linux_$(uname -m).tar.gz" | tar -xz
fi
mkdir -p voices
VOICE_FILE="voices/$(basename "$PIPER_VOICE").onnx"
if [ ! -f "$VOICE_FILE" ]; then
  curl -fsSL -o "$VOICE_FILE" "https://huggingface.co/rhasspy/piper-voices/resolve/main/$PIPER_VOICE.onnx"
  curl -fsSL -o "$VOICE_FILE.json" "https://huggingface.co/rhasspy/piper-voices/resolve/main/$PIPER_VOICE.onnx.json"
fi

cat <<OUT

Offline speech engines installed in $DIR. Add to .env:
LOCAL_WHISPER_BIN=$DIR/whisper.cpp/build/bin/whisper-cli
LOCAL_WHISPER_MODEL=$DIR/whisper.cpp/models/ggml-$WHISPER_MODEL.bin
LOCAL_PIPER_BIN=$DIR/piper/piper
LOCAL_PIPER_VOICES=$DIR/voices
Then run: php bin/console ai:provider --slug=local --enable
OUT
