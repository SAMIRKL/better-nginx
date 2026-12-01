#!/usr/bin/env bash
# Downloads the pinned FrankenPHP static binary into .cache/frankenphp/ and checks
# its sha256. The release build and the installer tests use it from there.
#
#   scripts/fetch-frankenphp.sh [amd64|arm64]
#
# To move to a newer FrankenPHP, change the version and both sums together, from
# the "digest" of the assets on https://github.com/php/frankenphp/releases.
set -euo pipefail

FRANKENPHP_VERSION="v1.13.5"
declare -A ASSET=([amd64]="frankenphp-linux-x86_64" [arm64]="frankenphp-linux-aarch64")
declare -A SHA256=(
  [amd64]="1eac8bbaca19c6ffd751baba70a2390eaa826484a57db9cc46439662b68ea952"
  [arm64]="3f726a3946434cf3a86f110321ebfc6577ed90f1baba6d753dbd3180ce6b3abe"
)

arch="${1:-amd64}"
[[ -n "${ASSET[$arch]:-}" ]] || { echo "unknown arch $arch (amd64 or arm64)" >&2; exit 1; }

root="$(cd "$(dirname "$0")/.." && pwd)"
dir="$root/.cache/frankenphp/$FRANKENPHP_VERSION"
out="$dir/frankenphp-$arch"
mkdir -p "$dir"

check() { echo "${SHA256[$arch]}  $1" | sha256sum -c --status; }

if [[ -f "$out" ]] && check "$out"; then
  echo "$out"
  exit 0
fi

url="https://github.com/php/frankenphp/releases/download/$FRANKENPHP_VERSION/${ASSET[$arch]}"
echo "downloading $url" >&2
curl -fL --proto '=https' --tlsv1.2 --retry 3 -o "$out.part" "$url"
if ! check "$out.part"; then
  rm -f "$out.part"
  echo "sha256 mismatch for $url, not using it" >&2
  exit 1
fi
chmod 0755 "$out.part"
mv "$out.part" "$out"
echo "$out"
