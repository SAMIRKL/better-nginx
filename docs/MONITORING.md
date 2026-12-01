# Monitoring, logs and notifications

## Where the numbers come from

`php artisan metrics:collect` runs every minute from the Laravel scheduler. Each run asks
the agent once and stores what it got in `monitoring_metrics`. Nothing is estimated or
filled in: a source that can't be read writes no rows, and its reason is kept in the
`monitoring.availability` setting, which the dashboard and the Monitoring page show.

| Metric | Source | Notes |
|---|---|---|
| `cpu.usage` | `/proc/stat` | The agent's first reading after it starts has no usage (needs two readings) |
| `cpu.load1` | `/proc/loadavg` | |
| `mem.used`, `mem.used_percent`, `swap.used` | `/proc/meminfo` | used = total - available |
| `disk.used_percent` (label: mount) | `statfs` | tmpfs, overlay and other pseudo filesystems are skipped; a device mounted twice counts once, under its shortest mount |
| `net.rx_rate`, `net.tx_rate` (label: interface) | `/proc/net/dev` | Bytes per second against the previous run; no value when a counter went down (interface reset) |
| `nginx.active` / `reading` / `writing` / `waiting` | stub_status | |
| `nginx.rps` | stub_status `requests` | Against the previous run; no value after an nginx restart (the counter resets) |
| `php.workers` (label: pool) | process list | Worker processes per pool, from `/proc` |
| `php.memory` (label: PHP version) | process list | RSS of the master process |
| `nginx.error_lines` | live `*error.log` files | Lines at `[error]` or worse written since the previous run. The first run only remembers where the files end |

Samples older than `monitoring.retention_days` (default 7, 1 to 90) are deleted by the same
command. One run writes about 20 rows.

Charts ask for a range (1h to 30d). The API averages samples into buckets so a chart
gets about 240 points, and a gap of more than three buckets shows as a gap.

### stub_status

The agent reads stub_status from one fixed loopback URL, `stub_status_url` in
`agent.json` (default `http://127.0.0.1:8089/better-nginx-status`). If nothing answers
there, Monitoring offers to write `<managed>/sites/00-better-nginx-status.conf`: a server
that listens on `127.0.0.1:<port>` only, with `allow 127.0.0.1; allow ::1; deny all;`
and a 404 for every other path. It goes through the normal deployer (`nginx -t`, reload,
rollback). It is refused when nginx already answers there, when `nginx -V` shows the
module was compiled out, or when another program holds the port. A `listen
127.0.0.1:80` next to a `listen 80` would change which server answers local requests, so
the port has to be free.

### What is not measured

- Response times: nginx doesn't record them unless `$request_time` /
  `$upstream_response_time` are in the access log format, and Better Nginx doesn't parse
  access logs for metrics.
- PHP-FPM active / idle workers and the listen queue need `pm.status_path` on each pool.
  The counts here are processes only.
- Nginx Plus API metrics are not used, even on Plus.

## Logs

Logs are read through the agent (`log.list`, `log.read`, `log.chunk`), only from
`log_roots` in `agent.json` (by default `/var/log/nginx` and directories from
`nginx -V`). The panel doesn't copy or cache log contents.

- Tail: the last N lines (up to 2000 per request), "load older" goes back from the first
  offset shown.
- Filters (text, client IP, status class or code, host, time range) are applied by the
  agent while reading backwards, up to 64 MB from the end of the file.
- Live: the page asks every 2 seconds for lines after the last offset. A file that got
  smaller (logrotate) is read again from the start, and the page says so.
- Download streams the file through the agent at the size it had when the download
  started. Downloads are recorded in the audit log.
- Rotated `.gz` files can be read (tail only) and downloaded.

## Notifications

Stored in `notifications`. Raised by:

- a deployment that failed (`critical` when the previous files could not be restored),
- certificate issue and renewal failures, certificates close to expiry,
- discovery finding a broken nginx configuration,
- drift detection,
- monitoring: the agent not answering, nginx not running, a disk at 90% or more.

Monitoring conditions are checked every minute but notify once per condition. A new
notification comes when the condition clears and returns, or when the last one was
read and 24 hours have passed (6 hours for the agent, 1 hour for nginx down).

Notifications are shown in the panel only. There is no email, webhook or chat delivery.
