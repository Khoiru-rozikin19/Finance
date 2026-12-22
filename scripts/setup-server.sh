#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# FinBot Ledger - First-Time Server Setup Script (Ubuntu/Debian & Docker/Sandbox)
# Jalankan di dalam folder hasil git clone:
#   bash scripts/setup-server.sh --port=8000 --url=https://domain-anda.com --seed
# ==============================================================================

SCRIPT_PATH="$(readlink -f "${BASH_SOURCE[0]}")"
APP_DIR="$(cd "$(dirname "$SCRIPT_PATH")/.." && pwd)"
APP_PORT="${APP_PORT:-8000}"
APP_URL_ARG=""
RUN_SEED=false

for arg in "$@"; do
    case "$arg" in
        --port=*) APP_PORT="${arg#*=}" ;;
        --url=*) APP_URL_ARG="${arg#*=}" ;;
        --seed) RUN_SEED=true ;;
        -h|--help)
            echo "Penggunaan: bash scripts/setup-server.sh [--port=8000] [--url=https://domain.tld] [--seed]"
            exit 0
            ;;
        *)
            echo "Opsi tidak dikenal: $arg"
            exit 1
            ;;
    esac
done

SUDO=""
if [[ "${EUID:-$(id -u)}" -ne 0 ]] && command -v sudo >/dev/null 2>&1; then
    SUDO="sudo"
fi

echo "==> Direktori aplikasi : $APP_DIR"
echo "==> Port web server   : $APP_PORT"

# 1. Install system dependencies (PHP >= 8.3, Git, SQLite, Composer, Node 22)
install_deps_ubuntu() {
    export DEBIAN_FRONTEND=noninteractive
    $SUDO apt-get update -y
    $SUDO apt-get install -y ca-certificates curl git unzip sqlite3 \
        php-cli php-sqlite3 php-mbstring php-xml php-curl php-zip php-bcmath
}

if ! command -v php >/dev/null 2>&1 || ! php -m | grep -qiE 'pdo_sqlite|mbstring|xml|curl|zip'; then
    echo "==> Menginstal paket PHP & dependensi sistem..."
    install_deps_ubuntu
fi

if ! command -v composer >/dev/null 2>&1; then
    echo "==> Menginstal Composer..."
    EXPECTED_CHECKSUM="$(curl -fsSL https://composer.github.io/installer.sig)"
    php -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');"
    ACTUAL_CHECKSUM="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
    if [[ "$EXPECTED_CHECKSUM" != "$ACTUAL_CHECKSUM" ]]; then
        rm -f /tmp/composer-setup.php
        echo "ERROR: Checksum Composer tidak cocok!" >&2
        exit 1
    fi
    $SUDO php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
    rm -f /tmp/composer-setup.php
fi

NEED_NODE=false
if ! command -v node >/dev/null 2>&1; then
    NEED_NODE=true
else
    NODE_MAJOR="$(node -v | sed -E 's/^v([0-9]+).*/\1/')"
    if [[ "${NODE_MAJOR:-0}" -lt 20 ]]; then
        NEED_NODE=true
    fi
fi

if [[ "$NEED_NODE" == true ]]; then
    echo "==> Menginstal Node.js 22 LTS (dibutuhkan Vite & Bot WA nanti)..."
    curl -fsSL https://deb.nodesource.com/setup_22.x | $SUDO bash -
    $SUDO apt-get install -y nodejs
fi

if ! command -v pm2 >/dev/null 2>&1; then
    echo "==> Menginstal PM2 untuk menjalankan web & bot WA di background..."
    $SUDO npm install -g pm2 || true
fi

cd "$APP_DIR"
chmod +x "$APP_DIR"/scripts/*.sh

# 2. Siapkan .env & APP_KEY
if [[ ! -f .env ]]; then
    echo "==> Membuat .env dari .env.example..."
    cp .env.example .env
fi

set_env_kv() {
    local key="$1"
    local val="$2"
    if grep -qE "^${key}=" .env; then
        sed -i "s|^${key}=.*|${key}=${val}|" .env
    else
        printf '\n%s=%s\n' "$key" "$val" >> .env
    fi
}

set_env_kv "APP_ENV" "production"
set_env_kv "APP_DEBUG" "false"
set_env_kv "APP_PORT" "$APP_PORT"
set_env_kv "DB_CONNECTION" "sqlite"

if [[ -n "$APP_URL_ARG" ]]; then
    set_env_kv "APP_URL" "$APP_URL_ARG"
else
    set_env_kv "APP_URL" "http://localhost:${APP_PORT}"
fi

# 3. Siapkan database SQLite & folder writable
mkdir -p database storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
if [[ ! -f database/database.sqlite ]]; then
    touch database/database.sqlite
fi

# 4. Install dependency PHP & Node, generate key, build aset, migrasi DB
echo "==> Menginstal dependency Composer..."
composer install --no-dev --optimize-autoloader --no-interaction

if ! grep -qE '^APP_KEY=base64:.+' .env; then
    echo "==> Membuat APP_KEY baru..."
    php artisan key:generate --force
fi

if ! grep -qE '^WA_GATEWAY_URL=' .env; then
    set_env_kv "WA_GATEWAY_URL" "http://127.0.0.1:3001"
fi
if ! grep -qE '^WA_GATEWAY_PORT=' .env; then
    set_env_kv "WA_GATEWAY_PORT" "3001"
fi
if ! grep -qE '^WA_WEBHOOK_SECRET=.+' .env; then
    WA_SECRET="$(php -r 'echo bin2hex(random_bytes(24));')"
    set_env_kv "WA_WEBHOOK_SECRET" "$WA_SECRET"
fi

echo "==> Menginstal dependency NPM & membuild aset Vite..."
if [[ -f package-lock.json ]]; then
    npm ci
else
    npm install
fi
npm run build

if [[ -d "$APP_DIR/whatsapp-gateway" ]]; then
    echo "==> Menginstal dependency Baileys Bot WhatsApp..."
    npm --prefix "$APP_DIR/whatsapp-gateway" install --omit=dev --no-package-lock
fi

echo "==> Menjalankan migrasi database..."
php artisan migrate --force

if [[ "$RUN_SEED" == true ]]; then
    echo "==> Menjalankan seeder akun awal & contoh data..."
    php artisan db:seed --force
fi

php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 5. Daftarkan perintah global finbot-update & finbot-status
if [[ -d /usr/local/bin ]]; then
    $SUDO ln -sf "$APP_DIR/scripts/update.sh" /usr/local/bin/finbot-update
    $SUDO ln -sf "$APP_DIR/scripts/status.sh" /usr/local/bin/finbot-status
fi

# 6. Jalankan web server Laravel via PM2 (tanpa systemd) atau fallback nohup
echo "==> Menjalankan web server di port $APP_PORT & gateway WhatsApp..."
if command -v pm2 >/dev/null 2>&1; then
    pm2 delete finbot-web >/dev/null 2>&1 || true
    pm2 start "php artisan serve --host=0.0.0.0 --port=${APP_PORT}" \
        --name finbot-web \
        --cwd "$APP_DIR" \
        --time
    if [[ -f "$APP_DIR/whatsapp-gateway/ecosystem.config.js" ]]; then
        pm2 delete finbot-wa >/dev/null 2>&1 || true
        pm2 start "$APP_DIR/whatsapp-gateway/ecosystem.config.js"
    fi
    pm2 save || true
else
    PID_FILE="$APP_DIR/storage/logs/web-server.pid"
    if [[ -f "$PID_FILE" ]] && kill -0 "$(cat "$PID_FILE")" 2>/dev/null; then
        kill "$(cat "$PID_FILE")" || true
        sleep 1
    fi
    nohup php artisan serve --host=0.0.0.0 --port="$APP_PORT" \
        > "$APP_DIR/storage/logs/web-server.log" 2>&1 < /dev/null &
    echo $! > "$PID_FILE"
fi

sleep 2
HTTP_CODE="$(curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1:${APP_PORT}/up" || echo "000")"

echo ""
echo "=================================================================="
echo " Setup FinBot Ledger selesai!"
echo " Healthcheck /up : HTTP $HTTP_CODE (Port $APP_PORT)"
echo " Update kapanpun : finbot-update   (atau bash scripts/update.sh)"
echo " Cek status      : finbot-status   (atau bash scripts/status.sh)"
echo "=================================================================="
