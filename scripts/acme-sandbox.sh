#!/usr/bin/env bash
# Pebble (Let's Encrypt's test CA) next to bn-sandbox, so ACME issuance and
# renewal run for real without touching the public CA.
#
#   scripts/acme-sandbox.sh up     start pebble + challtestsrv, plug them into the sandbox
#   scripts/acme-sandbox.sh down   remove them
#
# challtestsrv answers every DNS name with the sandbox's address, so pebble's
# HTTP-01 validation lands on the sandbox nginx (port 80). The directory URL
# for the panel is https://pebble:14000/dir.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
NET=bn-acme
PEBBLE_IMAGE=ghcr.io/letsencrypt/pebble:latest
CHALL_IMAGE=ghcr.io/letsencrypt/pebble-challtestsrv:latest

case "${1:-up}" in
up)
    docker inspect bn-sandbox >/dev/null 2>&1 || { echo "start the sandbox first (scripts/dev-sandbox.sh up)" >&2; exit 1; }
    docker network inspect "$NET" >/dev/null 2>&1 || docker network create "$NET" >/dev/null
    docker network connect "$NET" bn-sandbox 2>/dev/null || true
    ip=$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" bn-sandbox)

    docker rm -f bn-challtestsrv bn-pebble >/dev/null 2>&1 || true
    docker run -d --name bn-challtestsrv --network "$NET" "$CHALL_IMAGE" \
        -defaultIPv6 "" -defaultIPv4 "$ip" -http01 "" -https01 "" -tlsalpn01 "" -doh "" >/dev/null
    docker run -d --name bn-pebble --network "$NET" --network-alias pebble \
        -e PEBBLE_VA_NOSLEEP=1 -e PEBBLE_WFE_NONCEREJECT=0 \
        -v "$ROOT/sandbox/pebble-config.json:/pebble-config.json:ro" \
        "$PEBBLE_IMAGE" -config /pebble-config.json -dnsserver bn-challtestsrv:8053 >/dev/null

    # the agent has to trust pebble's https listener (only in the sandbox config)
    tmp=$(mktemp)
    docker cp bn-pebble:/test/certs/pebble.minica.pem "$tmp"
    docker cp "$tmp" bn-sandbox:/etc/better-nginx/acme-ca.pem
    rm -f "$tmp"

    for _ in $(seq 1 50); do
        docker exec bn-sandbox curl -sf --cacert /etc/better-nginx/acme-ca.pem https://pebble:14000/dir >/dev/null 2>&1 && break
        sleep 0.2
    done
    docker exec bn-sandbox curl -sf --cacert /etc/better-nginx/acme-ca.pem https://pebble:14000/dir >/dev/null \
        || { docker logs bn-pebble; echo "pebble did not come up" >&2; exit 1; }
    echo "pebble is up: directory https://pebble:14000/dir (sandbox $ip)"
    ;;
down)
    docker rm -f bn-challtestsrv bn-pebble >/dev/null 2>&1 || true
    docker network disconnect "$NET" bn-sandbox >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
    echo "pebble removed"
    ;;
*)
    echo "usage: $0 up|down" >&2
    exit 1
    ;;
esac
