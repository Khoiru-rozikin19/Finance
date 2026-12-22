#!/usr/bin/env bash
set -euo pipefail

SCRIPT_PATH="$(readlink -f "${BASH_SOURCE[0]}")"
APP_DIR="$(cd "$(dirname "$SCRIPT_PATH")/.." && pwd)"
cd "$APP_DIR"

APP_PORT="8000"
if [[ -f .env ]] && grep -qE '^APP_PORT=' .env; then
    APP_PORT="$(grep -E '^APP_PORT=' .env | head -n1 | cut -d= -f2 | tr -d '"' | tr -d "'" | tr -d '\r')"
fi

echo "=== FinBot Ledger Server Status ==="
echo "Direktori : $APP_DIR"
echo "Commit    : $(git rev-parse --short HEAD 2>/dev/null || echo '-') ($(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo '-'))"
echo "Port      : $APP_PORT"
echo "Health /up: HTTP $(curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1:${APP_PORT}/up" || echo "000")"
echo "WA Gateway: $(curl -s "http://127.0.0.1:3001/status" | grep -oE '"status":"[^"]+"' || echo "offline")"

if command -v pm2 >/dev/null 2>&1; then
    echo ""
    pm2 status
elif [[ -f "$APP_DIR/storage/logs/web-server.pid" ]]; then
    PID="$(cat "$APP_DIR/storage/logs/web-server.pid")"
    if kill -0 "$PID" 2>/dev/null; then
        echo "Proses PID: $PID (BERJALAN)"
    else
        echo "Proses PID: $PID (MATI)"
    fi
fi
