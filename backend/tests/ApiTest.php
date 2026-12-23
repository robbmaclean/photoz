<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\Api;
use Photoz\Request;
use Photoz\Response;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    use MediaFixtures;

    private function get(string $method, array $query = [], ?string $cookie = null, ?string $ifNoneMatch = null): Response
    {
        return $this->api()->{$method}(new Request('GET', $query, sessionCookie: $cookie, ifNoneMatch: $ifNoneMatch, now: $this->now));
    }

    private function post(string $method, array $body, ?string $cookie = null, string $ip = '10.0.0.1'): Response
    {
        return $this->api()->{$method}(new Request('POST', [], (string) json_encode($body), $cookie, contentType: 'application/json', ip: $ip, now: $this->now));
    }

    /** Unlocks with a PIN and returns the session cookie value. */
    private function unlock(string $pin, ?int $eventId = null, ?string $cookie = null): string
    {
        $response = $this->post('session', $eventId === null ? ['pin' => $pin, 'admin' => true] : ['pin' => $pin, 'eventId' => $eventId], $cookie);
        $this->assertSame(200, $response->status, $response->body);
        preg_match('/^photoz_session=([^;]*)/', $response->headers['Set-Cookie'], $m);

        return $m[1];
    }

    private function json(Response $response): array
    {
        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testEventsListIsPublicButHidesPins(): void
    {
        $this->addImage('a.jpg', 1_700_000_000);

        $data = $this->json($this->get('listEvents'));

        $this->assertSame(1, $data['activeEventId']);
        $this->assertFalse($data['admin']);
        $this->assertSame(1, $data['events'][0]['photoCount']);
        $this->assertSame('', $data['events'][0]['name']);
        $this->assertFalse($data['events'][0]['unlocked']);
        $this->assertArrayNotHasKey('pin', $data['events'][0]);
    }

    public function testAdminSeesEventPins(): void
    {
        $this->addImage('a.jpg');
        $cookie = $this->unlock('1234');

        $data = $this->json($this->get('listEvents', cookie: $cookie));

        $this->assertTrue($data['admin']);
        $this->assertSame('1001', $data['events'][0]['pin']);
        $this->assertTrue($data['events'][0]['unlocked']);
    }

    public function testPhotosRequireAnUnlockedEvent(): void
    {
        $this->addImage('a b.jpg', 1_700_000_000);
        $this->get('listEvents');

        $locked = $this->get('listPhotos', ['event' => '1']);
        $this->assertSame(401, $locked->status);
        $this->assertSame('locked', $this->json($locked)['error']['code']);

        $cookie = $this->unlock('1001', 1);
        $response = $this->get('listPhotos', ['event' => '1'], $cookie);
        $photo = $this->json($response)['photos'][0];

        $this->assertSame(200, $response->status);
        $this->assertSame('private, no-cache', $response->headers['Cache-Control']);
        $this->assertSame('a b.jpg', $photo['id']);
        $this->assertSame('2023-11-14T22:13:20Z', $photo['takenAt']);
        $this->assertStringStartsWith('api/image.php?photo=a%20b.jpg&v=', $photo['url']);
        $this->assertStringNotContainsString($this->root, $response->body, 'must not expose filesystem paths');
    }

    public function testEventPinOnlyUnlocksItsOwnEvent(): void
    {
        $this->addImage('old.jpg', 1_700_000_000);
        $this->addImage('new.jpg', 1_700_500_000);
        $this->get('listEvents');

        $cookie = $this->unlock('1001', 1);

        $this->assertSame(200, $this->get('listPhotos', ['event' => '1'], $cookie)->status);
        $this->assertSame(401, $this->get('listPhotos', ['event' => '2'], $cookie)->status);
        $this->assertSame(401, $this->get('image', ['photo' => 'new.jpg'], $cookie)->status);
        $this->assertSame(403, $this->post('session', ['pin' => '1001', 'eventId' => 2])->status);
    }

    public function testGuestUnlockEffectivelyNeverExpiresButAdminDoes(): void
    {
        $this->addImage('a.jpg', 1_700_000_000);
        $this->get('listEvents');
        $cookie = $this->unlock('1001', 1);
        $cookie = $this->unlock('1234', cookie: $cookie);
        $this->assertNotNull($this->json($this->get('listEvents', cookie: $cookie))['adminExpiresAt']);

        $this->now += 16 * 60;
        $events = $this->json($this->get('listEvents', cookie: $cookie));
        $this->assertFalse($events['admin'], 'admin expires after 15 minutes by default');
        $this->assertNull($events['adminExpiresAt']);
        $this->assertTrue($events['events'][0]['unlocked'], '...and the browser falls back to its guest unlock');

        $this->now += 399 * 86400;
        $this->assertSame(200, $this->get('listPhotos', ['event' => '1'], $cookie)->status);
    }

    public function testTamperedCookieIsIgnored(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $cookie = $this->unlock('1001', 1);
        [$payload, $signature] = explode('.', $cookie);
        $forged = rtrim(strtr(base64_encode('{"a":9999999999,"e":{}}'), '+/', '-_'), '=') . '.' . $signature;

        $this->assertSame(401, $this->get('listPhotos', ['event' => '1'], $forged)->status);
    }

    public function testWrongPinsAreThrottled(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        for ($i = 0; $i < 8; $i++) {
            $this->assertSame(403, $this->post('session', ['pin' => '0000', 'eventId' => 1])->status);
        }

        $blocked = $this->post('session', ['pin' => '1001', 'eventId' => 1]);
        $this->assertSame(429, $blocked->status);
        $this->assertSame(200, $this->post('session', ['pin' => '1001', 'eventId' => 1], ip: '10.0.0.2')->status, 'other visitors are unaffected');

        $this->now += 16 * 60;
        $this->assertSame(200, $this->post('session', ['pin' => '1001', 'eventId' => 1])->status, 'throttle expires');
    }

    public function testCorrectPinDoesNotResetFailures(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        for ($i = 0; $i < 7; $i++) {
            $this->post('session', ['pin' => '0000', 'eventId' => 1]);
        }
        $this->assertSame(200, $this->post('session', ['pin' => '1001', 'eventId' => 1])->status);
        $this->assertSame(403, $this->post('session', ['pin' => '0000', 'eventId' => 1])->status);
        $this->assertSame(429, $this->post('session', ['pin' => '1001', 'eventId' => 1])->status, 'still blocked after 8 failures');
    }

    public function testSiteWideLockoutEscalates(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $guess = function (int $n): void {
            for ($i = 0; $i < $n; $i++) {
                $this->post('session', ['pin' => '0000', 'eventId' => 1], ip: "203.0.113.{$i}");
            }
        };

        $guess(30); // distributed guessing from 30 addresses
        $this->assertSame(429, $this->post('session', ['pin' => '1001', 'eventId' => 1], ip: '198.51.100.7')->status);

        $this->now += 61 * 60;
        $this->assertSame(200, $this->post('session', ['pin' => '1001', 'eventId' => 1], ip: '198.51.100.7')->status, 'first lockout lasts 1 h');

        $guess(30);
        $this->now += 61 * 60;
        $this->assertSame(429, $this->post('session', ['pin' => '1001', 'eventId' => 1], ip: '198.51.100.7')->status, 'second lockout lasts 2 h');
        $this->now += 60 * 60;
        $this->assertSame(200, $this->post('session', ['pin' => '1001', 'eventId' => 1], ip: '198.51.100.7')->status);
    }

    public function testDefaultAdminPinOnlyWorksLocallyOrDuringTheFirstDay(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $public = '198.51.100.20';

        $this->assertSame(200, $this->post('session', ['pin' => '1234', 'admin' => true], ip: $public)->status, 'grace period after install');

        $this->now += 25 * 3600;
        $refused = $this->post('session', ['pin' => '1234', 'admin' => true], ip: $public);
        $this->assertSame(403, $refused->status);
        $this->assertSame('forbidden', $this->json($refused)['error']['code']);
        $this->assertSame(200, $this->post('session', ['pin' => '1234', 'admin' => true], ip: '192.168.1.5')->status, 'local network (dev)');

        $custom = $this->api(['adminPin' => '4826'])->session(new Request('POST', [], '{"pin":"4826","admin":true}', contentType: 'application/json', ip: $public, now: $this->now));
        $this->assertSame(200, $custom->status);
        $this->assertSame(403, $this->api(['adminPin' => '4826'])->session(new Request('POST', [], '{"pin":"1234","admin":true}', contentType: 'application/json', ip: '192.168.1.5', now: $this->now))->status);
    }

    public function testGuestAndAdminSignInsAreSeparate(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');

        $this->assertSame(403, $this->post('session', ['pin' => '1234', 'eventId' => 1])->status, 'admin PIN is refused at a guest prompt');
        $this->assertSame(403, $this->post('session', ['pin' => '1001', 'admin' => true])->status, 'event PIN is refused at the admin prompt');
        $this->assertSame(400, $this->post('session', ['pin' => '1001'])->status, 'a guest sign-in needs an event');
    }

    public function testGuestSignOutForgetsOnlyThatEvent(): void
    {
        $this->addImage('old.jpg', 1_700_000_000);
        $this->addImage('new.jpg', 1_700_500_000);
        $this->get('listEvents');
        $cookie = $this->unlock('1001', 1);
        $cookie = $this->unlock('1002', 2, $cookie);
        $cookie = $this->unlock('1234', cookie: $cookie);
        $this->assertSame([1, 2], $this->json($this->get('listEvents', cookie: $cookie))['unlockedEventIds']);

        $response = $this->post('session', ['action' => 'forget', 'eventId' => 2], $cookie);
        preg_match('/^photoz_session=([^;]*)/', $response->headers['Set-Cookie'], $m);

        $this->assertSame(['admin' => true, 'unlockedEventIds' => [1]], $this->json($response));
        $this->assertSame([1], $this->json($this->get('listEvents', cookie: $m[1]))['unlockedEventIds']);
    }

    public function testAdminLockKeepsEventUnlocks(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $cookie = $this->unlock('1001', 1);
        $cookie = $this->unlock('1234', cookie: $cookie);

        $response = $this->post('session', ['action' => 'lock'], $cookie);
        preg_match('/^photoz_session=([^;]*)/', $response->headers['Set-Cookie'], $m);

        $this->assertSame(['admin' => false, 'unlockedEventIds' => [1]], $this->json($response));
        $this->assertSame(200, $this->get('listPhotos', ['event' => '1'], $m[1])->status);
    }

    public function testSessionRequiresJson(): void
    {
        $response = $this->api()->session(new Request('POST', [], 'pin=1234', contentType: 'application/x-www-form-urlencoded'));
        $this->assertSame(400, $response->status);
    }

    public function testMatchingEtagReturns304WithoutBody(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $cookie = $this->unlock('1234');
        $etag = $this->get('listPhotos', ['event' => '1'], $cookie)->headers['ETag'];

        $response = $this->get('listPhotos', ['event' => '1'], $cookie, $etag);
        $this->assertSame(304, $response->status);
        $this->assertSame('', $response->body);

        $this->addImage('b.jpg', 1_700_000_100);
        $this->assertSame(200, $this->get('listPhotos', ['event' => '1'], $cookie, $etag)->status);
    }

    public function testEtagComparisonToleratesCompressionSuffixesAndWeakTags(): void
    {
        $this->assertTrue(Api::etagMatches('"abc-gzip"', '"abc"'));
        $this->assertTrue(Api::etagMatches('W/"abc"', '"abc"'));
        $this->assertTrue(Api::etagMatches('"x", "abc-br"', '"abc"'));
        $this->assertFalse(Api::etagMatches('"abcd"', '"abc"'));
    }

    public function testEmptyGalleryHasNoEvents(): void
    {
        $this->assertSame(['activeEventId' => null, 'admin' => false, 'adminExpiresAt' => null, 'unlockedEventIds' => [], 'unassignedPhotoCount' => 0, 'events' => []], $this->json($this->get('listEvents')));
    }

    public function testInvalidAndUnknownEvents(): void
    {
        $this->assertSame(400, $this->get('listPhotos')->status);
        $this->assertSame(400, $this->get('listPhotos', ['event' => '../1'])->status);
        $this->assertSame(404, $this->get('listPhotos', ['event' => '99'])->status);
    }

    public function testMissingMediaDirectoryReturns503(): void
    {
        $response = $this->api(['mediaDir' => $this->root . '/missing'])->listEvents(new Request());
        $this->assertSame(503, $response->status);
        $this->assertStringNotContainsString($this->root, $response->body);
    }

    public function testRejectsUnsupportedMethods(): void
    {
        $response = $this->api()->listPhotos(new Request('POST'));
        $this->assertSame(405, $response->status);
        $this->assertSame('GET, HEAD', $response->headers['Allow']);
        $this->assertSame(405, $this->api()->download(new Request('DELETE', ['photo' => 'a.jpg']))->status);
        $this->assertSame(405, $this->api()->changeEvent(new Request('PUT'))->status);
    }

    public function testLocateFindsTheEventOfAPhoto(): void
    {
        $this->addImage('old.jpg', 1_700_000_000);
        $this->addImage('New.JPG', 1_700_500_000);

        $this->assertSame(['eventId' => 2, 'slug' => '2023-11-20', 'photoId' => 'New.JPG'], $this->json($this->get('locate', ['photo' => 'New.JPG'])));
        $this->assertSame(2, $this->json($this->get('locate', ['photo' => 'new.jpg']))['eventId']);
        $this->assertSame(404, $this->get('locate', ['photo' => 'missing.jpg'])->status);
        $this->assertSame(400, $this->get('locate', ['photo' => '../old.jpg'])->status);
    }

    public function testImagesDownloadsAndThumbnailsRequireUnlock(): void
    {
        $path = $this->addImage('photo.jpg');
        $this->get('listEvents');

        foreach (['image', 'download', 'thumbnail'] as $endpoint) {
            $this->assertSame(401, $this->get($endpoint, ['photo' => 'photo.jpg'])->status, $endpoint);
        }

        $cookie = $this->unlock('1001', 1);
        $image = $this->get('image', ['photo' => 'photo.jpg'], $cookie);
        $download = $this->get('download', ['photo' => 'photo.jpg'], $cookie);

        $this->assertSame(realpath($path), $image->file);
        $this->assertSame('private, max-age=86400', $image->headers['Cache-Control']);
        $this->assertSame('attachment; filename="photo.jpg"; filename*=UTF-8\'\'photo.jpg', $download->headers['Content-Disposition']);
        $this->assertSame('nosniff', $download->headers['X-Content-Type-Options']);
    }

    public function testDownloadRejectsUnsafeNames(): void
    {
        file_put_contents($this->root . '/secret.jpg', self::imageBytes('jpg'));
        touch($this->root . '/secret.jpg', 1_700_000_000);
        $cookie = $this->unlock('1234');

        foreach (['../secret.jpg', '../../../../../etc/passwd', 'x.php', null, ['a']] as $name) {
            $response = $this->get('download', ['photo' => $name], $cookie);
            $this->assertSame(400, $response->status);
            $this->assertNull($response->file);
        }
    }

    public function testMissingOrIncompletePhotoIs404(): void
    {
        $cookie = $this->unlock('1234');
        $this->assertSame(404, $this->get('download', ['photo' => 'missing.jpg'], $cookie)->status);

        file_put_contents($this->mediaDir . '/broken.jpg', substr(self::imageBytes('jpg', 300, 300), 0, 600));
        touch($this->mediaDir . '/broken.jpg', 1_700_000_000);
        $this->assertSame(404, $this->get('image', ['photo' => 'broken.jpg'], $cookie)->status);
    }

    public function testThumbnailIsGeneratedInCacheDirectory(): void
    {
        $this->addImage('big.png', 1_700_000_000, 1600, 400);
        $this->get('listEvents');
        $cookie = $this->unlock('1234');

        $response = $this->api(['thumbnailMaxSize' => 200])->thumbnail(new Request('GET', ['photo' => 'big.png'], sessionCookie: $cookie, now: $this->now));

        $this->assertSame(200, $response->status);
        $this->assertStringStartsWith($this->cacheDir . '/thumbnails/', (string) $response->file);
        [$width, $height] = getimagesize((string) $response->file);
        $this->assertSame([200, 50], [$width, $height]);
    }

    public function testOnlyAdminsCanChangeEvents(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $eventCookie = $this->unlock('1001', 1);

        $body = ['id' => 1, 'action' => 'update', 'name' => 'Party', 'start' => '2023-11-14T00:00:00Z', 'end' => '2023-11-15T00:00:00Z'];
        $this->assertSame(403, $this->post('changeEvent', $body)->status);
        $this->assertSame(403, $this->post('changeEvent', $body, $eventCookie)->status);
        $this->assertSame(403, $this->post('changeEvent', ['id' => 1, 'action' => 'delete'], $eventCookie)->status);
        $this->assertFileExists($this->mediaDir . '/a.jpg');
    }

    public function testAdminCanRenameAndRescheduleAnEvent(): void
    {
        $this->addImage('a.jpg', 1_700_000_000);
        $this->get('listEvents');
        $cookie = $this->unlock('1234');

        $response = $this->post('changeEvent', [
            'id' => 1, 'action' => 'update', 'name' => "  Smith\u{0007} Wedding ",
            'start' => '2023-11-14T12:00:00-08:00', 'end' => '2023-11-15T02:00:00-08:00',
        ], $cookie);
        $event = $this->json($this->get('listEvents', cookie: $cookie))['events'][0];

        $this->assertSame(200, $response->status);
        $this->assertSame('Smith  Wedding', $event['name']);
        $this->assertSame('2023-11-14T20:00:00Z', $event['start']);
        $this->assertSame('2023-11-15T10:00:00Z', $event['end']);
    }

    public function testEventUpdateValidation(): void
    {
        $cookie = $this->unlock('1234');
        $base = ['id' => 1, 'action' => 'update', 'name' => 'x', 'start' => '2023-11-15T00:00:00Z', 'end' => '2023-11-14T00:00:00Z'];

        $this->assertSame(400, $this->post('changeEvent', $base, $cookie)->status, 'end before start');
        $this->assertSame(400, $this->post('changeEvent', ['end' => 'tomorrow'] + $base, $cookie)->status);
        $this->assertSame(400, $this->post('changeEvent', ['name' => str_repeat('x', 81), 'end' => '2023-11-16T00:00:00Z'] + $base, $cookie)->status);
        $this->assertSame(404, $this->post('changeEvent', ['id' => 9, 'end' => '2023-11-16T00:00:00Z'] + $base, $cookie)->status);
    }

    public function testAdminCanDeleteAnEventAndItsPhotos(): void
    {
        $this->addImage('old.jpg', 1_700_000_000);
        $this->addImage('new1.jpg', 1_700_500_000);
        $this->addImage('new2.jpg', 1_700_500_100);
        $cookie = $this->unlock('1234');
        $this->get('listEvents');

        $response = $this->post('changeEvent', ['id' => 2, 'action' => 'delete'], $cookie);

        $this->assertSame(['deletedPhotos' => 2], $this->json($response));
        $this->assertFileDoesNotExist($this->mediaDir . '/new1.jpg');
        $this->assertFileExists($this->mediaDir . '/old.jpg');
        $events = $this->json($this->get('listEvents', cookie: $cookie));
        $this->assertSame([1], array_column($events['events'], 'id'));
        $this->assertSame(1, $events['activeEventId']);

        // Photobooth-App's sync re-uploads the file: it stays hidden and does not start a new event.
        $this->addImage('new1.jpg', 1_700_500_000);
        $events = $this->json($this->get('listEvents', cookie: $cookie));
        $this->assertSame([1], array_column($events['events'], 'id'));
        $this->assertSame(404, $this->get('image', ['photo' => 'new1.jpg'], $cookie)->status);
    }

    public function testAdminCanChangeAnEventPin(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $cookie = $this->unlock('1234');
        $base = ['id' => 1, 'action' => 'update', 'name' => '', 'start' => '2023-11-14T00:00:00Z', 'end' => '2023-11-15T00:00:00Z'];

        $this->assertSame(400, $this->post('changeEvent', ['pin' => '12'] + $base, $cookie)->status);
        $this->assertSame(400, $this->post('changeEvent', ['pin' => '1234'] + $base, $cookie)->status, 'must differ from the admin PIN');
        $this->assertSame(200, $this->post('changeEvent', ['pin' => '2468'] + $base, $cookie)->status);

        $this->assertSame('2468', $this->json($this->get('listEvents', cookie: $cookie))['events'][0]['pin']);
        $this->assertSame(200, $this->post('session', ['pin' => '2468', 'eventId' => 1], ip: '10.9.9.9')->status);
    }

    public function testAPublicEventIsOpenToEveryone(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $cookie = $this->unlock('1234');
        $base = ['id' => 1, 'action' => 'update', 'name' => '', 'start' => '2023-11-14T00:00:00Z', 'end' => '2023-11-15T00:00:00Z'];
        $pin = $this->json($this->get('listEvents', cookie: $cookie))['events'][0]['pin'];

        $this->assertSame('pin', $this->json($this->get('listEvents'))['events'][0]['visibility'], 'new events are PIN-protected');
        $this->assertSame(400, $this->post('changeEvent', ['pin' => ''] + $base, $cookie)->status, 'an empty PIN is no longer allowed');
        $this->assertSame(400, $this->post('changeEvent', ['visibility' => 'open'] + $base, $cookie)->status);
        $this->assertSame(200, $this->post('changeEvent', ['visibility' => 'public'] + $base, $cookie)->status);

        $event = $this->json($this->get('listEvents'))['events'][0];
        $this->assertSame('public', $event['visibility']);
        $this->assertSame('open', $event['access']);
        $this->assertTrue($event['unlocked']);
        $this->assertArrayNotHasKey('pin', $event);
        $this->assertSame(200, $this->get('listPhotos', ['event' => '1'])->status);
        $this->assertSame(200, $this->get('image', ['photo' => 'a.jpg'])->status);
        $this->assertSame(403, $this->post('session', ['pin' => $pin, 'eventId' => 1], ip: '10.9.9.9')->status, 'the stored PIN of a public event never signs in');

        $this->assertSame(200, $this->post('changeEvent', ['visibility' => 'pin'] + $base, $cookie)->status, 'the stored PIN is kept');
        $this->assertSame('pin', $this->json($this->get('listEvents'))['events'][0]['visibility']);
        $this->assertSame(401, $this->get('listPhotos', ['event' => '1'])->status, 'PIN protection locks it again');
    }

    public function testEventsWithoutAPinFromOlderVersionsArePublicAndNeedAPinToBeProtected(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $file = $this->root . '/data/events.json';
        $data = json_decode((string) file_get_contents($file), true);
        $data['events'][0]['pin'] = '';
        unset($data['events'][0]['visibility']);
        file_put_contents($file, json_encode($data));
        $cookie = $this->unlock('1234');
        $base = ['id' => 1, 'action' => 'update', 'name' => '', 'start' => '2023-11-14T00:00:00Z', 'end' => '2023-11-15T00:00:00Z'];

        $this->assertSame('public', $this->json($this->get('listEvents'))['events'][0]['visibility']);
        $this->assertSame(400, $this->post('changeEvent', ['visibility' => 'pin'] + $base, $cookie)->status, 'a PIN-protected event needs a PIN');
        $this->assertSame(200, $this->post('changeEvent', ['visibility' => 'private'] + $base, $cookie)->status, 'private events need no PIN');
        $this->assertSame(200, $this->post('changeEvent', ['visibility' => 'pin', 'pin' => '2468'] + $base, $cookie)->status);
        $this->assertSame(200, $this->post('session', ['pin' => '2468', 'eventId' => 1], ip: '10.9.9.9')->status);
    }

    public function testCollagesListTheirOriginals(): void
    {
        foreach ([0, 5, 10, 15] as $i => $offset) {
            $this->addImage("shot{$i}.jpg", 1_700_000_000 + $offset, 64, 48);
        }
        $this->addImage('strip.jpg', 1_700_000_031, 20, 90);
        $this->addImage('later.jpg', 1_700_000_500, 64, 48);
        $cookie = $this->unlock('1234');
        $this->get('listEvents');

        $photos = array_column($this->json($this->get('listPhotos', ['event' => '1'], $cookie))['photos'], null, 'id');

        $this->assertSame(['shot1.jpg', 'shot2.jpg', 'shot3.jpg'], $photos['strip.jpg']['originalIds'], 'shot0 is more than 30 s before the strip');
        $this->assertSame('strip.jpg', $photos['shot3.jpg']['collageId']);
        $this->assertNull($photos['shot0.jpg']['collageId']);
        $this->assertNull($photos['later.jpg']['collageId']);
        $this->assertSame([], $photos['later.jpg']['originalIds']);
    }

    public function testAdminCanDeleteAPhotoOrACollageWithItsOriginals(): void
    {
        foreach ([0, 10, 20] as $i => $offset) {
            $this->addImage("shot{$i}.jpg", 1_700_000_000 + $offset, 64, 48);
        }
        $this->addImage('strip.jpg', 1_700_000_025, 20, 90);
        $this->addImage('single.jpg', 1_700_000_900, 64, 48);
        $cookie = $this->unlock('1234');
        $this->get('listEvents');

        $this->assertSame(403, $this->post('changePhoto', ['photo' => 'single.jpg', 'action' => 'delete'], $this->unlock('1001', 1, null))->status, 'guests cannot delete');
        $this->assertSame(['deletedPhotos' => 1], $this->json($this->post('changePhoto', ['photo' => 'single.jpg', 'action' => 'delete'], $cookie)));
        $this->assertSame(['deletedPhotos' => 4], $this->json($this->post('changePhoto', ['photo' => 'strip.jpg', 'action' => 'delete'], $cookie)));

        $this->assertSame([], array_values(array_diff(scandir($this->mediaDir), ['.', '..'])));
        $this->assertSame(404, $this->post('changePhoto', ['photo' => 'strip.jpg', 'action' => 'delete'], $cookie)->status);
        $this->assertSame(400, $this->post('changePhoto', ['photo' => '../x.jpg', 'action' => 'delete'], $cookie)->status);

        $this->addImage('single.jpg', 1_700_000_900, 64, 48); // re-uploaded by sync
        $this->assertSame([], $this->json($this->get('listPhotos', ['event' => '1'], $cookie))['photos']);
    }

    public function testEndedEventsWithoutPhotosAreHiddenAndNeverCurrent(): void
    {
        $this->addImage('old.jpg', 1_700_000_000);
        $this->addImage('test.jpg', 1_700_500_000);
        $cookie = $this->unlock('1234');
        $this->get('listEvents');

        $this->assertSame(['deletedPhotos' => 1], $this->json($this->post('changePhoto', ['photo' => 'test.jpg', 'action' => 'delete'], $cookie)));

        foreach ([null, $cookie] as $who) {
            $events = $this->json($this->get('listEvents', cookie: $who));
            $this->assertSame([1], array_column($events['events'], 'id'), 'the emptied, ended event is hidden');
            $this->assertSame(1, $events['activeEventId']);
        }
        $this->assertSame(200, $this->get('listPhotos', ['event' => '2'], $cookie)->status, 'the definition is kept');

        // An emptied event that is still running stays the current event.
        $this->addImage('now.jpg', $this->now - 120);
        $this->get('listEvents');
        $this->post('changePhoto', ['photo' => 'now.jpg', 'action' => 'delete'], $cookie);
        $events = $this->json($this->get('listEvents', cookie: $cookie));
        $this->assertSame([3, 1], array_column($events['events'], 'id'));
        $this->assertSame(3, $events['activeEventId']);
        $this->assertSame(0, $events['events'][0]['photoCount']);
    }

    public function testSettingsAreAdminOnlyAndValidated(): void
    {
        $this->assertSame(403, $this->get('settings')->status);
        $cookie = $this->unlock('1234');

        $current = $this->json($this->get('settings', cookie: $cookie));
        $this->assertSame(15, $current['adminSessionMinutes']);
        $this->assertTrue($current['adminPinIsDefault']);
        $this->assertArrayNotHasKey('adminPin', $current);

        $this->assertSame(400, $this->post('settings', ['adminSessionMinutes' => 0], $cookie)->status);
        $this->assertSame(400, $this->post('settings', ['adminSessionMinutes' => '30'], $cookie)->status);
        $this->assertSame(400, $this->post('settings', ['adminPin' => '12'], $cookie)->status);
        $this->assertSame(400, $this->post('settings', ['newEventPin' => '1234'], $cookie)->status, 'must differ from the admin PIN');
        $this->assertSame(400, $this->post('settings', ['photoboothVersion' => 'v10'], $cookie)->status, 'only supported versions');
        $this->assertFileDoesNotExist($this->root . '/data/settings.json');
        $this->assertSame('v9', $this->json($this->post('settings', ['photoboothVersion' => 'v9'], $cookie))['photoboothVersion']);
    }

    public function testSavedSettingsTakeEffect(): void
    {
        $this->addImage('a.jpg');
        $this->get('listEvents');
        $cookie = $this->unlock('1234');

        $saved = $this->json($this->post('settings', ['adminSessionMinutes' => 60, 'adminPin' => '4826', 'newEventPin' => '2468'], $cookie));
        $this->assertSame(60, $saved['adminSessionMinutes']);
        $this->assertSame('2468', $saved['newEventPin']);
        $this->assertFalse($saved['adminPinIsDefault']);

        $this->assertSame(403, $this->post('session', ['pin' => '1234', 'admin' => true], ip: '10.1.1.1')->status, 'old admin PIN no longer works');
        $fresh = $this->unlock('4826');
        $this->now += 59 * 60;
        $this->assertTrue($this->json($this->get('listEvents', cookie: $fresh))['admin'], 'admin lasts the configured 60 minutes');
    }

    public function testGuestsOnlySeeTheCurrentAndTheirUnlockedEvents(): void
    {
        $this->addImage('one.jpg', 1_700_000_000);
        $this->addImage('two.jpg', 1_700_500_000);
        $this->addImage('three.jpg', 1_701_000_000);
        $this->get('listEvents');

        $this->assertSame([3], array_column($this->json($this->get('listEvents'))['events'], 'id'));
        $guest = $this->unlock('1001', 1);
        $this->assertSame([3, 1], array_column($this->json($this->get('listEvents', cookie: $guest))['events'], 'id'));
        $this->assertSame([3, 2, 1], array_column($this->json($this->get('listEvents', cookie: $this->unlock('1234')))['events'], 'id'));
    }
}