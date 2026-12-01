#!/usr/bin/env bash
set -euo pipefail

SSH_TARGET="${1:?Usage: $0 user@host}"
PROJECT_DIR="$(cd "$(dirname "$0")/.." && pwd)"

echo "Syncing code to $SSH_TARGET ..."

rsync -az --delete \
    --exclude='.git' \
    --exclude='vendor' \
    --exclude='data' \
    --exclude='.tempest' \
    "$PROJECT_DIR/app/" \
    "$SSH_TARGET:~/benchmark/app/"

rsync -az \
    "$PROJECT_DIR/composer.json" \
    "$PROJECT_DIR/composer.lock" \
    "$SSH_TARGET:~/benchmark/"

echo "Running benchmark ..."

ssh "$SSH_TARGET" 'bash -s' << 'BENCH_EOF'
set -euo pipefail
cd ~/benchmark

composer install --no-dev --quiet --ignore-platform-reqs 2>/dev/null

rm -rf .tempest
php8.5 tempest cache:clear --force 2>/dev/null
php8.5 tempest discovery:generate 2>/dev/null

sync && echo 3 > /proc/sys/vm/drop_caches 2>/dev/null || true

echo ""
echo "========================================="
echo "  Benchmark: 100M rows"
echo "========================================="
echo ""

php8.5 tempest data:parse \
    --inputPath="$HOME/data/data.csv" \
    --outputPath="$HOME/data/data.json"

echo ""
echo "Output file:"
ls -lh ~/data/data.json 2>/dev/null || echo "(not found)"
BENCH_EOF
