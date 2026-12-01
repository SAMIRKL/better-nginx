# Better Nginx

> Everything Nginx, Simplified.

A standalone web panel for managing an **existing** Nginx server: discover what's already
there, adopt it gradually, create sites, issue SSL, manage PHP-FPM, and deploy config
changes safely (validate → backup → test → reload → verify, with automatic rollback).

- Panel: Laravel 13 API + Vue 3 SPA, served by FrankenPHP on `:2087` — never by the nginx it manages
- System access: `better-nginx-agent`, a small Go daemon running as root with a fixed
  operation allowlist over a local unix socket
- Storage: SQLite (WAL)

## Repository

| dir | what |
|-----|------|
| `backend/` | Laravel API |
| `frontend/` | Vue 3 + TypeScript SPA |
| `agent/` | Go privileged agent |
| `templates/` | nginx / php-fpm templates |
| `installer/` | install / uninstall scripts |
| `packaging/` | systemd units, FrankenPHP Caddyfile |
| `tests/integration/` | docker sandbox with real nginx + php-fpm |
| `docs/` | architecture, security model, API |

Start with [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Install

```bash
sudo bash install.sh --package better-nginx-<version>-linux-amd64.tar.gz
```

Ubuntu 22.04 / 24.04, Debian 12 / 13 with systemd. See [docs/INSTALLATION.md](docs/INSTALLATION.md)
and [docs/ADMINISTRATION.md](docs/ADMINISTRATION.md) (updates, the `better-nginx` command,
keys, troubleshooting).

## Development

```bash
# backend
cd backend && composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan bn:admin admin
php artisan serve            # :8000

# frontend
cd frontend && npm install && npm run dev   # :5173, proxies /api to :8000
```

Tests:

```bash
cd backend && php artisan test
cd frontend && npx vitest run
```
