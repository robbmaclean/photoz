<?php

declare(strict_types=1);

namespace Photoz;

/** One immutable archived file of a GallerySync media item (a processed revision or a camera original). */
final readonly class MediaFile
{
    public const PROCESSED = 'processed';
    public const ORIGINAL = 'original';

    public function __construct(
        public string $sha256,
        public int $size,
        public string $contentType,
        public int $width,
        public int $height,
        public string $filename,
        public string $role,
        public ?int $revision,
        public int $receivedAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'sha256' => $this->sha256,
            'size' => $this->size,
            'contentType' => $this->contentType,
            'width' => $this->width,
            'height' => $this->height,
            'filename' => $this->filename,
            'role' => $this->role,
            'revision' => $this->revision,
            'receivedAt' => $this->receivedAt,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['sha256'],
            (int) $data['size'],
            (string) $data['contentType'],
            (int) $data['width'],
            (int) $data['height'],
            (string) $data['filename'],
            (string) $data['role'],
            isset($data['revision']) ? (int) $data['revision'] : null,
            (int) ($data['receivedAt'] ?? 0),
        );
    }

    public function extension(): string
    {
        return MediaArchive::extensionFor($this->contentType);
    }
}
