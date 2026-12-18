<?php

declare(strict_types=1);

namespace Photoz;

final readonly class Config
{
    /**
     * @param list<string> $extensions
     */
    public function __construct(
        public string $mediaDir,
        public string $mediaUrl,
        public string $apiUrl,
        public ?string $cacheDir,
        public array $extensions = ['jpg', 'jpeg', 'png'],
        public int $settleSeconds = 2,
        public int $minBytes = 1024,
        public bool $thumbnails = true,
        public int $thumbnailMaxSize = 720,
        public int $thumbnailQuality = 80,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        return new self(
            mediaDir: rtrim((string) $values['mediaDir'], '/\\'),
            mediaUrl: trim((string) $values['mediaUrl'], '/'),
            apiUrl: trim((string) $values['apiUrl'], '/'),
            cacheDir: isset($values['cacheDir']) ? rtrim((string) $values['cacheDir'], '/\\') : null,
            extensions: array_values(array_map(
                static fn ($ext): string => strtolower((string) $ext),
                (array) ($values['extensions'] ?? ['jpg', 'jpeg', 'png']),
            )),
            settleSeconds: (int) ($values['settleSeconds'] ?? 2),
            minBytes: (int) ($values['minBytes'] ?? 1024),
            thumbnails: (bool) ($values['thumbnails'] ?? true),
            thumbnailMaxSize: (int) ($values['thumbnailMaxSize'] ?? 720),
            thumbnailQuality: (int) ($values['thumbnailQuality'] ?? 80),
        );
    }
}
