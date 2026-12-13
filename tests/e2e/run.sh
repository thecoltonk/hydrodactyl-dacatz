#!/usr/bin/env bash
# Dacatz e2e harness: local staging stack + UI tests on many devices + in-game tests.
#
#   tests/e2e/run.sh            up + ui + game + report
#   tests/e2e/run.sh up         start/seed the stack only
#   tests/e2e/run.sh ui         Playwright device matrix (stack must be up)
#   tests/e2e/run.sh game       mineflayer tests (stack must be up)
#   tests/e2e/run.sh report     print the last results
#   tests/e2e/run.sh down       stop everything and wipe staging data
#
# Never points at the real panel: everything is 127.0.0.1 / a local Docker bridge.
# Needs: docker (+ compose), java 21, node 22, go 1.22+, curl, python3, root (Wings).
set -euo pipefail
E2E="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$E2E/../.." && pwd)"
RT="$E2E/.runtime"
cd "$E2E"
mkdir -p "$RT/bin" "$RT/results"
export COMPOSE_PROJECT_NAME=dacatz-e2e
log() { printf '\033[1;34m[e2e]\033[0m %s\n' "$*"; }
dc() { docker compose -f "$E2E/compose.yaml" "$@"; }
panel() { dc exec -T panel "$@"; }

ensure_docker() {
    if ! docker info >/dev/null 2>&1; then
        log "starting dockerd"
        (dockerd > "$RT/dockerd.log" 2>&1 &)
        for _ in $(seq 1 30); do docker info >/dev/null 2>&1 && return; sleep 1; done
        echo "docker daemon did not start (see $RT/dockerd.log)" >&2; exit 1
    fi
}

up() {
    ensure_docker
    # Throwaway env (APP_KEY etc.) and an optional extra CA for TLS-intercepting sandboxes.
    [ -f "$RT/panel.env" ] || sed -e "s#__APP_KEY__#base64:$(head -c32 /dev/urandom | base64)#" \
        -e "s#__HASHIDS_SALT__#$(head -c12 /dev/urandom | base64 | tr -dc A-Za-z0-9)#" env.template > "$RT/panel.env"
    if [ ! -f "$RT/extra-ca.crt" ]; then
        if [ -f /root/.ccr/ca-bundle.crt ]; then cp /root/.ccr/ca-bundle.crt "$RT/extra-ca.crt"; else : > "$RT/extra-ca.crt"; fi
    fi

    log "frontend build"
    [ -f "$REPO/public/build/manifest.json" ] && [ "${E2E_SKIP_BUILD:-0}" = 1 ] || (cd "$REPO" && pnpm build > "$RT/pnpm-build.log" 2>&1)

    log "compose up (MariaDB 10.5, Redis, panel on PHP 8.4)"
    dc up -d --build --wait database cache
    if ! dc exec -T database mysql -upanel -pe2e panel -e 'select 1 from migrations limit 1' >/dev/null 2>&1; then
        # The panel image has no mysql client for Laravel's schema load, so load the dump here.
        dc exec -T database mysql -upanel -pe2e panel < "$REPO/database/schema/mysql-schema.sql"
    fi
    dc up -d panel worker scheduler
    panel php artisan migrate --force > "$RT/migrate.log"
    panel php tests/e2e/stack/seed.php base > /dev/null

    log "Wings (official release) on the host"
    [ -x "$RT/bin/wings" ] || { curl -fsSL -o "$RT/bin/wings" https://github.com/pterodactyl/wings/releases/latest/download/wings_linux_amd64; chmod +x "$RT/bin/wings"; }
    # IPv4-only bridge: this kernel has no IPv6, so Wings can't create its default one.
    docker network inspect pterodactyl_nw >/dev/null 2>&1 || docker network create --driver bridge \
        --subnet 172.30.0.0/16 --gateway 172.30.0.1 -o com.docker.network.bridge.name=pterodactyl0 pterodactyl_nw > /dev/null
    mkdir -p /etc/pterodactyl
    python3 stack/wings-config.py "$RT/wings-config.json" /etc/pterodactyl/config.yml
    if ! pgrep -f "$RT/bin/wings" >/dev/null; then
        (nohup "$RT/bin/wings" --config /etc/pterodactyl/config.yml > "$RT/wings.log" 2>&1 &)
        for _ in $(seq 1 30); do curl -s -o /dev/null http://127.0.0.1:8443/ && break; sleep 1; done
    fi

    log "test servers + keys"
    panel php tests/e2e/stack/seed.php servers > /dev/null
    panel php tests/e2e/stack/seed.php keys > /dev/null
    stack/stage-servers.sh

    log "doorbell daemon"
    (cd "$REPO/dacatz-doorbell" && CGO_ENABLED=0 go build -o "$RT/bin/dacatz-doorbell" .)
    python3 - "$RT" <<'PY'
import json, sys
rt = sys.argv[1]
seed = json.load(open(rt + "/seed.json"))
json.dump({"panel_url": "http://127.0.0.1:8080", "token": seed["doorbell_token"], "api_host": "0.0.0.0",
           "api_port": 8091, "poll_seconds": 5}, open(rt + "/doorbell.json", "w"), indent=2)
PY
    pkill -f "$RT/bin/dacatz-doorbell" 2>/dev/null || true
    (nohup "$RT/bin/dacatz-doorbell" -config "$RT/doorbell.json" > "$RT/doorbell.log" 2>&1 &)

    [ -d node_modules/mineflayer ] || npm install --no-audit --no-fund > "$RT/npm.log" 2>&1
    log "stack is up: panel http://127.0.0.1:8080 (admin / player / packer, password in .runtime/seed.json)"
}

down() {
    pkill -f "$RT/bin/dacatz-doorbell" 2>/dev/null || true
    pkill -f "$RT/bin/wings" 2>/dev/null || true
    for c in $(docker ps -aq --filter label=Service=Pterodactyl 2>/dev/null); do docker rm -f "$c" >/dev/null; done
    dc down -v 2>/dev/null || true
    docker network rm pterodactyl_nw >/dev/null 2>&1 || true
    rm -rf /var/lib/pterodactyl/volumes/* "$RT/seed.json" "$RT/panel.env"
}

case "${1:-all}" in
    up) up ;;
    ui) node ui/run.js "${@:2}" ;;
    game) node game/run.js "${@:2}" ;;
    report) node report.js ;;
    down) down ;;
    all) up; node ui/run.js || true; node game/run.js || true; node report.js ;;
    *) sed -n '2,12p' "$0"; exit 1 ;;
esac
