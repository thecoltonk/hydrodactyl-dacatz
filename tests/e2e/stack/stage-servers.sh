#!/usr/bin/env bash
# Puts Fabric/Paper 1.21.11 files into each test server's Wings volume, so no
# install script (or in-container download) is needed. Caches under .runtime/mc-cache.
set -euo pipefail
E2E="$(cd "$(dirname "$0")/.." && pwd)"
CACHE="$E2E/.runtime/mc-cache"
VOLUMES=/var/lib/pterodactyl/volumes
MC=1.21.11
mkdir -p "$CACHE"

prime() { # egg url
    local egg=$1 url=$2
    [ -f "$CACHE/prime-$egg/.primed" ] && return
    rm -rf "$CACHE/prime-$egg" && mkdir -p "$CACHE/prime-$egg"
    curl -fsSL -o "$CACHE/prime-$egg/server.jar" "$url"
    # First run without a eula downloads the vanilla jar and libraries, then exits.
    (cd "$CACHE/prime-$egg" && timeout 600 java -Xmx1G -jar server.jar nogui > prime.log 2>&1 || true)
    rm -rf "$CACHE/prime-$egg/logs" "$CACHE/prime-$egg/prime.log" "$CACHE/prime-$egg/eula.txt" "$CACHE/prime-$egg/server.properties"
    touch "$CACHE/prime-$egg/.primed"
}

loader=$(curl -fsSL https://meta.fabricmc.net/v2/versions/loader/$MC | python3 -c 'import json,sys;print(json.load(sys.stdin)[0]["loader"]["version"])')
installer=$(curl -fsSL https://meta.fabricmc.net/v2/versions/installer | python3 -c 'import json,sys;print([x["version"] for x in json.load(sys.stdin) if x["stable"]][0])')
prime fabric "https://meta.fabricmc.net/v2/versions/loader/$MC/$loader/$installer/server/jar"
paper=$(curl -fsSL https://fill.papermc.io/v3/projects/paper/versions/$MC/builds/latest | python3 -c 'import json,sys;print(json.load(sys.stdin)["downloads"]["server:default"]["url"])')
prime paper "$paper"

python3 - "$E2E/.runtime/seed.json" <<'PY' | while read -r uuid egg port id; do
import json, sys
for s in json.load(open(sys.argv[1]))["servers"].values():
    print(s["uuid"], s["egg"], s["port"], s["id"])
PY
    dir="$VOLUMES/$uuid"
    [ -d "$dir" ] || { echo "no volume for $uuid (is Wings up?)" >&2; exit 1; }
    if [ ! -f "$dir/.e2e-staged" ] || [ "${E2E_RESTAGE:-0}" = 1 ]; then
        find "$dir" -mindepth 1 -delete
        # Plain copy, not -a: the files must look as new as a real install's, or
        # the panel's version detection treats them as left over from before it.
        cp -R "$CACHE/prime-$egg/." "$dir/"
        rm -f "$dir/.primed"
        echo "eula=true" > "$dir/eula.txt"
        printf 'server-port=%s\nonline-mode=false\nmotd=e2e %s\nview-distance=4\nsimulation-distance=4\nspawn-protection=0\nenforce-secure-profile=false\n' "$port" "$egg" > "$dir/server.properties"
        touch "$dir/.e2e-staged"
    fi
    chown -R pterodactyl:pterodactyl "$dir"
    # Like production's existing servers: the egg variable says "latest" while
    # the files are 1.21.11. (Creating the server pinned "latest" to the newest
    # release, which these staged files aren't.)
    docker compose -f "$E2E/compose.yaml" exec -T panel php tests/e2e/stack/probe.php variable \
        "{\"server\":$id,\"name\":\"MINECRAFT_VERSION\",\"value\":\"latest\"}" < /dev/null > /dev/null
    echo "staged $egg -> $uuid"
done
