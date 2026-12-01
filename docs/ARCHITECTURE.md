# Better Nginx — Architecture

This doc explains how the pieces fit together and *why* they are split the way they are.
If you only read one doc before touching the code, read this one.

## 1. The big picture

```text
 Browser (Vue SPA)
      │  HTTPS :2087  (or https://panel.example.com via nginx → 127.0.0.1:2089)
      ▼
 ┌──────────────────────────────────────────────┐
 │ better-nginx-panel   (FrankenPHP, user: betternginx)
 │   Laravel API  /api/v1/*   + built SPA in public/
 │   ├─ Controllers / FormRequests / Resources   ← presentation + application
 │   ├─ app/Services/*                           ← domain services, config engine
 │   └─ app/Services/Agent/AgentClient           ← system integration (client side)
 └───────────────┬──────────────────────────────┘
                 │ HTTP over unix socket /run/better-nginx/agent.sock
                 │ (0660 root:betternginx, HMAC signed, SO_PEERCRED checked)
                 ▼
 ┌──────────────────────────────────────────────┐
 │ better-nginx-agent   (Go, root)
 │   fixed operation allowlist, path policy, audit log
 │   execs only: nginx, php-fpm*, php*, systemctl (no shell)
 └───────────────┬──────────────────────────────┘
                 ▼
        Linux: nginx, php-fpm, /etc/nginx, /var/log/nginx, /proc ...

 better-nginx-worker     queue:work   (jobs: discovery, deploy, ssl, backup)
 better-nginx-scheduler  schedule:work (metrics, renewals, drift checks, retention)
```

Everything except the agent runs unprivileged as the `betternginx` system user.
The panel is never served by the nginx it manages, so breaking nginx never locks
you out of the panel.

## 2. Repository layout

```text
backend/     Laravel 13 API (bundled FrankenPHP with PHP 8.5 in production)
frontend/    Vue 3 + TS + Vite + Pinia + Router + Tailwind 4, built into backend/public/app
agent/       Go agent (cmd/better-nginx-agent, internal/*)
templates/   versioned nginx + php-fpm templates the config builder renders
installer/   install.sh, uninstall.sh, better-nginx (admin command)
packaging/   systemd units, Caddyfile for FrankenPHP, php ini, bin/php wrapper
tests/       integration/ (docker sandbox: real nginx + php-fpm), installer/ (systemd container)
scripts/     dev helpers (sandbox), build-release.sh, installer-test.sh
docs/        you are here
```

### Backend layout (hybrid, decided at kickoff)

We keep the house Laravel conventions for the HTTP layer and put system logic into
service namespaces so each domain still has a clear boundary.

```text
app/Http/Controllers/API/REST/V1/Dashboard/   one controller per resource (WebsiteController, ...)
app/Http/Requests/API/REST/V1/Dashboard/<X>/  APIDashboard<X><Store|Update|Index>Request
app/Http/Resources/API/REST/V1/<X>/           API<X><Index|Show>Resource
app/Models/                                    Eloquent models
app/Services/Agent/         AgentClient (unix socket + HMAC), AgentException
app/Services/Nginx/Parser/  Lexer, Parser, Node, Directive, Block, Comment (lossless AST)
app/Services/Nginx/         ConfigAnalyzer, DumpSplitter, CapabilityRegistry, BuildInfoParser
app/Services/Discovery/     DiscoveryRunner, NginxDiscovery, PhpDiscovery, CertificateDiscovery
app/Services/Php/           PoolParser, PoolBuilder
app/Services/Deployment/    ChangeSet, DeploymentService (pipeline driver)
app/Services/Websites/      TemplateRenderer, WebsiteConfigBuilder, ManagedLayout
app/Services/Ssl/           CertificateService (calls agent acme/import ops)
app/Services/Monitoring/    MetricsCollector, MetricSeries, StatusEndpoint
app/Services/Backup/        BackupService
app/Services/Audit/         Audit (tiny helper that writes audit_logs)
app/Jobs/                   RunDiscoveryJob, DeployJob, IssueCertificateJob, CreateBackupJob, ...
```

All JSON responses go through `APIResponse` (negartarh/apiwrapper) so the SPA always gets
`{status, message, data, errors, execution, version}`.

## 3. Ownership model

Every nginx/php file we know about has a row in `configuration_files` with an `ownership`:

| ownership   | meaning | panel can write? |
|-------------|---------|------------------|
| `managed`   | created by Better Nginx (lives under the managed dir) or adopted | yes, via deployment pipeline |
| `discovered`| found by discovery, read-only until adopted | no |
| `external`  | was managed/adopted, but changed on disk outside the panel | no — admin must review & re-adopt |

`discovered_configurations.status` keeps the finer discovery-state vocabulary from the
brief (`discovered`, `imported`, `managed`, `external`, `unknown`, `invalid`).

Adopting a file = snapshot the current content (recovery point), record its hash, flip to
`managed`. Adoption never rewrites the file.

## 4. Where managed config lives

We don't assume `sites-enabled` exists. On first deploy the panel figures out an
*integration point* from the parsed `http {}` context:

1. If `http` includes a glob like `/etc/nginx/conf.d/*.conf` → write a hook file
   `conf.d/zz-better-nginx.conf` containing `include <managed>/sites/*.conf;`
2. else if it includes `sites-enabled/*` → hook file `sites-enabled/zz-better-nginx`
3. else → the admin has to approve adding one `include` line to the main config
   (shown as a diff, backed up, deployed through the same pipeline).

Managed dir = `<nginx conf dir>/better-nginx/` with `sites/`, `snippets/`, `upstreams/`.
Disabled sites are kept as `sites/<name>.conf.disabled` so the glob skips them.

## 5. Deployment pipeline (summary)

Prepare → Validate (parse generated config in PHP) → Backup (snapshot current content) →
Stage + Deploy + Test (agent: lock, verify expected hashes, atomic writes, `nginx -t -c <main>`)
→ Apply (reload) → Verify (service active, master alive) → Audit.
Any failure after writing → agent restores previous bytes, re-tests, reloads if needed and
returns full diagnostics. Details in `CONFIGURATION_ENGINE.md`.

## 6. Long-running work

Anything that can take more than ~2s runs in a queued job and is tracked in `operations`
(uuid, type, status, progress, log lines, result). The API returns `operation_id`; the SPA
polls `GET /api/v1/operations/{id}` every second while it's running. We didn't add
websockets — polling one small row is cheap and works through any proxy.

## 7. Data

SQLite at `/var/lib/better-nginx/database.sqlite`, WAL mode, foreign keys on,
`busy_timeout` 5s (queue worker + web + scheduler share the file). Monitoring samples go
to `monitoring_metrics`, written and pruned by `metrics:collect` (every minute) based on
`settings.monitoring.retention_days`. See MONITORING.md.

## 8. Frontend

- Vue 3 `<script setup lang="ts">`, Pinia stores per domain, a tiny `api` service on axios
  that unwraps the envelope and throws `ApiError`.
- Sanctum SPA auth: `GET /sanctum/csrf-cookie` then session cookie + `X-XSRF-TOKEN`.
- i18n: `vue-i18n` with `en` and `fa`; `fa` flips `dir="rtl"` on `<html>` and switches the
  font to Vazirmatn. Use logical Tailwind utilities (`ms-*`, `pe-*`, `start-*`) so RTL works.
- Design system: slate palette, `rounded-2xl` cards, one primary action per panel, dark
  mode via `dark:` class on `<html>`. Base components live in `src/components/ui`.
- Experience modes (quick / standard / advanced) are a store value; components check
  `ui.isAdvanced` etc. Same API underneath, only presentation changes.

## 9. Runtime and releases

The panel runs on the FrankenPHP static binary shipped in the release (pinned in
`scripts/fetch-frankenphp.sh`, currently v1.13.5 with PHP 8.5). The host's PHP version
doesn't matter and the user's PHP installs are never touched. `bin/php` wraps
`frankenphp php-cli` for artisan, the worker and the scheduler.

There is **no fallback runtime**: if the static binary can't run (exotic arch, very old
kernel), the installer stops at stage 9 and says so. Only `amd64` and `arm64` are built.

Install layout (see INSTALLATION.md for every path):

```text
/opt/better-nginx/releases/<version>/   root owned, read only for the panel
/opt/better-nginx/current -> releases/<version>
/etc/better-nginx/                      policy, keys, panel.env, runtime.env, TLS
/var/lib/better-nginx/panel/            panel database, storage, caches (betternginx)
/var/lib/better-nginx/updates/          incoming/ (panel writable), staging, snapshots, state
```

Updates are done by the agent (`agent/internal/update`), not by the panel, because the
panel is stopped in the middle of an update: verify the Ed25519 signature, unpack,
stop the panel units, copy the database, switch `current`, reset Laravel's bootstrap
caches (they hold absolute release paths), migrate as `betternginx`, start, check
`/up`; on any failure switch back and restore the database. ADMINISTRATION.md has the
operator side.

## 10. Deviations from the brief

- **Laravel 13** instead of "Laravel" generic — it's what's current; PHP floor is 8.3.
- **Layout**: hybrid instead of `app/Core` + `app/Modules` (see section 2). Same boundaries,
  house naming conventions.
- **`config_operations`** stores per-file actions inside a deployment; generic background
  work lives in `operations`.
- **Policies**: single admin in v1, so authorization is "authenticated or not". There's a
  `role` column on users so roles can be added later without a migration dance.
- **PHP installation workflow** (8.5 in the brief) is **not built**. It needs apt and
  third-party repos (sury / ondrej); the agent has no package manager operation at all.