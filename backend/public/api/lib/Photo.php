<?php

declare(strict_types=1);

namespace Photoz;

/**
 * A gallery photo or collage: either a legacy file in mediaDir (rclone, id = filename) or the latest
 * processed revision of a GallerySync media item (id = media UUID). The internal path is never sent
 * to clients.
 */
final readonly class Photo
{
    public string $id;

    public function __construct(
        public string $filename,
        public string $path,
        public int $size,
        public int $modifiedAt,
        public int $width,
        public int $height,
        public string $contentType,
        public string $revision,
        string $id = '',
        public ?MediaRecord $media = null,
        public ?MediaFile $file = null,
    ) {
        $this->id = $id === '' ? $filename : $id;
    }

    /**
     * The gallery item for a GallerySync media record (its latest processed revision), or for one
     * specific file of it when $file is given. Null when nothing displayable has arrived yet.
     */
    public static function fromMedia(MediaRecord $media, MediaArchive $archive, ?MediaFile $file = null): ?self
    {
        $file ??= $media->latest();
        $path = $file === null ? null : $archive->path($file->sha256, $file->contentType);
        if ($file === null || $path === null) {
            return null;
        }

        return new self(
            filename: $file->filename,
            path: $path,
            size: $file->size,
            modifiedAt: self::effectiveTime($media),
            width: $file->width,
            height: $file->height,
            contentType: $file->contentType,
            revision: ($file->revision === null ? 'o' : 'r' . $file->revision) . '-' . substr($file->sha256, 0, 12),
            id: $media->id,
            media: $media,
            file: $file,
        );
    }

    /**
     * Time used for ordering and event assignment: the capture time when it is plausible (the booth
     * clock may be wrong), otherwise the time the gallery first received the item.
     */
    public static function effectiveTime(MediaRecord $media): int
    {
        $plausible = $media->capturedAt >= 1_420_070_400 && $media->capturedAt <= max($media->receivedAt, 1) + 600;

        return $media->captureTrusted || $plausible ? $media->capturedAt : $media->receivedAt;
    }

    /**
     * Serialises the photo according to contracts/photo-list.schema.json.
     *
     * @param list<string> $originalIds for a collage: the photos it was made from (oldest first)
     * @param string|null $collageId for an original: the collage it belongs to
     * @return array<string, mixed>
     */
    public function toApi(Config $config, array $originalIds = [], ?string $collageId = null): array
    {
        $media = $this->media;
        if ($media === null) {
            $query = 'photo=' . rawurlencode($this->filename) . '&v=' . rawurlencode($this->revision);
        } else {
            $query = 'photo=' . rawurlencode($this->id) . '&file=' . ($this->file?->sha256 ?? '');
        }
        $urls = self::urls($config, $query);
        $files = static function (array $list) use ($config, $media): array {
            return array_values(array_map(static fn (MediaFile $f): array => [
                'revision' => $f->revision,
                'role' => $f->role,
                'filename' => $f->filename,
                ...self::urls($config, 'photo=' . rawurlencode((string) $media?->id) . '&file=' . $f->sha256),
                'width' => $f->width,
                'height' => $f->height,
                'size' => $f->size,
                'contentType' => $f->contentType,
            ], $list));
        };

        return [
            'id' => $this->id,
            'filename' => $this->filename,
            ...$urls,
            'takenAt' => gmdate('Y-m-d\TH:i:s\Z', $this->modifiedAt),
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'contentType' => $this->contentType,
            'revision' => $this->revision,
            'originalIds' => $originalIds,
            'collageId' => $collageId,
            'source' => $media === null ? 'legacy' : 'gallerysync',
            'mediaType' => $media?->type,
            'revisionNumber' => $media?->latest()?->revision,
            'revisions' => $media === null ? [] : $files(array_reverse(array_values($media->revisions))),
            'cameraOriginals' => $media === null ? [] : $files($media->originals),
        ];
    }

    /** @return array{url: string, downloadUrl: string, thumbnailUrl: string} */
    private static function urls(Config $config, string $query): array
    {
        // Files are served through PHP so access can be checked; Apache never serves media directly.
        $imageUrl = "{$config->apiUrl}/image.php?{$query}";

        return [
            'url' => $imageUrl,
            'downloadUrl' => "{$config->apiUrl}/download.php?{$query}",
            'thumbnailUrl' => $config->thumbnails ? "{$config->apiUrl}/thumbnail.php?{$query}" : $imageUrl,
        ];
    }
}
