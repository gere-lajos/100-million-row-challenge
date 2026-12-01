#!/usr/bin/env bash
set -euo pipefail

SSH_TARGET="${1:?Usage: $0 user@host [git-repo-url]}"
REPO_URL="${2:-https://github.com/tempestphp/100-million-row-challenge.git}"

echo "Setting up benchmark server on $SSH_TARGET ..."
echo "Repo: $REPO_URL"

ssh "$SSH_TARGET" "REPO_URL='$REPO_URL'" 'bash -s' << 'SETUP_EOF'
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

echo "--- Installing system packages ---"
apt-get update -qq
apt-get install -y -qq software-properties-common > /dev/null
add-apt-repository -y ppa:ondrej/php > /dev/null 2>&1
apt-get update -qq

apt-get install -y -qq \
    php8.5-cli \
    php8.5-mbstring \
    php8.5-xml \
    php8.5-zip \
    php8.5-intl \
    git \
    unzip > /dev/null

echo "--- Configuring PHP (matching benchmark: no JIT, 1536M memory) ---"
cat > /etc/php/8.5/cli/conf.d/99-benchmark.ini << 'INI'
memory_limit = 1536M
opcache.enable_cli = 1
opcache.jit = off
opcache.jit_buffer_size = 0
INI

echo "--- Installing Composer ---"
if [ ! -f /usr/local/bin/composer ]; then
    curl -sS https://getcomposer.org/installer | php8.5 -- --install-dir=/usr/local/bin --filename=composer > /dev/null
fi

echo "--- Cloning repository ---"
if [ -d ~/benchmark ]; then
    echo "    ~/benchmark already exists, pulling latest"
    cd ~/benchmark
    git fetch --all
    git reset --hard origin/main
else
    git clone "$REPO_URL" ~/benchmark
    cd ~/benchmark
fi

echo "--- Installing PHP dependencies ---"
composer update --no-dev --quiet --ignore-platform-reqs

echo "--- Creating data directory ---"
mkdir -p ~/data

echo "--- Generating 100M-row dataset (unseeded, this will take a while) ---"
php8.5 tempest data:generate 100_000_000 --outputPath="$HOME/data/data.csv" --seed=0 --force

echo ""
echo "========================================="
echo "  Setup complete"
echo "========================================="
echo ""
echo "PHP version:"
php8.5 -v | head -1
echo ""
echo "Loaded extensions:"
php8.5 -m 2>/dev/null | grep -iE "pcntl|mbstring|opcache|igbinary|intl|fileinfo|zip" | sort || true
echo ""
echo "PHP memory_limit:"
php8.5 -r "echo ini_get('memory_limit') . PHP_EOL;"
echo ""
echo "OPcache JIT:"
php8.5 -r "echo 'jit=' . ini_get('opcache.jit') . ' buffer=' . ini_get('opcache.jit_buffer_size') . PHP_EOL;"
echo ""
echo "Data file:"
ls -lh ~/data/data.csv
echo ""
echo "igbinary installed: $(php8.5 -m 2>/dev/null | grep -qi igbinary && echo 'YES (WARNING: benchmark server does NOT have this)' || echo 'no (matches benchmark server)')"
SETUP_EOF

echo ""
echo "Done. You can now run: ./scripts/bench.sh $SSH_TARGET"
