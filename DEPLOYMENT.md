# Hostinger Deployment Guide

Target: `https://sehacore.com` at the domain document root.

A ready-to-upload package is built with `pay-deploy.zip` (see "Building the
package" below). It already contains `vendor/` (dev dependencies removed),
`public/build/`, a production `.env`, and the Firebase service-account key.

## 1. Upload Files
Upload `pay-deploy.zip` to the Hostinger document root for `sehacore.com`
(typically `public_html/`) via hPanel File Manager or SFTP, then extract it
there and delete the zip.

The package already excludes `node_modules/`, `android/`, `.git/`, `tests/`,
`storage/logs/*`, `public/hot`, and the local `.env`.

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

## 5. Storage Symlink
```bash
php artisan storage:link --force
```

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

## 10. Android app
The production APK is built by `npm run cap:build`
(`capacitor.config.ts` defaults `server.url` to `https://sehacore.com`).
Rebuild after server-side changes only when the URL or native config
changes — the app loads the live site, so frontend deploys need no APK
rebuild. Use `npm run cap:build:dev` to point a build at the LAN dev server.

## Building the package
1. `npm run build` (fresh `public/build`)
2. Copy the tree to `pay-deploy/` excluding dev/local paths (see §1)
3. Copy `.env.production` → `pay-deploy/.env`
4. `composer install --no-dev --optimize-autoloader` inside `pay-deploy/`
5. Zip `pay-deploy/*` → `pay-deploy.zip`

## Architecture Notes
- Root `.htaccess` rewrites all traffic to `public/` and enforces HTTPS
- `public/.htaccess` is standard Laravel front controller
- `public/index.php` includes a `SCRIPT_NAME` fix for the `public/` rewrite
- Sessions, cache, and queue use the database driver
- Frontend assets are pre-built in `public/build/`
