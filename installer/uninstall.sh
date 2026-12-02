#!/usr/bin/env bash
# Removes Better Nginx.
#
# By default only the program goes: services, /opt/better-nginx and the command.
# Websites keep running: every nginx and PHP-FPM file the panel wrote stays where
# it is, and so do the panel data, settings and keys (a later install picks them up).
#
#   --remove-nginx-config   also take the Better Nginx folder and include hook out of
#                           nginx (saved to a tar.gz first; put back if nginx -t fails)
#   --purge                 also delete panel data, settings, keys, backups, logs and
#                           the betternginx user
#   --yes                   don't ask
#
# Also runs on its own (uninstall.sh from the release page), for an installation whose
# /opt/better-nginx is already broken or gone.
set -Eeuo pipefail

PREFIX=/opt/better-nginx
ETC=/etc/better-nginx
DATA=/var/lib/better-nginx
LOGDIR=/var/log/better-nginx
PANEL_USER=betternginx
UNITS=(better-nginx-worker better-nginx-scheduler better-nginx-panel better-nginx-agent)

remove_nginx=0 purge=0 yes=0
for a in "$@"; do
  case "$a" in
    --remove-nginx-config) remove_nginx=1 ;;
    --purge) purge=1 ;;
    --yes|-y) yes=1 ;;
    -h|--help) sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "unknown option $a" >&2; exit 2 ;;
  esac
done
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 1; }

# nothing of ours left: say so instead of "removing" things that aren't there
found=0
for p in "$PREFIX" "$ETC" "$DATA" "$LOGDIR" /usr/local/sbin/better-nginx /var/lib/better-nginx-acme; do
  [[ -e "$p" || -L "$p" ]] && found=1
done
for u in "${UNITS[@]}"; do [[ -e "/etc/systemd/system/$u.service" ]] && found=1; done
if [[ $found -eq 0 ]]; then
  echo "Better Nginx is not installed on this server (nothing found to remove)."
  exit 0
fi

STAMP="$(date -u +%Y%m%d-%H%M%S)"
report=()

# websites can point at certificates and the ACME webroot under our data dirs;
# deleting those would break nginx on its next reload
if [[ $purge -eq 1 && $remove_nginx -eq 0 ]] && command -v nginx >/dev/null; then
  if refs="$(nginx -T 2>/dev/null | grep -E "($DATA|/var/lib/better-nginx-acme)/" | sort -u | head -n 5)" && [[ -n "$refs" ]]; then
    echo "nginx config still uses files that --purge would delete:" >&2
    echo "$refs" >&2
    echo "Move those websites to other certificates first, or add --remove-nginx-config." >&2
    exit 1
  fi
fi
note() { report+=("$*"); echo "  $*"; }

echo "This removes Better Nginx from this server."
echo "  kept:    websites, nginx and PHP-FPM config$([[ $remove_nginx -eq 1 ]] && echo ' (except the Better Nginx folder and hook)')$([[ $purge -eq 0 ]] && echo ", $DATA, $ETC")"
[[ $purge -eq 1 ]] && echo "  deleted: $DATA (database, backups, certificates issued by the panel), $ETC (keys), $LOGDIR"
if [[ $yes -ne 1 ]]; then
  read -r -p "Continue? [y/N] " a; [[ "$a" == y || "$a" == yes ]] || exit 1
  if [[ $purge -eq 1 ]]; then
    read -r -p "Type purge to delete the data and keys for good: " a; [[ "$a" == purge ]] || exit 1
  fi
fi

# nginx first, while the agent's policy still says where things are
if [[ $remove_nginx -eq 1 ]]; then
  nginx_bin="$(command -v nginx || echo /usr/sbin/nginx)"
  conf="$(sed -n 's/.*"conf": "\([^"]*\)".*/\1/p' "$ETC/agent.json" 2>/dev/null | head -n1)"
  [[ -n "$conf" ]] || conf="$("$nginx_bin" -V 2>&1 | grep -o -- '--conf-path=[^ ]*' | cut -d= -f2)"
  confdir="$(dirname "${conf:-/etc/nginx/nginx.conf}")"
  managed="$confdir/better-nginx"
  mapfile -t hooks < <(grep -rlsx --include='*' '# Managed by Better Nginx. Loads the upstreams and websites created in the panel.' "$confdir" 2>/dev/null || true)
  if [[ -d "$managed" || ${#hooks[@]} -gt 0 ]]; then
    saved="/root/better-nginx-nginx-config-$STAMP.tar.gz"
    items=("${hooks[@]}"); [[ -d "$managed" ]] && items+=("$managed")
    tar -czf "$saved" -P "${items[@]}"
    chmod 0600 "$saved"
    rm -f "${hooks[@]}"; rm -rf "$managed"
    if "$nginx_bin" -t -c "${conf:-/etc/nginx/nginx.conf}" >/dev/null 2>&1; then
      systemctl reload nginx 2>/dev/null || "$nginx_bin" -s reload || true
      note "nginx: removed $managed and ${#hooks[@]} hook file(s), saved in $saved; nginx -t passed and nginx reloaded"
    else
      tar -xzf "$saved" -P
      note "nginx: NOT removed. Without the Better Nginx files nginx -t fails (another file includes them); put back as they were. Copy: $saved"
    fi
  else
    note "nginx: no Better Nginx folder or hook found in $confdir"
  fi
fi

for u in "${UNITS[@]}"; do
  systemctl disable --now "$u" >/dev/null 2>&1 || true
  rm -f "/etc/systemd/system/$u.service"
done
systemctl daemon-reload
note "services stopped and removed"

# only the rules the installer opened (--open-firewall) and wrote down; the panel port
# serves nothing any more
if [[ -f "$ETC/firewall" ]]; then
  while read -r fw port; do
    [[ "$port" =~ ^[0-9]+/tcp$ ]] || continue
    case "$fw" in
      ufw)
        if command -v ufw >/dev/null && ufw --force delete allow "$port" >/dev/null 2>&1; then note "firewall: ufw rule for $port removed"
        else note "firewall: could not remove the ufw rule for $port, check 'ufw status'"; fi ;;
      firewalld)
        if command -v firewall-cmd >/dev/null && firewall-cmd --permanent --remove-port="$port" >/dev/null 2>&1; then
          firewall-cmd --reload >/dev/null 2>&1 || true
          note "firewall: firewalld port $port closed"
        else note "firewall: could not close $port in firewalld, check 'firewall-cmd --list-ports'"; fi ;;
    esac
  done < "$ETC/firewall"
  rm -f "$ETC/firewall"
fi

rm -f /usr/local/sbin/better-nginx
rm -rf "$PREFIX"
note "program removed ($PREFIX)"

if [[ $purge -eq 1 ]]; then
  rm -rf "$DATA" "$ETC" "$LOGDIR" /var/lib/better-nginx-acme /run/better-nginx
  if getent passwd "$PANEL_USER" >/dev/null; then userdel "$PANEL_USER" 2>/dev/null || true; fi
  getent group "$PANEL_USER" >/dev/null && groupdel "$PANEL_USER" 2>/dev/null || true
  note "data, settings, keys, logs and the $PANEL_USER user deleted"
else
  note "kept: $DATA (database, backups), $ETC (keys, settings), $LOGDIR, user $PANEL_USER"
  note "      install again to use them, or run uninstall with --purge to delete them"
fi

printf '%s\n' "Better Nginx uninstall $STAMP" "${report[@]}" > "/root/better-nginx-uninstall-$STAMP.txt"
echo "Report: /root/better-nginx-uninstall-$STAMP.txt"
