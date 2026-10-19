<?php

namespace Modules\Notifications\Support;

/**
 * Server-side multi-series line chart → PNG binary, drawn with GD.
 *
 * Email clients strip JavaScript and block remote images, so report
 * charts are rendered here and embedded as CID inline attachments.
 */
class LineChartPng
{
    /**
     * @param  array  $spec  {title?, subtitle?, labels: string[], series: [{name, color, data: float[]}]}
     * @return string|null PNG binary, or null when GD is unavailable / spec is empty
     */
    public static function render(array $spec): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $labels = array_map('strval', $spec['labels'] ?? []);
        $series = array_values(array_filter(
            $spec['series'] ?? [],
            fn ($s) => is_array($s) && ! empty($s['data']) && is_array($s['data'])
        ));
        $n = count($labels);
        if ($n === 0 || ! $series) {
            return null;
        }
        foreach ($series as &$s) {
            $s['data'] = array_map('floatval', array_pad(array_values($s['data']), $n, 0.0));
            $s['data'] = array_slice($s['data'], 0, $n);
            $s['name'] = (string) ($s['name'] ?? '');
            $s['color'] = (string) ($s['color'] ?? '#6366f1');
        }
        unset($s);

        $w = 860;
        $h = 400;
        $padL = 62;
        $padR = 18;
        $padT = 58;
        $padB = 42;
        $plotW = $w - $padL - $padR;
        $plotH = $h - $padT - $padB;

        $max = 0.0;
        foreach ($series as $s) {
            $max = max($max, max($s['data']));
        }
        $max = self::niceCeil($max);

        $img = imagecreatetruecolor($w, $h);
        imageantialias($img, true);

        $white = imagecolorallocate($img, 255, 255, 255);
        $ink = imagecolorallocate($img, 30, 41, 59);    // slate-800
        $muted = imagecolorallocate($img, 100, 116, 139); // slate-500
        $grid = imagecolorallocate($img, 226, 232, 240);  // slate-200
        $axis = imagecolorallocate($img, 148, 163, 184);  // slate-400
        imagefilledrectangle($img, 0, 0, $w, $h, $white);

        if (! empty($spec['title'])) {
            imagestring($img, 4, $padL, 14, (string) $spec['title'], $ink);
        }
        if (! empty($spec['subtitle'])) {
            imagestring($img, 2, $padL, 36, (string) $spec['subtitle'], $muted);
        }

        // Horizontal gridlines + y-axis labels (6 ticks: 0..max)
        for ($i = 0; $i <= 5; $i++) {
            $y = $padT + $plotH - (int) round($plotH * $i / 5);
            imageline($img, $padL, $y, $w - $padR, $y, $grid);
            $label = self::shortNum($max * $i / 5);
            imagestring($img, 2, $padL - 10 - strlen($label) * 6, $y - 7, $label, $muted);
        }
        imageline($img, $padL, $padT, $padL, $padT + $plotH, $axis);
        imageline($img, $padL, $padT + $plotH, $w - $padR, $padT + $plotH, $axis);

        // X-axis ticks + labels, thinned to ~12 visible marks
        $xStep = max(1, (int) ceil($n / 12));
        for ($i = 0; $i < $n; $i += $xStep) {
            $x = $padL + (int) round($plotW * $i / max(1, $n - 1));
            imageline($img, $x, $padT + $plotH, $x, $padT + $plotH + 4, $axis);
            imagestring($img, 2, $x - (strlen($labels[$i]) * 6) / 2, $padT + $plotH + 9, $labels[$i], $muted);
        }

        // Legend — right-aligned row above the plot
        $lx = $w - $padR;
        foreach (array_reverse($series) as $s) {
            $box = strlen($s['name']) * 6 + 26;
            $lx -= $box;
            $c = self::color($img, $s['color']);
            imagefilledrectangle($img, $lx, 18, $lx + 10, 28, $c);
            imagestring($img, 2, $lx + 15, 18, $s['name'], $ink);
        }

        $toX = fn ($i) => $padL + (int) round($plotW * $i / max(1, $n - 1));
        $toY = fn ($v) => $padT + $plotH - (int) round($plotH * ($v / $max));

        foreach ($series as $s) {
            $c = self::color($img, $s['color']);
            imagesetthickness($img, 3);
            for ($i = 1; $i < $n; $i++) {
                imageline($img, $toX($i - 1), $toY($s['data'][$i - 1]), $toX($i), $toY($s['data'][$i]), $c);
            }
            imagesetthickness($img, 1);
            for ($i = 0; $i < $n; $i++) {
                imagefilledellipse($img, $toX($i), $toY($s['data'][$i]), 7, 7, $c);
            }
        }

        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);

        return $png !== false && $png !== '' ? $png : null;
    }

    /** Round up to a clean axis maximum (1, 2, 2.5, 5 ×10^k per tick, 5 ticks). */
    private static function niceCeil(float $v): float
    {
        if ($v <= 0) {
            return 1.0;
        }
        $pow = 10 ** floor(log10($v / 5));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($m * $pow * 5 >= $v) {
                return $m * $pow * 5;
            }
        }

        return $pow * 50;
    }

    /** Compact tick label: 12500 → 12.5k */
    private static function shortNum(float $v): string
    {
        if ($v >= 1000000) {
            return rtrim(rtrim(number_format($v / 1000000, 1), '0'), '.').'M';
        }
        if ($v >= 1000) {
            return rtrim(rtrim(number_format($v / 1000, 1), '0'), '.').'k';
        }

        return $v == (int) $v ? (string) (int) $v : number_format($v, 1);
    }

    private static function color($img, string $hex): int
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6) {
            $hex = '6366f1';
        }

        return imagecolorallocate(
            $img,
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2))
        );
    }
}
