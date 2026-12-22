#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# FinBot Ledger - Script Auto-Update dari GitHub
# Cara pakai:
#   finbot-update               (tarik update terbaru & restart web)
#   finbot-update --full        (paksa install composer + npm ci + build ulang)
#   finbot-update --force-git   (reset perubahan lokal di server & ikuti origin)
# ==============================================================================

SCRIPT_PATH="$(readlink -f "${BASH_SOURCE[0]}")"
APP_DIR="$(cd "$(dirname "$SCRIPT_PATH")/.." && pwd)"
FORCE_FULL=false
FORCE_GIT=false

for arg in "$@"; do
    case "$arg" in
        --full) FORCE_FULL=true ;;
        --force-git) FORCE_GIT=true ;;
        -h|--help)
            echo "Penggunaan: finbot-update [--full] [--force-git]"
            exit 0
            ;;
        *)
            echo "Opsi tidak dikenal: $arg"
            exit 1
            ;;
    esac
done

cd "$APP_DIR"

if [[ ! -d .git ]]; then
    echo "ERROR: $APP_DIR bukan repository Git." >&2
    exit 1
fi

BRANCH="$(git rev-parse --abbrev-ref HEAD)"
if [[ "$BRANCH" == "HEAD" ]]; then
    BRANCH="main"
fi

APP_PORT="8000"
if [[ -f .env ]] && grep -qE '^APP_PORT=' .env; then
    APP_PORT="$(grep -E '^APP_PORT=' .env | head -n1 | cut -d= -f2 | tr -d '"' | tr -d "'" | tr -d '\r')"
fi

echo "==> [1/6] Mengecek perubahan di GitHub (branch: $BRANCH)..."
if [[ -n "$(git status --porcelain)" ]]; then
    if [[ "$FORCE_GIT" == true ]]; then
        echo "--> Reset file ter-track lokal (--force-git aktif)..."
        git reset --hard HEAD
    else
        echo "ERROR: Ada perubahan file lokal yang belum di-commit di server:" >&2
        git status --short >&2
        echo "Jalankan 'finbot-update --force-git' jika ingin menimpa perubahan lokal tersebut." >&2
        exit 1
    fi
fi

git fetch origin "$BRANCH"
OLD_REV="$(git rev-parse HEAD)"
NEW_REV="$(git rev-parse "origin/$BRANCH")"

if [[ "$OLD_REV" == "$NEW_REV" && "$FORCE_FULL" == false ]]; then
    echo "--> Kode sudah versi terbaru ($OLD_REV)."
else
    echo "==> [2/6] Menarik pembaruan dari origin/$BRANCH..."
    git pull --ff-only origin "$BRANCH"
    chmod +x "$APP_DIR"/scripts/*.sh 2>/dev/null || true
fi

CHANGED_FILES=""
if [[ "$OLD_REV" != "$NEW_REV" ]]; then
    CHANGED_FILES="$(git diff --name-only "$OLD_REV" "$NEW_REV")"
fi

echo "==> [3/6] Memeriksa dependency Composer..."
if [[ "$FORCE_FULL" == true || ! -d vendor ]] || echo "$CHANGED_FILES" | grep -qE '^(composer\.json|composer\.lock)$'; then
    composer install --no-dev --optimize-autoloader --no-interaction
else
    echo "--> Tidak ada perubahan composer.lock, dilewati."
fi

echo "==> [4/6] Memeriksa aset frontend (Vite/Tailwind)..."
if [[ "$FORCE_FULL" == true || ! -d node_modules ]] || echo "$CHANGED_FILES" | grep -qE '^(package\.json|package-lock\.json)$'; then
    if [[ -f package-lock.json ]]; then
        npm ci
    else
        npm install
    fi
    npm run build
elif [[ ! -f public/build/manifest.json ]] || echo "$CHANGED_FILES" | grep -qE '^(resources/|vite\.config\.)'; then
    npm run build
else
    echo "--> Tidak ada perubahan resources CSS/JS, build dilewati."
fi

if [[ -d "$APP_DIR/whatsapp-gateway" ]]; then
    if [[ "$FORCE_FULL" == true || ! -d "$APP_DIR/whatsapp-gateway/node_modules" ]] || echo "$CHANGED_FILES" | grep -qE '^whatsapp-gateway/package'; then
        echo "==> Menginstal dependency WhatsApp Gateway (Baileys)..."
        npm --prefix "$APP_DIR/whatsapp-gateway" install --omit=dev --no-package-lock
    fi
fi

if [[ -f .env ]] && ! grep -qE '^WA_WEBHOOK_SECRET=.+' .env; then
    WA_SECRET="$(php -r 'echo bin2hex(random_bytes(24));')"
    printf '\nWA_GATEWAY_URL=http://127.0.0.1:3001\nWA_GATEWAY_PORT=3001\nWA_WEBHOOK_SECRET=%s\n' "$WA_SECRET" >> .env
fi

echo "==> [5/6] Migrasi database & refresh cache Laravel..."
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "==> [6/6] Me-restart web server (port $APP_PORT) & Bot WhatsApp..."
if command -v pm2 >/dev/null 2>&1; then
    if pm2 describe finbot-web >/dev/null 2>&1; then
        pm2 restart finbot-web --update-env
    else
        pm2 start "php artisan serve --host=0.0.0.0 --port=${APP_PORT}" \
            --name finbot-web \
            --cwd "$APP_DIR" \
            --time
    fi
    if [[ -f "$APP_DIR/whatsapp-gateway/ecosystem.config.js" ]]; then
        if pm2 describe finbot-wa >/dev/null 2>&1; then
            pm2 restart finbot-wa --update-env
        else
            pm2 start "$APP_DIR/whatsapp-gateway/ecosystem.config.js"
        fi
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
echo "✔ Update selesai! Commit aktif: $(git rev-parse --short HEAD) | Healthcheck /up: HTTP $HTTP_CODE"
