#!/usr/bin/env bash
# Builds and signs a Better Nginx release package.
#
#   scripts/build-release.sh <version> [amd64|arm64]
#
# Needs: go, node/npm (frontend), composer, openssl 3, the signing key in
# $BN_SIGNING_KEY (Ed25519 private key PEM). Without it a development key is
# created in .cache/keys/ and the package is only installable where that key's
# public half is trusted.
#
# BN_DIST         output dir instead of dist/
# BN_TEST_OVERLAY dir copied over the release before packing; only for
#                 scripts/installer-test.sh (adds a migration to prove updates run them)
#
# Output in dist/:
#   better-nginx-<version>-linux-<arch>.tar.gz       the release
#   better-nginx-<version>-linux-<arch>.tar.gz.sig   signed statement (see agent/internal/update)
#   latest.json                                      update feed entry for the panel
#   uninstall.sh                                     standalone uninstaller
set -euo pipefail

version="${1:?usage: build-release.sh <version> [amd64|arm64]}"
arch="${2:-amd64}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]{1,20})?$ ]] || { echo "bad version $version" >&2; exit 1; }
[[ "$arch" == amd64 || "$arch" == arm64 ]] || { echo "bad arch $arch" >&2; exit 1; }

root="$(cd "$(dirname "$0")/.." && pwd)"
dist="${BN_DIST:-$root/dist}"
name="better-nginx-$version"
stage="$dist/build/$name"
pkg="$dist/$name-linux-$arch.tar.gz"
log() { printf '\n== %s\n' "$*" >&2; }

key="${BN_SIGNING_KEY:-}"
if [[ -n "$key" ]]; then
  # a real release must be signed by the key whose public half is in the repo;
  # servers only accept updates from that one
  if ! cmp -s <(openssl pkey -in "$key" -pubout) "$root/packaging/release.pub.pem"; then
    echo "BN_SIGNING_KEY does not match packaging/release.pub.pem; refusing to sign with it" >&2
    exit 1
  fi
else
  key="$root/.cache/keys/release-dev.key"
  if [[ ! -f "$key" ]]; then
    log "no BN_SIGNING_KEY, creating a development key in $key"
    mkdir -p "$(dirname "$key")"
    (umask 077 && openssl genpkey -algorithm ed25519 -out "$key")
  fi
fi

rm -rf "$stage" && mkdir -p "$stage/bin"

log "agent ($arch)"
commit="$(git -C "$root" rev-parse --short HEAD 2>/dev/null || echo unknown)"
(cd "$root/agent" && CGO_ENABLED=0 GOOS=linux GOARCH="$arch" go build -trimpath \
  -ldflags "-s -w -X betternginx/agent/internal/app.Version=$version" \
  -o "$stage/bin/better-nginx-agent" ./cmd/better-nginx-agent)

log "frankenphp"
cp "$("$root/scripts/fetch-frankenphp.sh" "$arch")" "$stage/bin/frankenphp"
cp "$root/packaging/bin/php" "$stage/bin/php"
chmod 0755 "$stage/bin/"*

log "frontend"
(cd "$root/frontend" && npm run build >/dev/null)

log "backend"
# tracked files only: no .env, no local database, no dev leftovers
mkdir -p "$stage/backend"
git -C "$root" ls-files -z --cached --others --exclude-standard backend | grep -zv '^backend/tests/' | grep -zv '^backend/phpunit.xml' \
  | (cd "$root" && xargs -0 cp --parents -t "$stage") 
cp -r "$root/backend/public/app" "$stage/backend/public/app"
rm -f "$stage/backend/.env" "$stage/backend/database/database.sqlite"
printf '%s\n' "$version" > "$stage/backend/VERSION"
(cd "$stage/backend" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress \
  --prefer-dist --optimize-autoloader --classmap-authoritative --no-scripts >/dev/null)
# package:discover needs the app; it writes bootstrap/cache, which is rebuilt on the server anyway
rm -rf "$stage/backend/bootstrap/cache/"*.php

log "installer, packaging, templates, docs"
cp -r "$root/installer" "$stage/installer"
cp -r "$root/packaging" "$stage/packaging"
cp -r "$root/templates" "$stage/templates"
mkdir -p "$stage/docs"
cp "$root"/docs/{INSTALLATION,ADMINISTRATION,SECURITY_MODEL,BACKUPS,MONITORING}.md "$stage/docs/" 2>/dev/null || true
openssl pkey -in "$key" -pubout -out "$stage/packaging/release.pub.pem"
chmod -R u=rwX,go=rX "$stage"
chmod 0755 "$stage/bin/"* "$stage/installer/"*.sh "$stage/installer/better-nginx"

if [[ -n "${BN_TEST_OVERLAY:-}" ]]; then
  log "test overlay $BN_TEST_OVERLAY"
  cp -r "$BN_TEST_OVERLAY"/. "$stage/"
  chmod -R u=rwX,go=rX "$stage"
fi

# the agent refuses links in a package; composer and npm shouldn't leave any
if links="$(find "$stage" -type l | head -5)" && [[ -n "$links" ]]; then
  echo "symlinks in the package:" >&2; echo "$links" >&2; exit 1
fi

changelog=""
if [[ -f "$root/CHANGELOG.md" ]]; then
  # the section of this version: from "## <version>" (alone or followed by a space) to the next "## "
  changelog="$(awk -v v="## $version" '!on && ($0 == v || index($0, v " ") == 1) {on=1; next} /^## / && on {exit} on' "$root/CHANGELOG.md")"
fi
built_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
python3 - "$stage/release.json" "$version" "$arch" "$built_at" "$commit" "$changelog" <<'PY'
import json, sys
path, version, arch, built, commit, changelog = sys.argv[1:]
json.dump({"format": "bnrel1", "version": version, "arch": arch, "built_at": built, "commit": commit, "changelog": changelog.strip()},
          open(path, "w"), indent=2)
PY
chmod 0644 "$stage/release.json"

log "package"
# release.json has to be the first file: the agent reads it without unpacking
list="$(mktemp)"
{
  echo "$name"
  echo "$name/release.json"
  (cd "$dist/build" && find "$name" -mindepth 1 ! -path "$name/release.json" | LC_ALL=C sort)
} > "$list"
tar --owner=0 --group=0 --numeric-owner --no-recursion -C "$dist/build" -T "$list" -cf - | gzip -9 > "$pkg"
rm -f "$list"

sha="$(sha256sum "$pkg" | cut -d' ' -f1)"
stmt="$(mktemp)"
printf 'bnrel1\nversion=%s\narch=%s\nsha256=%s\n' "$version" "$arch" "$sha" > "$stmt"
sig="$(openssl pkeyutl -sign -inkey "$key" -rawin -in "$stmt" | base64 -w0)"
rm -f "$stmt"
printf 'format=bnrel1\nversion=%s\narch=%s\nsha256=%s\nsignature=%s\n' "$version" "$arch" "$sha" "$sig" > "$pkg.sig"

python3 - "$dist/latest.json" "$version" "$arch" "$built_at" "$sha" "$(basename "$pkg")" "$changelog" <<'PY'
import json, os, sys
path, version, arch, built, sha, file, changelog = sys.argv[1:]
feed = {}
if os.path.exists(path):
    feed = json.load(open(path))
    if feed.get("version") != version:
        feed = {}
feed.update({"version": version, "released_at": built, "changelog": changelog.strip()})
feed.setdefault("packages", {})[arch] = {"file": file, "sha256": sha}
json.dump(feed, open(path, "w"), indent=2)
PY

# package size for the README badge (shields.io endpoint format); only for real
# releases, a dev build shouldn't change a committed file
if [[ -n "${BN_SIGNING_KEY:-}" ]]; then
  mkdir -p "$root/.github/badges"
  python3 - "$root/.github/badges/package-$arch.json" "$(stat -c %s "$pkg")" "$arch" <<'PY'
import json, sys
path, size, arch = sys.argv[1], int(sys.argv[2]), sys.argv[3]
json.dump({"schemaVersion": 1, "label": f"package ({arch})", "message": f"{size / 1024 / 1024:.0f} MB", "color": "0f172a"},
          open(path, "w"))
PY
fi

# standalone installer for the download page, with the release key built in
python3 - "$root/installer/install.sh" "$stage/packaging/release.pub.pem" "$dist/install.sh" <<'PY'
import sys
src, key, out = sys.argv[1:]
s = open(src).read()
line = 'BN_RELEASE_PUBKEY=""'
assert s.count(line) == 1
s = s.replace(line, 'BN_RELEASE_PUBKEY="' + open(key).read().strip() + '"')
open(out, "w").write(s)
PY
chmod 0755 "$dist/install.sh"
# and the uninstaller on its own, for when the installed copy is broken or gone
install -m 0755 "$root/installer/uninstall.sh" "$dist/uninstall.sh"

rm -rf "$dist/build"
log "done"
ls -l "$pkg" "$pkg.sig" >&2
echo "$pkg"
