<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\Event;
use Photoz\EventCatalog;
use Photoz\Session;
use PHPUnit\Framework\TestCase;

final class EventStoreTest extends TestCase
{
    use MediaFixtures;

    /** Unix time for a wall-clock time in Los Angeles. */
    private static function la(string $time): int
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('America/Los_Angeles')))->getTimestamp();
    }

    private function catalog(): EventCatalog
    {
        return $this->eventStore()->reconcile($this->library()->listPhotos());
    }

    /** @return array<int, list<string>> */
    private function grouping(EventCatalog $catalog): array
    {
        $result = [];
        foreach ($catalog->events as $event) {
            $result[$event->id] = array_map(static fn ($p): string => $p->filename, $catalog->photos($event->id));
        }

        return $result;
    }

    public function testFirstPhotoStartsAnEventEndingAtSixAmTheNextMorningPacific(): void
    {
        $this->addImage('a.jpg', self::la('2026-12-12 19:30:00'));

        $event = $this->catalog()->activeEvent();

        $this->assertEquals(new Event(1, '', self::la('2026-12-12 19:30:00'), self::la('2026-12-13 06:00:00'), '1001', '2026-12-12', ['2026-12-12']), $event);
    }

    public function testDefaultEndHandlesDaylightSavingTime(): void
    {
        $store = $this->eventStore();
        // Night before DST starts (Mar 8 2026, clocks spring forward at 2am).
        $this->assertSame(self::la('2026-03-08 06:00:00'), $store->defaultEnd(self::la('2026-03-07 20:00:00')));
        $this->assertSame('2026-03-08T13:00:00+00:00', gmdate('c', $store->defaultEnd(self::la('2026-03-07 20:00:00'))));
        $this->assertSame('2026-07-05T13:00:00+00:00', gmdate('c', $store->defaultEnd(self::la('2026-07-04 21:00:00'))));
    }

    public function testPhotosAfterMidnightStayWithTheEveningEvent(): void
    {
        $this->addImage('evening.jpg', self::la('2026-12-12 21:00:00'));
        $this->addImage('late.jpg', self::la('2026-12-13 01:30:00'));

        $this->assertSame([1 => ['late.jpg', 'evening.jpg']], $this->grouping($this->catalog()));
    }

    public function testNewBurstCreatesEventAndShrinksThePreviousOne(): void
    {
        $this->addImage('a1.jpg', self::la('2026-12-03 18:00:00'));
        $this->addImage('a2.jpg', self::la('2026-12-03 22:15:00'));
        $this->catalog();

        $this->addImage('b1.jpg', self::la('2026-12-12 19:00:00'));
        $catalog = $this->catalog();

        $this->assertSame([2 => ['b1.jpg'], 1 => ['a2.jpg', 'a1.jpg']], $this->grouping($catalog));
        $this->assertSame(self::la('2026-12-03 22:15:00'), $catalog->event(1)?->end, 'previous event shrinks to its last photo');
        $this->assertSame(self::la('2026-12-13 06:00:00'), $catalog->event(2)?->end);
        $this->assertSame(2, $catalog->activeEvent()?->id);
        $this->assertSame('1002', $catalog->event(2)?->pin);
    }

    public function testBackfillGroupsExistingPhotosIntoEvents(): void
    {
        foreach (['2025-08-21 20:00', '2025-08-21 23:59', '2026-12-03 18:00', '2026-12-12 20:00', '2026-12-13 00:30'] as $i => $time) {
            $this->addImage("p{$i}.jpg", self::la($time));
        }

        $catalog = $this->catalog();

        $this->assertSame([3 => ['p4.jpg', 'p3.jpg'], 2 => ['p2.jpg'], 1 => ['p1.jpg', 'p0.jpg']], $this->grouping($catalog));
        $this->assertSame(self::la('2025-08-21 23:59'), $catalog->event(1)?->end);
        $this->assertSame(self::la('2026-12-03 18:00'), $catalog->event(2)?->end);
    }

    public function testReconcileIsStableAndDoesNotRewriteUnchangedData(): void
    {
        $this->addImage('a.jpg', self::la('2026-12-12 19:00:00'));
        $this->catalog();
        $file = $this->root . '/data/events.json';
        touch($file, 1_000_000_000);
        clearstatcache();

        $this->catalog();
        clearstatcache();

        $this->assertSame(1_000_000_000, filemtime($file));
    }

    public function testEditedRangesAreRespectedAndLeftoverPhotosAreUnassigned(): void
    {
        $this->addImage('a1.jpg', self::la('2026-12-12 19:00:00'));
        $this->addImage('a2.jpg', self::la('2026-12-12 23:00:00'));
        $this->catalog();

        $this->eventStore()->update(1, 'Party', self::la('2026-12-12 22:00:00'), self::la('2026-12-13 06:00:00'));
        $catalog = $this->catalog();

        $this->assertSame([1 => ['a2.jpg']], $this->grouping($catalog));
        $this->assertSame(['a1.jpg'], array_map(static fn ($p): string => $p->filename, $catalog->unassigned));
        $this->assertSame('Party', $catalog->event(1)?->name);
        $this->assertSame('1001', $catalog->event(1)?->pin, 'editing keeps the PIN');
    }

    public function testIdsKeepIncrementingAfterDeletion(): void
    {
        $this->addImage('a.jpg', self::la('2026-12-03 19:00:00'));
        $this->addImage('b.jpg', self::la('2026-12-12 19:00:00'));
        $store = $this->eventStore();
        $store->delete(2, $this->library()->listPhotos(), static fn () => null);
        unlink($this->mediaDir . '/b.jpg');

        $this->addImage('c.jpg', self::la('2026-12-15 19:00:00'));
        $catalog = $this->catalog();

        $this->assertSame([3, 1], array_map(static fn (Event $e): int => $e->id, $catalog->events));
    }

    public function testEventDataLivesOutsideTheMediaDirectory(): void
    {
        $this->addImage('a.jpg');
        $this->catalog();

        $this->assertFileExists($this->root . '/data/events.json');
        $this->assertSame(['a.jpg'], array_values(array_diff(scandir($this->mediaDir), ['.', '..'])));
    }

    public function testSessionCookieRoundTripAndExpiry(): void
    {
        $key = str_repeat('k', 64);
        $session = (new Session())->withEvent(5, 2_000, 0)->withAdmin(1_500)->withToken('0123456789abcdef', 2_000, 3);
        $restored = Session::fromCookie($session->toCookie($key), $key, 1_000);

        $this->assertTrue($restored->isAdmin(1_000));
        $this->assertTrue($restored->hasPinGrant(5, 0, 1_000));
        $this->assertFalse($restored->hasPinGrant(5, 1, 1_000), 'a changed PIN (generation) ends the sign-in');
        $this->assertFalse($restored->hasPinGrant(6, 0, 1_600));
        $this->assertFalse($restored->isAdmin(1_600));
        $this->assertSame([2_000, 3], $restored->tokens['0123456789abcdef']);
        $this->assertFalse(Session::fromCookie($session->toCookie($key), 'other-key', 1_000)->hasPinGrant(5, 0, 1_000));
        $this->assertFalse(Session::fromCookie('garbage', $key, 1_000)->isAdmin(1_000));
    }

    public function testVersionOneCookiesStayValid(): void
    {
        $key = str_repeat('k', 64);
        $payload = rtrim(strtr(base64_encode('{"a":0,"e":{"5":2000}}'), '+/', '-_'), '=');
        $cookie = $payload . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $key, true)), '+/', '-_'), '=');

        $this->assertTrue(Session::fromCookie($cookie, $key, 1_000)->hasPinGrant(5, 0, 1_000));
    }
}
