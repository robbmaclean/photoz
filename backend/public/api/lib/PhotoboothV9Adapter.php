<?php

declare(strict_types=1);

namespace Photoz;

/**
 * photobooth-app 9.x (verified with 9.2.2).
 *
 * v9 media items have a stable `identifier`, the capture job's `job_identifier`, a `media_type` of
 * image | collage | animation | video | multicamera and a `show_in_gallery` flag (collage/animation
 * components are hidden). Applying a filter keeps the identifier and increments the item's revision.
 */
final class PhotoboothV9Adapter implements PhotoboothAdapter
{
    private const MEDIA_TYPES = ['image', 'collage', 'animation', 'video', 'multicamera'];
    /** Field names GallerySync may use for the position of a component within its capture job. */
    private const ORDER_FIELDS = ['component_index', 'component_order', 'position'];

    public function version(): PhotoboothVersion
    {
        return PhotoboothVersion::V9;
    }

    public function supportsReportedVersion(string $reported): bool
    {
        return (bool) preg_match('/^v?9\.\d+(\.\d+)?([.+-][0-9A-Za-z.+-]*)?$/', trim($reported));
    }

    public function normalize(array $metadata): NormalizedMetadata
    {
        $reported = $metadata['photobooth_version'] ?? null;
        if (!is_string($reported) || !$this->supportsReportedVersion($reported)) {
            throw new IngestException(422, 'unsupported_version', sprintf(
                'This gallery is configured for photobooth-app %s; the device reported %s.',
                $this->version()->label(),
                is_string($reported) ? substr($reported, 0, 40) : 'no version',
            ));
        }

        $deviceId = MetadataRules::deviceId($metadata['device_id'] ?? null) ?? throw MetadataRules::invalid('device_id is missing or invalid.');
        $identifier = MetadataRules::uuid($metadata['identifier'] ?? null) ?? throw MetadataRules::invalid('identifier must be a UUID.');
        $job = MetadataRules::uuid($metadata['job_identifier'] ?? null) ?? throw MetadataRules::invalid('job_identifier must be a UUID.');
        $revision = MetadataRules::nonNegativeInt($metadata['revision'] ?? null) ?? throw MetadataRules::invalid('revision must be a whole number.');

        $type = $metadata['media_type'] ?? null;
        if (!is_string($type) || !in_array(strtolower($type), self::MEDIA_TYPES, true)) {
            throw MetadataRules::invalid('media_type must be one of ' . implode(', ', self::MEDIA_TYPES) . '.');
        }
        $visible = MetadataRules::bool($metadata['show_in_gallery'] ?? null) ?? throw MetadataRules::invalid('show_in_gallery must be a boolean.');
        $capturedAt = MetadataRules::time($metadata['captured_at'] ?? null) ?? throw MetadataRules::invalid('captured_at must be an ISO 8601 time.');
        $trusted = MetadataRules::bool($metadata['capture_time_trusted'] ?? false) ?? false;

        $role = $metadata['file_role'] ?? null;
        if ($role !== MediaFile::ORIGINAL && $role !== MediaFile::PROCESSED) {
            throw MetadataRules::invalid('file_role must be "original" or "processed".');
        }
        $filename = MetadataRules::filename($metadata['filename'] ?? null) ?? throw MetadataRules::invalid('filename must be a plain .jpg, .png or .gif file name.');
        $contentType = is_string($metadata['content_type'] ?? null) ? strtolower(trim($metadata['content_type'])) : '';
        if (!in_array($contentType, MetadataRules::CONTENT_TYPES, true)) {
            throw new IngestException(415, 'unsupported_media_type', 'Only JPEG, PNG and GIF files can be archived.');
        }
        $byteSize = MetadataRules::nonNegativeInt($metadata['byte_size'] ?? null) ?? throw MetadataRules::invalid('byte_size must be a whole number.');
        $sha256 = MetadataRules::sha256($metadata['sha256'] ?? null) ?? throw MetadataRules::invalid('sha256 must be 64 hexadecimal digits.');

        $tokenHash = null;
        if (($metadata['photo_share_token_hash'] ?? null) !== null) {
            $tokenHash = MetadataRules::sha256($metadata['photo_share_token_hash']) ?? throw MetadataRules::invalid('photo_share_token_hash must be a SHA-256 hex digest.');
        }

        $order = null;
        foreach (self::ORDER_FIELDS as $field) {
            if (($metadata[$field] ?? null) !== null) {
                $order = MetadataRules::nonNegativeInt($metadata[$field]) ?? throw MetadataRules::invalid("{$field} must be a whole number.");
                break;
            }
        }

        return new NormalizedMetadata(
            deviceId: $deviceId,
            photoboothVersion: trim($reported),
            identifier: $identifier,
            job: $job,
            revision: $revision,
            type: strtolower($type),
            visible: $visible,
            capturedAt: $capturedAt,
            captureTrusted: $trusted,
            role: $role,
            filename: $filename,
            contentType: $contentType,
            byteSize: $byteSize,
            sha256: $sha256,
            tokenHash: $tokenHash,
            order: $order,
        );
    }
}
