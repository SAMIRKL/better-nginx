# API specification

Base URL: `/api/v1`. JSON only. All endpoints except `auth/login` and `auth/status` need an
authenticated session.

## Auth flow (Sanctum SPA)

```text
GET  /sanctum/csrf-cookie          → sets XSRF-TOKEN cookie
POST /api/v1/auth/login            {username, password, remember?}
GET  /api/v1/auth/me
POST /api/v1/auth/logout
PUT  /api/v1/auth/password         {current_password, password, password_confirmation}
```

Send `X-XSRF-TOKEN` (value of the cookie) and `Accept: application/json` on every request.
Axios does the XSRF part automatically with `withCredentials` + `withXSRFToken`.

## Envelope

Every response:

```json
{
  "status": 200,
  "message": "OK",
  "data": { },
  "errors": [],
  "execution": "8ms",
  "version": "1.0.0"
}
```

Errors (≥ 400) carry the details in `errors` and `data` is `[]`. Validation errors are `400`
with `errors` = `{field: [messages]}` and `message` = the first message.

Paginated lists put the Laravel paginator in `data` (`data.data`, `data.current_page`,
`data.last_page`, `data.total`, `data.per_page`). `per_page` defaults to 12.

## Long-running operations

Endpoints that start background work return `202` with:

```json
{ "data": { "operation_id": "9b1d...", "status": "queued" } }
```

Poll `GET /api/v1/operations/{id}` →
`{id, type, status: queued|running|succeeded|failed, progress 0-100, log: [...], result, error, started_at, finished_at}`.

## Endpoints

The full, current endpoint list (with request fields) is maintained in the table below.
Request validation rules live in `backend/app/Http/Requests/API/REST/V1/Dashboard/*`.

All under `/api/v1`. Everything except login needs the session (`auth:sanctum`); POST/PUT/DELETE need
the `X-XSRF-TOKEN` header. "system-actions" = extra throttle for anything that touches the server.

| Method | Path | Notes |
|---|---|---|
| POST | `/auth/login` | `{username, password, remember?}`, throttle:login, lockout after repeated failures |
| GET | `/auth/me` | current user |
| POST | `/auth/logout` | |
| PUT | `/auth/profile` | `{name, email?}` |
| PUT | `/auth/password` | `{current_password, password, password_confirmation}`, other sessions signed out |
| GET | `/system/health` | never fails: `{agent:{available,error,version}, nginx:{installed,version,edition,status}, discovery, version, unread_notifications}` |
| GET | `/system/info` | os / kernel / cpu / memory from the agent |
| GET | `/system/ports` | listening ports with process name |
| GET | `/search?q=` | `[{type: website\|certificate\|file, id, label, hint}]` |
| GET | `/operations` | paginated, newest first |
| GET | `/operations/{id}` | see "Long-running operations" |
| GET | `/discovery` | paginated runs |
| GET | `/discovery/latest` | latest run with summary, warnings, capabilities, configurations, services, or `null` |
| GET | `/discovery/{id}` | one run |
| POST | `/discovery/run` | 202 `{operation_id, run_id, status}`; returns the running one if a run is already going |
| GET | `/discovery/servers` | import candidates `{key, file, line, server_names, listen, type, ssl, root, loaded, confidence, ownership, imported_website_id, importable, reason}` |
| POST | `/discovery/import` | `{all: true}` or `{servers: ["/path:line", ...]}` → `{imported:[{key, website_id, name}], skipped:[{key, reason}]}`. Never touches files |
| GET | `/config/files` | paginated, filters `search`, `ownership`, `role`; no content |
| GET | `/config/files/{id}` | content (read live through the agent), parse errors, analysis, `writable:false` for non managed |
| GET | `/config/files/{id}/diff` | managed version vs disk now: `{identical, stats, hunks, disk_sha256, ...}` |
| GET | `/config/integration` | `{managed_dir, conf_path, status: present\|needed\|manual\|unknown, hook_path, via, suggested_line?}` |
| POST | `/config/files/{id}/adopt` | discovered → managed; snapshot only, the file is not written |
| POST | `/config/files/{id}/accept` | external → managed keeping the disk version; nothing written |
| POST | `/config/files/{id}/overwrite` | `{confirm: "<file name>"}`; 202 operation; puts the managed version back through the pipeline |
| POST | `/config/drift` | run the drift check now → `{checked, changed[], missing[]}` |
| POST | `/config/files/{id}/check` | `{content}` → `{parse_errors[], test: null}`; parser only, not rate limited |
| POST | `/config/files/{id}/validate` | `{content, test: true}` → parse errors plus a real `nginx -t` / `php-fpm -t` (written, tested, restored) |
| PUT | `/config/files/{id}` | `{content, base_sha256, summary?}`; 202 operation; 422 when the file is locked (`edit_blocked` in show), stale or unchanged |
| GET | `/config/files/{id}/history` | panel versions of the file: `{id, deployment_id, summary, user, at, sha256, current, stats}` |
| GET | `/config/files/{id}/history/{v}` | `{content, stats, hunks}` against the current file |
| POST | `/config/files/{id}/restore` | `{version_id, base_sha256}`; 202 operation; a new deployment |
| POST | `/config/snippets` | `{name, content}` → `<managed>/snippets/<name>.conf`; 201 operation |
| DELETE | `/config/files/{id}` | snippets only; 202 operation (nginx -t refuses it while something includes it) |
| GET | `/config/deployments` | paginated history, filters `status`, `trigger`, `path`, `include_tests` |
| GET | `/config/deployments/{id}` | outputs, errors, restore status, per file diff hunks, `can_rollback` |
| POST | `/config/deployments/{id}/rollback` | 202 operation, or 422 `{status: conflict\|failed_validation, errors}` with nothing written |
| GET | `/websites` | paginated, filters `search` (name/domain), `status`, `type`, `source`; 12 per page |
| GET | `/websites/templates` | template list with `fields` and `websocket` |
| GET | `/websites/options` | PHP versions + pools (`listener_ok`), usable certificates, upstreams, web root, capabilities, integration |
| POST | `/websites/conflicts` | `{domains}` → `[{domain, blocking, website_id, website, file}]` |
| POST | `/websites/preview` | the file a new website would get: `{path, content, stats, hunks, conflicts}`; nothing saved |
| GET | `/websites/{id}` | detail with domains, pool, file, server blocks, last 10 deployments, `last_error` |
| POST | `/websites/{id}/preview` | same as above for an existing website with changes, diff against the deployed file |
| POST | `/websites` | 201 `{website, deployment_id, operation_id}`; 400 validation; 422 domain conflict (`errors.code = domain_conflict`) or refused before writing |
| PUT | `/websites/{id}` | 202 operation; managed websites only (422 for imported) |
| GET | `/websites/{id}/config` | imported websites: `{path, sha256, ownership, adopt_required, blocks[{line, end_line, text, server_names, kind, main}], others[{line, label}], settings{line, client_max_body_size, ssl, certificate{path, key, certificate_id}, locations[{line, match, proxy_pass, proxy_*_timeout, summary}]}}` |
| POST | `/websites/{id}/config/preview` | `{base_sha256, mode: blocks\|settings, blocks[{line, text}] \| settings{…}}` → `{path, changed, stats, hunks}`; nothing written |
| POST | `/websites/{id}/config/test` | same body (+ `adopt`, needed the first time since the test writes the file briefly), runs `nginx -t` with the change and puts the old file back: `{ok, status, output}` |
| PUT | `/websites/{id}/config` | same body (+ `adopt`, required the first time) → 202 `{deployment_id, operation_id}`; 422 when the file changed since `base_sha256`, nothing changed, or a block isn't a single server block |
| GET | `/websites/{id}/security` | `{settings, editable, ssl, auth_file, capabilities}`; basic auth users come back as names only |
| PUT | `/websites/{id}/security` | full settings object (ip rules, basic auth, rate/conn limits, headers, HSTS, TLS profile, hidden/sensitive file blocking, path rules); a user without `password` keeps the stored hash; 202 operation; refused for custom websites and for modules the build lacks |
| GET | `/security/audit` | `{checked_websites, counts, findings[{code, severity, params, fixable, website}], at}`; reads config text only |
| GET | `/security/settings` | `{server_tokens_off, server_tokens_set_in}` |
| PUT | `/security/settings` | `{server_tokens_off}`; deployed synchronously, setting reverted if nginx refuses it |
| GET | `/backups` | `{backups: paginated rows, warning}`; synced with the agent's archive list first (archives without a row are imported, rows without an archive marked `missing`) |
| GET | `/backups/{id}` | row + manifest `files[{component, path, size, sha256}]`; never contents |
| POST | `/backups` | `{components[], note?}`; components from `nginx_managed, nginx, php, certs, panel`; 202 operation |
| POST | `/backups/{id}/verify` | full decrypt in the agent; sets `integrity` (`passed`/`failed`) and `verified_at` |
| POST | `/backups/{id}/restore` | `{component, dry_run, confirm}` (component: nginx_managed, nginx or php); `confirm` must equal the archive id unless dry run; 202 operation, `result: {changed, unchanged, drift}` |
| GET | `/backups/{id}/download` | the encrypted `.bnbk` file, streamed from the agent |
| DELETE | `/backups/{id}` | deletes the archive and the row |
| GET/PUT | `/backups/settings` | `{schedule, schedule_hour, components[], retention_count, before_deploy}` (schedule: off, daily or weekly) (GET adds `available_components`, `restorable`, `panel_export_ready`) |
| DELETE | `/websites/{id}` | 202; imported websites only lose the panel record (`operation_id: null`) |
| POST | `/websites/{id}/{enable\|disable}` | 202 operation |
| POST | `/websites/{id}/clone` | `{name, domains}` → 201; certificate is not copied |
| GET | `/ssl/certificates` | paginated, `status` filter; expiring / failed first. Never contains key material |
| GET | `/ssl/certificates/{id}` | detail with paths, DNS provider, websites, last 30 events (with the ACME log lines) |
| GET | `/ssl/options` | CA directories, default directory, email, DNS providers, key types, renew window, `ssl` capability, ACME webroot, managed websites |
| POST | `/ssl/precheck` | `{domains}` → `[{domain, resolves, addresses, points_here, http_reached, http_error}]`; fetches a real token through each domain |
| POST | `/ssl/issue` | `{domains, challenge, dns_provider_id?, directory, email?, key_type, auto_renew, website_ids[], https_redirect}` → 202 `{certificate, operation_id}`. http-01 runs the precheck again inside the job and stops before the CA if a domain fails. Wildcards need dns-01; every selected website has to be fully covered |
| POST | `/ssl/import` | `{name?, certificate, private_key, chain?}` → 201; 422 `key_mismatch` / `invalid_pem` from the agent. Validation errors never echo the input |
| PUT | `/ssl/certificates/{id}` | `{auto_renew, acme_email}`; renewable (panel ACME) certificates only |
| POST | `/ssl/certificates/{id}/renew` | 202 operation; 422 for imported / certbot certificates |
| POST | `/ssl/certificates/{id}/recheck` | re-reads the files through the agent |
| DELETE | `/ssl/certificates/{id}` | 422 while a website uses it; files are removed only for certificates the panel stored |
| GET / POST / DELETE | `/ssl/dns-providers` | store verifies the token through the agent first (422 when the provider rejects it); tokens are never returned; delete refused while auto-renewing certificates use it |
| GET | `/proxy/upstreams` | `{upstreams, methods[{name, available}], keepalive, active_health_checks}` — methods follow the nginx build |
| GET | `/proxy/upstreams/{id}` | one upstream with servers, `used_by`, file |
| POST | `/proxy/upstreams/preview` | the generated file, nothing saved |
| POST / PUT / DELETE | `/proxy/upstreams[/{id}]` | 201/202 with `operation_id`; discovered upstreams are read only (422); delete refused while used |
| GET | `/services` | `{init, available, units[{unit, kind, active_state, sub_state, main_pid, php_version, websites, actions, note}]}`; `available: false` without systemd |
| POST | `/services/{unit}/{start\|stop\|restart\|reload}` | 422 for nginx units (use `/nginx/*`), for Better Nginx's own units (only queue / scheduler restart) and when `php-fpm -t` fails (`errors.code = config_test_failed`) |
| GET | `/php` | present versions with pools (`managed`, `listener_ok`, websites) |
| GET | `/php/pools/{id}` | pool + file content + last 15 deployments |
| GET | `/php/versions/{id}/pool-defaults?name=` | defaults for a new pool (socket dir and owner copied from the existing pools) |
| POST | `/php/versions/{id}/pools/preview`, `/php/pools/{id}/preview` | generated file (+ diff for an existing pool) |
| POST | `/php/versions/{id}/pools` | 201 + operation; refuses an existing pool name, an existing file, a socket / port another pool uses |
| PUT / DELETE | `/php/pools/{id}` | managed pools only; delete refused while websites use it; a failed `php-fpm -t` restores file and record |
| POST | `/php/versions/{id}/reload` | `php-fpm -t`, then systemd reload or USR2 to the master when there is no systemd |
| POST | `/php/refresh` | re-detects PHP without a full discovery run |
| GET | `/nginx/status` | install + running state + stub_status if configured |
| POST | `/nginx/test` | nginx -t; 422 with `details.output` when it fails |
| POST | `/nginx/{start\|stop\|reload\|restart}` | runs nginx -t first (except stop); 422 `verify_failed` if the result isn't live (e.g. bind() failed on reload) |
| GET | `/dashboard` | one call for the dashboard; blocks `nginx`, `system`, `php`, `services`, `errors` are each `{available: false, reason}` when the agent can't answer them; `websites`, `certificates`, `notifications` come from the DB; `rps` and network rates only from a sample of the last 5 minutes |
| GET | `/monitoring/series?metrics[]=&range=` | up to 10 metrics, range `1h, 6h, 24h, 7d, 30d`; `{series: {metric: [{label, points: [[ms, value]]}]}, availability, retention_days}`; unknown metric names are a 400 |
| GET | `/monitoring/status` | availability of each source, stub_status endpoint state, what isn't measured |
| PUT | `/monitoring/settings` | `{retention_days}` 1 to 90 |
| POST | `/monitoring/status-endpoint` | writes the loopback stub_status server block (see MONITORING.md); 422 when nginx already answers, the module is missing or the port is taken |
| GET | `/logs` | files from the agent's log roots, each with `kind` (access, error, other), `website` when a site writes it, `live_path` for rotated copies; plus `roots` and the logrotate config |
| GET | `/logs/read` | `path, mode (tail or follow), lines (max 2000), before, after, filter[text, ip, status, host, since, until]`; the agent refuses paths outside its log roots (422 `path_denied`) |
| GET | `/logs/download?path=` | the file as it was when the download started; audited |
| GET | `/notifications` | `?unread=1&level=&category=&page=`; `{notifications: paginated, unread, categories}` |
| POST | `/notifications/read` | `{ids?}`; without ids marks all as read |
| DELETE | `/notifications/read` | deletes the read ones |
| DELETE | `/notifications/{id}` | |
| GET | `/updates` | `{current, agent_version, panel_version, state, packages, release_key, feed_configured, history}`; `state` is the running or last update / rollback with its steps |
| POST | `/updates/check` | reads `BN_UPDATE_FEED_URL`; `{configured: false}` without a feed, else `{version, current, newer, changelog, file, sha256}`; 422 when the feed is unreadable or names a bad file |
| POST | `/updates/download` | downloads the feed's package and `.sig` into the inbox, checks the feed sha256, then returns what `/updates/inspect` returns |
| POST | `/updates/upload` | multipart `package` + `signature`; the package name must be `better-nginx-<v>-linux-<arch>.tar.gz`; returns the verified package |
| POST | `/updates/inspect` | `{name}`; the agent checks the signature and reads the manifest: `{version, current, newer, changelog, sha256, size, built_at, commit}`; 422 `bad_signature`, `wrong_arch`, `no_release_key` |
| DELETE | `/updates/packages/{name}` | removes a package and its `.sig` from the inbox |
| POST | `/updates/apply` | `{name, backup = true, allow_downgrade = false}`; backup first (422 and nothing changed if it fails), then 202 `{state, backup_id}`; the panel stops shortly after, poll `GET /updates` |
| POST | `/updates/rollback` | `{confirm: "rollback"}`; 202 `{state}`; 422 `nothing_to_roll_back` or `update_running` (also while the agent restarts after an update) |

Agent errors map to `503` (`agent_unavailable`) or `422` (`details.code` = agent error code).
