<?php
// Regenerate launcher icons, splash artwork and the web app-logo from a
// single master image. Usage: php scripts/gen-icons.php <image>
$srcPath = $argv[1] ?? null;
if (!$srcPath || !is_file($srcPath)) { fwrite(STDERR, "image required\n"); exit(1); }

$src = imagecreatefromstring(file_get_contents($srcPath));
$w = imagesx($src); $h = imagesy($src);

// Sample the corner color as the background.
$c = imagecolorat($src, 2, 2);
$br = ($c >> 16) & 0xFF; $bg_ = ($c >> 8) & 0xFF; $bb = $c & 0xFF;
printf("bg ~ #%02X%02X%02X\n", $br, $bg_, $bb);

// Flood-fill-remove the border-connected background -> transparent.
$tol = 40;
$img = imagecreatetruecolor($w, $h);
imagealphablending($img, false);
imagesavealpha($img, true);
imagecopy($img, $src, 0, 0, 0, 0, $w, $h);

$visited = array_fill(0, $w * $h, false);
$queue = new SplQueue();
$push = function ($x, $y) use (&$queue, &$visited, $img, $w, $br, $bg_, $bb, $tol) {
    $idx = $y * $w + $x;
    if ($visited[$idx]) return;
    $px = imagecolorat($img, $x, $y);
    $r = ($px >> 16) & 0xFF; $g = ($px >> 8) & 0xFF; $b = $px & 0xFF;
    $d = sqrt(($r - $br) ** 2 + ($g - $bg_) ** 2 + ($b - $bb) ** 2);
    if ($d > $tol) return;
    $visited[$idx] = true;
    $queue->enqueue([$x, $y]);
};
for ($x = 0; $x < $w; $x++) { $push($x, 0); $push($x, $h - 1); }
for ($y = 0; $y < $h; $y++) { $push(0, $y); $push($w - 1, $y); }

$transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
while (!$queue->isEmpty()) {
    [$x, $y] = $queue->dequeue();
    imagesetpixel($img, $x, $y, $transparent);
    if ($x > 0) $push($x - 1, $y);
    if ($x < $w - 1) $push($x + 1, $y);
    if ($y > 0) $push($x, $y - 1);
    if ($y < $h - 1) $push($x, $y + 1);
}

// Content bounding box.
$minX = $w; $minY = $h; $maxX = 0; $maxY = 0;
for ($y = 0; $y < $h; $y++) {
    for ($x = 0; $x < $w; $x++) {
        $px = imagecolorat($img, $x, $y);
        if ((($px >> 24) & 0x7F) < 127) {
            if ($x < $minX) $minX = $x;
            if ($x > $maxX) $maxX = $x;
            if ($y < $minY) $minY = $y;
            if ($y > $maxY) $maxY = $y;
        }
    }
}
$cw = $maxX - $minX + 1; $ch = $maxY - $minY + 1;
printf("content %dx%d at %d,%d\n", $cw, $ch, $minX, $minY);

// Square content canvas (transparent), slight padding.
$side = (int)(max($cw, $ch) * 1.04);
$square = imagecreatetruecolor($side, $side);
imagealphablending($square, false);
imagesavealpha($square, true);
imagefill($square, 0, 0, $transparent);
imagecopyresampled($square, $img, (int)(($side - $cw) / 2), (int)(($side - $ch) / 2), $minX, $minY, $cw, $ch, $cw, $ch);

$res = __DIR__ . '/../android/app/src/main/res';

$render = function ($size, $artFraction, $bgColor = null) use ($square, $side) {
    $out = imagecreatetruecolor($size, $size);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    if ($bgColor === null) {
        $t = imagecolorallocatealpha($out, 0, 0, 0, 127);
        imagefill($out, 0, 0, $t);
    } else {
        [$r, $g, $b] = $bgColor;
        imagefill($out, 0, 0, imagecolorallocate($out, $r, $g, $b));
    }
    $art = (int)($size * $artFraction);
    imagecopyresampled($out, $square, (int)(($size - $art) / 2), (int)(($size - $art) / 2), 0, 0, $art, $art, $side, $side);
    return $out;
};

// Adaptive foreground (transparent, artwork ~64% — inside the 66dp
// safe-zone circle so masks never clip the hexagon).
foreach (['mdpi' => 108, 'hdpi' => 162, 'xhdpi' => 216, 'xxhdpi' => 324, 'xxxhdpi' => 432] as $d => $s) {
    imagepng($render($s, 0.64), "$res/mipmap-$d/ic_launcher_foreground.png", 9);
}
// Legacy square + round icons (opaque, artwork ~92% so it fills nicely).
foreach (['mdpi' => 48, 'hdpi' => 72, 'xhdpi' => 96, 'xxhdpi' => 144, 'xxxhdpi' => 192] as $d => $s) {
    imagepng($render($s, 0.94, [$br, $bg_, $bb]), "$res/mipmap-$d/ic_launcher.png", 9);
    imagepng($render($s, 0.94, [$br, $bg_, $bb]), "$res/mipmap-$d/ic_launcher_round.png", 9);
}

// Web logo: transparent, tight.
$logo = imagecreatetruecolor(512, 512);
imagealphablending($logo, false);
imagesavealpha($logo, true);
imagefill($logo, 0, 0, imagecolorallocatealpha($logo, 0, 0, 0, 127));
imagecopyresampled($logo, $square, 0, 0, 0, 0, 512, 512, $side, $side);
imagepng($logo, __DIR__ . '/../public/app-logo.png', 9);

// Native splashes: white canvas, logo centered ~34% of height.
foreach (glob("$res/drawable*/splash.png") as $f) {
    [$sw, $sh] = getimagesize($f);
    $canvas = imagecreatetruecolor($sw, $sh);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    $art = (int)(min($sw, $sh) * 0.34);
    imagecopyresampled($canvas, $square, (int)(($sw - $art) / 2), (int)(($sh - $art) / 2), 0, 0, $art, $art, $side, $side);
    imagepng($canvas, $f, 9);
    echo "splash $sw x $sh\n";
}
echo "done\n";
