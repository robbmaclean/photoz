<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Version-specific interpretation of what a photo booth sends. Gallery business logic (events,
 * storage, sharing, deletion) never looks at photobooth-app versions; it only sees NormalizedMetadata.
 */
interface PhotoboothAdapter
{
    public function version(): PhotoboothVersion;

    /** True when the installed photobooth-app version reported by a device is handled by this adapter. */
    public function supportsReportedVersion(string $reported): bool;

    /**
     * Validates and normalizes upload metadata.
     *
     * @param array<string, mixed> $metadata
     * @throws IngestException (unsupported_version, invalid_metadata, unsupported_media_type)
     */
    public function normalize(array $metadata): NormalizedMetadata;
}
