# Regenerates android/app/src/main/res/**/splash.png on the launcher stage
# color (#0C1630) with app-logo.png centered — so the native launch splash
# cross-fades into the navy app launcher without a white flash.
Add-Type -AssemblyName System.Drawing

$stage = [System.Drawing.Color]::FromArgb(0x0C, 0x16, 0x30)
$logo  = [System.Drawing.Image]::FromFile('C:\xampp\htdocs\pay\public\app-logo.png')

Get-ChildItem 'C:\xampp\htdocs\pay\android\app\src\main\res' -Recurse -Filter 'splash.png' | ForEach-Object {
    $old = [System.Drawing.Image]::FromFile($_.FullName)
    $w = $old.Width; $h = $old.Height; $old.Dispose()

    $bmp = New-Object System.Drawing.Bitmap($w, $h)
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::HighQuality
    $g.Clear($stage)

    # logo at ~30% of the shorter side, centered (matches the old splash)
    $side = [Math]::Min($w, $h)
    $size = [int]($side * 0.30)
    $x = [int](($w - $size) / 2); $y = [int](($h - $size) / 2)
    $g.DrawImage($logo, $x, $y, $size, $size)

    $g.Dispose()
    $tmp = "$($_.FullName).tmp.png"
    $bmp.Save($tmp, [System.Drawing.Imaging.ImageFormat]::Png)
    $bmp.Dispose()
    Move-Item $tmp $_.FullName -Force
    Write-Host "regenerated $($_.FullName) ($w x $h)"
}
$logo.Dispose()
