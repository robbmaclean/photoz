<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Upload metadata after version-specific interpretation. Everything outside the adapters works
 * with this normalized form only (see contracts/gallerysync-v1.openapi.yaml, MediaMetadata).
 */
final readonly class NormalizedMetadata
{
    public function __construct(
        public string $deviceId,
        public string $photoboothVersion,
        public string $identifier,
        public string $job,
        public int $revision,
        public string $type,
        public bool $visible,
        public int $capturedAt,
        public bool $captureTrusted,
        public string $role,
        public string $filename,
        public string $contentType,
        public int $byteSize,
        public string $sha256,
        public ?string $tokenHash,
        public ?int $order,
    ) {
    }
}
