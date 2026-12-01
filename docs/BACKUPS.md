# Backups

Backups are archives the agent writes to `<data_dir>/backups/<id>.bnbk` (root only,
`0600`). The panel keeps one row per archive. It never sees the encryption key and
never reads file contents out of an archive.

## Format

`BNBK1` header, then a tar.gz split into 1 MiB chunks, each sealed with AES-256-GCM
using `/etc/better-nginx/backup.key` (32 random bytes, hex, made at install). The last
chunk is sealed differently, so a truncated file fails to decrypt instead of looking
complete. Inside the tar, files sit under `<component>/<absolute path>`, next to a
`manifest.json` with each file's size, mode and sha256.

## What can go in

| Component | Contents | Restore from the panel |
|---|---|---|
| `nginx_managed` (default) | `<nginx conf>/better-nginx`: websites, upstreams, snippets, password files | yes |
| `nginx` (opt in) | the whole nginx configuration directory, including files Better Nginx doesn't manage | yes |
| `php` (default) | `/etc/php/<version>` of every detected PHP-FPM | yes (tested with the newest PHP-FPM) |
| `certs` (default) | `<data_dir>/certs` (our certificates and keys) and `/etc/letsencrypt` if present | no, by hand |
| `panel` (default) | an SQLite copy of the panel database (`VACUUM INTO`) | no, by hand |

Nothing else on the system is included. Private keys only exist inside the encrypted
archive; the panel lists their paths (the manifest) but never their content.

The panel database goes to the agent through `panel_export_dir` in `agent.json` (default
`<data_dir>/panel-export`, group writable by the panel user, `BN_PANEL_EXPORT_DIR` on the
panel side). The panel sends only the file name. The agent takes it only if it is a
regular file (not a symlink) directly in that directory that starts with the SQLite
header, and deletes it once it is archived.

## Kinds of backups and retention

- **manual**: kept until someone deletes it.
- **scheduled**: `backups.schedule` = off | daily | weekly (Monday), at `backups.schedule_hour`.
  `php artisan backups:scheduled` runs every ten minutes from the Laravel scheduler and
  only does something when a backup is due.
- **pre_deploy**: when `backups.before_deploy` is on, made before every deployment that
  isn't a test. Rollback does not depend on it; every deployment already keeps the old
  files in its snapshot. If this backup fails, the deployment goes on and the failure
  is logged in its operation.
- **pre_restore**: made by the agent before it restores anything.
- **imported**: archives found on disk with no row (for example after reinstalling the
  panel). "Check integrity" fills in their contents.

The newest `backups.retention_count` automatic backups are kept (scheduled, pre_deploy,
pre_restore, imported); older ones are deleted after each new backup.

## Integrity check

The agent decrypts the whole archive, which authenticates every chunk, and compares
every file with the manifest's sha256. Downloads are streamed from the agent in 4 MiB
chunks; the sha256 of the downloaded file equals the one shown in the panel.

## Restore (nginx / php)

From the panel: pick the part, run **Test first** (written, `nginx -t` / `php-fpm -t`,
then restored), then type the archive id and **Restore**. The agent:

1. makes a `pre_restore` backup of what is there now,
2. writes only the files that differ, through the normal deployer (test, reload, old files
   back if anything fails),
3. leaves files that exist now but aren't in the backup alone. It doesn't delete anything.

Afterwards the panel runs the drift check. Managed files that now differ from the panel's
records show up as external changes on the Configuration page, to accept or overwrite.

## By hand: certificates and the panel database

Decrypting needs root on a server that has the same `backup.key`:

```sh
sudo better-nginx-agent backup-decrypt -key /etc/better-nginx/backup.key bn-....bnbk > backup.tar.gz
tar xzf backup.tar.gz            # certs/... panel/... nginx_managed/... manifest.json
```

- Certificates: copy `certs/var/lib/better-nginx/certs/<name>/` back to the same place
  (`0600 root` for `privkey.pem`), then run discovery again.
- Panel database: stop the panel (web server, queue worker, scheduler), replace
  `database/database.sqlite` with the `.sqlite` file from `panel/`, and start it again. The
  database stores DNS provider tokens encrypted with the panel's `APP_KEY`, so the `.env`
  of the old install must come along, or those tokens have to be entered again.

Keep a copy of `/etc/better-nginx/backup.key` somewhere other than this server. Without
it, no archive can be read.
