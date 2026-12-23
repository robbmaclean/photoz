<?php

declare(strict_types=1);

/*
 * Mock GallerySync photo booth for local development (no Raspberry Pi needed).
 *
 *   docker compose run --rm mock-booth            # uploads a collage job and a filtered photo
 *   docker compose run --rm mock-booth --offline  # captures "an hour ago" (delayed upload)
 *
 * Registers (or re-keys) the device "mock-booth" in the dev data volume, then talks to the backend
 * exactly like the plugin: POST /api/v1/media (multipart) with Bearer authentication and SHA-256
 * verification of the acknowledgment. Prints the QR share URLs. Images are generated (never real photos).
 */

$lib = '/var/www/html/api/lib';
spl_autoload_register(static function (string $class) use ($lib): void {
    if (str_starts_with($class, 'Photoz\\')) {
        require_once $lib . '/' . substr($class, 7) . '.php';
    }
});

$base = rtrim(getenv('BASE_URL') ?: 'http://backend', '/');
$publicBase = rtrim(getenv('PUBLIC_URL') ?: 'http://localhost:4200', '/');
$offset = in_array('--offline', $argv, true) ? 3600 : 0;
$config = Photoz\Config::fromArray(['mediaDir' => '/tmp', 'apiUrl' => 'api', 'dataDir' => '/var/www/photoz-data']);
$devices = Photoz\DeviceRegistry::forConfig($config);
$credential = $devices->rotate('mock-booth', time()) ?? $devices->create('Mock booth', 'mock-booth', time())[1];

function uuid(): string
{
    $hex = bin2hex(random_bytes(16));

    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20);
}

function image(int $width, int $height, array $rgb, string $label, bool $gray = false): string
{
    $im = imagecreatetruecolor($width, $height);
    imagefill($im, 0, 0, (int) imagecolorallocate($im, ...$rgb));
    for ($i = 0; $i < 12; $i++) {
        $color = (int) imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255));
        imagefilledellipse($im, random_int(0, $width), random_int(0, $height), random_int(60, 300), random_int(60, 300), $color);
    }
    $white = (int) imagecolorallocate($im, 255, 255, 255);
    imagefilledrectangle($im, 20, 20, 20 + strlen($label) * 9 + 20, 52, (int) imagecolorallocate($im, 0, 0, 0));
    imagestring($im, 5, 30, 28, $label, $white);
    if ($gray) {
        imagefilter($im, IMG_FILTER_GRAYSCALE);
    }
    ob_start();
    imagejpeg($im, null, 85);

    return (string) ob_get_clean();
}

function upload(string $base, string $credential, array $meta, string $bytes): array
{
    $meta += [
        'device_id' => 'mock-booth',
        'photobooth_version' => '9.2.2',
        'capture_time_trusted' => true,
        'content_type' => 'image/jpeg',
        'byte_size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
    ];
    $file = tempnam(sys_get_temp_dir(), 'booth');
    file_put_contents($file, $bytes);
    $ch = curl_init($base . '/api/v1/media');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$credential}"],
        CURLOPT_POSTFIELDS => [
            'metadata' => json_encode($meta),
            'file' => new CURLFile($file, 'image/jpeg', $meta['filename']),
        ],
    ]);
    $body = (string) curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unlink($file);
    $ack = json_decode($body, true) ?? [];
    // Like the plugin: only a matching acknowledgment counts as archived.
    $ok = in_array($status, [200, 201], true) && ($ack['status'] ?? '') === 'archived' && ($ack['sha256'] ?? '') === $meta['sha256'];
    printf("  %s %-9s %s rev %d -> %d %s\n", $ok ? 'ok  ' : 'FAIL', $meta['file_role'], substr($meta['identifier'], 0, 8), $meta['revision'], $status, $ok ? "event {$ack['event']['id']} ({$ack['event']['slug']})" . ($ack['event_created'] ? ' created' : '') : $body);

    return $ack;
}

$token = static fn (): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$now = time() - $offset;
$iso = static fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);

echo "Mock booth uploading to {$base} as device mock-booth\n";

// A 4-shot collage: hidden components (camera original + processed), then the visible collage with the QR token.
$job = uuid();
$collageToken = $token();
for ($i = 0; $i < 4; $i++) {
    $id = uuid();
    $common = ['identifier' => $id, 'job_identifier' => $job, 'media_type' => 'image', 'show_in_gallery' => false, 'component_index' => $i, 'captured_at' => $iso($now - 60 + $i * 5), 'filename' => "shot_{$i}.jpg"];
    upload($base, $credential, $common + ['file_role' => 'original', 'revision' => 0], image(1200, 800, [40 + $i * 40, 90, 160], "Shot " . ($i + 1) . ' (camera original)'));
    upload($base, $credential, $common + ['file_role' => 'processed', 'revision' => 1], image(1200, 800, [40 + $i * 40, 90, 160], "Shot " . ($i + 1)));
}
upload($base, $credential, [
    'identifier' => uuid(), 'job_identifier' => $job, 'media_type' => 'collage', 'show_in_gallery' => true, 'captured_at' => $iso($now - 30),
    'file_role' => 'processed', 'revision' => 1, 'filename' => 'collage.jpg', 'photo_share_token_hash' => hash('sha256', $collageToken),
], image(1200, 1800, [200, 120, 60], 'Collage'));

// A single photo: camera original, revision 1, then a filter applied (revision 2) uploaded out of order.
$photo = uuid();
$photoToken = $token();
$single = ['identifier' => $photo, 'job_identifier' => uuid(), 'media_type' => 'image', 'show_in_gallery' => true, 'captured_at' => $iso($now - 10), 'filename' => 'single.jpg', 'photo_share_token_hash' => hash('sha256', $photoToken)];
$colors = [70, 160, 90];
upload($base, $credential, $single + ['file_role' => 'processed', 'revision' => 2], image(1200, 800, $colors, 'Single photo (filter)', true));
upload($base, $credential, $single + ['file_role' => 'original', 'revision' => 0], image(1200, 800, $colors, 'Single photo (camera original)'));
upload($base, $credential, $single + ['file_role' => 'processed', 'revision' => 1], image(1200, 800, $colors, 'Single photo'));

echo "\nQR share links (as printed by the booth):\n";
echo "  collage: {$publicBase}/share/{$collageToken}\n";
echo "  photo:   {$publicBase}/share/{$photoToken}\n";
