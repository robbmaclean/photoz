<?php

declare(strict_types=1);

/*
 * Generates non-personal sample photos for local development.
 * Usage (from the repository root):
 *   docker compose run --rm --no-deps -v ./samples:/out backend php /srv/tools/make-sample-photos.php /out
 */

$out = rtrim($argv[1] ?? '/out', '/');
if (!is_dir($out)) {
    mkdir($out, 0777, true);
}

$samples = [
    ['sample-01-collage.jpg', 1800, 1200, [[255, 154, 139], [255, 106, 136]]],
    ['sample-02-portrait.jpg', 1000, 1500, [[132, 250, 176], [143, 211, 244]]],
    ['sample-03-strip.jpg', 600, 1800, [[161, 140, 209], [251, 194, 235]]],
    ['sample-04-landscape.png', 1500, 1000, [[246, 211, 101], [253, 160, 133]]],
    ['sample-05-square.jpg', 1200, 1200, [[102, 126, 234], [118, 75, 162]]],
];

foreach ($samples as $i => [$name, $width, $height, [$from, $to]]) {
    $image = imagecreatetruecolor($width, $height);
    for ($y = 0; $y < $height; $y++) {
        $t = $y / max(1, $height - 1);
        $color = imagecolorallocate(
            $image,
            (int) ($from[0] + ($to[0] - $from[0]) * $t),
            (int) ($from[1] + ($to[1] - $from[1]) * $t),
            (int) ($from[2] + ($to[2] - $from[2]) * $t),
        );
        imageline($image, 0, $y, $width, $y, $color);
    }

    $white = imagecolorallocatealpha($image, 255, 255, 255, 60);
    $isStrip = str_contains($name, 'strip');
    $frames = $isStrip ? 3 : 1;
    $frameHeight = (int) ($height / $frames);
    for ($f = 0; $f < $frames; $f++) {
        $cx = (int) ($width / 2);
        $cy = (int) ($frameHeight * $f + $frameHeight / 2);
        $r = (int) (min($width, $frameHeight) * 0.28);
        imagefilledellipse($image, $cx, $cy, $r * 2, $r * 2, $white);
        imagefilledrectangle($image, $cx - (int) ($r * 0.45), $cy - (int) ($r * 0.25), $cx - (int) ($r * 0.25), $cy - (int) ($r * 0.05), imagecolorallocate($image, 40, 40, 50));
        imagefilledrectangle($image, $cx + (int) ($r * 0.25), $cy - (int) ($r * 0.25), $cx + (int) ($r * 0.45), $cy - (int) ($r * 0.05), imagecolorallocate($image, 40, 40, 50));
        imagearc($image, $cx, $cy + (int) ($r * 0.1), (int) ($r * 1.1), (int) ($r * 0.8), 20, 160, imagecolorallocate($image, 40, 40, 50));
        if ($isStrip && $f < $frames - 1) {
            imagefilledrectangle($image, 0, $frameHeight * ($f + 1) - 6, $width, $frameHeight * ($f + 1) + 6, imagecolorallocate($image, 255, 255, 255));
        }
    }
    $label = 'Photoz sample ' . ($i + 1);
    imagestring($image, 5, 20, $height - 30, $label, imagecolorallocate($image, 255, 255, 255));

    $path = "{$out}/{$name}";
    str_ends_with($name, '.png') ? imagepng($image, $path, 6) : imagejpeg($image, $path, 85);
    // Spread timestamps so ordering is visible in the gallery.
    touch($path, strtotime('2026-01-01 12:00:00') + $i * 600);
    echo "created {$path}\n";
}
