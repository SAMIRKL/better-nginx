#!/usr/bin/env bash
# Starts the development sandbox: a docker container with real nginx + php-fpm
# and the agent, exposing the agent socket to the host panel.
#
#   scripts/dev-sandbox.sh up      build agent + image, start container
#   scripts/dev-sandbox.sh down    stop and remove it (all changes inside are lost)
#   scripts/dev-sandbox.sh shell   bash inside the container
#   scripts/dev-sandbox.sh call nginx.status '{}'
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
NAME=bn-sandbox
RUN_DIR="$ROOT/.sandbox/run"
BIN_DIR="$ROOT/.sandbox/bin"

build_agent() {
    mkdir -p "$BIN_DIR"
    if command -v go >/dev/null 2>&1; then
        (cd "$ROOT/agent" && CGO_ENABLED=0 go build -trimpath -o "$BIN_DIR/better-nginx-agent" ./cmd/better-nginx-agent)
    else
        docker run --rm -v "$ROOT/agent:/src" -v "$BIN_DIR:/out" -w /src -e CGO_ENABLED=0 golang:1.24 \
            go build -buildvcs=false -trimpath -o /out/better-nginx-agent ./cmd/better-nginx-agent
    fi
}

case "${1:-up}" in
up)
    build_agent
    docker build -q --build-arg HOST_GID="$(id -g)" -t bn-sandbox "$ROOT/sandbox" >/dev/null
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    mkdir -p "$RUN_DIR"
    docker run -d --name "$NAME" \
        -v "$RUN_DIR:/run/better-nginx" \
        -v "$BIN_DIR:/opt/bn:ro" \
        -p 127.0.0.1:8080:80 -p 127.0.0.1:8443:443 \
        bn-sandbox >/dev/null
    # the socket file can be left over from the last run, wait for the log line instead
    for _ in $(seq 1 100); do
        docker logs "$NAME" 2>&1 | grep -q "listening on" && break
        sleep 0.2
    done
    if ! docker logs "$NAME" 2>&1 | grep -q "listening on"; then
        docker logs "$NAME"
        echo "agent did not start" >&2
        exit 1
    fi
    docker logs "$NAME" 2>&1 | tail -5
    echo
    echo "sandbox is up. put this in backend/.env:"
    echo "BN_AGENT_SOCKET=$RUN_DIR/agent.sock"
    echo "BN_AGENT_KEY_FILE=$RUN_DIR/agent.key"
    ;;
down)
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    # files in the run dir belong to root inside the container
    docker run --rm -v "$ROOT/.sandbox:/x" ubuntu:24.04 rm -rf /x/run >/dev/null 2>&1 || true
    echo "sandbox removed"
    ;;
shell)
    docker exec -it "$NAME" bash
    ;;
call)
    shift
    docker exec "$NAME" /opt/bn/better-nginx-agent call -config /etc/better-nginx/agent.json "$@"
    ;;
*)
    echo "usage: $0 up|down|shell|call <op> [json]" >&2
    exit 1
    ;;
esac
