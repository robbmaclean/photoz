<?php

declare(strict_types=1);

namespace Photoz;

/** A file received in a multipart request ($_FILES entry). */
final readonly class UploadedFile
{
    /**
     * @param bool $fromPhp true for real HTTP uploads (moved with move_uploaded_file); tests pass false
     */
    public function __construct(
        public string $tmpPath,
        public int $size,
        public int $error = UPLOAD_ERR_OK,
        public bool $fromPhp = false,
    ) {
    }

    /** @param array<string, mixed> $entry */
    public static function fromPhpEntry(array $entry): ?self
    {
        if (!is_string($entry['tmp_name'] ?? null) || is_array($entry['error'] ?? null)) {
            return null;
        }
        $error = (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmp = (string) $entry['tmp_name'];
        if ($error === UPLOAD_ERR_OK && !is_uploaded_file($tmp)) {
            return null;
        }

        return new self($tmp, (int) ($entry['size'] ?? 0), $error, true);
    }
}
