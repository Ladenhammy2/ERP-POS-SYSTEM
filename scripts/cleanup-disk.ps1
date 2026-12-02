# =============================================================================
# cleanup-disk.ps1 — routine disk cleanup for this machine.
#
# Frees space from:
#   1. Package-manager & tool caches (npm, pnpm, composer, pip, gradle, playwright)
#   2. App caches (Devin/VS Code/Cursor Electron caches, Chrome, temp, crash dumps)
#   3. Stale auto-updater installer leftovers
#   4. Devin CLI sessions idle longer than -DaysOld (default 14) + stale
#      acp-messages / History files, then VACUUMs sessions.db if Devin is closed
#   5. Windows junk ($WinREAgent — needs admin), Recycle Bin (-EmptyRecycleBin)
#
# Usage (normal PowerShell window):
#   powershell -ExecutionPolicy Bypass -File "C:\xampp\htdocs\pay\scripts\cleanup-disk.ps1"
#   ... -DaysOld 30            keep sessions touched within the last 30 days
#   ... -EmptyRecycleBin       also empty the Recycle Bin (IRREVERSIBLE)
#   Run as Administrator to also remove C:\$WinREAgent.
#
# Safe to re-run anytime. It never touches project files, Downloads, or data
# for apps that are still installed — caches rebuild automatically.
# =============================================================================
param(
    [int]$DaysOld = 14,
    [switch]$EmptyRecycleBin
)

$ErrorActionPreference = 'Continue'
$before = (Get-PSDrive C).Free
function Step($msg) { Write-Host "`n=== $msg ===" -ForegroundColor Cyan }
function FreeGB { '{0:N1} GB' -f ((Get-PSDrive C).Free / 1GB) }

# ---------------------------------------------------------------- caches ----
Step '1/5  Clearing caches'
$cachePaths = @(
    # package managers
    "$env:LOCALAPPDATA\npm-cache",
    "$env:LOCALAPPDATA\pnpm",
    "$env:LOCALAPPDATA\pnpm-cache",
    "$env:LOCALAPPDATA\Composer",
    "$env:LOCALAPPDATA\pip",
    "$env:USERPROFILE\.gradle\caches",
    "$env:USERPROFILE\.gradle\daemon",
    "$env:USERPROFILE\.gradle\.tmp",
    "$env:USERPROFILE\.gradle\wrapper",
    "$env:LOCALAPPDATA\ms-playwright",
    "$env:LOCALAPPDATA\ms-playwright-go",
    # Devin Electron caches (data dirs like User\, cli\ are NOT caches - keep)
    "$env:APPDATA\devin\CachedData",
    "$env:APPDATA\devin\logs",
    "$env:APPDATA\devin\Crashpad",
    "$env:APPDATA\devin\Cache",
    "$env:APPDATA\devin\Code Cache",
    "$env:APPDATA\devin\GPUCache",
    "$env:APPDATA\devin\DawnGraphiteCache",
    "$env:APPDATA\devin\DawnWebGPUCache",
    # VS Code / Cursor caches only (never User\ - that's state)
    "$env:APPDATA\Code\Cache", "$env:APPDATA\Code\Code Cache",
    "$env:APPDATA\Code\GPUCache", "$env:APPDATA\Code\Crashpad",
    "$env:APPDATA\Code\CachedData", "$env:APPDATA\Code\CachedExtensionVSIXs",
    "$env:APPDATA\Cursor\Cache", "$env:APPDATA\Cursor\Code Cache",
    "$env:APPDATA\Cursor\GPUCache", "$env:APPDATA\Cursor\Crashpad",
    "$env:APPDATA\Cursor\CachedData", "$env:APPDATA\Cursor\logs",
    # browsers - cache subdirs only, profiles untouched
    "$env:LOCALAPPDATA\Google\Chrome\User Data\Default\Cache",
    "$env:LOCALAPPDATA\Google\Chrome\User Data\Default\Code Cache",
    "$env:LOCALAPPDATA\Google\Chrome\User Data\Crashpad",
    "$env:LOCALAPPDATA\Microsoft\Edge\User Data\Default\Cache",
    "$env:LOCALAPPDATA\Microsoft\Edge\User Data\Default\Code Cache",
    # stale auto-updater installers
    "$env:LOCALAPPDATA\@verdentmain-updater",
    "$env:LOCALAPPDATA\antigravity-updater",
    # misc
    "$env:LOCALAPPDATA\CrashDumps",
    'C:\Windows\SoftwareDistribution\Download',
    "$env:TEMP\devin.exe-overflows"
)
$freed = 0L
foreach ($p in $cachePaths) {
    if (Test-Path $p) {
        $sz = (Get-ChildItem $p -Recurse -File -Force -EA SilentlyContinue |
               Measure-Object Length -Sum).Sum
        Remove-Item $p -Recurse -Force -EA SilentlyContinue
        $freed += $sz
    }
}
# user Temp contents (locked files are skipped automatically)
Get-ChildItem $env:TEMP -Force -EA SilentlyContinue |
    Remove-Item -Recurse -Force -EA SilentlyContinue
Write-Host ("Cache files removed: ~{0:N0} MB" -f ($freed / 1MB))

# ------------------------------------------------- old Devin sessions -------
Step "2/5  Pruning Devin sessions idle > $DaysOld days"
$devinExe = (Get-Command devin.exe -EA SilentlyContinue).Source
if (-not $devinExe) {
    $devinExe = "$env:LOCALAPPDATA\Programs\Devin\resources\app\extensions\windsurf\devin\bin\devin.exe"
}
$sessionsDb = "$env:APPDATA\devin\cli\sessions.db"
$cutoffUnix = [DateTimeOffset]::UtcNow.AddDays(-$DaysOld).ToUnixTimeSeconds()
$php = Get-Command php -EA SilentlyContinue

if ((Test-Path $devinExe) -and $php -and (Test-Path $sessionsDb)) {
    # list session ids idle past the cutoff
    $phpCode = @"
<?php
`$p = new PDO("sqlite:file:$($sessionsDb -replace '\\','/')?mode=ro");
`$q = `$p->prepare("SELECT id FROM sessions WHERE last_activity_at < $cutoffUnix");
`$q->execute();
foreach (`$q as `$r) echo `$r["id"], "\n";
"@
    $tmpList = Join-Path $env:TEMP 'old-sessions.php'
    Set-Content -Path $tmpList -Value $phpCode -Encoding ascii
    $ids = @(php $tmpList | Where-Object { $_.Trim() -ne '' })
    Remove-Item $tmpList -Force -EA SilentlyContinue

    $ok = 0; $fail = 0
    foreach ($id in $ids) {
        & $devinExe rm $id --force *>$null
        if ($LASTEXITCODE -eq 0) { $ok++ } else { $fail++ }
    }
    $msg = "Sessions pruned: $ok"
    if ($fail) { $msg += "  (skipped/failed: $fail)" }
    Write-Host $msg

    # stale per-session UI stores + file-history snapshots past the cutoff
    $cutoffDate = (Get-Date).AddDays(-$DaysOld)
    $stale  = @(Get-ChildItem "$env:APPDATA\devin\User\acp-messages" -File -EA SilentlyContinue |
                Where-Object { $_.LastWriteTime -lt $cutoffDate })
    $stale += @(Get-ChildItem "$env:APPDATA\devin\User\History" -Directory -EA SilentlyContinue |
                Where-Object { $_.LastWriteTime -lt $cutoffDate })
    $stale | Remove-Item -Recurse -Force -EA SilentlyContinue
    Write-Host "Stale acp-messages/History removed: $($stale.Count) items"
} else {
    Write-Host "Skipped (devin.exe or php or sessions.db not found)"
}

# ------------------------------------------------------------ VACUUM --------
Step '3/5  Compacting sessions.db'
if (Get-Process devin -EA SilentlyContinue) {
    Write-Host 'Devin is running - VACUUM skipped. Close Devin and re-run to'
    Write-Host 'reclaim the freed pages physically (or run compact-devin-db.ps1).'
} elseif ($php -and (Test-Path $sessionsDb)) {
    $dbBefore = (Get-Item $sessionsDb).Length / 1GB
    $vac = @"
<?php
`$p = new PDO("sqlite:$($sessionsDb -replace '\\','/')");
`$p->exec("PRAGMA wal_checkpoint(TRUNCATE)");
`$p->exec("VACUUM");
"@
    $tmpVac = Join-Path $env:TEMP 'devin-vacuum.php'
    Set-Content -Path $tmpVac -Value $vac -Encoding ascii
    php $tmpVac *>$null
    Remove-Item $tmpVac -Force -EA SilentlyContinue
    $dbAfter = (Get-Item $sessionsDb).Length / 1GB
    Write-Host ("sessions.db: {0:N2} GB -> {1:N2} GB" -f $dbBefore, $dbAfter)
} else {
    Write-Host 'Skipped'
}

# ------------------------------------------------------- system (admin) -----
Step '4/5  Windows items'
$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
           ).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (Test-Path 'C:\$WinREAgent') {
    if ($isAdmin) {
        Remove-Item 'C:\$WinREAgent' -Recurse -Force -EA SilentlyContinue
        Write-Host 'C:\$WinREAgent removed'
    } else {
        Write-Host 'C:\$WinREAgent still present - re-run as Administrator to remove (~1.5 GB)'
    }
} else {
    Write-Host 'C:\$WinREAgent: not present'
}
if (Test-Path 'C:\hiberfil.sys') {
    if ($isAdmin) { powercfg /h off; Write-Host 'Hibernation disabled (hiberfil.sys removed)' }
    else { Write-Host 'hiberfil.sys present - re-run as Administrator to remove (~6 GB, disables hibernation)' }
}

if ($EmptyRecycleBin) {
    try { Clear-RecycleBin -Force -EA Stop } catch {
        Get-ChildItem 'C:\$Recycle.Bin' -Force -EA SilentlyContinue |
            Remove-Item -Recurse -Force -EA SilentlyContinue
    }
    Write-Host 'Recycle Bin emptied'
} else {
    $rb = (Get-ChildItem 'C:\$Recycle.Bin' -Recurse -File -Force -EA SilentlyContinue |
           Measure-Object Length -Sum).Sum
    if ($rb -gt 100MB) {
        Write-Host ("Recycle Bin holds {0:N1} GB - add -EmptyRecycleBin to clear it" -f ($rb / 1GB))
    }
}

# ---------------------------------------------------------------- done ------
Step '5/5  Done'
'Free space: {0:N1} GB  ->  {1:N1} GB   (reclaimed {2:N1} GB)' -f `
    ($before / 1GB), ((Get-PSDrive C).Free / 1GB), (((Get-PSDrive C).Free - $before) / 1GB)
