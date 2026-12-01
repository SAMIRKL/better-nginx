#!/bin/sh
set -e
# keys are made once and live in the mounted run dir so the host panel can read them
mkdir -p /run/better-nginx
if [ ! -f /run/better-nginx/agent.key ]; then
    /opt/bn/better-nginx-agent keygen -out /run/better-nginx/agent.key -group betternginx
fi
if [ ! -f /etc/better-nginx/backup.key ]; then
    /opt/bn/better-nginx-agent keygen -out /etc/better-nginx/backup.key
fi
chmod 0750 /run/better-nginx
chgrp betternginx /run/better-nginx
# the panel (host user, betternginx group here) drops its db snapshot for backups here
mkdir -p /run/better-nginx/panel-export
chgrp betternginx /run/better-nginx/panel-export
chmod 2770 /run/better-nginx/panel-export

php-fpm8.3 --daemonize
nginx
exec /opt/bn/better-nginx-agent serve -config /etc/better-nginx/agent.json
