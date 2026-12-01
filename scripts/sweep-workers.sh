#!/usr/bin/env bash
set -euo pipefail

PARSER="app/Parser.php"
ORIGINAL=$(cat "$PARSER")

trap 'printf "%s" "$ORIGINAL" > "$PARSER"' EXIT

for workers in 9 10 12 14; do
    sed -i '' "s/private const int WORKERS = [0-9]*/private const int WORKERS = $workers/" "$PARSER"
    echo "=== WORKERS=$workers ==="
    for run in 1 2 3; do
        php tempest data:parse 2>&1
    done
    echo ""
done
