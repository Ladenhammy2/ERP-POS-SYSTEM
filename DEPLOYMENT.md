# Hostinger Deployment Guide

Target: `https://sehacore.com` at the domain document root.

The upload must contain `vendor/` (dev dependencies removed via
`composer install --no-dev --optimize-autoloader`), `public/build/` (from
`npm run build`), a production `.env` (copied from `.env.production`), and
the Firebase service-account key.

## 1. Upload Files
Zip the project locally, upload the archive to the Hostinger document root
for `sehacore.com` (typically `public_html/`) via hPanel File Manager or
SFTP, extract it there, and delete the zip. Prefer SSH `unzip` over the
hPanel extractor — it can silently truncate large archives and drop files.

Exclude from the upload: `node_modules/`, `android/`, `.git/`, `tests/`,
`docs/`, `storage/logs/*`, `storage/app/backups/*`, `storage/framework/*`,
`public/hot`, `public/storage` (a Windows symlink — `storage:link` recreates
it on the server), `bootstrap/cache/*.php`, the local `.env`, and local
database dumps (`*.sql`, `*.sqlite*`). Recreate the empty skeleton dirs
`storage/framework/{cache,sessions,views}`, `storage/logs`, and
`bootstrap/cache` — Laravel needs them writable.

The package ships `post-deploy.sh` at its root — after extracting, one SSH
command performs §3–§7 in order (writable dirs, storage symlink, stale-cache
clear, APP_KEY guard, migrate, cache rebuild, queue restart):

```bash
bash post-deploy.sh
# `php` resolving to the wrong CLI version on the host:
PHP=/opt/alt/php82/usr/bin/php bash post-deploy.sh
```

The manual steps below remain the reference for what the script does and
for hosts without SSH; `db:seed --force` (fresh install) and the hPanel
cron/SSL setup are still one-time manual steps.

## 2. .env File
The package ships a `.env` (copied from `.env.production`) already configured:

- `APP_ENV=production`, `APP_DEBUG=false`
- `APP_URL=https://sehacore.com`
- DB credentials for Hostinger MySQL (`u137213770_sehacore`)
- `SESSION_DRIVER=database` (the `sessions` table must exist after migrate)
- SMTP via Gmail (`sehacoresupport@gmail.com`)

**Do not** regenerate `APP_KEY` once real data exists — it would invalidate
encrypted sessions/data. Keep `.env.production` out of version control; it
contains live secrets.

## 3. Directory Permissions
```bash
cd ~/domains/sehacore.com/public_html   # adjust to actual document root
chmod -R 775 storage/ bootstrap/cache/
chmod 600 storage/app/private/firebase-service-account.json
```

## 4. Run Migrations on Server
```bash
php artisan migrate --force
php artisan db:seed --force   # first install on a fresh database only
```

## 4a. Re-post payroll journals (once — after the dual-currency update)
Payslips posted by pre-1.8.4 code wrote single-currency journals (leg-1
amounts only, treated as base). Correct them against the live data:

```bash
php artisan accounting:repost-payroll --dry-run   # preview old vs new lines
php artisan accounting:repost-payroll             # apply
```
Options: `--company=<id>` to scope, `--payslip=<id>` for a single slip.
Idempotent — a second run reports all journals unchanged.

## 5. Storage Symlink
```bash
php artisan storage:link --force
```
> The package deliberately ships **without** `public/storage` — the local
> copy is a Windows symlink that cannot survive zipping/extraction (a real
> directory in its place would make this command fail with "link already
> exists"). `storage:link` recreates it on the server.
>
> `storage:link` fails on hosts where `symlink()` and `exec()` are both
> disabled ("Call to undefined function Illuminate\Filesystem\exec()") —
> PHP's `disable_functions` does not restrict the SSH shell, so create the
> link manually instead:
>
> ```bash
> cd ~/domains/sehacore.com/public_html/public
> ln -s ../storage/app/public storage
> ```

## 6. Firebase service-account key (push notifications)
`storage/app/private/firebase-service-account.json` is included in the
package. It must stay private — never under `public/`, never committed.
`notifications.fcm.credentials` points at this path by default. Push
delivery runs on the queue, which the cron scheduler below processes.

## 7. Cache Optimization

Verify the env loaded BEFORE caching — `config:cache` run while `.env` is
unreadable bakes `'key' => null` into `bootstrap/cache/config.php` and every
request then fails with "No application encryption key has been specified"
until `config:clear`:

```bash
php artisan tinker --execute="exit(config('app.key') ? 0 : 1)" || { echo 'ABORT: APP_KEY not loaded — fix .env first'; exit 1; }
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

## 8. Cron Job (Hostinger hPanel > Cron Jobs)
```
* * * * * cd /home/u137213770/domains/sehacore.com/public_html && php artisan schedule:run >> /dev/null 2>&1
```
> Adjust the path to the actual home directory/document root, and use the
> full PHP binary path hPanel shows if `php` is wrong (e.g.
> `/opt/alt/php82/usr/bin/php`). Required: the scheduler runs
> `queue:work --stop-when-empty` every minute — email and push notifications
> are queued and never send without it.

## 9. SSL Certificate
Enable free SSL in Hostinger hPanel > SSL for `sehacore.com` and `www`.
The root `.htaccess` already forces HTTPS; the Android app requires valid
HTTPS (WebViews reject self-signed certs).

HTTPS is enforced at three layers — none needs manual setup on this host:

- **Request layer** — the root `.htaccess` 301-redirects `http://` →
  `https://` before Laravel boots (the `192.168.77.66` dev-LAN host is
  exempt — the Capacitor dev shell loads it over cleartext).
- **Response layer** — `SecurityHeaders` middleware sends
  `Strict-Transport-Security: max-age=31536000; includeSubDomains` on
  every response, and the session cookie is `Secure` when
  `SESSION_SECURE_COOKIE=true` (default in production).
- **Generation layer** — `URL::forceScheme('https')` runs whenever
  `config('app.force_https')` is truthy, which **defaults to
  `APP_ENV=production`**. This is the layer a proxy deploy must not skip:
  behind TLS termination the request scheme is `http`, and without it
  every absolute URL the app hands out (the `/api/media/*` product/logo
  links, `*.signedDownload` attachment links, mail links) is minted
  `http://` → mixed-content blocks and links that fight the 301.
  `APP_FORCE_HTTPS=true|false` in `.env` pins it either way.

## 10. Android app
The production APK is built by `npm run cap:build`
(`capacitor.config.ts` defaults `server.url` to `https://sehacore.com`).
The shell renders the live site, so `scripts/cap-slim.js` deletes the synced
`assets/public/assets` bundle after `cap sync` — the APK stays ~5 MB instead
of carrying the whole web build twice.
Rebuild after server-side changes only when the URL or native config
changes — the app loads the live site, so frontend deploys need no APK
rebuild. Use `npm run cap:build:dev` to point a build at the LAN dev server.

## Architecture Notes
- Root `.htaccess` rewrites all traffic to `public/` and enforces HTTPS
- `public/.htaccess` is standard Laravel front controller
- `public/index.php` includes a `SCRIPT_NAME` fix for the `public/` rewrite
- Sessions, cache, and queue use the database driver
- Frontend assets are pre-built in `public/build/`

## 11. Upload storage hardening (one-time, first deploy after it lands)
The upload pipeline now writes to the PRIVATE disk (`storage/app/private`)
behind the `/api/media/*` gate — the old public upload dirs are 404'd by
`.htaccess`. On the first deploy carrying these changes:

1. `php artisan migrate --force` — adds `storage_files`,
   `company_storage_usage`, and `sa_packages.storage_limit_mb`.
2. `php artisan uploads:migrate-public` — DRY RUN, review the plan.
3. `php artisan uploads:migrate-public --apply` — moves every file out of
   `public/{product-images,logos,letterheads}` + `storage/app/public/*`
   onto the private disk and rewrites referencing columns to canonical
   `{dir}/{file}` keys. Old public URLs 404 at the .htaccess layer;
   copies are verified before the source is unlinked.
4. `php artisan uploads:reconcile-storage` — repairs the usage counter
   against the ledger.
5. `php artisan uploads:gc` — dry-run the orphan report; when it looks
   right, `uploads:gc --apply` reaps unreferenced files older than 7d and
   backfills ledger rows for live pre-ledger files. Runs weekly at
   04:30 Sundays after this deploy — no action needed.

Env knobs (all optional, sane defaults):
- `APP_FORCE_HTTPS` — defaults ON in production; forces https on every
  generated URL (media links, signed downloads, mail links). Required
  behind a TLS-terminating proxy.
- `UPLOAD_SCANNER` — FQCN of a `scan(string $path): void` class run on
  every upload before it lands. Bundled:
  `\App\Support\UploadScanners\ClamAvScanner` + `CLAMAV_HOST`/`CLAMAV_PORT`
  /`CLAMAV_TIMEOUT`. Scanner outages FAIL CLOSED (503) — a down daemon
  refuses uploads instead of skipping the scan. Shared hosting can't run
  `clamd` — point `CLAMAV_HOST` at a TCP-reachable daemon (a small VPS),
  or leave it unset: the in-process OOXML/PDF container inspection in
  `SecureUpload` runs either way.
- Upload/import rejections + scanner verdicts log to the `security`
  channel — `storage/logs/security-*.log`, 30-day retention. Grep it for
  `upload rejected` / `import file rejected` during incident review.
- `sa_packages.storage_limit_mb` — per-package storage cap (MB); NULL =
  unlimited. Edit in Superadmin → Packages.
