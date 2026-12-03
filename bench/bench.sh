#!/usr/bin/env bash
# Runs benchmarks with a clean PHP (no xdebug, no php.ini), optionally with opcache + JIT
# Usage: bench/bench.sh [plain|jit] [run.php options...]
set -euo pipefail
cd "$(dirname "$0")/.."
MODE="${1:-plain}"; shift || true
EXT_DIR="$(php -r 'echo ini_get("extension_dir");')"
ARGS=(-n -d "extension=$EXT_DIR/tokenizer.so" -d memory_limit=-1 -d zend.assertions=-1)
if [ "$MODE" = "jit" ]; then
    ARGS+=(-d "zend_extension=$EXT_DIR/opcache.so" -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M)
fi
exec php "${ARGS[@]}" bench/run.php "$@"
