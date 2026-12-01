# Development roadmap & checklist

Legend: `[x]` done and tested · `[~]` done, only partly tested (see note) · `[ ]` not done

Test locations:
- **local** = ran on the dev machine (unit/feature tests, vitest, go test)
- **sandbox** = ran inside the docker sandbox (`tests/integration`) against real nginx + php-fpm
- **server** = needs a real Ubuntu/Debian VM with systemd (not run yet unless stated)

## Phase 1 — Foundation
- [x] Repository setup (monorepo, gitignore, README, LICENSE)
- [x] Laravel setup (Sanctum SPA, apiwrapper, SQLite WAL/FK pragmas)
- [x] Vue setup (TS, Pinia, Router, Tailwind 4, i18n en/fa + RTL)
- [x] Database schema (all tables from the brief)
- [x] Design system (ui components, dark/light, toasts, confirm dialog, command palette)
- [x] Authentication (login, logout, password change, lockout, rate limit, audit)
- [x] Application layout (collapsible sidebar, breadcrumbs, experience modes)
- [x] Initial docs

## Phase 2 — Discovery engine
- [x] Nginx detection (binary, -V parser, -T splitter) — local + sandbox
- [~] PHP / PHP-FPM detection (multi version, pools, sockets) — sandbox has one version (8.3); multi-version only unit tested
- [x] SSL discovery — sandbox (self-signed), letsencrypt layout unit tested only
- [~] Service discovery (systemd + no-systemd fallback) — sandbox has no systemd; systemctl parsing unit tested, real systemd = **server** (not run)
- [x] Config parser (lossless AST, confidence) — local
- [x] Capability registry — local + sandbox
- [x] Discovery UI + Import Wizard — vitest + API checked against the sandbox agent; browser click-through not done (browser automation was unavailable)

## Phase 3 — System agent
- [x] Go agent, unix socket, SO_PEERCRED, HMAC — local + sandbox
- [x] Operation allowlist + param validation
- [x] Path policy — local + sandbox
- [~] Nginx ops (test, reload, restart, status) — sandbox via signals; systemd path = **server** (not run)
- [~] PHP-FPM ops — sandbox via USR2; systemd path = **server** (not run)
- [x] Audit log (agent jsonl + panel audit_logs)
- [x] Integration tests (sandbox) — `scripts/sandbox-test.sh`

## Phase 4 — Configuration engine
- [x] Template engine + config builder — built in Phase 5
- [x] Validation (own parser before nginx -t, ownership/path rules) — local
- [x] Snapshots (before/after per file, per deployment) — local + sandbox
- [x] Transactional deploy (agent) — sandbox, incl. bind() failure on reload and writes through symlinks
- [x] Rollback (refuses when files changed since) — local + sandbox
- [x] External change detection (drift check every 5 min + adopt / accept / overwrite) — local + sandbox; Configuration UI vitest only

## Phase 5 — Website management
- [x] Website CRUD, enable/disable, clone, delete — local (fake disk) + sandbox over the HTTP API
- [x] Static / PHP / proxy / custom types — sandbox: one site per template, nginx -t + curl
- [x] Templates (static, php, wordpress, laravel, node, nextjs, websocket, proxy, custom)
- [x] Import existing website (read-only) + adopt — import from Phase 2, shown read-only; files adopted from the Configuration page
- [x] Quick website wizard — vitest only; not clicked through in a real browser yet
- [ ] Re-generate a website with a newer template version (no template has a v2 yet)

## Phase 6 — SSL & reverse proxy
- [x] ACME HTTP-01 (agent, x/crypto/acme) — sandbox against Pebble (issue, renew, rollback, reload); **not run against real Let's Encrypt**
- [x] Domain precheck before any CA request (DNS + a real token fetched through each domain) — local + sandbox
- [x] DNS-01 provider architecture (+ Cloudflare) — local with a faked agent only; **Cloudflare never called for real**
- [x] Certificate import, details, assignment, delete — local + sandbox (import, key mismatch, no key in responses or the audit log)
- [x] Auto renewal + renewal logs (`certificates:renew` twice a day, reload, rollback to the previous pair if nginx refuses) — local + sandbox
- [x] Reverse proxy hosts (proxy websites), path routes, websocket, cache, timeouts, extra headers — local + sandbox (curl)
- [x] Upstreams with round robin / least_conn / ip_hash / hash / random, weights, backup, keepalive, passive health checks — local + sandbox (balancing seen with curl)
- [x] SSL and Proxy UI — vitest only; not clicked through in a real browser yet
- [ ] Active health checks (open source nginx has none; only shown when the build reports them)

## Phase 7 — Advanced management
- [x] PHP manager: pools create / edit / delete (bn-*.conf, php-fpm -t, reload, restore on failure), reload, re-detect — local + sandbox (php-fpm 8.3, reload by USR2, no systemd)
- [ ] PHP install workflow (spec 8.5) — not built, the agent runs no package manager
- [x] Config editor (Monaco with nginx/ini highlighting, check, real nginx -t / php-fpm -t, save through the pipeline, stale-save guard, history + restore, snippets) — local + sandbox (API); UI vitest only, not clicked in a real browser
- [x] Security manager: IP allow/deny, basic auth, rate + connection limits, security headers + HSTS, TLS profile, hidden/sensitive file blocking, path rules, server_tokens, config audit — local tests for all; sandbox curl against real nginx for basic auth, IP/path rules, rate limit, file blocking, headers, server_tokens and the audit (connection limit, HSTS and the TLS profile were not exercised live: the sandbox site has no certificate); UI vitest only, not clicked in a browser. No WAF.
- [x] Service manager (systemd units, php-fpm tested first, own units protected) — local with a faked agent only; **the sandbox has no systemd**, so start/stop never ran for real
- [x] Backup manager: manual / scheduled / before deployment, integrity check, download, restore of nginx + PHP config (test first, typed confirmation, safety backup), retention, panel DB snapshot — local + sandbox (created, verified, downloaded and decrypted with `backup-decrypt`, restored a changed site file); the scheduler itself was only run in tests; certificate and panel DB restore are manual (docs/BACKUPS.md); UI vitest only

## Phase 8 — Monitoring & logs
- [x] System metrics + retention (`metrics:collect` every minute; rates from two samples, no value across counter resets) — local + sandbox; run by hand, not by a long running scheduler
- [x] Nginx stub_status metrics, and adding the loopback status page from the panel — sandbox (added on a free port, answered, refused the second time, removed)
- [x] PHP-FPM worker metrics: process counts per pool only; active / idle needs `pm.status_path` (not done)
- [x] Log viewer (tail, load older, filters, live follow by polling, download) — sandbox (policy refused /etc/passwd and `..`, download sha256 matched the file)
- [x] Dashboard + charts (ECharts) — sandbox data, checked in headless Chrome (en / fa, light / dark); live follow only tested with vitest
- [x] Notifications page; monitoring raises one notification per condition (agent down, nginx down, disk at 90%) — the conditions were only tested with a faked agent
- Not built: response time metrics, email / webhook delivery of notifications, websockets (pages poll)

## Phase 9 — Installer & production
- [x] install.sh: 18 stages, signed package check, existing nginx / PHP / SSL left alone, panel domain as a normal proxy website, report — **systemd container** (privileged, `scripts/installer-test.sh`) on Ubuntu 22.04, 24.04, Debian 12, 13 with an existing nginx + php-fpm site (checksums before and after); **not on a real VM / cloud server**, arm64 not built or run
- [x] uninstall.sh: keeps data and nginx config by default, `--remove-nginx-config` (saved first, put back if `nginx -t` fails), `--purge` (refused while nginx uses our certificate files) — systemd container
- [x] Update manager: Ed25519 signed packages, safe unpacking, backup first (panel), DB copy, migrations, health check, automatic rollback on failure, manual rollback, history, `better-nginx` CLI, panel Updates page — Go tests (tampering, unsafe tar entries, failed health / migrations roll back) + container: CLI and panel API update and rollback, tampered package refused, a new migration ran and was rolled back with the database. Panel page: vitest + headless Chrome against the sandbox agent (en / fa, light / dark, a real package verified in the page); the Install button itself was not clicked in a browser (the install ran through the same API in the container). The update feed was only tested with a faked HTTP server
- [x] Hardening review — see SECURITY_MODEL "Production hardening"; no third party review
- [x] Release packaging script (`scripts/build-release.sh`, FrankenPHP pinned by sha256, dev signing key when none is given)
- [x] Admin docs (INSTALLATION.md, ADMINISTRATION.md)
- Not built: a fallback runtime when FrankenPHP can't run, automatic updates (on purpose), arm64 testing

## Technical risks

| Risk | Impact | Mitigation |
|------|--------|-----------|
| `nginx -T` / `-t` behave differently without root (can't open logs/pid) | false negatives in discovery | always run via the root agent |
| Reload succeeds but workers fail to bind (port in use) | silent outage | Verify stage checks unit state + scans error log tail for `[emerg]` after reload |
| Parser misses an exotic syntax (lua blocks, map with regex, `if` with parens) | wrong analysis | lossless AST + `partial` confidence; we never regenerate unmanaged files from the AST |
| SQLite lock contention (web + worker + scheduler) | `database is locked` | WAL + busy_timeout 5000 + short transactions |
| FrankenPHP static binary not available for arch | panel won't start | amd64 / arm64 only; the installer checks the binary runs and stops otherwise (no fallback runtime) |
| No systemd (containers, WSL) | service control fails | agent init detection + `nginx -s` fallback |
| ACME rate limits during testing | locked out for a week | staging directory URL is the default until the admin flips "production" |
| Debian 13 / Ubuntu 22.04 package differences | installer breakage | installer only needs base tools + OpenSSL 3; everything else is bundled; all four distros run in `scripts/installer-test.sh` |

## Dependencies

Runtime on the target server: systemd, `tar`, `openssl` (3.x), `iproute2`, `curl` (for
`--url` and the health check), nginx (any build, not installed by us unless the admin
passes `--install-nginx`).
Bundled: FrankenPHP v1.13.5 static binary (PHP 8.5), Go agent static binary, Laravel vendor
dir, built SPA.
Dev: PHP ≥ 8.3 + composer, Node ≥ 22, Go ≥ 1.22 (toolchain auto-download to 1.24), Docker
for the sandbox.
