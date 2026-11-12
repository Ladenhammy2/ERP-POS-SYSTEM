#!/usr/bin/env bash
# SehaCore — one-shot post-deploy for the pay-deploy.zip package.
#
# After extracting the zip in the Hostinger document root, run ONCE:
#     bash post-deploy.sh
# If `php` resolves to the wrong CLI version on the host, override it:
#     PHP=/opt/alt/php82/usr/bin/php bash post-deploy.sh
#
# Performs every step from DEPLOYMENT.md §3–§7 in the right order.
set -euo pipefail
cd "$(dirname "$0")"
PHP=${PHP:-php}

echo '==> 1/6 Writable + skeleton dirs (zips can drop empty dirs)'
mkdir -p storage/framework/{cache,sessions,views,testing} \
         storage/logs storage/app/{public,private,backups} bootstrap/cache
chmod -R 775 storage bootstrap/cache
[ -f storage/app/private/firebase-service-account.json ] && \
    chmod 600 storage/app/private/firebase-service-account.json

echo '==> 2/6 Storage symlink'
if [ ! -e public/storage ]; then
    $PHP artisan storage:link --force 2>/dev/null || {
        echo '    storage:link unavailable — creating the link manually'
        (cd public && ln -s ../storage/app/public storage)
    }
fi

echo '==> 3/6 Clearing stale framework caches'
$PHP artisan optimize:clear

echo '==> 4/6 APP_KEY guard (never bake a null key into config:cache)'
$PHP artisan tinker --execute="exit(config('app.key') ? 0 : 1)" || {
    echo 'ABORT: config(app.key) is null — fix .env before caching.'
    exit 1
}

echo '==> 5/6 Migrations'
$PHP artisan migrate --force

echo '==> 6/6 Framework caches + queue restart'
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache
$PHP artisan queue:restart 2>/dev/null || true

echo
echo 'Deploy complete.'
echo '  Fresh install only : php artisan db:seed --force'
echo '  Cron (hPanel, once): * * * * * cd '"$(pwd)"' && php artisan schedule:run >> /dev/null 2>&1'
