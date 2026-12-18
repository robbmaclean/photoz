<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Generates small JPEG gallery thumbnails on demand with GD and stores them in
 * the application cache directory (never inside photobooth/). Originals are
 * never modified.
 */
final class Thumbnailer
{
    public function __construct(private readonly Config $config)
    {
    }

    public static function isSupported(): bool
    {
        return function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng');
    }

    /** Returns the cached thumbnail path, generating it if needed, or null on failure. */
    public function thumbnailFor(Photo $photo): ?string
    {
        if (!$this->config->thumbnails || $this->config->cacheDir === null || !self::isSupported()) {
            return null;
        }
        $dir = $this->config->cacheDir . '/thumbnails';
        $target = $dir . '/' . hash('sha256', $photo->filename . '|' . $photo->revision) . '.jpg';
        if (is_file($target)) {
            return $target;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return null;
        }

        $this->raiseMemoryLimitFor($photo);
        $source = $photo->contentType === 'image/png'
            ? @imagecreatefrompng($photo->path)
            : @imagecreatefromjpeg($photo->path);
        if ($source === false) {
            return null;
        }

        $source = $this->applyOrientation($source, $photo);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $this->config->thumbnailMaxSize / max($width, $height));
        $thumbWidth = max(1, (int) round($width * $scale));
        $thumbHeight = max(1, (int) round($height * $scale));

        $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
        // Flatten transparent PNGs onto white rather than black.
        imagefill($thumb, 0, 0, (int) imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height);
        imageinterlace($thumb, true);

        $temp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok = imagejpeg($thumb, $temp, $this->config->thumbnailQuality);
        if (!$ok || !@rename($temp, $target)) {
            @unlink($temp);

            return null;
        }

        return $target;
    }

    private function applyOrientation(\GdImage $image, Photo $photo): \GdImage
    {
        if ($photo->contentType !== 'image/jpeg') {
            return $image;
        }
        $orientation = ImageValidator::orientation($photo->path);
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated === false ? $image : $rotated;
    }

    private function raiseMemoryLimitFor(Photo $photo): void
    {
        // Decoding needs roughly 5 bytes per pixel plus headroom.
        $needed = $photo->width * $photo->height * 5 + 64 * 1024 * 1024;
        $current = $this->bytes((string) ini_get('memory_limit'));
        if ($current !== -1 && $current < $needed) {
            @ini_set('memory_limit', (string) min($needed, 512 * 1024 * 1024));
        }
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
