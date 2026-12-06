#!/usr/bin/env bash
set -euo pipefail

# Local and manual-CI smoke test for the Docker image.
# Verifies FrankenPHP boot, SQLite migration, /up, /login, TRUSTED_PROXIES HSTS, and queue:work.
IMAGE="${1:-papyrus:smoke}"
CONTAINER="papyrus-smoke-$$"
PORT="${PAPYRUS_SMOKE_PORT:-18000}"
DATA_DIR="$(mktemp -d)"

cleanup() {
    docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
    # The container writes bind-mounted files as root on Linux, so the runner
    # cannot delete them. Cleanup is best effort; the job VM is ephemeral.
    rm -rf "$DATA_DIR" >/dev/null 2>&1 || true
}
trap cleanup EXIT

mkdir -p "$DATA_DIR/database" "$DATA_DIR/storage"
APP_KEY="base64:$(openssl rand -base64 32)"

docker build -t "$IMAGE" .

docker run -d --name "$CONTAINER" \
    -p "127.0.0.1:${PORT}:8000" \
    -e APP_ENV=production \
    -e APP_DEBUG=false \
    -e APP_KEY="$APP_KEY" \
    -e "APP_URL=http://localhost:${PORT}" \
    -e DB_CONNECTION=sqlite \
    -e DB_DATABASE=/data/database/database.sqlite \
    -e SESSION_DRIVER=database \
    -e QUEUE_CONNECTION=database \
    -e CACHE_STORE=database \
    -e PAPYRUS_ROLE=web \
    -e TRUSTED_PROXIES='*' \
    -v "$DATA_DIR/database:/data/database" \
    -v "$DATA_DIR/storage:/app/storage" \
    "$IMAGE" >/dev/null

ready=0
for _ in $(seq 1 30); do
    if curl -fsS "http://127.0.0.1:${PORT}/up" >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 1
done

if [ "$ready" -ne 1 ]; then
    echo "FAIL: container did not become ready on /up" >&2
    docker logs "$CONTAINER" >&2 || true
    exit 1
fi

curl -fsS -H "Host: localhost" "http://127.0.0.1:${PORT}/login" >/dev/null
curl -fsSI -H "Host: localhost" -H "X-Forwarded-Proto: https" "http://127.0.0.1:${PORT}/login" \
    | grep -qi '^strict-transport-security:'

docker exec -e PAPYRUS_ROLE=worker "$CONTAINER" php artisan queue:work --once --stop-when-empty

echo "OK: Docker smoke test passed"
