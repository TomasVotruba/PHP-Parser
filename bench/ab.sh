#!/usr/bin/env bash
# A/B compare current working tree against a git ref (default HEAD), alternating runs pinned to one core.
# Reports CPU instructions and cycles from perf, far less noisy than wall time. MODE=jit enables opcache + JIT.
# Usage: bench/ab.sh [ref] [rounds] [run.php options...]
set -euo pipefail
cd "$(dirname "$0")/.."
REF="${1:-HEAD}"; ROUNDS="${2:-4}"; shift 2 || shift $# || true
BASE_DIR="${TMPDIR:-/tmp}/php-parser-ab-base"
if [ ! -d "$BASE_DIR" ]; then
    git worktree add -q --detach "$BASE_DIR" "$REF"
else
    git -C "$BASE_DIR" checkout -q --detach "$REF"
fi
rm -rf "$BASE_DIR/vendor" && cp -r vendor "$BASE_DIR/vendor" && composer dump-autoload -q -d "$BASE_DIR"
CORE="${CORE:-2}"
run() {
    local out
    out=$(perf stat -e instructions,cycles -x, -o /dev/fd/3 taskset -c "$CORE" bench/bench.sh "${MODE:-plain}" "$@" 3>&1 1>/dev/null 2>/dev/null \
        | awk -F, '/instructions|cycles/ {printf "%s %.3fG  ", $3, $1/1e9}')
    echo "$out"
}
for i in $(seq "$ROUNDS"); do
    echo "base: $(run --autoload="$BASE_DIR/vendor/autoload.php" "$@")"
    echo "new:  $(run "$@")"
done
