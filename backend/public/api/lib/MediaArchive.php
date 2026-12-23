<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Content-addressed storage for GallerySync uploads in archiveDir (outside the web root, never
 * inside photobooth/):
 *
 *   archiveDir/staging/<random>.part    private staging while an upload is verified
 *   archiveDir/files/ab/<sha256>.<ext>  published, immutable files (one copy per content hash)
 *
 * Files are only reachable through the API (image/download/thumbnail endpoints) after an access check.
 */
final class MediaArchive
{
    public function __construct(private readonly ?string $root)
    {
    }

    public static function forConfig(Config $config): self
    {
        return new self($config->archiveDir);
    }

    public function available(): bool
    {
        return $this->root !== null && $this->ensureDir($this->root . '/files') && $this->ensureDir($this->root . '/staging');
    }

    public static function extensionFor(string $contentType): string
    {
        return match ($contentType) {
            'image/png' => 'png',
            'image/gif' => 'gif',
            default => 'jpg',
        };
    }

    public function path(string $sha256, string $contentType): ?string
    {
        if ($this->root === null || !preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            return null;
        }

        return $this->root . '/files/' . substr($sha256, 0, 2) . '/' . $sha256 . '.' . self::extensionFor($contentType);
    }

    /**
     * Moves an upload into private staging and returns the staged path. The caller verifies it
     * (hash, size, image signature) before publish() or discard().
     */
    public function stage(UploadedFile $file): string
    {
        if (!$this->available()) {
            throw new IngestException(503, 'archive_unavailable', 'The archive is temporarily unavailable.', true);
        }
        $staged = $this->root . '/staging/' . bin2hex(random_bytes(12)) . '.part';
        $moved = $file->fromPhp ? @move_uploaded_file($file->tmpPath, $staged) : @copy($file->tmpPath, $staged);
        if (!$moved) {
            @unlink($staged);
            throw new IngestException(503, 'archive_unavailable', 'The upload could not be stored. Please retry.', true);
        }
        @chmod($staged, 0640);
        $handle = @fopen($staged, 'rb+');
        if ($handle !== false) {
            @fsync($handle);
            fclose($handle);
        }

        return $staged;
    }

    /** Atomically publishes a verified staged file; an identical existing copy is kept. */
    public function publish(string $staged, string $sha256, string $contentType): string
    {
        $target = $this->path($sha256, $contentType);
        if ($target === null || !$this->ensureDir(dirname($target))) {
            $this->discard($staged);
            throw new IngestException(503, 'archive_unavailable', 'The archive is temporarily unavailable.', true);
        }
        clearstatcache(true, $target);
        if (is_file($target) && hash_file('sha256', $target) === $sha256) {
            $this->discard($staged);

            return $target;
        }
        if (!@rename($staged, $target)) {
            $this->discard($staged);
            throw new IngestException(503, 'archive_unavailable', 'The upload could not be stored. Please retry.', true);
        }

        return $target;
    }

    public function discard(string $staged): void
    {
        if (is_file($staged)) {
            @unlink($staged);
        }
    }

    public function remove(string $sha256, string $contentType): void
    {
        $path = $this->path($sha256, $contentType);
        if ($path !== null && is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }

    /** Removes staging leftovers of interrupted uploads (older than an hour). */
    public function cleanStaging(int $now): void
    {
        if ($this->root === null) {
            return;
        }
        foreach (glob($this->root . '/staging/*.part') ?: [] as $file) {
            if ((int) @filemtime($file) < $now - 3600) {
                @unlink($file);
            }
        }
    }

    private function ensureDir(string $dir): bool
    {
        return is_dir($dir) || @mkdir($dir, 0750, true) || is_dir($dir);
    }
}
