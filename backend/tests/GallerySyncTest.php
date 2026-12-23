<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\DeviceRegistry;
use PHPUnit\Framework\TestCase;

/** GallerySync device API: authentication, archival, collages, revisions, events and deletion. */
final class GallerySyncTest extends TestCase
{
    use MediaFixtures;
    use BoothFixtures;

    /** Unix time for a wall-clock time in Los Angeles. */
    private static function la(string $time): int
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('America/Los_Angeles')))->getTimestamp();
    }

    private static function iso(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /** @return array<string, array<string, mixed>> photos of an event keyed by id (as admin) */
    private function photos(int $eventId = 1): array
    {
        return array_column($this->decode($this->call('listPhotos', ['event' => (string) $eventId], $this->adminCookieFor()))['photos'], null, 'id');
    }

    public function testUploadsRequireAnEnabledDeviceCredential(): void
    {
        $this->assertSame(401, $this->upload('nope-nope-nope-nope-nope')->status);
        $credential = $this->device();
        $this->assertSame(401, $this->upload($credential . 'x')->status);

        DeviceRegistry::forConfig($this->config())->setEnabled('booth-1', false);
        $response = $this->upload($credential);
        $this->assertSame(401, $response->status);
        $this->assertSame(['code' => 'unauthorized', 'message' => 'A valid device credential is required.', 'retryable' => false], $this->decode($response)['error']);
        $this->assertSame([], glob($this->root . '/archive/files/*/*') ?: []);
    }

    public function testFirstUploadArchivesAndCreatesAnActiveEvent(): void
    {
        $credential = $this->device();
        $bytes = $this->jpeg();
        $captured = self::la('2026-12-22 19:30:00');

        $response = $this->upload($credential, ['captured_at' => self::iso($captured), 'photo_share_token_hash' => hash('sha256', str_repeat('t', 43))], $bytes);
        $ack = $this->decode($response);

        $this->assertSame(201, $response->status);
        $this->assertSame('archived', $ack['status']);
        $this->assertSame(self::uuid('photo-1'), $ack['identifier']);
        $this->assertSame(hash('sha256', $bytes), $ack['sha256']);
        $this->assertTrue($ack['event_created']);
        $this->assertSame(['id' => '1', 'name' => 'Winter 2026', 'slug' => '2026-12-22', 'settings' => ['event_sharing_enabled' => true]], $ack['event']);
        $this->assertSame('registered', $ack['share_token']['status']);
        $this->assertArrayNotHasKey('pin', $ack['event']);
        $this->assertFileExists($this->root . '/archive/files/' . substr($ack['sha256'], 0, 2) . '/' . $ack['sha256'] . '.jpg');

        $events = $this->decode($this->call('listEvents'));
        $this->assertSame(1, $events['activeEventId']);
        $this->assertSame(1, $events['events'][0]['photoCount']);

        $photo = $this->photos()[self::uuid('photo-1')];
        $this->assertSame('gallerysync', $photo['source']);
        $this->assertSame(1, $photo['revisionNumber']);
        $image = $this->call('image', ['photo' => $photo['id'], 'file' => $ack['sha256']], $this->adminCookieFor());
        $this->assertSame(200, $image->status);
        $this->assertSame($bytes, file_get_contents((string) $image->file));
        $this->assertSame(401, $this->call('image', ['photo' => $photo['id'], 'file' => $ack['sha256']])->status, 'archived media needs access too');
    }

    public function testExactRetriesAreAcknowledgedWithoutDuplicates(): void
    {
        $credential = $this->device();
        $bytes = $this->jpeg();
        $this->assertSame(201, $this->upload($credential, [], $bytes)->status);

        $retry = $this->upload($credential, [], $bytes);

        $this->assertSame(200, $retry->status);
        $this->assertTrue($this->decode($retry)['duplicate']);
        $this->assertFalse($this->decode($retry)['event_created']);
        $this->assertCount(1, $this->photos());
        $this->assertCount(1, glob($this->root . '/archive/files/*/*') ?: []);
    }

    public function testConflictingContentForAnExistingRevisionIsRejected(): void
    {
        $credential = $this->device();
        $this->upload($credential, [], $this->jpeg());

        $response = $this->upload($credential, [], $this->jpeg());

        $this->assertSame(409, $response->status);
        $this->assertSame('revision_conflict', $this->decode($response)['error']['code']);
        $this->assertFalse($this->decode($response)['error']['retryable']);
    }

    public function testCorruptedTransfersAreRejectedAndNotPublished(): void
    {
        $credential = $this->device();
        $bytes = $this->jpeg();

        $response = $this->upload($credential, ['sha256' => hash('sha256', 'something else')], $bytes);
        $this->assertSame(422, $response->status);
        $this->assertSame('integrity_mismatch', $this->decode($response)['error']['code']);
        $this->assertTrue($this->decode($response)['error']['retryable']);

        $truncated = substr($bytes, 0, (int) (strlen($bytes) / 2));
        $this->assertSame('invalid_image', $this->decode($this->upload($credential, [], $truncated))['error']['code']);
        $this->assertSame('content_type_mismatch', $this->decode($this->upload($credential, ['content_type' => 'image/png', 'filename' => 'a.png'], $bytes))['error']['code']);
        $this->assertSame(415, $this->upload($credential, ['content_type' => 'video/mp4'], $bytes)->status);
        $this->assertSame(400, $this->upload($credential, ['filename' => '../evil.php'], $bytes)->status);

        $this->assertSame([], glob($this->root . '/archive/files/*/*') ?: []);
        $this->assertSame([], glob($this->root . '/archive/staging/*') ?: [], 'staging is cleaned up');
        $this->assertSame([], $this->decode($this->call('listEvents'))['events']);
    }

    public function testDevicesCannotSpoofEachOther(): void
    {
        $one = $this->device('booth-1');
        $two = $this->device('booth-2');
        $this->upload($one);

        $this->assertSame('device_mismatch', $this->decode($this->upload($two, ['device_id' => 'booth-1']))['error']['code']);
        $this->assertSame('identifier_conflict', $this->decode($this->upload($two, ['revision' => 2], device: 'booth-2'))['error']['code']);
        $this->assertSame('identifier_conflict', $this->decode($this->upload($two, ['identifier' => 'other'], device: 'booth-2'))['error']['code'], 'job belongs to booth-1');
        $this->assertSame(404, $this->deviceRequest($two, 'GET', 'media/' . self::uuid('photo-1'))->status);
        $this->assertSame(403, $this->deviceRequest($two, 'POST', 'deletions', ['operation_id' => self::uuid('op'), 'device_id' => 'booth-2', 'scope' => 'media', 'identifier' => self::uuid('photo-1')])->status);
        $this->assertCount(1, $this->photos());
    }

    public function testUnsupportedPhotoboothVersionsFailSafely(): void
    {
        $credential = $this->device();

        $response = $this->upload($credential, ['photobooth_version' => '10.0.1']);

        $this->assertSame(422, $response->status);
        $this->assertSame('unsupported_version', $this->decode($response)['error']['code']);
        $this->assertFalse($this->decode($response)['error']['retryable']);
    }

    public function testCollagesUseCaptureJobsAndComponentsArriveLate(): void
    {
        $credential = $this->device();
        $time = $this->now - 600;
        $this->upload($credential, ['identifier' => 'collage', 'job_identifier' => 'job', 'media_type' => 'collage', 'captured_at' => self::iso($time + 20)], $this->jpeg(20, 90));

        $photos = $this->photos();
        $this->assertSame([self::uuid('collage')], array_keys($photos), 'the finished collage is available before its components');

        foreach ([2, 0, 1] as $index) {
            $this->upload($credential, [
                'identifier' => "part{$index}",
                'job_identifier' => 'job',
                'show_in_gallery' => false,
                'component_index' => $index,
                'captured_at' => self::iso($time + $index),
            ]);
        }
        // A hidden component of another job whose visible item has not arrived stays hidden.
        $this->upload($credential, ['identifier' => 'orphan', 'job_identifier' => 'job-2', 'show_in_gallery' => false]);

        $photos = $this->photos();
        $this->assertSame([self::uuid('part0'), self::uuid('part1'), self::uuid('part2')], $photos[self::uuid('collage')]['originalIds']);
        $this->assertSame(self::uuid('collage'), $photos[self::uuid('part1')]['collageId']);
        $this->assertArrayNotHasKey(self::uuid('orphan'), $photos);
        $this->assertSame(1, $this->decode($this->call('listEvents'))['events'][0]['photoCount']);
    }

    public function testTheNewestRevisionIsShownRegardlessOfArrivalOrder(): void
    {
        $credential = $this->device();
        $original = $this->jpeg(120, 90);
        $this->upload($credential, ['revision' => 2, 'filename' => 'clicked.jpg']);
        $this->upload($credential, ['file_role' => 'original', 'revision' => 0], $original);
        $this->upload($credential, ['revision' => 1]);
        $retry = $this->upload($credential, ['file_role' => 'original', 'revision' => 2], $original);

        $photo = $this->photos()[self::uuid('photo-1')];

        $this->assertSame(2, $photo['revisionNumber']);
        $this->assertSame([2, 1], array_column($photo['revisions'], 'revision'));
        $this->assertCount(1, $photo['cameraOriginals'], 'an unchanged original is stored once');
        $this->assertSame(120, $photo['cameraOriginals'][0]['width']);
        $this->assertTrue($this->decode($retry)['duplicate']);
        $this->assertSame(1, $this->decode($this->call('listEvents'))['events'][0]['photoCount'], 'revisions are not separate photos');
    }

    public function testDelayedUploadsJoinTheirHistoricalEventOrGetTheirOwn(): void
    {
        $credential = $this->device();
        $this->addImage('legacy-a.jpg', self::la('2026-12-01 19:00'));
        $this->addImage('legacy-b.jpg', self::la('2026-12-01 22:00'));
        $this->upload($credential, ['identifier' => 'new', 'job_identifier' => 'job-new', 'captured_at' => self::iso(self::la('2026-12-12 20:00'))]);

        $late = $this->decode($this->upload($credential, ['identifier' => 'late', 'job_identifier' => 'job-late', 'captured_at' => self::iso(self::la('2026-12-01 21:00'))]));
        $gap = $this->decode($this->upload($credential, ['identifier' => 'gap', 'job_identifier' => 'job-gap', 'captured_at' => self::iso(self::la('2026-12-06 19:00'))]));
        $sameJob = $this->decode($this->upload($credential, ['identifier' => 'gap-part', 'job_identifier' => 'job-gap', 'show_in_gallery' => false, 'captured_at' => self::iso(self::la('2026-12-12 21:00'))]));

        $this->assertSame('1', $late['event']['id'], 'delayed upload joins the historical event');
        $this->assertSame('3', $gap['event']['id'], 'an upload between events gets its own event');
        $this->assertTrue($gap['event_created']);
        $this->assertSame('2026-12-06', $gap['event']['slug']);
        $this->assertSame('3', $sameJob['event']['id'], 'members of a capture job stay together');
        $events = $this->decode($this->call('listEvents', cookie: $this->adminCookieFor()));
        $this->assertSame(2, $events['activeEventId'], 'the newest event stays active');
        $this->assertSame(self::iso(self::la('2026-12-07 06:00')), array_column($events['events'], null, 'id')[3]['end']);
    }

    public function testSeveralBoothsShareTheAutomaticallyCreatedEvent(): void
    {
        $one = $this->device('booth-1');
        $two = $this->device('booth-2');

        $a = $this->decode($this->upload($one, ['identifier' => 'a', 'job_identifier' => 'job-a']));
        $b = $this->decode($this->upload($two, ['identifier' => 'b', 'job_identifier' => 'job-b'], device: 'booth-2'));

        $this->assertTrue($a['event_created']);
        $this->assertFalse($b['event_created']);
        $this->assertSame($a['event']['id'], $b['event']['id']);
        $this->assertCount(1, $this->decode($this->call('listEvents'))['events']);
    }

    public function testUntrustedImplausibleCaptureTimesFallBackToTheReceiptTime(): void
    {
        $credential = $this->device();

        $ack = $this->decode($this->upload($credential, ['captured_at' => '1970-01-01T00:00:00Z', 'capture_time_trusted' => false]));

        $this->assertSame((new \DateTimeImmutable('@' . $this->now))->setTimezone(new \DateTimeZone('America/Los_Angeles'))->format('Y-m-d'), $ack['event']['slug']);
    }

    public function testBoothDeletionsAreTombstonedIdempotentAndListed(): void
    {
        $credential = $this->device();
        $this->upload($credential, ['identifier' => 'collage', 'job_identifier' => 'job', 'media_type' => 'collage']);
        $this->upload($credential, ['identifier' => 'part', 'job_identifier' => 'job', 'show_in_gallery' => false]);
        $request = ['operation_id' => self::uuid('op-1'), 'device_id' => 'booth-1', 'scope' => 'job', 'job_identifier' => self::uuid('job')];

        $first = $this->decode($this->deviceRequest($credential, 'POST', 'deletions', $request));
        $again = $this->decode($this->deviceRequest($credential, 'POST', 'deletions', $request));

        $this->assertSame(2, $first['deleted_media']);
        $this->assertFalse($first['repeated']);
        $this->assertTrue($again['repeated']);
        $this->assertSame(2, $again['deleted_media']);
        $this->assertSame([], $this->photos());
        $this->assertSame([], glob($this->root . '/archive/files/*/*') ?: [], 'files are removed');
        $retry = $this->upload($credential, ['identifier' => 'collage', 'job_identifier' => 'job', 'media_type' => 'collage', 'revision' => 3]);
        $this->assertSame(410, $retry->status, 'a later revision cannot resurrect it');
        $this->assertSame('deleted', $this->decode($retry)['error']['code']);
        $this->assertSame(410, $this->upload($credential, ['identifier' => 'new-part', 'job_identifier' => 'job'])->status, 'nor another job member (old backup)');
        $this->assertSame('deleted', $this->decode($this->deviceRequest($credential, 'GET', 'media/' . self::uuid('part')))['status']);

        $page = $this->decode($this->deviceRequest($credential, 'GET', 'deletions'));
        $this->assertSame([['operation_id' => self::uuid('op-1'), 'scope' => 'job', 'job_identifier' => self::uuid('job'), 'origin' => 'device', 'deleted_at' => self::iso($this->now)]], $page['deletions']);
        $this->assertFalse($page['has_more']);
        $empty = $this->decode($this->deviceRequest($credential, 'GET', 'deletions', query: ['cursor' => $page['next_cursor']]));
        $this->assertSame([], $empty['deletions']);
        $this->assertSame(400, $this->deviceRequest($credential, 'GET', 'deletions', query: ['cursor' => 'bogus'])->status);
        $this->assertSame(409, $this->deviceRequest($credential, 'POST', 'deletions', ['scope' => 'media', 'identifier' => self::uuid('x')] + $request)->status);
    }

    public function testBoothDeletionOfAnUnknownItemStillPreventsItsUpload(): void
    {
        $credential = $this->device();
        $this->deviceRequest($credential, 'POST', 'deletions', ['operation_id' => self::uuid('op'), 'device_id' => 'booth-1', 'scope' => 'media', 'identifier' => self::uuid('photo-1')]);

        $this->assertSame(410, $this->upload($credential)->status);
    }

    public function testGalleryDeletionsReachTheOwningBoothOnly(): void
    {
        $one = $this->device('booth-1');
        $two = $this->device('booth-2');
        $this->upload($one, ['identifier' => 'collage', 'job_identifier' => 'job', 'media_type' => 'collage']);
        $this->upload($one, ['identifier' => 'part', 'job_identifier' => 'job', 'show_in_gallery' => false]);
        $this->upload($one, ['identifier' => 'single', 'job_identifier' => 'job-2']);
        $admin = $this->adminCookieFor();

        $this->assertSame(['deletedPhotos' => 2], $this->decode($this->call('changePhoto', [], $admin, ['photo' => self::uuid('collage'), 'action' => 'delete'])));
        $this->assertSame(['deletedPhotos' => 1], $this->decode($this->call('changePhoto', [], $admin, ['photo' => self::uuid('single'), 'action' => 'delete'])));

        $deletions = $this->decode($this->deviceRequest($one, 'GET', 'deletions'))['deletions'];
        $this->assertSame([['job', 'gallery'], ['media', 'gallery']], array_map(static fn (array $d): array => [$d['scope'], $d['origin']], $deletions));
        $this->assertSame(self::uuid('single'), $deletions[1]['identifier']);
        $this->assertSame([], $this->decode($this->deviceRequest($two, 'GET', 'deletions'))['deletions']);
        $this->assertSame(410, $this->upload($one, ['identifier' => 'single', 'job_identifier' => 'job-2', 'revision' => 2])->status);
    }

    public function testDeletingAnEventDeletesItsSyncedJobsAndRetiresItsSlug(): void
    {
        $credential = $this->device();
        $ack = $this->decode($this->upload($credential));
        $admin = $this->adminCookieFor();

        $this->assertSame(['deletedPhotos' => 1], $this->decode($this->call('changeEvent', [], $admin, ['id' => 1, 'action' => 'delete'])));

        $this->assertSame(410, $this->upload($credential, ['revision' => 2])->status);
        $next = $this->decode($this->upload($credential, ['identifier' => 'next', 'job_identifier' => 'job-next']));
        $this->assertSame('2', $next['event']['id']);
        $this->assertNotSame($ack['event']['slug'], $next['event']['slug'], 'slugs are never reused');
    }

    public function testLegacyCopiesOfSyncedOrDeletedContentAreHidden(): void
    {
        $credential = $this->device();
        $bytes = $this->jpeg();
        $this->upload($credential, ['filename' => 'booth-name.jpg'], $bytes);
        file_put_contents($this->mediaDir . '/booth-name.jpg', $bytes);
        touch($this->mediaDir . '/booth-name.jpg', $this->now - 300);

        $this->assertSame([self::uuid('photo-1')], array_keys($this->photos()), 'the rclone copy is not shown twice');
        $located = $this->decode($this->call('locate', ['photo' => 'booth-name.jpg']));
        $this->assertSame(self::uuid('photo-1'), $located['photoId'], 'old filename QR links open the synced photo');

        $this->call('changePhoto', [], $this->adminCookieFor(), ['photo' => self::uuid('photo-1'), 'action' => 'delete']);
        $this->assertSame([], $this->photos(), 'the legacy copy cannot bring a deleted photo back');
        $this->assertSame(404, $this->call('image', ['photo' => 'booth-name.jpg'], $this->adminCookieFor())->status);
    }

    public function testStatusAndEventSettingsEndpoints(): void
    {
        $credential = $this->device();
        $bytes = $this->jpeg();
        $this->upload($credential, ['photo_share_token_hash' => hash('sha256', str_repeat('q', 43))], $bytes);

        $status = $this->decode($this->deviceRequest($credential, 'GET', 'media/' . strtoupper(str_replace('-', '', self::uuid('photo-1')))));
        $this->assertSame('archived', $status['status']);
        $this->assertSame([['revision' => 1, 'sha256' => hash('sha256', $bytes), 'byte_size' => strlen($bytes), 'filename' => 'clicked.jpg', 'content_type' => 'image/jpeg']], $status['revisions']);
        $this->assertSame('registered', $status['share_token']['status']);
        $this->assertSame(404, $this->deviceRequest($credential, 'GET', 'media/' . self::uuid('unknown'))->status);

        $settings = $this->decode($this->deviceRequest($credential, 'GET', 'events/1/settings'));
        $this->assertSame('1', $settings['id']);
        $this->assertArrayNotHasKey('pin', $settings);
        $this->assertSame(404, $this->deviceRequest($credential, 'GET', 'events/99/settings')->status);
        $this->assertSame(405, $this->deviceRequest($credential, 'DELETE', 'media')->status);
        $this->assertSame(404, $this->deviceRequest($credential, 'GET', 'unknown')->status);
    }
}
