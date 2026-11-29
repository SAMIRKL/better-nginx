#!/usr/bin/env bash
# Recreates the sandbox and runs the agent integration checks against it.
# Only touches the throwaway container, never the host.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
docker build -q --build-arg HOST_GID="$(id -g)" -t bn-sandbox "$ROOT/sandbox" >/dev/null
"$ROOT/scripts/dev-sandbox.sh" up >/dev/null
python3 "$ROOT/tests/integration/agent_sandbox_test.py"
