<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Verifies that an image file is complete and decodable without fully decoding it.
 *
 * Header parsing alone cannot prove an upload finished, so in addition to
 * getimagesize() we check the format's end-of-file marker:
 *   - JPEG must contain the EOI marker (FF D9) near the end of the file.
 *   - PNG must end with the IEND chunk.
 */
final class ImageValidator
{
    private const TAIL_BYTES = 1024;

    /**
     * @return array{width: int, height: int, contentType: string}|null
     */
    public static function inspect(string $path, int $size): ?array
    {
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        $contentType = match ($info[2]) {
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_GIF => 'image/gif',
            default => null,
        };
        if ($contentType === null || !self::hasCompleteTail($path, $size, $contentType)) {
            return null;
        }

        [$width, $height] = [$info[0], $info[1]];
        // Browsers honour EXIF orientation, so report the displayed dimensions.
        if ($contentType === 'image/jpeg' && self::orientation($path) >= 5) {
            [$width, $height] = [$height, $width];
        }

        return ['width' => $width, 'height' => $height, 'contentType' => $contentType];
    }

    private static function hasCompleteTail(string $path, int $size, string $contentType): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $length = min($size, self::TAIL_BYTES);
            if (fseek($handle, -$length, SEEK_END) !== 0) {
                return false;
            }
            $tail = (string) fread($handle, $length);
        } finally {
            fclose($handle);
        }

        if ($contentType === 'image/png') {
            return str_ends_with($tail, "IEND\xAE\x42\x60\x82");
        }
        if ($contentType === 'image/gif') {
            return str_ends_with(rtrim($tail, "\x00"), ';'); // GIF trailer 0x3B
        }

        // Inside JPEG entropy-coded data 0xFF is always followed by 0x00 or a
        // restart marker, so FF D9 in the tail is the end-of-image marker. A few
        // encoders append padding after EOI, hence searching the tail.
        return str_contains($tail, "\xFF\xD9");
    }

    /** EXIF orientation (1-8) of a JPEG; 1 when unknown. */
    public static function orientation(string $path): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path, 'IFD0');

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }
}
