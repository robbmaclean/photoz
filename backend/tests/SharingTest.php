<?php

declare(strict_types=1);

namespace Photoz\Tests;

use PHPUnit\Framework\TestCase;

/** Share links, event sharing policy, PIN changes and revocation (all enforced on the server). */
final class SharingTest extends TestCase
{
    use MediaFixtures;
    use BoothFixtures;

    private const QR = 'QrTokenGeneratedOfflineByTheBooth_0123456789';
    private const OTHER_QR = 'AnotherQrTokenFromTheBooth_abcdefghijklmnopq';

    private string $booth;

    /** Event 1 with a QR-shared photo ("shared") and an unrelated photo ("other"). */
    private function eventWithTwoPhotos(): void
    {
        $this->booth = $this->device();
        $this->upload($this->booth, ['identifier' => 'shared', 'job_identifier' => 'job-shared', 'photo_share_token_hash' => hash('sha256', self::QR)]);
        $this->upload($this->booth, ['identifier' => 'other', 'job_identifier' => 'job-other', 'photo_share_token_hash' => hash('sha256', self::OTHER_QR)]);
    }

    private function open(string $token, ?string $cookie = null): array
    {
        $response = $this->call('share', [], $cookie, ['token' => $token]);

        return [$response, self::cookieOf($response, $cookie)];
    }

    private function setSharing(bool $enabled): void
    {
        $this->updateEvent(['sharing' => $enabled]);
    }

    private function updateEvent(array $changes): array
    {
        $event = $this->decode($this->call('listEvents', cookie: $this->adminCookieFor()))['events'][0];
        $response = $this->call('changeEvent', [], $this->adminCookieFor(), $changes + ['id' => 1, 'action' => 'update', 'name' => $event['name'], 'start' => $event['start'], 'end' => $event['end']]);
        $this->assertSame(200, $response->status, $response->body);

        return $this->decode($response);
    }

    private function image(string $label, ?string $cookie): int
    {
        return $this->call('image', ['photo' => self::uuid($label)], $cookie)->status;
    }

    public function testAQrTokenOpensThePhotoAndTheEventWhenSharingIsEnabled(): void
    {
        $this->eventWithTwoPhotos();

        [$response, $cookie] = $this->open(self::QR);

        $this->assertSame(['type' => 'photo', 'eventId' => 1, 'slug' => $this->decode($this->call('listEvents'))['events'][0]['slug'], 'photoId' => self::uuid('shared'), 'access' => 'event'], $this->decode($response));
        $this->assertStringContainsString('HttpOnly', $response->headers['Set-Cookie']);
        $this->assertStringNotContainsString(self::QR, (string) $cookie, 'the token itself is not the session');
        $this->assertSame(200, $this->image('other', $cookie));
        $events = $this->decode($this->call('listEvents', cookie: $cookie));
        $this->assertSame('share', $events['events'][0]['access']);
        $this->assertArrayHasKey('pin', $events['events'][0], 'event-wide guests see the PIN while sharing is on');
        $this->assertSame([1], $events['unlockedEventIds']);
        $this->assertSame(403, $this->call('settings', [], $cookie)->status, 'share links never grant admin');
        $this->assertSame(403, $this->call('changePhoto', [], $cookie, ['photo' => self::uuid('shared'), 'action' => 'delete'])->status);
    }

    public function testWithSharingDisabledAPhotoTokenOnlyGrantsThatPhoto(): void
    {
        $this->eventWithTwoPhotos();
        [, $cookie] = $this->open(self::QR);
        $this->setSharing(false);

        $this->assertSame('photo', $this->decode($this->open(self::QR, $cookie)[0])['access']);
        $this->assertSame(200, $this->image('shared', $cookie));
        $this->assertSame(401, $this->image('other', $cookie), 'existing share-derived event access ends');
        $list = $this->decode($this->call('listPhotos', ['event' => '1'], $cookie));
        $this->assertTrue($list['restricted']);
        $this->assertSame([self::uuid('shared')], array_column($list['photos'], 'id'));
        $events = $this->decode($this->call('listEvents', cookie: $cookie));
        $this->assertSame('photo', $events['events'][0]['access']);
        $this->assertArrayNotHasKey('pin', $events['events'][0]);
        $this->assertSame(403, $this->call('share', [], $cookie, ['action' => 'issue', 'type' => 'event', 'eventId' => 1])->status);
        $this->assertSame(200, $this->call('share', [], $cookie, ['action' => 'issue', 'type' => 'photo', 'photo' => self::uuid('shared')])->status, 'photo sharing stays available');
        $this->assertSame(401, $this->call('share', [], $cookie, ['action' => 'issue', 'type' => 'photo', 'photo' => self::uuid('other')])->status);

        $this->setSharing(true);
        $this->assertSame(200, $this->image('other', $cookie), 're-enabling restores the token');
    }

    public function testQrTokensFromADisabledPeriodGainEventAccessWhenSharingIsEnabledLater(): void
    {
        $this->eventWithTwoPhotos();
        $this->setSharing(false);
        [$response, $cookie] = $this->open(self::QR);
        $this->assertSame('photo', $this->decode($response)['access']);

        $this->setSharing(true);

        $this->assertSame(200, $this->image('other', $cookie));
    }

    public function testPinSignInsSurviveDisablingSharingButThePinIsHidden(): void
    {
        $this->eventWithTwoPhotos();
        $pin = $this->decode($this->call('listEvents', cookie: $this->adminCookieFor()))['events'][0]['pin'];
        $cookie = self::cookieOf($this->call('session', [], null, ['pin' => $pin, 'eventId' => 1]));
        $this->setSharing(false);

        $this->assertSame(200, $this->image('other', $cookie));
        $event = $this->decode($this->call('listEvents', cookie: $cookie))['events'][0];
        $this->assertSame('pin', $event['access']);
        $this->assertArrayNotHasKey('pin', $event, 'non-admins never get the PIN while sharing is off');
        $this->assertArrayHasKey('pin', $this->decode($this->call('listEvents', cookie: $this->adminCookieFor()))['events'][0]);
    }

    public function testEventShareLinks(): void
    {
        $this->eventWithTwoPhotos();
        $this->assertSame(403, $this->call('share', [], null, ['action' => 'issue', 'type' => 'event', 'eventId' => 1])->status, 'needs event access');
        $issued = $this->decode($this->call('share', [], $this->adminCookieFor(), ['action' => 'issue', 'type' => 'event', 'eventId' => 1]));
        $again = $this->decode($this->call('share', [], $this->adminCookieFor(), ['action' => 'issue', 'type' => 'event', 'eventId' => 1]));
        $this->assertSame($issued, $again, 'sharing twice gives the same link');
        $this->assertMatchesRegularExpression('#^events/[a-z0-9-]+\?token=[A-Za-z0-9_-]{43}$#', $issued['url']);

        [$response, $cookie] = $this->open($issued['token']);
        $this->assertSame(['type' => 'event', 'access' => 'event'], array_intersect_key($this->decode($response), ['type' => 1, 'access' => 1]));
        $this->assertNull($this->decode($response)['photoId']);
        $this->assertSame(200, $this->image('shared', $cookie));

        $this->setSharing(false);
        [$response, $fresh] = $this->open($issued['token']);
        $this->assertSame('none', $this->decode($response)['access'], 'resolves the event but needs the PIN');
        $this->assertSame(401, $this->call('listPhotos', ['event' => '1'], $fresh)->status);
    }

    public function testChangingThePinSignsOutEveryGuestOfThatEventOnly(): void
    {
        $this->eventWithTwoPhotos();
        $this->upload($this->booth, ['identifier' => 'later', 'job_identifier' => 'job-later', 'captured_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now + 400)]);
        $admin = $this->adminCookieFor();
        $events = array_column($this->decode($this->call('listEvents', cookie: $admin))['events'], null, 'id');
        $this->assertCount(1, $events, 'same event');
        $this->upload($this->booth, ['identifier' => 'next-event', 'job_identifier' => 'job-next', 'captured_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now + 5 * 86400)]);
        $events = array_column($this->decode($this->call('listEvents', cookie: $admin))['events'], null, 'id');

        $pinCookie = self::cookieOf($this->call('session', [], null, ['pin' => $events[1]['pin'], 'eventId' => 1]));
        $pinCookie = self::cookieOf($this->call('session', [], $pinCookie, ['pin' => $events[2]['pin'], 'eventId' => 2]), $pinCookie);
        [, $shareCookie] = $this->open(self::QR);
        $this->setSharing(false);
        [, $photoCookie] = $this->open(self::QR);
        $this->setSharing(true);

        $this->updateEvent(['pin' => '86420']);

        $this->assertSame(401, $this->image('other', $pinCookie), 'PIN sign-in ended');
        $this->assertSame(401, $this->image('other', $shareCookie), 'share-derived access ended');
        $this->assertSame(401, $this->image('shared', $photoCookie), 'photo-scoped access ended');
        $this->assertSame([2], $this->decode($this->call('listEvents', cookie: $pinCookie))['unlockedEventIds'], 'other events are unaffected');
        $this->assertSame(200, $this->image('other', $admin), 'admins stay signed in');

        [, $renewed] = $this->open(self::QR, $shareCookie);
        $this->assertSame(200, $this->image('other', $renewed), 'a valid token establishes a fresh session');
        $this->assertSame(200, $this->image('other', self::cookieOf($this->call('session', [], null, ['pin' => '86420', 'eventId' => 1]))));
    }

    public function testEmergencyRevocationForAnEvent(): void
    {
        $this->eventWithTwoPhotos();
        $admin = $this->adminCookieFor();
        $eventLink = $this->decode($this->call('share', [], $admin, ['action' => 'issue', 'type' => 'event', 'eventId' => 1]))['token'];
        [, $eventGuest] = $this->open($eventLink);
        [, $qrGuest] = $this->open(self::QR);
        $pin = $this->decode($this->call('listEvents', cookie: $admin))['events'][0]['pin'];

        $result = $this->decode($this->call('share', [], $admin, ['action' => 'revoke', 'scope' => 'event', 'eventId' => 1, 'includePhotos' => false, 'pin' => '']));

        $this->assertFalse($result['pinChanged']);
        $this->assertSame($pin, $this->decode($this->call('listEvents', cookie: $admin))['events'][0]['pin'], 'a blank PIN keeps the PIN');
        $this->assertSame(410, $this->open($eventLink)[0]->status);
        $this->assertSame(401, $this->image('shared', $eventGuest));
        $this->assertSame(200, $this->image('other', $qrGuest), 'photo links stay unless selected');
        $newLink = $this->decode($this->call('share', [], $admin, ['action' => 'issue', 'type' => 'event', 'eventId' => 1]))['token'];
        $this->assertNotSame($eventLink, $newLink);
        $this->assertSame(200, $this->open($newLink)[0]->status);

        $this->setSharing(false);
        $this->setSharing(true);
        $this->assertSame(410, $this->open($eventLink)[0]->status, 'toggling sharing never restores revoked links');

        $result = $this->decode($this->call('share', [], $admin, ['action' => 'revoke', 'scope' => 'event', 'eventId' => 1, 'includePhotos' => true, 'pin' => '97531']));
        $this->assertTrue($result['pinChanged']);
        $this->assertSame(410, $this->open(self::QR)[0]->status);
        $this->assertSame(410, $this->open(self::OTHER_QR)[0]->status);
        $this->assertSame(401, $this->image('other', $qrGuest));
        $this->assertSame('97531', $this->decode($this->call('listEvents', cookie: $admin))['events'][0]['pin']);
        $this->assertSame(403, $this->call('share', [], $qrGuest, ['action' => 'revoke', 'scope' => 'event', 'eventId' => 1])->status);
    }

    public function testPrivateEventsOnlyShowGuestsTheirOwnPhotos(): void
    {
        $this->eventWithTwoPhotos();
        $pin = $this->decode($this->call('listEvents', cookie: $this->adminCookieFor()))['events'][0]['pin'];
        $pinCookie = self::cookieOf($this->call('session', [], null, ['pin' => $pin, 'eventId' => 1]));
        $eventLink = $this->decode($this->call('share', [], $this->adminCookieFor(), ['action' => 'issue', 'type' => 'event', 'eventId' => 1]))['token'];

        $this->updateEvent(['visibility' => 'private']);

        [$response, $cookie] = $this->open(self::QR);
        $this->assertSame('photo', $this->decode($response)['access'], 'sharing is on, but private events never grant event-wide access');
        $this->assertSame(200, $this->image('shared', $cookie));
        $this->assertSame(401, $this->image('other', $cookie));
        $list = $this->decode($this->call('listPhotos', ['event' => '1'], $cookie));
        $this->assertTrue($list['restricted']);
        $this->assertSame([self::uuid('shared')], array_column($list['photos'], 'id'));
        $event = $this->decode($this->call('listEvents', cookie: $cookie))['events'][0];
        $this->assertSame(['private', 'photo'], [$event['visibility'], $event['access']]);
        $this->assertArrayNotHasKey('pin', $event);
        $this->assertSame(200, $this->call('share', [], $cookie, ['action' => 'issue', 'type' => 'photo', 'photo' => self::uuid('shared')])->status, 'guests can share their own photos');
        $this->assertSame(403, $this->call('share', [], $cookie, ['action' => 'issue', 'type' => 'event', 'eventId' => 1])->status);

        $locked = $this->call('listPhotos', ['event' => '1']);
        $this->assertSame([401, 'private_event'], [$locked->status, $this->decode($locked)['error']['code']]);
        $this->assertSame(401, $this->image('other', $pinCookie), 'earlier PIN sign-ins no longer browse the event');
        $this->assertSame(403, $this->call('session', [], null, ['pin' => $pin, 'eventId' => 1])->status, 'the PIN no longer signs in');
        $this->assertSame('none', $this->decode($this->open($eventLink)[0])['access'], 'event links grant nothing');
        $this->assertSame(200, $this->image('other', $this->adminCookieFor()), 'admins see everything');
        $this->assertFalse($this->decode($this->upload($this->booth, ['identifier' => 'third', 'job_identifier' => 'job-third']))['event']['settings']['event_sharing_enabled']);

        $this->updateEvent(['visibility' => 'pin']);
        $this->assertSame(200, $this->image('other', $cookie), 'back to PIN protection with sharing on: the QR code opens the event again');
    }

    public function testRegeneratingAPhotoShareTokenOnlyAffectsThatPhoto(): void
    {
        $this->eventWithTwoPhotos();
        $admin = $this->adminCookieFor();
        $before = $this->decode($this->call('share', [], $admin, ['action' => 'issue', 'type' => 'photo', 'photo' => self::uuid('shared')]))['token'];

        $this->call('share', [], $admin, ['action' => 'revoke', 'scope' => 'photo', 'photo' => self::uuid('shared')]);

        $this->assertSame(410, $this->open(self::QR)[0]->status, 'the QR code is revoked too');
        $this->assertSame(410, $this->open($before)[0]->status);
        $this->assertSame(200, $this->open(self::OTHER_QR)[0]->status);
        $after = $this->decode($this->call('share', [], $admin, ['action' => 'issue', 'type' => 'photo', 'photo' => self::uuid('shared')]))['token'];
        $this->assertNotSame($before, $after);
        $this->assertSame(200, $this->open($after)[0]->status);

        $retry = $this->decode($this->upload($this->booth, ['identifier' => 'shared', 'job_identifier' => 'job-shared', 'revision' => 2, 'photo_share_token_hash' => hash('sha256', self::QR)]));
        $this->assertSame('revoked', $retry['share_token']['status'], 'retries cannot restore a revoked token');
    }

    public function testDelayedTokenRegistrationsCannotSlipPastARevocation(): void
    {
        $this->eventWithTwoPhotos();
        $admin = $this->adminCookieFor();
        $this->call('share', [], $admin, ['action' => 'revoke', 'scope' => 'event', 'eventId' => 1, 'includePhotos' => true]);
        $this->now += 120;

        $old = $this->decode($this->upload($this->booth, ['identifier' => 'offline', 'job_identifier' => 'job-offline', 'captured_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now - 320), 'photo_share_token_hash' => hash('sha256', 'OldQrCodePrintedBeforeTheRevocation_xyz123')]));
        $new = $this->decode($this->upload($this->booth, ['identifier' => 'fresh', 'job_identifier' => 'job-fresh', 'captured_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now - 10), 'photo_share_token_hash' => hash('sha256', 'NewQrCodeAfterTheRevocation_abcdefghijk')]));
        $untrusted = $this->decode($this->upload($this->booth, ['identifier' => 'unsure', 'job_identifier' => 'job-unsure', 'captured_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now - 10), 'capture_time_trusted' => false, 'photo_share_token_hash' => hash('sha256', 'UntrustedClockQrCode_abcdefghijklmnopqrs')]));

        $this->assertSame('rejected', $old['share_token']['status']);
        $this->assertSame('archived', $old['status'], 'the photo itself is still archived');
        $this->assertSame('registered', $new['share_token']['status']);
        $this->assertSame('rejected', $untrusted['share_token']['status'], 'uncertain clocks are treated conservatively');
        $this->assertSame(404, $this->open('OldQrCodePrintedBeforeTheRevocation_xyz123')[0]->status);
    }

    public function testUnknownTokensRevealNothingAndPendingUploadsCanBeRetried(): void
    {
        $response = $this->call('share', [], null, ['token' => self::QR]);
        $this->assertSame(404, $response->status);
        $this->assertSame('token_not_found', $this->decode($response)['error']['code']);
        $this->assertArrayNotHasKey('Set-Cookie', $response->headers);
        $this->assertSame(404, $this->call('share', [], null, ['token' => 'short'])->status);

        $this->eventWithTwoPhotos(); // the booth comes online and uploads the photo
        $this->assertSame(200, $this->open(self::QR)[0]->status);
    }

    public function testWaitingGuestsCannotLockOutTheBoothOrEachOther(): void
    {
        $this->eventWithTwoPhotos();
        $limit = ['shareAttemptsPerIp' => 3, 'pinAttemptsPerIp' => 1];
        for ($i = 0; $i < 10; $i++) {
            // Same Wi-Fi IP as the booth (10.0.0.9), polling a QR code whose photo isn't uploaded yet.
            $response = $this->api($limit)->share(new \Photoz\Request('POST', [], (string) json_encode(['token' => 'NotUploadedYet_' . str_repeat('x', 30)]), contentType: 'application/json', ip: '10.0.0.9', now: $this->now));
            $this->assertSame(404, $response->status);
        }

        $this->assertSame(201, $this->upload($this->booth, ['identifier' => 'late', 'job_identifier' => 'job-late'])->status);
        $this->assertSame(200, $this->call('share', [], null, ['token' => self::QR])->status);
    }

    public function testGuestSignOutAlsoForgetsShareLinks(): void
    {
        $this->eventWithTwoPhotos();
        [, $cookie] = $this->open(self::QR);

        $cookie = self::cookieOf($this->call('session', [], $cookie, ['action' => 'forget', 'eventId' => 1]), $cookie);

        $this->assertSame(401, $this->image('shared', $cookie));
    }

    public function testLegacyPhotosCanBeSharedToo(): void
    {
        $this->addImage('legacy.jpg', $this->now - 600);
        $this->addImage('legacy-2.jpg', $this->now - 500);
        $admin = $this->adminCookieFor();
        $this->call('listEvents');
        $issued = $this->decode($this->call('share', [], $admin, ['action' => 'issue', 'type' => 'photo', 'photo' => 'legacy.jpg']));
        $this->updateEvent(['sharing' => false]);

        [$response, $cookie] = $this->open($issued['token']);

        $this->assertSame('legacy.jpg', $this->decode($response)['photoId']);
        $this->assertSame(200, $this->call('image', ['photo' => 'legacy.jpg'], $cookie)->status);
        $this->assertSame(401, $this->call('image', ['photo' => 'legacy-2.jpg'], $cookie)->status);
    }
}
