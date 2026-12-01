#!/usr/bin/env bash
set -euo pipefail

SSH_TARGET="${1:?Usage: $0 user@host}"
PROJECT_DIR="$(cd "$(dirname "$0")/.." && pwd)"

echo "Syncing profiler to $SSH_TARGET ..."

rsync -az \
    "$PROJECT_DIR/scripts/profile.php" \
    "$SSH_TARGET:~/benchmark/scripts/"

echo "Dropping caches and running profiler ..."

ssh "$SSH_TARGET" 'bash -s' << 'EOF'
set -euo pipefail

sync && echo 3 > /proc/sys/vm/drop_caches 2>/dev/null || true

echo ""
echo "========================================="
echo "  Running profiler on 100M rows"
echo "========================================="
echo ""

php8.5 ~/benchmark/scripts/profile.php \
    "$HOME/data/data.csv" \
    "$HOME/data/data_profile.json"
EOF
