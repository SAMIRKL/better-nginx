# Changelog

Each `## <version>` section is packed into that release and shown on the panel's
Updates page before installing. Newest first.

## Unreleased

- Uninstall closes the firewall rule the installer opened with `--open-firewall` (and
  only that one).
- `uninstall.sh` is published next to `install.sh`, for installations too broken for
  `better-nginx uninstall`; it says so when nothing is installed.

## 1.0.0-rc.1 (2026-12-01)

First release candidate. Tested in containers on Ubuntu 22.04 / 24.04 and Debian 12 / 13
(amd64), not yet on a real server. arm64 is not built.

Install and updates
- Installer for Ubuntu 22.04 / 24.04 and Debian 12 / 13: checks the package signature,
  never installs, upgrades or replaces nginx or PHP, never touches existing websites,
  writes an installation report.
- Panel on its own HTTPS port (2087), independent of nginx; optional panel domain
  through nginx.
- Signed updates from the panel or with `better-nginx update`: backup first, database
  copy, migrations, health check, automatic rollback if the new version doesn't come
  up, manual rollback, history.
- Uninstall keeps websites, nginx config and panel data unless asked otherwise.

Discovery
- Finds nginx (build, modules, config tree), PHP-FPM versions and pools, certificates
  and services on a server that is already in use. Read only.
- Import existing sites as read only, adopt config files when you want to manage them.

Websites and proxy
- Websites with templates: static, PHP, WordPress, Laravel, Node, Next.js, websocket,
  reverse proxy, custom.
- Reverse proxy hosts, path routes, upstreams with load balancing and passive health
  checks.
- Every change is tested with `nginx -t` and rolled back if nginx refuses it or the
  reload fails. External edits are detected.

SSL
- Let's Encrypt over HTTP-01 with a domain check before asking the CA, DNS-01 with
  Cloudflare, certificate import, automatic renewal.

Server management
- Config editor with nginx highlighting, real `nginx -t`, history and restore.
- PHP-FPM pools, service manager, per-site security (IP rules, basic auth, rate and
  connection limits, security headers, TLS profile) and a config audit.
- Encrypted backups (manual, scheduled, before deployments) with verify, download and
  restore of nginx and PHP config.
- Dashboard, monitoring charts, log viewer with live follow, notifications.
- English and Persian (right to left), light and dark theme.

Known limitations
- Not tested on a real server yet; Let's Encrypt was only tested against a test CA
  (Pebble) and Cloudflare DNS-01 only against a faked API.
- No PHP installation from the panel, no active upstream health checks (open source
  nginx has none), no email or webhook notifications, no response time metrics.
- No web application firewall: the security settings are nginx access control and
  hardening.
- Basic auth password files are readable by local users on the server (0644).
