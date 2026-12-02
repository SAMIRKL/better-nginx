#!/usr/bin/env bash
# Better Nginx installer.
#
#   sudo bash install.sh --package better-nginx-1.0.0-linux-amd64.tar.gz
#   sudo bash install.sh --url https://<your release host>/better-nginx-1.0.0-linux-amd64.tar.gz
#   sudo ./installer/install.sh            (from an unpacked release)
#
# Run `install.sh --help` for every option. It never installs, upgrades or
# replaces nginx or PHP on its own (nginx only with --install-nginx when there is
# none), never removes websites, and writes a report at the end.
set -Eeuo pipefail
umask 022

# release public key (PEM). scripts/build-release.sh fills this in for the copy of
# install.sh published next to the packages, so the package can be checked
# against a key that did not come out of the package itself.
BN_RELEASE_PUBKEY=""

PREFIX=/opt/better-nginx
ETC=/etc/better-nginx
DATA=/var/lib/better-nginx
PANEL_DATA=$DATA/panel
LOGDIR=/var/log/better-nginx
PANEL_USER=betternginx
UNITS=(better-nginx-agent better-nginx-panel better-nginx-worker better-nginx-scheduler)

opt_package="" opt_url="" opt_pubkey=""
opt_port=2087 opt_local_port=2089 opt_bind="0.0.0.0" opt_domain="" opt_no_direct=0
opt_cert="" opt_key=""
opt_admin="admin" opt_admin_pw_file=""
opt_nginx_bin="" opt_nginx_conf="" opt_install_nginx=0
opt_open_fw=0 opt_reinstall=0 opt_yes=0 opt_any_os=0

usage() {
  cat <<'EOF'
Better Nginx installer

Package (one of):
  --package FILE           release .tar.gz; FILE.sig must be next to it
  --url URL                download the release .tar.gz and its .sig over https
  (none)                   use the release this script was unpacked from
  --public-key FILE        release public key to check the signature with

Panel access:
  --port N                 direct HTTPS port (default 2087)
  --bind ADDR              address for the direct port (default 0.0.0.0)
  --domain NAME            also serve the panel on NAME through nginx (proxy to 127.0.0.1)
  --no-direct-port         with --domain: bind the direct port to 127.0.0.1 only
  --cert FILE --key FILE   certificate for the direct port (default: self-signed)
  --open-firewall          allow the port in ufw / firewalld if one is active

Nginx:
  --nginx-binary PATH      nginx binary, when it isn't in the usual places
  --nginx-conf PATH        main nginx.conf, when nginx -V doesn't point to it
  --install-nginx          install the distribution's nginx package when no nginx exists

Administrator:
  --admin-user NAME        login name (default admin)
  --admin-password-file F  read the password from F instead of generating one

Other:
  --reinstall              reinstall over an existing installation (keeps data and keys)
  --yes                    don't ask, answer yes
  --any-os                 try on a distribution that isn't supported
  -h, --help
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --package) opt_package="$2"; shift 2 ;;
    --url) opt_url="$2"; shift 2 ;;
    --public-key) opt_pubkey="$2"; shift 2 ;;
    --port) opt_port="$2"; shift 2 ;;
    --bind) opt_bind="$2"; shift 2 ;;
    --domain) opt_domain="${2,,}"; shift 2 ;;
    --no-direct-port) opt_no_direct=1; shift ;;
    --cert) opt_cert="$2"; shift 2 ;;
    --key) opt_key="$2"; shift 2 ;;
    --open-firewall) opt_open_fw=1; shift ;;
    --nginx-binary) opt_nginx_bin="$2"; shift 2 ;;
    --nginx-conf) opt_nginx_conf="$2"; shift 2 ;;
    --install-nginx) opt_install_nginx=1; shift ;;
    --admin-user) opt_admin="$2"; shift 2 ;;
    --admin-password-file) opt_admin_pw_file="$2"; shift 2 ;;
    --reinstall) opt_reinstall=1; shift ;;
    --yes|-y|--non-interactive) opt_yes=1; shift ;;
    --any-os) opt_any_os=1; shift ;;
    -h|--help) usage; exit 0 ;;
    *) echo "unknown option $1 (see --help)" >&2; exit 2 ;;
  esac
done

# ---------------------------------------------------------------- output / report

STAMP="$(date -u +%Y%m%d-%H%M%S)"
WORK="$(mktemp -d /tmp/better-nginx-install.XXXXXX)"
LOG="$WORK/install.log"
REPORT=()
WARNINGS=()
CURRENT_STAGE="start"
ADMIN_PASSWORD=""

if [[ -t 1 ]]; then B=$'\e[1m' G=$'\e[32m' Y=$'\e[33m' R=$'\e[31m' N=$'\e[0m'; else B="" G="" Y="" R="" N=""; fi
say()  { printf '%s\n' "$*" | tee -a "$LOG"; }
info() { printf '   %s\n' "$*" | tee -a "$LOG"; }
warn() { printf '   %s! %s%s\n' "$Y" "$*" "$N" | tee -a "$LOG"; WARNINGS+=("$*"); }
die()  { printf '\n%sx %s%s\n' "$R" "$*" "$N" | tee -a "$LOG" >&2; exit 1; }
note() { REPORT+=("$*"); }
stage() {
  CURRENT_STAGE="$1. $2"
  printf '\n%s[%2d/18] %s%s\n' "$B" "$1" "$2" "$N" | tee -a "$LOG"
}
# commands' own output goes to the log only
run() { "$@" >>"$LOG" 2>&1; }
confirm() {
  [[ $opt_yes -eq 1 ]] && return 0
  [[ -t 0 ]] || die "$1 Re-run with --yes to accept."
  local a; read -r -p "   $1 [y/N] " a
  [[ "$a" == y || "$a" == Y || "$a" == yes ]]
}

write_report() {
  local status="$1" dest="$LOGDIR/install-report-$STAMP.txt"
  [[ -d "$LOGDIR" ]] || dest="$WORK/install-report.txt"
  {
    echo "Better Nginx installation report"
    echo "date:    $(date -u '+%Y-%m-%d %H:%M:%S UTC')"
    echo "status:  $status"
    [[ "$status" != succeeded ]] && echo "stopped at: $CURRENT_STAGE"
    echo
    for line in "${REPORT[@]}"; do echo "$line"; done
    if [[ ${#WARNINGS[@]} -gt 0 ]]; then
      echo; echo "Warnings:"
      for w in "${WARNINGS[@]}"; do echo "  - $w"; done
    fi
    echo; echo "Full log: $LOGDIR/install-log-$STAMP.txt"
  } > "$dest"
  chmod 0600 "$dest"
  [[ -d "$LOGDIR" ]] && cp "$LOG" "$LOGDIR/install-log-$STAMP.txt" && chmod 0600 "$LOGDIR/install-log-$STAMP.txt"
  echo "$dest"
}

on_exit() {
  local code=$?
  if [[ $code -ne 0 ]]; then
    local r; r="$(write_report "failed" 2>/dev/null || true)"
    printf '\n%sInstallation stopped at "%s".%s\n' "$R" "$CURRENT_STAGE" "$N" >&2
    printf 'Nothing outside Better Nginx'"'"'s own folders was changed. Report: %s\n' "$r" >&2
    printf 'Last lines of the log:\n' >&2; tail -n 15 "$LOG" >&2 || true
  fi
  rm -rf "$WORK"
}
trap on_exit EXIT

# --------------------------------------------------------------------- helpers

ARCH=""
SRC=""       # unpacked release dir
VERSION=""
SIG_STATUS=""

# run artisan of the installed release as the panel user, with the units' env
artisan() {
  local envs=()
  while IFS= read -r line; do [[ "$line" =~ ^[A-Z_]+= ]] && envs+=("$line"); done < "$ETC/runtime.env"
  (cd "$PREFIX/current/backend" && runuser -u "$PANEL_USER" -- env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin HOME="$PANEL_DATA" "${envs[@]}" \
    "$PREFIX/current/bin/php" artisan "$@")
}

agent_call() {
  "$PREFIX/current/bin/better-nginx-agent" call -config "$ETC/agent.json" "$@"
}

port_in_use() { ss -ltnH "sport = :$1" 2>/dev/null | grep -q .; }

sig_field() { sed -n "s/^$1=//p" "$2" | head -n1; }

# checks FILE against FILE.sig with the release key; same statement the agent checks
verify_package() {
  local pkg="$1" key="$2" sig="$1.sig"
  [[ -f "$sig" ]] || die "signature file $sig not found (it is published next to the package)"
  [[ "$(sig_field format "$sig")" == bnrel1 ]] || die "$sig is not a Better Nginx signature"
  local v a s; v="$(sig_field version "$sig")"; a="$(sig_field arch "$sig")"; s="$(sig_field sha256 "$sig")"
  [[ "$(basename "$pkg")" == "better-nginx-$v-linux-$a.tar.gz" ]] || die "the signature is for $v/$a, the file is $(basename "$pkg")"
  [[ "$a" == "$ARCH" ]] || die "the package is for $a, this server is $ARCH"
  echo "$s  $pkg" | sha256sum -c --status || die "sha256 of $pkg doesn't match the signed one: the file is damaged or was changed"
  printf 'bnrel1\nversion=%s\narch=%s\nsha256=%s\n' "$v" "$a" "$s" > "$WORK/statement"
  sig_field signature "$sig" | base64 -d > "$WORK/sig.bin" 2>/dev/null || die "bad signature encoding"
  openssl pkeyutl -verify -pubin -inkey "$key" -rawin -in "$WORK/statement" -sigfile "$WORK/sig.bin" >>"$LOG" 2>&1 \
    || die "the signature of $pkg is not from the release key; refusing to install it"
  VERSION="$v"
}

unpack_package() {
  local pkg="$1" top="better-nginx-$VERSION"
  # list first: only plain files and dirs below the top folder
  local bad
  bad="$(tar -tvzf "$pkg" | awk -v top="$top" '
      { t = substr($1, 1, 1); n = $NF }
      t != "-" && t != "d" { print "type " t ": " n; next }
      n != top && n != top "/" && index(n, top "/") != 1 { print "outside: " n; next }
      n ~ /(^|\/)\.\.(\/|$)/ { print "dotdot: " n }' | head -n 5)"
  [[ -z "$bad" ]] || die "refusing the package, unexpected entries: $bad"
  tar -xzf "$pkg" -C "$WORK" --no-same-owner --no-same-permissions
  SRC="$WORK/$top"
}

# ======================================================================= stages

stage 1 "Operating system"
[[ -f /etc/os-release ]] || die "/etc/os-release not found"
# shellcheck disable=SC1091
. /etc/os-release
case "${ID:-}-${VERSION_ID:-}" in
  ubuntu-22.04|ubuntu-24.04|debian-12|debian-13) info "$PRETTY_NAME (supported)" ;;
  *)
    [[ $opt_any_os -eq 1 ]] || die "${PRETTY_NAME:-unknown} is not supported (Ubuntu 22.04/24.04, Debian 12/13). --any-os tries anyway."
    warn "${PRETTY_NAME:-unknown} is not a supported distribution, continuing because of --any-os" ;;
esac
case "$(uname -m)" in
  x86_64) ARCH=amd64 ;;
  aarch64|arm64) ARCH=arm64 ;;
  *) die "unsupported cpu $(uname -m)" ;;
esac
info "architecture $ARCH, kernel $(uname -r)"
note "System:      ${PRETTY_NAME:-?} ($ARCH)"

stage 2 "Dependencies"
need=()
for c in tar gzip openssl sha256sum base64 ss runuser getent useradd; do
  command -v "$c" >/dev/null || need+=("$c")
done
[[ -n "$opt_url" ]] && ! command -v curl >/dev/null && need+=(curl)
if [[ ${#need[@]} -gt 0 ]]; then
  declare -A pkgof=([tar]=tar [gzip]=gzip [openssl]=openssl [sha256sum]=coreutils [base64]=coreutils [ss]=iproute2 [runuser]=util-linux [getent]=libc-bin [useradd]=passwd [curl]=curl)
  pkgs=(); for c in "${need[@]}"; do pkgs+=("${pkgof[$c]}"); done
  info "missing: ${need[*]}"
  confirm "Install ${pkgs[*]} with apt-get (packages already installed are not upgraded)?" || die "missing tools: ${need[*]}"
  run apt-get update
  DEBIAN_FRONTEND=noninteractive run apt-get install -y --no-install-recommends --no-upgrade ca-certificates "${pkgs[@]}"
  note "Installed:   ${pkgs[*]} (apt)"
fi
ossl="$(openssl version | awk '{print $2}')"
[[ "${ossl%%.*}" -ge 3 ]] || die "openssl $ossl is too old to check Ed25519 signatures (3.0 or newer needed)"
info "all present (openssl $ossl)"

stage 3 "Permissions and existing installation"
[[ $EUID -eq 0 ]] || die "run as root (sudo bash install.sh ...)"
[[ -d /run/systemd/system ]] || die "systemd is not running; Better Nginx runs its services with systemd"
mode="fresh"
if [[ -e "$PREFIX/current" || -f /etc/systemd/system/better-nginx-agent.service ]]; then
  mode="reinstall"
  [[ $opt_reinstall -eq 1 ]] || die "Better Nginx is already installed ($(cat "$PREFIX/current/backend/VERSION" 2>/dev/null || echo unknown)). Use 'better-nginx update' to update it, or --reinstall to install over it (data and keys are kept)."
  info "existing installation, reinstalling over it (data, database and keys are kept)"
elif [[ -f "$ETC/panel.env" || -f "$PANEL_DATA/database.sqlite" ]]; then
  mode="restore"
  info "data of an earlier installation found, it will be used again (database, keys, settings)"
fi
note "Mode:        $mode"
for d in /opt /var/lib; do
  free_mb=$(df -Pm "$d" | awk 'NR==2 {print $4}')
  [[ "$free_mb" -ge 800 ]] || die "$d has ${free_mb} MB free, at least 800 MB are needed"
done
info "running as root, systemd present, enough disk space"

stage 4 "Existing nginx"
nginx_bin="$opt_nginx_bin"
if [[ -z "$nginx_bin" ]]; then
  for c in "$(command -v nginx 2>/dev/null || true)" /usr/sbin/nginx /usr/local/nginx/sbin/nginx /usr/local/sbin/nginx /usr/local/openresty/nginx/sbin/nginx; do
    [[ -n "$c" && -x "$c" ]] && { nginx_bin="$c"; break; }
  done
fi
if [[ -z "$nginx_bin" && $opt_install_nginx -eq 1 ]]; then
  info "no nginx found, installing the distribution package (--install-nginx)"
  run apt-get update
  DEBIAN_FRONTEND=noninteractive run apt-get install -y nginx
  nginx_bin=/usr/sbin/nginx
  note "Installed:   nginx from the distribution (asked with --install-nginx)"
fi
nginx_conf="$opt_nginx_conf"
if [[ -n "$nginx_bin" ]]; then
  [[ -x "$nginx_bin" ]] || die "$nginx_bin is not executable"
  nginx_v="$("$nginx_bin" -V 2>&1 || true)"
  nginx_version="$(sed -n 's/.*nginx version: //p' <<<"$nginx_v" | head -n1)"
  [[ -z "$nginx_conf" ]] && nginx_conf="$(grep -o -- '--conf-path=[^ ]*' <<<"$nginx_v" | cut -d= -f2 || true)"
  [[ -z "$nginx_conf" ]] && nginx_conf="$(dirname "$(dirname "$nginx_bin")")/conf/nginx.conf"
  [[ -f "$nginx_conf" ]] || die "nginx config $nginx_conf not found; pass --nginx-conf"
  info "$nginx_version at $nginx_bin, config $nginx_conf"
  if "$nginx_bin" -t -c "$nginx_conf" >>"$LOG" 2>&1; then
    info "current config passes nginx -t"
  else
    warn "the current nginx config does not pass nginx -t. Better Nginx won't deploy changes until it does; nothing was changed."
  fi
  note "Nginx:       $nginx_version, $nginx_bin, $nginx_conf (left as it is)"
else
  nginx_version=""
  warn "nginx is not installed. Better Nginx manages an existing nginx; install it (apt-get install nginx, or --install-nginx) and run discovery in the panel."
  note "Nginx:       not installed"
  [[ -z "$opt_domain" ]] || die "--domain needs nginx"
fi

stage 5 "Existing PHP"
php_found=()
for f in /usr/sbin/php-fpm* /usr/sbin/php*-fpm /opt/remi/*/root/usr/sbin/php-fpm; do
  [[ -x "$f" ]] || continue
  v="$("$f" -v 2>/dev/null | head -n1 | awk '{print $2}')"
  php_found+=("$f ($v)")
done
if [[ ${#php_found[@]} -gt 0 ]]; then
  for p in "${php_found[@]}"; do info "php-fpm $p"; done
  note "PHP-FPM:     ${php_found[*]} (left as they are)"
else
  info "no php-fpm found (only needed for PHP websites)"
  note "PHP-FPM:     none"
fi

stage 6 "Existing SSL certificates"
le=0; [[ -d /etc/letsencrypt/live ]] && le="$(find /etc/letsencrypt/live -mindepth 1 -maxdepth 1 -type d | wc -l)"
ngx_certs=0
if [[ -n "$nginx_bin" ]]; then
  ngx_certs="$("$nginx_bin" -T -c "$nginx_conf" 2>/dev/null | grep -cE '^\s*ssl_certificate\s' || true)"
fi
info "Let's Encrypt lineages: $le, ssl_certificate lines in nginx: $ngx_certs"
note "SSL:         $le Let's Encrypt lineage(s), $ngx_certs ssl_certificate line(s) (imported read-only by discovery)"

stage 7 "Existing services"
svc="$(systemctl list-units --type=service --all --no-legend --plain 'nginx*' 'php*fpm*' 'openresty*' 'angie*' 2>/dev/null | awk '{print $1 " " $4}' || true)"
if [[ -n "$svc" ]]; then
  while read -r u s; do info "$u: $s"; done <<<"$svc"
  note "Services:    $(tr '\n' ' ' <<<"$svc")"
else
  info "no nginx or php-fpm units"
fi
port_in_use "$opt_local_port" && [[ $mode != reinstall ]] && die "port $opt_local_port (panel, loopback) is already in use"
if port_in_use "$opt_port" && [[ $mode != reinstall ]]; then
  die "port $opt_port is already in use; pick another with --port"
fi

stage 8 "Capabilities"
if [[ -n "$nginx_bin" ]]; then
  caps=()
  for m in http_ssl_module http_v2_module http_v3_module http_stub_status_module http_realip_module http_auth_request_module stream; do
    grep -q -- "--with-$m" <<<"$nginx_v" && caps+=("${m%_module}")
  done
  info "${caps[*]:-none of the optional modules}"
  note "Modules:     ${caps[*]:-none} (the panel only offers what the build has)"
else
  info "skipped, no nginx"
fi

stage 9 "Runtime"
if [[ -n "$opt_package" || -n "$opt_url" ]]; then
  key="$opt_pubkey"
  if [[ -z "$key" && -n "$BN_RELEASE_PUBKEY" ]]; then key="$WORK/release.pub.pem"; printf '%s\n' "$BN_RELEASE_PUBKEY" > "$key"; fi
  [[ -z "$key" && -f "$ETC/release.pub.pem" ]] && key="$ETC/release.pub.pem"
  [[ -n "$key" ]] || die "no release key to check the package with; pass --public-key"
  if [[ -n "$opt_url" ]]; then
    [[ "$opt_url" == https://* ]] || die "--url must be https"
    opt_package="$WORK/$(basename "$opt_url")"
    info "downloading $opt_url"
    curl -fsSL --proto '=https' --tlsv1.2 -o "$opt_package" "$opt_url" || die "download failed"
    curl -fsSL --proto '=https' --tlsv1.2 -o "$opt_package.sig" "$opt_url.sig" || die "download of the signature failed"
  fi
  [[ -f "$opt_package" ]] || die "$opt_package not found"
  verify_package "$opt_package" "$key"
  SIG_STATUS="verified with $(openssl pkey -pubin -in "$key" -outform DER 2>/dev/null | sha256sum | cut -c1-16)…"
  unpack_package "$opt_package"
else
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
  [[ -f "$here/release.json" ]] || die "not inside an unpacked release; pass --package or --url"
  SRC="$here"
  VERSION="$(cat "$SRC/backend/VERSION")"
  SIG_STATUS="not checked (installed from the unpacked folder $SRC)"
  warn "installing from an unpacked folder: the package signature was not checked by this script"
fi
grep -q "\"arch\": \"$ARCH\"" "$SRC/release.json" || die "this release is not for $ARCH"
info "Better Nginx $VERSION, signature: $SIG_STATUS"
note "Release:     $VERSION, signature $SIG_STATUS"

# panel user first, files below are owned by it
if ! getent passwd "$PANEL_USER" >/dev/null; then
  useradd --system --home-dir "$PANEL_DATA" --no-create-home --shell /usr/sbin/nologin --user-group "$PANEL_USER"
  info "created system user $PANEL_USER (no shell, no sudo)"
fi

if [[ $mode == reinstall ]]; then
  for u in better-nginx-worker better-nginx-scheduler better-nginx-panel; do run systemctl stop "$u" || true; done
fi
rel="$PREFIX/releases/$VERSION"
mkdir -p "$PREFIX/releases"
if [[ -e "$rel" ]]; then
  mv "$rel" "$PREFIX/releases/.replaced-$VERSION-$STAMP"
  note "Previous:    files of $VERSION moved to $PREFIX/releases/.replaced-$VERSION-$STAMP"
fi
cp -a "$SRC" "$rel.partial"
chown -R root:root "$rel.partial"
chmod -R go-w "$rel.partial"
mv "$rel.partial" "$rel"
"$rel/bin/frankenphp" version >>"$LOG" 2>&1 || die "the bundled FrankenPHP does not run on this system"
info "FrankenPHP $("$rel/bin/frankenphp" version | awk '{print $2 " (PHP " $4 ")"}')"
ln -sfn "releases/$VERSION" "$PREFIX/current.new" && mv -Tf "$PREFIX/current.new" "$PREFIX/current"

stage 10 "Laravel"
install -d -m 0755 -o root -g root "$ETC"
install -d -m 0750 -o root -g "$PANEL_USER" "$DATA"
install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DATA" "$PANEL_DATA/cache" "$PANEL_DATA/caddy" \
  "$PANEL_DATA/storage" "$PANEL_DATA/storage/app" "$PANEL_DATA/storage/app/private" "$PANEL_DATA/storage/framework" \
  "$PANEL_DATA/storage/framework/cache" "$PANEL_DATA/storage/framework/sessions" "$PANEL_DATA/storage/framework/views" \
  "$PANEL_DATA/storage/logs"
install -d -m 2770 -o root -g "$PANEL_USER" "$DATA/panel-export" "$DATA/updates/incoming"
chmod 0755 "$DATA/updates"
install -d -m 0750 -o root -g "$PANEL_USER" "$LOGDIR"
install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$LOGDIR/panel"

host="$(hostname -f 2>/dev/null || hostname)"
ip="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<NF;i++) if ($i=="src") print $(i+1)}' | head -n1)"
[[ $opt_no_direct -eq 1 ]] && { [[ -n "$opt_domain" ]] || die "--no-direct-port needs --domain"; opt_bind=127.0.0.1; }
if [[ -n "$opt_domain" ]]; then app_url="https://$opt_domain"; else app_url="https://${ip:-$host}:$opt_port"; fi

cat > "$ETC/runtime.env" <<EOF
# Written by the installer. Loaded by the better-nginx-* units and by the agent
# when it runs artisan during updates. KEY=VALUE only, no quotes.
LARAVEL_STORAGE_PATH=$PANEL_DATA/storage
APP_CONFIG_CACHE=$PANEL_DATA/cache/config.php
APP_ROUTES_CACHE=$PANEL_DATA/cache/routes.php
APP_SERVICES_CACHE=$PANEL_DATA/cache/services.php
APP_PACKAGES_CACHE=$PANEL_DATA/cache/packages.php
APP_EVENTS_CACHE=$PANEL_DATA/cache/events.php
DB_DATABASE=$PANEL_DATA/database.sqlite
PHP_BINARY=$PREFIX/current/bin/php
PHP_INI_SCAN_DIR=$PREFIX/current/packaging/php
XDG_CONFIG_HOME=$PANEL_DATA/caddy
XDG_DATA_HOME=$PANEL_DATA/caddy
BN_PANEL_PORT=$opt_port
BN_PANEL_BIND=$opt_bind
BN_PANEL_LOCAL_PORT=$opt_local_port
BN_PANEL_CERT=$ETC/tls/panel.crt
BN_PANEL_KEY=$ETC/tls/panel.key
EOF
chmod 0644 "$ETC/runtime.env"

if [[ -f "$ETC/panel.env" ]]; then
  info "keeping $ETC/panel.env (APP_KEY decrypts stored DNS tokens)"
  sed -i "s#^APP_URL=.*#APP_URL=$app_url#; s#^BN_PANEL_PORT=.*#BN_PANEL_PORT=$opt_port#" "$ETC/panel.env"
else
  (umask 027; cat > "$ETC/panel.env" <<EOF
# Better Nginx panel settings (Laravel .env). Written by the installer.
APP_NAME="Better Nginx"
APP_ENV=production
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=false
APP_URL=$app_url
APP_LOCALE=en
APP_FALLBACK_LOCALE=en

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=14

DB_CONNECTION=sqlite
DB_DATABASE=$PANEL_DATA/database.sqlite

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
QUEUE_CONNECTION=database
CACHE_STORE=database
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
MAIL_MAILER=log

BN_AGENT_SOCKET=/run/better-nginx/agent.sock
BN_AGENT_KEY_FILE=$ETC/agent.key
BN_DATA_DIR=$DATA
BN_PANEL_EXPORT_DIR=$DATA/panel-export
BN_PANEL_PORT=$opt_port
BN_PANEL_INTERNAL_PORT=$opt_local_port
# where the panel looks for new versions: empty = official GitHub releases,
# off = never look (upload packages by hand), or the https URL of your own latest.json
BN_UPDATE_FEED_URL=
EOF
  )
fi
chown root:"$PANEL_USER" "$ETC/panel.env"; chmod 0640 "$ETC/panel.env"
ln -sfn "$ETC/panel.env" "$rel/backend/.env"
install -m 0644 "$rel/packaging/Caddyfile" "$ETC/Caddyfile"
info "settings in $ETC (panel.env 0640 root:$PANEL_USER)"

stage 11 "Frontend"
[[ -f "$rel/backend/public/app/index.html" ]] || die "the release has no built frontend (backend/public/app)"
info "built SPA present ($(find "$rel/backend/public/app" -type f | wc -l) files)"

stage 12 "SQLite database"
db="$PANEL_DATA/database.sqlite"
if [[ -f "$db" ]]; then
  cp -a "$db" "$db.before-$mode-$STAMP"
  info "existing database kept, copy in $db.before-$mode-$STAMP"
  note "Database:    kept, copy before this run: $db.before-$mode-$STAMP"
else
  install -m 0640 -o "$PANEL_USER" -g "$PANEL_USER" /dev/null "$db"
  note "Database:    $db (new)"
fi
# cached config holds the paths of the release it was built in; build it again
rm -f "$PANEL_DATA"/cache/*.php
artisan migrate --force --no-interaction >>"$LOG" 2>&1 || die "database migrations failed"
artisan optimize >>"$LOG" 2>&1 || die "artisan optimize failed"
info "migrations ran, caches built"

stage 13 "Agent"
install -d -m 0755 "$ETC/tls"
if [[ ! -f "$ETC/agent.key" ]]; then
  "$rel/bin/better-nginx-agent" keygen -out "$ETC/agent.key" -group "$PANEL_USER" >>"$LOG"
fi
chown root:"$PANEL_USER" "$ETC/agent.key"; chmod 0640 "$ETC/agent.key"
if [[ ! -f "$ETC/backup.key" ]]; then
  (umask 077; openssl rand -hex 32 > "$ETC/backup.key")
  note "Backup key:  $ETC/backup.key (new). Keep a copy somewhere else: backups can't be decrypted without it."
fi
chown root:root "$ETC/backup.key"; chmod 0600 "$ETC/backup.key"
install -m 0644 -o root -g root "$rel/packaging/release.pub.pem" "$ETC/release.pub.pem.new"
if [[ -f "$ETC/release.pub.pem" ]] && ! cmp -s "$ETC/release.pub.pem" "$ETC/release.pub.pem.new"; then
  warn "the release key in this package differs from $ETC/release.pub.pem; keeping the installed key"
  rm -f "$ETC/release.pub.pem.new"
else
  mv -f "$ETC/release.pub.pem.new" "$ETC/release.pub.pem"
fi
if [[ ! -f "$ETC/agent.json" ]]; then
  ngx_json=""
  if [[ -n "$opt_nginx_bin" || -n "$opt_nginx_conf" ]]; then
    ngx_json=$(printf ',\n  "nginx": {"binary": "%s", "conf": "%s"}' "$opt_nginx_bin" "$opt_nginx_conf")
  fi
  (umask 077; cat > "$ETC/agent.json" <<EOF
{
  "allowed_users": ["$PANEL_USER"],
  "data_dir": "$DATA",
  "panel_export_dir": "$DATA/panel-export",
  "install_dir": "$PREFIX",
  "panel_user": "$PANEL_USER",
  "runtime_env": "$ETC/runtime.env",
  "panel_env": "$ETC/panel.env",
  "panel_health_url": "http://127.0.0.1:$opt_local_port/up",
  "update_public_key": "$ETC/release.pub.pem"$ngx_json
}
EOF
  )
fi
chown root:root "$ETC/agent.json"; chmod 0600 "$ETC/agent.json"
info "policy $ETC/agent.json (0600 root), key $ETC/agent.key (0640 root:$PANEL_USER)"

stage 14 "Systemd services"
for u in "${UNITS[@]}"; do
  install -m 0644 "$rel/packaging/systemd/$u.service" "/etc/systemd/system/$u.service"
done
run systemctl daemon-reload
run systemctl enable "${UNITS[@]}"
ln -sfn "$PREFIX/current/installer/better-nginx" /usr/local/sbin/better-nginx
info "${UNITS[*]} enabled; admin command: better-nginx"

stage 15 "Permissions"
# the panel user may write only its own data, the export dir and the update inbox
chown -R "$PANEL_USER":"$PANEL_USER" "$PANEL_DATA" "$LOGDIR/panel"
find "$PANEL_DATA" -type d -exec chmod 0750 {} + ; find "$PANEL_DATA" -type f -exec chmod 0640 {} +
chown root:"$PANEL_USER" "$DATA/panel-export" "$DATA/updates/incoming"; chmod 2770 "$DATA/panel-export" "$DATA/updates/incoming"
if find "$PREFIX" -perm -o+w ! -type l | grep -q .; then die "world writable files under $PREFIX"; fi
id -nG "$PANEL_USER" | grep -qw sudo && warn "$PANEL_USER is in the sudo group; it shouldn't be"
info "$PREFIX root owned and read-only for $PANEL_USER, data $PANEL_DATA owned by $PANEL_USER"

stage 16 "Network access"
if [[ -n "$opt_cert" ]]; then
  [[ -f "$opt_cert" && -f "$opt_key" ]] || die "--cert and --key must both be files"
  openssl x509 -in "$opt_cert" -noout >>"$LOG" 2>&1 || die "$opt_cert is not a certificate"
  [[ "$(openssl x509 -in "$opt_cert" -noout -pubkey | sha256sum)" == "$(openssl pkey -in "$opt_key" -pubout | sha256sum)" ]] \
    || die "$opt_key does not belong to $opt_cert"
  install -m 0644 "$opt_cert" "$ETC/tls/panel.crt"
  install -m 0640 -g "$PANEL_USER" "$opt_key" "$ETC/tls/panel.key"
  note "Panel TLS:   your certificate ($opt_cert)"
elif [[ ! -f "$ETC/tls/panel.crt" ]]; then
  san="DNS:$host,DNS:localhost,IP:127.0.0.1"
  [[ -n "$ip" ]] && san="$san,IP:$ip"
  [[ -n "$opt_domain" ]] && san="$san,DNS:$opt_domain"
  (umask 027; openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 825 \
    -subj "/CN=$host/O=Better Nginx panel" -addext "subjectAltName=$san" \
    -keyout "$ETC/tls/panel.key" -out "$ETC/tls/panel.crt" >>"$LOG" 2>&1)
  chgrp "$PANEL_USER" "$ETC/tls/panel.key"; chmod 0640 "$ETC/tls/panel.key"; chmod 0644 "$ETC/tls/panel.crt"
  note "Panel TLS:   self-signed, $(openssl x509 -in "$ETC/tls/panel.crt" -noout -fingerprint -sha256 | cut -d= -f2)"
  note "             (the browser warns once; compare this fingerprint before accepting it)"
fi

run systemctl restart better-nginx-agent
for _ in $(seq 1 30); do [[ -S /run/better-nginx/agent.sock ]] && break; sleep 1; done
[[ -S /run/better-nginx/agent.sock ]] || die "the agent did not start (journalctl -u better-nginx-agent)"
for u in better-nginx-panel better-nginx-worker better-nginx-scheduler; do run systemctl restart "$u"; done

fw=""
if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then fw=ufw
elif command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then fw=firewalld; fi
if [[ $opt_no_direct -eq 1 ]]; then
  info "direct port $opt_port listens on 127.0.0.1 only (--no-direct-port)"
elif [[ -n "$fw" && $opt_open_fw -eq 1 ]]; then
  if [[ $fw == ufw ]]; then run ufw allow "$opt_port/tcp" comment "Better Nginx panel"
  else run firewall-cmd --permanent --add-port="$opt_port/tcp"; run firewall-cmd --reload; fi
  # remembered so the uninstaller closes exactly the rules we opened and nothing the
  # admin opened; one line per rule, a reinstall on another port adds a line
  rule="$fw $opt_port/tcp"
  grep -qxF "$rule" "$ETC/firewall" 2>/dev/null || printf '%s\n' "$rule" >> "$ETC/firewall"
  chmod 0644 "$ETC/firewall"
  note "Firewall:    $fw now allows $opt_port/tcp"
elif [[ -n "$fw" ]]; then
  warn "$fw is active and was not changed; allow $opt_port/tcp to reach the panel (or re-run with --open-firewall)"
fi

stage 17 "Administrator"
if [[ -n "$opt_admin_pw_file" ]]; then
  ADMIN_PASSWORD="$(head -n1 "$opt_admin_pw_file")"
else
  ADMIN_PASSWORD="$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-20)"
fi
out="$(printf '%s\n' "$ADMIN_PASSWORD" | artisan bn:admin "$opt_admin" --password-stdin --if-none 2>&1)" || die "creating the administrator failed: $out"
echo "$out" >>"$LOG"
if grep -q "already exists" <<<"$out"; then
  ADMIN_PASSWORD=""
  info "an administrator already exists, kept (reset it with: better-nginx reset-password <user>)"
else
  info "administrator $opt_admin created"
  note "Admin:       $opt_admin (password shown once at the end of the install, not stored)"
fi

stage 18 "Verification"
ok=1
for u in "${UNITS[@]}"; do
  st=""
  for _ in $(seq 1 20); do st="$(systemctl is-active "$u" || true)"; [[ $st == active ]] && break; sleep 1; done
  if [[ $st == active ]]; then info "$u active"; else warn "$u is $st"; ok=0; fi
done
code=""
for _ in $(seq 1 30); do
  code="$(curl -sk -o /dev/null -w '%{http_code}' "https://127.0.0.1:$opt_port/up" 2>/dev/null || true)"
  [[ $code == 200 ]] && break; sleep 1
done
if [[ $code == 200 ]]; then info "panel answers on https://127.0.0.1:$opt_port"; else warn "panel on $opt_port returned '${code:-nothing}'"; ok=0; fi
if agent_call agent.info >>"$LOG" 2>&1; then info "agent answers on its socket"; else warn "agent did not answer"; ok=0; fi

info "running discovery (read only)"
if disc="$(artisan bn:setup discover 2>>"$LOG")"; then
  echo "$disc" >>"$LOG"
  info "discovery: $(sed -n 's/.*"status":"\([a-z]*\)".*/\1/p' <<<"$disc")"
  note "Discovery:   $disc"
else
  warn "discovery did not finish; run it from the Discovery page (details in the log)"
fi

if [[ -n "$opt_domain" ]]; then
  if out="$(artisan bn:setup panel-domain "$opt_domain" 2>&1)"; then
    info "$out"; note "Domain:      $opt_domain -> 127.0.0.1:$opt_local_port (a website in the panel; issue its certificate on the SSL page)"
  else
    warn "panel domain not set up: $out"
  fi
fi
[[ $ok -eq 1 ]] || die "verification failed (see the warnings above)"

note ""
note "Access:      https://${ip:-$host}:$opt_port$([[ $opt_no_direct -eq 1 ]] && echo ' (loopback only)')"
[[ -n "$opt_domain" ]] && note "             http://$opt_domain (https after its certificate is issued)"
note "Files:       program $PREFIX, settings $ETC, data $DATA, logs $LOGDIR"
note "Commands:    better-nginx status | update | rollback | reset-password | uninstall"
report="$(write_report succeeded)"

printf '\n%sBetter Nginx %s is installed.%s\n\n' "$G$B" "$VERSION" "$N"
printf '  Panel:     https://%s:%s\n' "${ip:-$host}" "$opt_port"
[[ -n "$opt_domain" ]] && printf '  Domain:    http://%s\n' "$opt_domain"
if [[ -n "$ADMIN_PASSWORD" ]]; then
  printf '  Login:     %s\n  Password:  %s\n' "$opt_admin" "$ADMIN_PASSWORD"
  printf '             (shown only now; change it after the first login)\n'
fi
printf '  Report:    %s\n\n' "$report"
