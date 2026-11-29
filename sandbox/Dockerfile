# Dev / integration sandbox: a throwaway ubuntu with real nginx + php-fpm and some
# "pre-existing" configs, so discovery and deploys can be tested without touching
# the host. Never point the panel at a real server while developing.
FROM ubuntu:24.04

ARG HOST_GID=1000
ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update \
 && apt-get install -y --no-install-recommends nginx php8.3-fpm php8.3-cli php8.3-mbstring php8.3-xml curl ca-certificates procps logrotate openssl \
 && rm -rf /var/lib/apt/lists/*

# the panel user's group on the host, so the host panel can open the socket + key
RUN (getent group ${HOST_GID} >/dev/null && groupmod -n betternginx $(getent group ${HOST_GID} | cut -d: -f1)) || groupadd -g ${HOST_GID} betternginx

# pre-existing setup the panel has to discover and NOT break
COPY fixtures/nginx/sites-available/ /etc/nginx/sites-available/
COPY fixtures/nginx/conf.d/ /etc/nginx/conf.d/
COPY fixtures/nginx/snippets/ /etc/nginx/snippets/
COPY fixtures/www/ /var/www/
COPY fixtures/php/shop.conf /etc/php/8.3/fpm/pool.d/shop.conf
RUN ln -sf /etc/nginx/sites-available/blog.test /etc/nginx/sites-enabled/blog.test \
 && ln -sf /etc/nginx/sites-available/api.test /etc/nginx/sites-enabled/api.test \
 && ln -sf ../sites-available/shop.test /etc/nginx/sites-enabled/shop.test \
 && mkdir -p /etc/ssl/bn-test && openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=shop.test" \
      -addext "subjectAltName=DNS:shop.test" -keyout /etc/ssl/bn-test/shop.test.key -out /etc/ssl/bn-test/shop.test.crt 2>/dev/null \
 && mkdir -p /etc/better-nginx /var/lib/better-nginx /var/log/better-nginx /run/php \
 && chown -R www-data:www-data /var/www

COPY agent.json /etc/better-nginx/agent.json
COPY entrypoint.sh /entrypoint.sh
RUN chmod 0644 /etc/better-nginx/agent.json && chmod 0755 /entrypoint.sh

EXPOSE 80 443
ENTRYPOINT ["/entrypoint.sh"]
