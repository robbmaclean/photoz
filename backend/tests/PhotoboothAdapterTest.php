<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\IngestException;
use Photoz\MediaFile;
use Photoz\PhotoboothAdapter;
use Photoz\PhotoboothAdapterFactory;
use Photoz\PhotoboothV9Adapter;
use Photoz\PhotoboothVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract every photobooth-app adapter must satisfy. A future v10 adapter is added to
 * adapters() (with its own valid sample metadata) and must pass the same tests.
 */
final class PhotoboothAdapterTest extends TestCase
{
    /** @return iterable<string, array{PhotoboothAdapter, array<string, mixed>}> */
    public static function adapters(): iterable
    {
        yield 'v9' => [new PhotoboothV9Adapter(), [
            'device_id' => 'booth-1',
            'photobooth_version' => '9.2.2',
            'identifier' => 'A1B2C3D4E5F60718293A4B5C6D7E8F90',
            'job_identifier' => '0f9e8d7c-6b5a-4938-2716-05f4e3d2c1b0',
            'revision' => 2,
            'media_type' => 'collage',
            'show_in_gallery' => true,
            'captured_at' => '2026-12-22T19:30:00-08:00',
            'capture_time_trusted' => true,
            'file_role' => 'processed',
            'filename' => 'collage.jpg',
            'content_type' => 'image/jpeg',
            'byte_size' => 1234,
            'sha256' => str_repeat('AB', 32),
            'photo_share_token_hash' => str_repeat('cd', 32),
            'component_order' => 3,
            'unknown_future_field' => 'ignored',
        ]];
    }

    #[DataProvider('adapters')]
    public function testNormalizesValidMetadata(PhotoboothAdapter $adapter, array $metadata): void
    {
        $m = $adapter->normalize($metadata);

        $this->assertSame('a1b2c3d4-e5f6-0718-293a-4b5c6d7e8f90', $m->identifier, 'UUIDs are normalized');
        $this->assertSame('0f9e8d7c-6b5a-4938-2716-05f4e3d2c1b0', $m->job);
        $this->assertSame(str_repeat('ab', 32), $m->sha256);
        $this->assertSame(MediaFile::PROCESSED, $m->role);
        $this->assertSame(1_797_996_600, $m->capturedAt);
        $this->assertSame('booth-1', $m->deviceId);
        $this->assertSame(3, $m->order);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function invalidFields(): iterable
    {
        yield 'version' => ['photobooth_version', '8.4.0', 'unsupported_version'];
        yield 'future major' => ['photobooth_version', '10.0.0', 'unsupported_version'];
        yield 'identifier' => ['identifier', 'not-a-uuid', 'invalid_metadata'];
        yield 'revision' => ['revision', -1, 'invalid_metadata'];
        yield 'media type' => ['media_type', 'hologram', 'invalid_metadata'];
        yield 'role' => ['file_role', 'thumbnail', 'invalid_metadata'];
        yield 'path traversal' => ['filename', '../../api/x.jpg', 'invalid_metadata'];
        yield 'executable' => ['filename', 'shell.php', 'invalid_metadata'];
        yield 'video' => ['content_type', 'video/mp4', 'unsupported_media_type'];
        yield 'hash' => ['sha256', 'abc', 'invalid_metadata'];
        yield 'time' => ['captured_at', 'yesterday', 'invalid_metadata'];
    }

    #[DataProvider('invalidFields')]
    public function testRejectsInvalidMetadataSafely(string $field, mixed $value, string $code): void
    {
        foreach (self::adapters() as [$adapter, $metadata]) {
            try {
                $adapter->normalize([$field => $value] + $metadata);
                $this->fail("{$field} should be rejected");
            } catch (IngestException $e) {
                $this->assertSame($code, $e->errorCode);
                $this->assertFalse($e->retryable, 'invalid metadata is never retried (and never deletes anything)');
            }
        }
    }

    public function testFactoryResolvesTheConfiguredVersion(): void
    {
        $this->assertInstanceOf(PhotoboothV9Adapter::class, PhotoboothAdapterFactory::for(PhotoboothVersion::V9));
        $this->assertSame(PhotoboothVersion::V9, PhotoboothVersion::fromSetting('unknown'));
        $this->assertSame([['value' => 'v9', 'label' => 'Version 9.x']], PhotoboothVersion::options());
        $this->assertSame('9.2.2', PhotoboothVersion::V9->verifiedRelease());
        foreach (PhotoboothVersion::cases() as $version) {
            $this->assertSame($version, PhotoboothAdapterFactory::for($version)->version());
        }
    }

    public function testV9AcceptsAll9xReleases(): void
    {
        $adapter = new PhotoboothV9Adapter();
        foreach (['9.0.0', '9.2.2', '9.10.1', 'v9.3.0', '9.2.2-rc1', '9.4'] as $version) {
            $this->assertTrue($adapter->supportsReportedVersion($version), $version);
        }
        foreach (['9', '19.0.0', '8.9.9', 'nine'] as $version) {
            $this->assertFalse($adapter->supportsReportedVersion($version), $version);
        }
    }
}
