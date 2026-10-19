# Rebuilds the Hostinger deployment package (pay-deploy.zip).
# Run from the repo root:  powershell -File scripts\build-deploy.ps1
$ErrorActionPreference = 'Stop'
$src  = 'C:\xampp\htdocs\pay'
$dest = 'C:\xampp\htdocs\pay-deploy'
$zip  = 'C:\xampp\htdocs\pay-deploy.zip'

Write-Host '1/5 Building frontend...' -ForegroundColor Cyan
Push-Location $src
npm run build
if ($LASTEXITCODE -ne 0) { Pop-Location; throw 'npm run build failed' }
Pop-Location

Write-Host '2/5 Syncing staging copy...' -ForegroundColor Cyan
robocopy $src $dest /MIR /NFL /NDL /NJH /NP `
    /XD node_modules android .git .idea .vscode .devin tests datacopies `
        "storage\logs" "storage\app\backups" "storage\framework\cache" `
        "storage\framework\sessions" "storage\framework\views" "storage\framework\testing" `
    /XF .env .env.local-backup .env.production hot "*.zip" .DS_Store phpunit.xml nul
if ($LASTEXITCODE -gt 7) { throw "robocopy failed ($LASTEXITCODE)" }

Copy-Item "$src\.env.production" "$dest\.env" -Force
Remove-Item "$dest\bootstrap\cache\*.php" -Force -ErrorAction SilentlyContinue
# Local dev backups are excluded from the robocopy sync but stale files can
# linger in the staging dir — never ship database dumps to production.
Remove-Item "$dest\storage\app\backups\*" -Recurse -Force -ErrorAction SilentlyContinue

Write-Host '3/5 Pruning dev dependencies...' -ForegroundColor Cyan
composer install --no-dev --optimize-autoloader --no-interaction --working-dir="$dest" --quiet
if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }

Write-Host '4/5 Zipping...' -ForegroundColor Cyan
Remove-Item $zip -Force -ErrorAction SilentlyContinue
Compress-Archive -Path "$dest\*" -DestinationPath $zip -CompressionLevel Optimal

Write-Host '5/5 Done:' -ForegroundColor Cyan
Get-Item $zip | Select-Object FullName, @{N='MB';E={[math]::Round($_.Length/1MB,1)}}
Write-Host 'Upload pay-deploy.zip to the Hostinger docroot, extract, then run the post-deploy commands (see DEPLOYMENT.md).' -ForegroundColor Green
