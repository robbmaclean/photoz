<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Discovers publishable photos in the configured media directory.
 *
 * The filesystem is the single source of truth; nothing is kept in memory
 * between requests. A file is published only when:
 *   1. its name is a safe, plain filename with an approved extension
 *      (this excludes rclone "*.partial" temporary uploads and dotfiles);
 *   2. it is a regular file, not a symlink, located directly in mediaDir;
 *   3. it is at least minBytes long;
 *   4. it has not changed for settleSeconds (based on both mtime and ctime,
 *      because rclone preserves the source mtime but cannot fake ctime);
 *   5. it is a decodable JPEG/PNG whose end-of-file marker is present.
 */
final class PhotoLibrary
{
    private const FILENAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 ._()~+\-]{0,250}$/';
    private const RECHECK_RECENT_SECONDS = 60;

    /** @var \Closure(): int */
    private \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly Config $config,
        private readonly MetadataCache $cache,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function isSafeFilename(mixed $filename): bool
    {
        if (!is_string($filename) || !preg_match(self::FILENAME_PATTERN, $filename)) {
            return false;
        }
        if (str_contains($filename, '..')) {
            return false;
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, $this->config->extensions, true);
    }

    /**
     * @return list<Photo> newest first; ties broken by filename (descending)
     */
    public function listPhotos(): array
    {
        $names = @scandir($this->config->mediaDir);
        if ($names === false) {
            throw new MediaUnavailableException('Media directory is not readable.');
        }

        $photos = [];
        $seen = [];
        foreach ($names as $name) {
            if (!$this->isSafeFilename($name)) {
                continue;
            }
            $seen[] = $name;
            $photo = $this->inspect($name);
            if ($photo !== null) {
                $photos[] = $photo;
            }
        }

        $this->cache->retainOnly($seen);
        $this->cache->save();

        usort($photos, static fn (Photo $a, Photo $b): int => [$b->modifiedAt, $b->filename] <=> [$a->modifiedAt, $a->filename]);

        return $photos;
    }

    /** Looks up a single published photo by its filename identifier. */
    public function findPhoto(mixed $filename): ?Photo
    {
        if (!$this->isSafeFilename($filename)) {
            return null;
        }
        $photo = $this->inspect($filename);
        $this->cache->save();

        return $photo;
    }

    /**
     * SHA-256 of a legacy file (cached by fingerprint). Used to recognise legacy copies of content that
     * arrived through GallerySync or was intentionally deleted.
     */
    public function contentHash(Photo $photo): ?string
    {
        clearstatcache(true, $photo->path);
        $stat = @stat($photo->path);
        if ($stat === false) {
            return null;
        }
        $fingerprint = "{$stat['size']}-{$stat['mtime']}-{$stat['ctime']}-{$stat['ino']}";
        $cached = $this->cache->hash($photo->filename, $fingerprint);
        if ($cached !== null) {
            return $cached;
        }
        $hash = @hash_file('sha256', $photo->path);
        if (!is_string($hash)) {
            return null;
        }
        $this->cache->putHash($photo->filename, $fingerprint, $hash);
        $this->cache->save();

        return $hash;
    }

    private function inspect(string $filename): ?Photo
    {
        $path = $this->config->mediaDir . DIRECTORY_SEPARATOR . $filename;

        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $realDir = realpath($this->config->mediaDir);
        $realPath = realpath($path);
        if ($realDir === false || $realPath === false || dirname($realPath) !== $realDir) {
            return null;
        }

        $stat = @stat($path);
        if ($stat === false || $stat['size'] < $this->config->minBytes) {
            return null;
        }

        $lastChange = max($stat['mtime'], $stat['ctime']);
        if (($this->clock)() - $lastChange < $this->config->settleSeconds) {
            return null;
        }

        $fingerprint = "{$stat['size']}-{$stat['mtime']}-{$stat['ctime']}-{$stat['ino']}";
        $cached = $this->cache->get($filename, $fingerprint);
        if ($cached !== null) {
            $info = $cached['valid']
                ? ['width' => (int) $cached['width'], 'height' => (int) $cached['height'], 'contentType' => (string) $cached['contentType']]
                : null;
        } else {
            $info = ImageValidator::inspect($path, $stat['size']);
            // Don't remember "incomplete" for files changed in the last minute: some file systems
            // (e.g. network/bind mounts) expose final size and timestamps before all content lands.
            if ($info !== null || ($this->clock)() - $lastChange > self::RECHECK_RECENT_SECONDS) {
                $this->cache->put($filename, $fingerprint, $info);
            }
        }

        if ($info === null) {
            return null;
        }

        return new Photo(
            filename: $filename,
            path: $realPath,
            size: $stat['size'],
            modifiedAt: $stat['mtime'],
            width: $info['width'],
            height: $info['height'],
            contentType: $info['contentType'],
            revision: substr(hash('sha256', $fingerprint), 0, 12),
        );
    }
}
