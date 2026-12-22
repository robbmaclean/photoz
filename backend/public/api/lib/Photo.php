<?php

declare(strict_types=1);

namespace Photoz;

/**
 * A published photo or collage. The internal path is never sent to clients.
 */
final readonly class Photo
{
    public function __construct(
        public string $filename,
        public string $path,
        public int $size,
        public int $modifiedAt,
        public int $width,
        public int $height,
        public string $contentType,
        public string $revision,
    ) {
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
        $encodedName = rawurlencode($this->filename);
        $version = rawurlencode($this->revision);
        // Originals are served through PHP (api/image.php) so access can be checked;
        // Apache never serves photobooth/ directly.
        $imageUrl = "{$config->apiUrl}/image.php?photo={$encodedName}&v={$version}";

        return [
            'id' => $this->filename,
            'filename' => $this->filename,
            'url' => $imageUrl,
            'downloadUrl' => "{$config->apiUrl}/download.php?photo={$encodedName}&v={$version}",
            'thumbnailUrl' => $config->thumbnails
                ? "{$config->apiUrl}/thumbnail.php?photo={$encodedName}&v={$version}"
                : $imageUrl,
            'takenAt' => gmdate('Y-m-d\TH:i:s\Z', $this->modifiedAt),
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'contentType' => $this->contentType,
            'revision' => $this->revision,
            'originalIds' => $originalIds,
            'collageId' => $collageId,
        ];
    }
}
