#!/usr/bin/env bash
# Fetches a pinned, reproducible corpus of real-world PHP code into bench/corpus
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)/corpus"
if [ ! -d "$DIR/symfony" ]; then
    git clone -q --depth 1 --branch v7.2.0 https://github.com/symfony/symfony.git "$DIR/symfony"
fi
echo "Corpus ready in $DIR"
