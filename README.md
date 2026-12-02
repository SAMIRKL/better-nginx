<div align="center">

<img src="docs/images/logo.svg" width="88" height="88" alt="Better Nginx logo">

# Better Nginx

**Everything Nginx, Simplified.**

A self-hosted web panel for the nginx server you **already run**.<br>
It finds what's there, lets you take it over at your own pace, and never deploys a change it hasn't tested.

[![Release](https://img.shields.io/github/v/release/SAMIRKL/better-nginx?include_prereleases&style=flat-square&label=release&color=0f172a)](https://github.com/SAMIRKL/better-nginx/releases)
[![Downloads](https://img.shields.io/github/downloads/SAMIRKL/better-nginx/total?style=flat-square&color=0f172a)](https://github.com/SAMIRKL/better-nginx/releases)
[![Package size](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FSAMIRKL%2Fbetter-nginx%2Fmain%2F.github%2Fbadges%2Fpackage-amd64.json&style=flat-square)](https://github.com/SAMIRKL/better-nginx/releases/latest)
[![Released](https://img.shields.io/github/release-date/SAMIRKL/better-nginx?style=flat-square&label=released&color=0f172a)](https://github.com/SAMIRKL/better-nginx/releases)
[![License](https://img.shields.io/github/license/SAMIRKL/better-nginx?style=flat-square&color=0f172a)](LICENSE)

[![Ubuntu](https://img.shields.io/badge/Ubuntu-22.04%20%7C%2024.04-E95420?style=flat-square&logo=ubuntu&logoColor=white)](docs/INSTALLATION.md)
[![Debian](https://img.shields.io/badge/Debian-12%20%7C%2013-A81D33?style=flat-square&logo=debian&logoColor=white)](docs/INSTALLATION.md)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)](backend)
[![Vue](https://img.shields.io/badge/Vue-3-42b883?style=flat-square&logo=vuedotjs&logoColor=white)](frontend)
[![Go](https://img.shields.io/badge/agent-Go-00ADD8?style=flat-square&logo=go&logoColor=white)](agent)

[Install](#-install) · [Features](#-features) · [Screenshots](#-screenshots) · [How it works](#-how-it-works) · [Docs](#-documentation)

<br>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/dashboard-dark.png">
  <img src="docs/images/dashboard-light.png" alt="Better Nginx dashboard" width="100%">
</picture>

</div>

## ✨ Why Better Nginx

Most panels want a fresh server and their own nginx. Better Nginx is built for the server
that already has sites on it:

- **It starts by reading.** Discovery maps your nginx build, config tree, PHP-FPM pools,
  certificates and services. Nothing is changed.
- **It takes over gradually.** Existing sites show up read only. Adopt a config file when
  you want the panel to manage it, and not before.
- **Every change is tested.** Each deployment goes through `nginx -t` and a verified
  reload. If anything fails, the previous files come back automatically.
- **The panel can't lock you out.** It runs on its own port (`:2087`), served by
  FrankenPHP, not by the nginx it manages.

## 🚀 Install

On Ubuntu 22.04 / 24.04 or Debian 12 / 13 (amd64, systemd), as root:

```bash
curl -fsSLO https://github.com/SAMIRKL/better-nginx/releases/download/v1.0.0-rc.1/install.sh
sudo bash install.sh --url https://github.com/SAMIRKL/better-nginx/releases/download/v1.0.0-rc.1/better-nginx-1.0.0-rc.1-linux-amd64.tar.gz
```

The installer checks the package's Ed25519 signature, leaves your existing nginx, PHP and
websites alone, and at the end prints the panel address and a one-time admin password:

```text
Better Nginx 1.0.0-rc.1 is installed.

  Panel:     https://203.0.113.10:2087
  Login:     admin
  Password:  (20 random characters, shown once)
  Report:    /var/log/better-nginx/install-report-<time>.txt
```

| Download | What it is |
|----------|------------|
| [`better-nginx-1.0.0-rc.1-linux-amd64.tar.gz`](https://github.com/SAMIRKL/better-nginx/releases/download/v1.0.0-rc.1/better-nginx-1.0.0-rc.1-linux-amd64.tar.gz) | the release: panel, agent, FrankenPHP runtime |
| [`….tar.gz.sig`](https://github.com/SAMIRKL/better-nginx/releases/download/v1.0.0-rc.1/better-nginx-1.0.0-rc.1-linux-amd64.tar.gz.sig) | Ed25519 signature over version, architecture and sha256 |
| [`install.sh`](https://github.com/SAMIRKL/better-nginx/releases/download/v1.0.0-rc.1/install.sh) | installer with the release public key built in |
| [`latest.json`](https://github.com/SAMIRKL/better-nginx/releases/latest/download/latest.json) | update feed for the panel |

Options (custom port, panel domain, your own certificate, firewall…) are in
[docs/INSTALLATION.md](docs/INSTALLATION.md). Updating later is one click on the Updates
page, or `better-nginx update <file>` on the server.

### Uninstall

```bash
sudo better-nginx uninstall                         # program only: websites keep running, data and keys stay
sudo better-nginx uninstall --remove-nginx-config   # also the panel's nginx files (saved to /root first)
sudo better-nginx uninstall --purge                 # also data, keys, backups, logs and the service user
```

Your websites, nginx and PHP are never removed. A firewall rule opened by the installer is
closed again. If the installation is too broken for the `better-nginx` command, the
standalone [`uninstall.sh`](https://github.com/SAMIRKL/better-nginx/releases/latest/download/uninstall.sh)
from the release page does the same.

## 🧩 Features

<table>
<tr>
<td width="50%" valign="top">

### 🔍 Discovery & adoption
- nginx build, modules and full config tree (`nginx -T`)
- PHP-FPM versions and pools, certificates, services
- Import existing sites, then edit them in place: only that site's server blocks change, even in a shared file

### 🌐 Websites & reverse proxy
- Templates: static, PHP, WordPress, Laravel, Node, Next.js, websocket, proxy, custom
- Path routes, upstreams with load balancing and passive health checks
- Preview the exact generated config and its diff before saving

### 🔒 SSL
- Let's Encrypt over HTTP-01, with a domain check before asking the CA
- DNS-01 with Cloudflare, certificate import, automatic renewal

</td>
<td width="50%" valign="top">

### 🛠 Server management
- Config editor with nginx highlighting, real `nginx -t`, history and restore
- PHP-FPM pools, service manager
- Per-site security: IP rules, basic auth, rate and connection limits, headers, TLS profile, config audit

### 💾 Backups & updates
- Encrypted backups: manual, scheduled, before every deployment
- Signed updates with database copy, health check and automatic rollback

### 📈 Monitoring
- Dashboard, CPU / memory / disk / network / requests charts
- Log viewer with live follow, notifications
- English and Persian (RTL), light and dark theme

</td>
</tr>
</table>

### Safe deployments

Websites, pools, the editor, security rules and rollbacks all deploy through one pipeline.
Nothing writes nginx config any other way.

```mermaid
flowchart LR
    A[Validate<br><sub>parse, paths, diff</sub>] --> B[Snapshot<br><sub>current files</sub>]
    B --> C[Write<br><sub>atomic rename,<br>conflict check</sub>]
    C --> D{nginx -t}
    D -- ok --> E[Reload]
    E --> F{Verify<br><sub>still running,<br>no emerg</sub>}
    F -- ok --> G([Live])
    D -- fails --> R[Restore previous files]
    F -- fails --> R
    R --> X([Nothing changed])
```

## 📸 Screenshots

<table>
<tr>
<td width="50%"><img src="docs/images/websites.png" alt="Websites"><p align="center"><sub>Websites: created here or imported</sub></p></td>
<td width="50%"><img src="docs/images/config-editor.png" alt="Config editor"><p align="center"><sub>Config editor with history</sub></p></td>
</tr>
<tr>
<td width="50%"><img src="docs/images/monitoring.png" alt="Monitoring"><p align="center"><sub>Monitoring: only what's really measured</sub></p></td>
<td width="50%"><img src="docs/images/discovery.png" alt="Discovery"><p align="center"><sub>Discovery of an existing server</sub></p></td>
</tr>
<tr>
<td width="50%"><img src="docs/images/updates.png" alt="Updates"><p align="center"><sub>Signed updates with rollback</sub></p></td>
<td width="50%"><img src="docs/images/websites-fa.png" alt="Persian interface"><p align="center"><sub>Persian, right to left</sub></p></td>
</tr>
</table>

<sub>Screenshots are from a development panel connected to a test container running real nginx and PHP-FPM.</sub>

## ⚙️ How it works

```mermaid
flowchart LR
    U([Browser]) -- "HTTPS :2087" --> P
    subgraph panel ["Panel · runs as betternginx, no root"]
        P[FrankenPHP<br>Laravel API + Vue SPA]
        Q[Queue worker<br>& scheduler]
    end
    P -- "signed requests<br>unix socket" --> A
    Q -- "signed requests<br>unix socket" --> A
    A[[better-nginx-agent<br><sub>Go · root · fixed allowlist</sub>]] --> N[nginx]
    A --> F[PHP-FPM]
    A --> C[(certificates<br>& config files)]
```

- **Panel**: Laravel 13 API and a Vue 3 SPA, SQLite (WAL), served by FrankenPHP. It runs
  as an unprivileged user with systemd sandboxing.
- **Agent**: a small Go daemon, the only part running as root. It listens on a local unix
  socket only, accepts signed requests, and performs a fixed list of operations within a
  path policy. No arbitrary commands or files.
- **Releases**: one signed tarball per architecture with everything in it, installed
  side by side under `/opt/better-nginx/releases/` so an update can switch back.

More in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and [docs/SECURITY_MODEL.md](docs/SECURITY_MODEL.md).

## 🧪 Project status

**1.0.0-rc.1 is a release candidate.** It's tested, but not yet on real servers:

- ✅ Install, update, rollback, uninstall and purge pass in a systemd container on Ubuntu 22.04 / 24.04 and Debian 12 / 13, with an existing nginx + PHP-FPM site that stays byte-for-byte unchanged
- ✅ Backend, frontend and agent test suites; deployments tested against real nginx and PHP-FPM in a container
- ⏳ Not yet run on a real VM or cloud server; arm64 is not built yet
- ⏳ Let's Encrypt tested against a test CA (Pebble), Cloudflare DNS-01 against a faked API
- ❌ Not included: PHP installation from the panel, a web application firewall, email/webhook notifications

Bug reports and results from real servers are very welcome.

## 📚 Documentation

| | |
|---|---|
| [Installation](docs/INSTALLATION.md) | options, the 18 stages, files and permissions, uninstall |
| [Administration](docs/ADMINISTRATION.md) | `better-nginx` command, updates, rollback, keys, troubleshooting |
| [Architecture](docs/ARCHITECTURE.md) | components, data flow, runtime |
| [Security model](docs/SECURITY_MODEL.md) | trust boundaries, agent allowlist, what we don't claim |
| [Configuration engine](docs/CONFIGURATION_ENGINE.md) | the deployment pipeline, snapshots, drift detection |
| [Discovery](docs/DISCOVERY_ENGINE.md) · [Backups](docs/BACKUPS.md) · [Monitoring](docs/MONITORING.md) | the individual modules |
| [API](docs/API_SPECIFICATION.md) | REST endpoints |
| [Changelog](CHANGELOG.md) | what's in each release |

## 👩‍💻 Development

```bash
# backend
cd backend && composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan bn:admin admin
php artisan serve                              # :8000

# frontend
cd frontend && npm install && npm run dev      # :5173, proxies /api to :8000
```

```bash
cd backend  && php artisan test                # backend tests
cd frontend && npx vitest run                  # frontend tests
cd agent    && go test ./...                   # agent tests
scripts/installer-test.sh ubuntu:24.04         # full install / update / uninstall in a container
```

<details>
<summary>Repository layout</summary>

| Folder | What |
|--------|------|
| `backend/` | Laravel API |
| `frontend/` | Vue 3 + TypeScript SPA |
| `agent/` | Go privileged agent |
| `templates/` | nginx / PHP-FPM templates |
| `installer/` | install, uninstall, `better-nginx` command |
| `packaging/` | systemd units, FrankenPHP Caddyfile |
| `scripts/` | release build, installer test |
| `tests/` | integration sandbox, installer test container |
| `docs/` | everything above |

</details>

## 📄 License

[MIT](LICENSE)
