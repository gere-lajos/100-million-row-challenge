#!/usr/bin/env bash
set -euo pipefail

PARSER="app/Parser.php"
ORIGINAL=$(cat "$PARSER")

trap 'printf "%s" "$ORIGINAL" > "$PARSER"' EXIT

for chunk in 2097152 4194304 8388608 16777216; do
    sed -i '' "s/private const int READ_CHUNK = [0-9]*/private const int READ_CHUNK = $chunk/" "$PARSER"
    echo "=== READ_CHUNK=$chunk ($(($chunk / 1048576))MB) ==="
    for run in 1 2 3; do
        php -d memory_limit=1536M tempest data:parse 2>&1
    done
    echo ""
done
