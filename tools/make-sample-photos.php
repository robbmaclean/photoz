<?php

declare(strict_types=1);

/*
 * Generates non-personal sample photos for local development, with timestamps relative to today,
 * shaped like Photobooth-App uploads: single full-size shots (1800x1200) and collages that are
 * uploaded right after the shots they were made from.
 *
 *   docker compose run --rm samples
 *
 * Creates (times in America/Los_Angeles):
 *   Event 1  ~60 days ago, evening  — singles + a 4-shot photo strip
 *   (stray)  3 days later, afternoon — one random photo (becomes its own event)
 *   Event 2  ~54 days ago, 9 PM–1 AM — singles + two 4-shot strips, crosses midnight
 *   Event 3  2 days ago, evening     — singles + a 2x2 grid collage + a 3-shot strip
 *
 * Usage: php make-sample-photos.php <photo dir> [<data dir to reset>]
 * Only files named sample-* are replaced; with a data dir, events.json and pin-attempts.json are
 * removed so events are rebuilt from these photos (the session key is kept).
 */

$out = rtrim($argv[1] ?? '/photos', '/');
$dataDir = isset($argv[2]) ? rtrim($argv[2], '/') : null;
if (!is_dir($out) && !mkdir($out, 0777, true)) {
    fwrite(STDERR, "Cannot create {$out}\n");
    exit(1);
}
foreach (glob("{$out}/sample-*") ?: [] as $old) {
    unlink($old);
}
if ($dataDir !== null) {
    foreach (['events.json', 'pin-attempts.json', 'share-attempts.json'] as $file) {
        @unlink("{$dataDir}/{$file}");
    }
}

$zone = new DateTimeZone('America/Los_Angeles');
$today = new DateTimeImmutable('today', $zone);
$at = static fn (int $daysAgo, string $time): int => $today->modify("-{$daysAgo} days {$time}")->getTimestamp();

$palette = [
    [[255, 154, 139], [255, 106, 136]], [[132, 250, 176], [143, 211, 244]], [[161, 140, 209], [251, 194, 235]],
    [[246, 211, 101], [253, 160, 133]], [[102, 126, 234], [118, 75, 162]], [[67, 233, 123], [56, 249, 215]],
    [[250, 112, 154], [254, 225, 64]], [[48, 207, 208], [51, 8, 103]],
];
$shotNumber = 0;

/** A single camera shot: gradient + smiley + label. */
$shot = static function (string $label) use ($palette, &$shotNumber): GdImage {
    [$from, $to] = $palette[$shotNumber++ % count($palette)];
    $w = 1800;
    $h = 1200;
    $image = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y += 2) {
        $t = $y / ($h - 1);
        $c = imagecolorallocate($image, (int) ($from[0] + ($to[0] - $from[0]) * $t), (int) ($from[1] + ($to[1] - $from[1]) * $t), (int) ($from[2] + ($to[2] - $from[2]) * $t));
        imagefilledrectangle($image, 0, $y, $w, $y + 1, $c);
    }
    $face = imagecolorallocatealpha($image, 255, 255, 255, 60);
    $ink = imagecolorallocate($image, 40, 40, 50);
    $cx = (int) ($w / 2 + (($shotNumber * 137) % 500) - 250);
    $cy = (int) ($h / 2);
    $r = 330;
    imagefilledellipse($image, $cx, $cy, $r * 2, $r * 2, $face);
    imagefilledellipse($image, $cx - 110, $cy - 80, 60, 60, $ink);
    imagefilledellipse($image, $cx + 110, $cy - 80, 60, 60, $ink);
    imagesetthickness($image, 10);
    imagearc($image, $cx, $cy + 40, 360, 240, 20, 160, $ink);
    imagestring($image, 5, 30, $h - 40, $label, imagecolorallocate($image, 255, 255, 255));

    return $image;
};

$save = static function (GdImage $image, string $name, int $time) use ($out): void {
    $path = "{$out}/{$name}";
    str_ends_with($name, '.png') ? imagepng($image, $path, 6) : imagejpeg($image, $path, 80);
    touch($path, $time);
    echo '  ' . date('Y-m-d H:i:s', $time) . "  {$name} (" . imagesx($image) . 'x' . imagesy($image) . ")\n";
};

$name = static fn (int $time, string $suffix): string => 'sample-' . (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('Ymd-His') . "-{$suffix}";

$single = static function (int $time) use ($shot, $save, $name): GdImage {
    $image = $shot('Photoz sample ' . date('M j H:i', $time));
    $save($image, $name($time, 'shot.jpg'), $time);

    return $image;
};

/**
 * Uploads $count shots 5 s apart, then a collage 10 s after the last shot (like Photobooth-App).
 * $layout: [columns, rows, cell width, cell height, padding]
 */
$collage = static function (int $start, int $count, array $layout, string $ext = 'jpg') use ($single, $save, $name): void {
    $shots = [];
    for ($i = 0; $i < $count; $i++) {
        $shots[] = $single($start + $i * 5);
    }
    [$cols, $rows, $cellW, $cellH, $pad] = $layout;
    $canvas = imagecreatetruecolor($cols * $cellW + ($cols + 1) * $pad, $rows * $cellH + ($rows + 1) * $pad + 80);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    foreach ($shots as $i => $image) {
        $x = $pad + ($i % $cols) * ($cellW + $pad);
        $y = $pad + intdiv($i, $cols) * ($cellH + $pad);
        imagecopyresampled($canvas, $image, $x, $y, 0, 0, $cellW, $cellH, imagesx($image), imagesy($image));
    }
    imagestring($canvas, 5, $pad, imagesy($canvas) - 50, 'Photoz sample collage', imagecolorallocate($canvas, 60, 60, 70));
    $time = $start + ($count - 1) * 5 + 10;
    $save($canvas, $name($time, "collage.{$ext}"), $time);
};

$strip = [1, 4, 540, 360, 30];      // classic 4-shot strip
$strip3 = [1, 3, 540, 360, 30];     // 3-shot strip
$grid = [2, 2, 840, 560, 40];       // 2x2 grid

echo "Event 1 (60 days ago):\n";
$single($at(60, '19:30'));
$single($at(60, '19:42:10'));
$collage($at(60, '20:15:00'), 4, $strip);
$single($at(60, '21:10:30'));

echo "Stray photo (57 days ago):\n";
$single($at(57, '13:20'));

echo "Event 2 (54 days ago, past midnight):\n";
$single($at(54, '21:00'));
$single($at(54, '21:20:45'));
$collage($at(54, '23:40:00'), 4, $strip);
$collage($at(53, '00:25:00'), 4, $strip);
$single($at(53, '00:50:15'));

echo "Event 3 (2 days ago):\n";
$single($at(2, '18:00'));
$collage($at(2, '18:30:00'), 4, $grid);
$single($at(2, '19:05:20'));
$collage($at(2, '19:45:00'), 3, $strip3, 'png');
$single($at(2, '20:10'));

echo "Done. Open http://localhost:4200/ (admin PIN 1234).\n";
