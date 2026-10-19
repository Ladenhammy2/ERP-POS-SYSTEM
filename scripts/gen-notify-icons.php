<?php

/**
 * Generates Android notification small icons (ic_stat_notify) at every
 * density from the app logo. Notification icons are rendered as monochrome
 * silhouettes — Android only honours the alpha channel and tints the glyph
 * with the notification colour — so the hexagon becomes solid white and the
 * bright inner artwork (bars, dot, ring) is knocked out to transparent,
 * letting the tinted circle show through as the glyph detail.
 *
 * Run from the repo root:  php scripts\gen-notify-icons.php
 */

$src = __DIR__.'/../public/app-logo.png';
$outBase = __DIR__.'/../android/app/src/main/res';

$sizes = [
    'drawable-mdpi' => 24,
    'drawable-hdpi' => 36,
    'drawable-xhdpi' => 48,
    'drawable-xxhdpi' => 72,
    'drawable-xxxhdpi' => 96,
];

if (! extension_loaded('gd')) {
    fwrite(STDERR, "GD extension is required.\n");
    exit(1);
}
if (! is_file($src)) {
    fwrite(STDERR, "Missing source logo: {$src}\n");
    exit(1);
}

$srcImg = imagecreatefrompng($src);
if (! $srcImg) {
    fwrite(STDERR, "Could not read {$src}\n");
    exit(1);
}
$sw = imagesx($srcImg);
$sh = imagesy($srcImg);

// Tight bounding box of the non-transparent artwork so the glyph fills the
// icon instead of sitting small inside padded margins.
$minX = $sw; $minY = $sh; $maxX = 0; $maxY = 0;
for ($y = 0; $y < $sh; $y++) {
    for ($x = 0; $x < $sw; $x++) {
        $a = (imagecolorat($srcImg, $x, $y) >> 24) & 0x7F;
        if ($a < 120) { // has visible alpha
            if ($x < $minX) $minX = $x;
            if ($x > $maxX) $maxX = $x;
            if ($y < $minY) $minY = $y;
            if ($y > $maxY) $maxY = $y;
        }
    }
}
$cropW = $maxX - $minX + 1;
$cropH = $maxY - $minY + 1;
if ($cropW <= 0 || $cropH <= 0) {
    fwrite(STDERR, "Logo has no visible pixels.\n");
    exit(1);
}

foreach ($sizes as $dir => $size) {
    $img = imagecreatetruecolor($size, $size);
    imagesavealpha($img, true);
    imagealphablending($img, false);
    $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
    imagefill($img, 0, 0, $transparent);

    // Scale the cropped artwork into a padded target (~88% of the canvas).
    $target = (int) floor($size * 0.88);
    $dx = (int) round(($size - $target) / 2);
    $dy = (int) round(($size - $target) / 2);
    imagecopyresampled($img, $srcImg, $dx, $dy, $minX, $minY, $target, $target, $cropW, $cropH);

    // Recolour: opaque → solid white; bright interior pixels → transparent
    // knock-out so the glyph reads through the notification tint.
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            $rgba = imagecolorat($img, $x, $y);
            $a = ($rgba >> 24) & 0x7F;          // GD alpha: 0 opaque → 127 clear
            if ($a >= 120) {
                continue;                      // already transparent
            }
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            $lum = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;

            if ($lum > 110) {
                // Bars / gold dot / ring → knock out so the circle colour shows.
                imagesetpixel($img, $x, $y, $transparent);
            } else {
                // Dark hexagon body → opaque white glyph.
                $alpha = min(127, $a);           // keep edge anti-aliasing
                imagesetpixel($img, $x, $y, imagecolorallocatealpha($img, 255, 255, 255, $alpha));
            }
        }
    }

    $outDir = $outBase.'/'.$dir;
    if (! is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }
    imagepng($img, $outDir.'/ic_stat_notify.png');
    imagedestroy($img);
    echo "wrote {$dir}/ic_stat_notify.png ({$size}px)\n";
}

imagedestroy($srcImg);
echo "Done.\n";
