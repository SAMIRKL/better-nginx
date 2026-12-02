#!/usr/bin/env bash
# Installs, updates, rolls back, uninstalls and reinstalls Better Nginx inside a
# throwaway privileged container with systemd, never on this machine.
#
#   scripts/installer-test.sh [ubuntu:24.04|ubuntu:22.04|debian:12|debian:13]
#
# Builds 1.0.0 and 1.0.1 into dist/test/ when missing (delete it after code changes).
# 1.0.1 carries an extra migration (tests/installer/overlay), to see that an update
# runs the new release's migrations and a rollback takes them back out.
set -euo pipefail

base="${1:-ubuntu:24.04}"
root="$(cd "$(dirname "$0")/.." && pwd)"
name="bn-installer-test"
image="bn-installer-test:${base//:/-}"
arch=amd64
v1=1.0.0 v2=1.0.1
out="$root/dist/test"
pkg() { echo "$out/better-nginx-$1-linux-$arch.tar.gz"; }
step() { printf '\n== %s\n' "$*"; }
inside() { docker exec "$name" "$@"; }
checks() { inside /root/server-checks.sh "$@"; }
failed=0
expect() { if "$@"; then :; else failed=1; fi; }

[[ -f "$(pkg "$v2")" ]] || BN_DIST="$out" BN_TEST_OVERLAY="$root/tests/installer/overlay" "$root/scripts/build-release.sh" "$v2" "$arch" >/dev/null
[[ -f "$(pkg "$v1")" ]] || BN_DIST="$out" "$root/scripts/build-release.sh" "$v1" "$arch" >/dev/null

step "image $image"
docker build -q --build-arg BASE="$base" -t "$image" "$root/tests/installer" >/dev/null
docker rm -f "$name" >/dev/null 2>&1 || true
docker run -d --name "$name" --privileged --cgroupns=private --tmpfs /run --tmpfs /run/lock --tmpfs /tmp:exec "$image" >/dev/null
trap 'docker rm -f "$name" >/dev/null 2>&1 || true' EXIT
for _ in $(seq 1 30); do inside systemctl is-system-running 2>/dev/null | grep -qE 'running|degraded' && break; sleep 1; done

docker cp "$root/tests/installer/server-checks.sh" "$name:/root/"
for f in "$(pkg $v1)" "$(pkg $v1).sig" "$(pkg $v2)" "$(pkg $v2).sig" "$out/install.sh" "$out/uninstall.sh"; do docker cp "$f" "$name:/root/"; done

step "existing server"
expect checks prepare

step "install $v1"
expect inside bash /root/install.sh --package "/root/$(basename "$(pkg $v1)")" --yes --admin-password-file /root/pw
expect checks installed
expect checks version "$v1"

step "second install without --reinstall is refused"
if inside bash /root/install.sh --package "/root/$(basename "$(pkg $v1)")" --yes >/dev/null 2>&1; then echo "  FAIL not refused"; failed=1; else echo "  ok   refused"; fi

step "tampered update is refused"
inside sh -c "mkdir -p /root/bad && cp /root/$(basename "$(pkg $v2)")* /root/bad/ && printf 'x' | dd of=/root/bad/$(basename "$(pkg $v2)") bs=1 seek=1000 conv=notrunc 2>/dev/null"
if inside better-nginx update "/root/bad/$(basename "$(pkg $v2)")" --yes; then echo "  FAIL accepted"; failed=1; else echo "  ok   refused"; fi
expect checks version "$v1"

step "update to $v2"
expect inside better-nginx update "/root/$(basename "$(pkg $v2)")" --yes
sleep 5   # the agent restarts itself on the new binary
expect checks installed
expect checks version "$v2"
expect checks migration present

step "rollback to $v1"
expect inside better-nginx rollback --yes
sleep 5
expect checks version "$v1"
expect checks migration absent
inside better-nginx history | head -n 30

step "update to $v2 from the panel (upload, backup first, follow the restart)"
expect checks panel-update "/root/$(basename "$(pkg $v2)")" "$v2"
expect checks version "$v2"
expect checks migration present

step "rollback from the panel"
expect checks panel-rollback
expect checks version "$v1"
expect checks migration absent

step "uninstall (keeps data)"
expect inside better-nginx uninstall --yes
expect checks uninstalled

step "install again over the kept data, with a panel domain and --open-firewall"
# ufw on, with a rule of the admin's own that the uninstaller must leave alone
# (only the container's network namespace, never this machine)
inside sh -c 'ufw allow 22/tcp >/dev/null && ufw --force enable >/dev/null'
expect inside bash /root/install.sh --package "/root/$(basename "$(pkg $v1)")" --yes --domain panel.test --open-firewall
expect checks installed
expect checks domain
expect checks firewall-open

step "uninstall --purge --remove-nginx-config with the standalone uninstall.sh"
expect inside bash /root/uninstall.sh --purge --remove-nginx-config --yes
expect checks purged

step "uninstall again: nothing left"
if out="$(inside bash /root/uninstall.sh --yes)" && grep -q "not installed" <<<"$out"; then echo "  ok   says not installed"
else echo "  FAIL $out"; failed=1; fi

step "result on $base"
[[ $failed -eq 0 ]] && echo "all checks passed" || { echo "SOME CHECKS FAILED"; exit 1; }
