#!/usr/bin/env bash
# Runs inside the test container. scripts/installer-test.sh calls one step at a time.
set -uo pipefail
fails=0
pass() { echo "  ok   $*"; }
fail() { echo "  FAIL $*"; fails=$((fails + 1)); }
check() {
  local d="$1" out; shift
  if out="$("$@" 2>&1)"; then pass "$d"; else fail "$d"; [[ -n "$out" ]] && tail -n 5 <<<"$out" | sed 's/^/         /'; fi
}
# what was on the server before; the panel's own folder and include hook only appear
# once a website is created in the panel (domain mode)
fingerprint() { find /etc/nginx /etc/php /var/www -type f ! -path '/etc/nginx/better-nginx/*' ! -name 'zz-better-nginx*' -exec sha256sum {} + | sort; }

PANEL=https://127.0.0.1:2087
JAR=/root/cookies
login() {
  rm -f $JAR
  curl -sk -c $JAR -b $JAR -o /dev/null -H "Referer: $PANEL/" "$PANEL/sanctum/csrf-cookie"
  local x; x="$(awk '$6 == "XSRF-TOKEN" {print $7}' $JAR)"; x="$(printf '%b' "${x//%/\\x}")"
  curl -sk -c $JAR -b $JAR -o /root/login.json -w '%{http_code}' -H "Origin: $PANEL" -H "Referer: $PANEL/" \
    -H "X-XSRF-TOKEN: $x" -H 'Accept: application/json' -H 'Content-Type: application/json' \
    -d "{\"username\":\"admin\",\"password\":\"$(cat /root/pw)\"}" "$PANEL/api/v1/auth/login"
}
api() { curl -sk -b $JAR -H "Referer: $PANEL/" -H 'Accept: application/json' "$PANEL/api/v1/$1"; }
# the session survives updates; logging in every time would hit the login rate limit
session() {
  [[ -f $JAR && "$(curl -sk -b $JAR -o /dev/null -w '%{http_code}' -H "Referer: $PANEL/" -H 'Accept: application/json' "$PANEL/api/v1/auth/me")" == 200 ]] || [[ "$(login)" == 200 ]]
}
xsrf() { local x; x="$(awk '$6 == "XSRF-TOKEN" {print $7}' $JAR)"; printf '%b' "${x//%/\\x}"; }
post() { curl -sk -b $JAR -c $JAR -H "Referer: $PANEL/" -H "Origin: $PANEL" -H 'Accept: application/json' -H "X-XSRF-TOKEN: $(xsrf)" "$@"; }
# waits for the agent's update state to leave "running"; the panel is down for part of it
wait_state() {
  local kind="$1" st=""
  for _ in $(seq 1 120); do
    st="$(api updates 2>/dev/null | grep -o "\"state\":{\"id\":\"[^\"]*\",\"kind\":\"$kind\",\"status\":\"[a-z]*\"" | sed 's/.*"status":"//; s/"$//')"
    [[ -n "$st" && "$st" != running ]] && break
    sleep 2
  done
  [[ "$st" == succeeded ]] || { echo "last answer:"; api updates | head -c 600; echo; }
  echo "$st"
}
reports_version() { session && api system/health | grep -q "\"version\":\"$1\""; }
artisan() {
  local envs=()
  while IFS= read -r line; do [[ "$line" =~ ^[A-Z_]+= ]] && envs+=("$line"); done < /etc/better-nginx/runtime.env
  (cd /opt/better-nginx/current/backend && runuser -u betternginx -- env -i PATH=/usr/bin:/bin HOME=/tmp "${envs[@]}" /opt/better-nginx/current/bin/php artisan "$@")
}
legacy_ok() { [[ "$(curl -s -H 'Host: legacy.test' http://127.0.0.1/)" == *"legacy site"* ]] && [[ "$(curl -s -H 'Host: legacy.test' http://127.0.0.1/info.php)" == *"php ok"* ]]; }

case "$1" in
  prepare)
    # an existing site with php, like on a server that is already in use
    mkdir -p /var/www/legacy
    echo '<h1>legacy site</h1>' > /var/www/legacy/index.html
    echo '<?php echo "php ok";' > /var/www/legacy/info.php
    sock="$(ls /run/php/php*-fpm.sock 2>/dev/null | head -n1)"; [[ -n "$sock" ]] || sock="/run/php/$(ls /etc/php)-fpm.sock"
    cat > /etc/nginx/sites-available/legacy.test <<NGX
server {
    listen 80;
    server_name legacy.test;
    root /var/www/legacy;
    index index.html;
    location ~ \.php\$ { include snippets/fastcgi-php.conf; fastcgi_pass unix:$sock; }
}
NGX
    ln -sf /etc/nginx/sites-available/legacy.test /etc/nginx/sites-enabled/legacy.test
    systemctl restart "php$(ls /etc/php)-fpm" nginx
    printf 'installer-test-%s\n' "$(openssl rand -hex 6)" > /root/pw
    fingerprint > /root/before.txt
    check "legacy site served before install" legacy_ok ;;

  installed)
    for u in better-nginx-agent better-nginx-panel better-nginx-worker better-nginx-scheduler; do
      check "$u active" test "$(systemctl is-active $u)" = active
    done
    check "panel /up on 2087" test "$(curl -sk -o /dev/null -w '%{http_code}' $PANEL/up)" = 200
    check "SPA served for /updates" sh -c "curl -sk $PANEL/updates | grep -q '<div id=\"app\"'"
    check "loopback port only on 127.0.0.1" sh -c "ss -ltnH 'sport = :2089' | grep -q '127.0.0.1:2089' && ! ss -ltnH 'sport = :2089' | grep -qv '127.0.0.1:2089'"
    check "panel runs as betternginx" test "$(ps -o user= -p "$(systemctl show -p MainPID --value better-nginx-panel)")" = betternginx
    check "agent runs as root" test "$(ps -o user= -p "$(systemctl show -p MainPID --value better-nginx-agent)")" = root
    check "agent.json 600 root" test "$(stat -c '%a %U' /etc/better-nginx/agent.json)" = "600 root"
    check "backup.key 600 root" test "$(stat -c '%a %U' /etc/better-nginx/backup.key)" = "600 root"
    check "agent.key 640 root:betternginx" test "$(stat -c '%a %U:%G' /etc/better-nginx/agent.key)" = "640 root:betternginx"
    check "panel user can't read the policy" bash -c '! runuser -u betternginx -- cat /etc/better-nginx/agent.json'
    check "panel user can't read the backup key" bash -c '! runuser -u betternginx -- cat /etc/better-nginx/backup.key'
    check "panel user can't write the program" bash -c '! runuser -u betternginx -- touch /opt/better-nginx/current/backend/x'
    check "debug off" grep -q '^APP_DEBUG=false' /etc/better-nginx/panel.env
    check "install report written" ls /var/log/better-nginx/install-report-*.txt
    check "nginx, php and websites untouched" diff <(fingerprint) /root/before.txt
    check "legacy site still served" legacy_ok
    check "login" test "$(login)" = 200
    check "dashboard answers" sh -c "curl -sk -b $JAR -H 'Referer: $PANEL/' -H 'Accept: application/json' $PANEL/api/v1/dashboard | grep -q '\"nginx\"'"
    check "discovery found nginx and legacy.test" sh -c "curl -sk -b $JAR -H 'Referer: $PANEL/' -H 'Accept: application/json' $PANEL/api/v1/discovery/servers | grep -q legacy.test"
    check "api refuses a foreign origin" test "$(curl -sk -b $JAR -o /dev/null -w '%{http_code}' -H 'Origin: https://evil.test' -H 'Referer: https://evil.test/' -H 'Accept: application/json' $PANEL/api/v1/auth/me)" = 401
    check "unknown op refused by the agent" bash -c '! /opt/better-nginx/current/bin/better-nginx-agent call -config /etc/better-nginx/agent.json exec "{}"'
    check "agent refuses to stop its own units" bash -c '! /opt/better-nginx/current/bin/better-nginx-agent call -config /etc/better-nginx/agent.json service.control "{\"unit\":\"better-nginx-panel\",\"action\":\"stop\"}"'
    ;;

  version) check "running $2" test "$(cat /opt/better-nginx/current/backend/VERSION)" = "$2"
    check "session kept, panel reports $2" reports_version "$2"
    check "panel /up" test "$(curl -sk -o /dev/null -w '%{http_code}' $PANEL/up)" = 200
    check "nginx, php and websites untouched" diff <(fingerprint) /root/before.txt ;;

  panel-update)
    f="$2"; n="$(basename "$f")"; v="$3"
    session >/dev/null
    out="$(post -F "package=@$f" -F "signature=@$f.sig" "$PANEL/api/v1/updates/upload")"
    check "upload verified by the agent" grep -q "\"version\":\"$v\"" <<<"$out"
    code="$(post -o /root/apply.json -w '%{http_code}' -H 'Content-Type: application/json' -d "{\"name\":\"$n\",\"backup\":true}" "$PANEL/api/v1/updates/apply")"
    check "update started from the panel" test "$code" = 202
    check "update finished" test "$(wait_state update)" = succeeded
    check "backup taken before the update" sh -c "curl -sk -b $JAR -H 'Referer: $PANEL/' -H 'Accept: application/json' $PANEL/api/v1/backups | grep -q '\"type\":\"pre_update\",\"status\":\"completed\"'" ;;

  panel-rollback)
    session >/dev/null
    check "rollback refused without the typed word" test "$(post -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d '{}' "$PANEL/api/v1/updates/rollback")" = 400
    # right after an update the agent is restarting and says "try again in a few seconds"
    for _ in 1 2 3 4 5 6; do
      code="$(post -o /root/rollback.json -w '%{http_code}' -H 'Content-Type: application/json' -d '{"confirm":"rollback"}' "$PANEL/api/v1/updates/rollback")"
      [[ $code == 503 || ( $code == 422 && "$(cat /root/rollback.json)" == *restarting* ) ]] && { sleep 2; continue; }
      break
    done
    check "rollback started from the panel" bash -c '[[ $1 == 202 ]] || { cat /root/rollback.json; exit 1; }' _ "$code"
    check "rollback finished" bash -c '[[ "$(tail -n1 <<<"$1")" == succeeded ]] || { echo "$1"; exit 1; }' _ "$(wait_state rollback)" ;;

  migration)
    # the table only exists after 1.0.1's extra migration ran
    # db:table exits 0 either way, it only warns about a missing table
    out="$(artisan db:table installer_test_marker 2>&1)"
    if [[ $2 == present ]]; then check "1.0.1 migration ran" bash -c '[[ $1 != *"doesn'"'"'t exist"* && $1 == *installer_test_marker* ]] || { echo "$1"; exit 1; }' _ "$out"
    else check "1.0.1 migration rolled back with the database" bash -c '[[ $1 == *"doesn'"'"'t exist"* ]] || { echo "$1"; exit 1; }' _ "$out"; fi ;;
  uninstalled)
    check "units gone" bash -c '! systemctl cat better-nginx-panel'
    check "program gone" test ! -e /opt/better-nginx
    check "data kept" test -f /var/lib/better-nginx/panel/database.sqlite
    check "keys kept" test -f /etc/better-nginx/panel.env
    check "nginx, php and websites untouched" diff <(fingerprint) /root/before.txt
    check "legacy site still served" legacy_ok ;;

  domain)
    check "panel domain through nginx" test "$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: panel.test' http://127.0.0.1/up)" = 200
    check "nginx -t" nginx -t
    check "legacy site still served" legacy_ok ;;

  firewall-open)
    check "ufw allows the panel port" sh -c "ufw status | grep -q '^2087/tcp .*ALLOW'"
    check "rule recorded for the uninstaller" grep -qx 'ufw 2087/tcp' /etc/better-nginx/firewall ;;

  purged)
    check "ufw rule for the panel port closed" sh -c "! ufw status | grep -q '^2087/tcp'"
    check "the admin's own ufw rule kept" sh -c "ufw status | grep -q '^22/tcp .*ALLOW'"
    check "data gone" test ! -e /var/lib/better-nginx
    check "settings gone" test ! -e /etc/better-nginx
    check "user gone" bash -c '! getent passwd betternginx'
    check "managed nginx dir gone" test ! -e /etc/nginx/better-nginx
    check "nginx -t" nginx -t
    check "nginx, php and websites as before the install" diff <(fingerprint) /root/before.txt
    check "legacy site still served" legacy_ok ;;
esac
exit $((fails > 0))
