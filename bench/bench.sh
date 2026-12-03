#!/usr/bin/env bash
# Runs benchmarks with a clean plain PHP: no php.ini, no Xdebug, no opcache, assertions off like production
# Usage: bench/bench.sh [plain] [run.php options...]
set -euo pipefail
cd "$(dirname "$0")/.."
if [ "${1:-}" = "plain" ]; then shift; fi
EXT_DIR="$(php -r 'echo ini_get("extension_dir");')"
exec php -n -d "extension=$EXT_DIR/tokenizer.so" -d memory_limit=-1 -d zend.assertions=-1 bench/run.php "$@"
