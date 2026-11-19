# Rebuilds the Hostinger deployment package (pay-deploy.zip).
# Run from the repo root:  powershell -File scripts\build-deploy.ps1
#
# Produces C:\xampp\htdocs\pay-deploy.zip - upload to the Hostinger docroot,
# extract, then run `bash post-deploy.sh` (it is inside the package and
# performs every post-deploy step from DEPLOYMENT.md in order).
$ErrorActionPreference = 'Stop'
$src  = 'C:\xampp\htdocs\pay'
$dest = 'C:\xampp\htdocs\pay-deploy'
$zip  = 'C:\xampp\htdocs\pay-deploy.zip'

Write-Host '1/6 Building frontend...' -ForegroundColor Cyan
Push-Location $src
npm run build
if ($LASTEXITCODE -ne 0) { Pop-Location; throw 'npm run build failed' }
Pop-Location

Write-Host '2/6 Syncing staging copy...' -ForegroundColor Cyan
# Wipe the staging dir: /MIR's purge ignores files excluded by /XD//XF, so
# anything excluded in a NEWER version of this script would otherwise keep
# shipping forever from a stale staging copy.
if (Test-Path $dest) { Remove-Item $dest -Recurse -Force }
# Directory/file exclusions follow DEPLOYMENT.md section 1, plus local debris and
# data dumps. Two subtleties:
#  - public\storage MUST be excluded - it is a Windows symlink and robocopy
#    would ship it as a real directory, breaking `storage:link` on the host.
#  - storage\app\private\firebase-service-account.json ships intentionally
#    (DEPLOYMENT.md section 6) - do not add a *firebase* file exclusion.
robocopy $src $dest /MIR /NFL /NDL /NJH /NP `
    /XD node_modules android .git .idea .vscode .devin .fleet .nova .zed `
        .codeium .windsurf .phpunit.cache __pycache__ tests datacopies coverage `
        "$src\scripts" "$src\docs" "$src\resources\js" "$src\resources\css" `
        "storage\logs" "storage\app\backups" "storage\debugbar" `
        "storage\framework\cache" "storage\framework\sessions" "storage\framework\views" "storage\framework\testing" `
        "$src\public\storage" `
        "$src\Modules\Accounting\Resources\assets" "$src\Modules\Assets\Resources\assets" `
        "$src\Modules\Backup\Resources\assets" "$src\Modules\Crm\Resources\assets" `
        "$src\Modules\Labels\Resources\assets" "$src\Modules\Notifications\Resources\assets" `
        "$src\Modules\Repair\Resources\assets" "$src\Modules\Superadmin\Resources\assets" `
        "$src\Modules\SystemMonitor\Resources\assets" `
    /XF .env .env.local-backup .env.production hot "*.zip" "*.tar.gz" "*.rar" "*.7z" `
        "*.sql" "*.sqlite" "*.sqlite3" "*.db" "*.log" "*.bak" "*.orig" "*.tmp" "*.swp" `
        "*.keystore" "*.jks" "*.pem" "*.crt" "*.p12" auth.json `
        "*.pyc" "*.pyd" "*.tsbuildinfo" .phpactor.json .phpunit.result.cache `
        .DS_Store Thumbs.db desktop.ini ehthumbs.db phpunit.xml nul `
        vite.config.js capacitor.config.ts package.json package-lock.json `
        scheduler-run.vbs scheduler-task.xml `
        Customers.xlsx customers-phone-issues.txt product-import-template.csv `
        .docs-demo.json ".doc-*.png" ".probe-*.png" ".after-login.png" ".login-*.png"
if ($LASTEXITCODE -gt 7) { throw "robocopy failed ($LASTEXITCODE)" }

Copy-Item "$src\.env.production" "$dest\.env" -Force
Copy-Item "$src\scripts\post-deploy.sh" "$dest\post-deploy.sh" -Force

# Regenerate public/app-version.json from the real version sources — the
# in-app update check compares the installed versionCode against this file,
# so it must always reflect the release being packaged, never a stale copy.
$pkgVersion = (Get-Content "$src\package.json" -Raw | ConvertFrom-Json).version
$gradle = Get-Content "$src\android\app\build.gradle" -Raw
$versionCode = [int]([regex]::Match($gradle, 'versionCode\s+(\d+)')).Groups[1].Value
@{
    version = $pkgVersion
    versionCode = $versionCode
    apkUrl = 'downloads/sehacore.apk'
    minVersionCode = 0
} | ConvertTo-Json | Set-Content "$dest\public\app-version.json" -Encoding UTF8
Remove-Item "$dest\bootstrap\cache\*.php" -Force -ErrorAction SilentlyContinue
# Local dev backups are excluded from the sync but stale files can linger in
# the staging dir - never ship database dumps to production.
Remove-Item "$dest\storage\app\backups\*" -Recurse -Force -ErrorAction SilentlyContinue

# Laravel needs these writable on the server; zip extraction can drop empty
# dirs, and post-deploy.sh re-asserts them as a backstop.
@(
    "$dest\storage\framework\cache",
    "$dest\storage\framework\sessions",
    "$dest\storage\framework\views",
    "$dest\storage\framework\testing",
    "$dest\storage\logs",
    "$dest\storage\app\public",
    "$dest\storage\app\private",
    "$dest\storage\app\backups",
    "$dest\bootstrap\cache"
) | ForEach-Object { New-Item -ItemType Directory -Force -Path $_ | Out-Null }

Write-Host '3/6 Pruning dev dependencies...' -ForegroundColor Cyan
composer install --no-dev --optimize-autoloader --no-interaction --working-dir="$dest" --quiet
if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }

Write-Host '4/6 Verifying package contents...' -ForegroundColor Cyan
$required = @(
    "$dest\.env",
    "$dest\artisan",
    "$dest\vendor\autoload.php",
    "$dest\public\build\manifest.json",
    "$dest\public\app-version.json",
    "$dest\public\downloads\sehacore.apk",
    "$dest\storage\app\private\firebase-service-account.json",
    "$dest\post-deploy.sh"
)
foreach ($p in $required) { if (-not (Test-Path $p)) { throw "Package incomplete - missing $p" } }
$forbidden = @(
    "$dest\.env.production",
    "$dest\Customers.xlsx",
    "$dest\customers-phone-issues.txt",
    "$dest\product-import-template.csv",
    "$dest\public\storage",
    "$dest\public\hot"
)
foreach ($p in $forbidden) { if (Test-Path $p) { throw "Package contaminated - found $p" } }
if (Test-Path "$dest\vendor\phpunit\phpunit") { throw 'dev dependencies still present (phpunit)' }
if (-not (Select-String -Path "$dest\.env" -Pattern '^APP_KEY=base64:' -Quiet)) {
    throw 'staged .env has no APP_KEY'
}

Write-Host '5/6 Zipping...' -ForegroundColor Cyan
Remove-Item $zip -Force -ErrorAction SilentlyContinue
# bsdtar writes forward-slash entry names — required for correct extraction
# on Linux/Hostinger. Compress-Archive AND ZipFile::CreateFromDirectory both
# emit backslashes under .NET Framework / PS5.1, which some extractors turn
# into literal "dir\file" filenames instead of directories.
& 'C:\Windows\System32\tar.exe' -a -c -f $zip -C $dest .
if ($LASTEXITCODE -ne 0) { throw 'tar failed' }

Write-Host '6/6 Done:' -ForegroundColor Cyan
Get-Item $zip | Select-Object FullName, @{N='MB';E={[math]::Round($_.Length/1MB,1)}}
Write-Host 'Upload pay-deploy.zip to the Hostinger docroot, extract, then run: bash post-deploy.sh' -ForegroundColor Green
