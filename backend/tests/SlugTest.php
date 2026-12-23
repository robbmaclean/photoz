<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\Slugs;
use PHPUnit\Framework\TestCase;

/** Permanent, customizable event URL slugs. */
final class SlugTest extends TestCase
{
    use MediaFixtures;
    use BoothFixtures;

    private function rename(int $id, string $slug): \Photoz\Response
    {
        $event = array_column($this->decode($this->call('listEvents', cookie: $this->adminCookieFor()))['events'], null, 'id')[$id];

        return $this->call('changeEvent', [], $this->adminCookieFor(), ['id' => $id, 'action' => 'update', 'name' => $event['name'], 'start' => $event['start'], 'end' => $event['end'], 'slug' => $slug]);
    }

    private function resolve(string $ref): ?array
    {
        $response = $this->call('changeEvent', ['ref' => $ref]);

        return $response->status === 200 ? $this->decode($response) : null;
    }

    public function testDefaultSlugsAreTheEventDateAndUnique(): void
    {
        $la = new \DateTimeZone('America/Los_Angeles');
        $this->addImage('a.jpg', (new \DateTimeImmutable('2026-12-20 08:00', $la))->getTimestamp());
        $this->call('listEvents');
        // A second burst on the same day (after an admin shortened the first event).
        $this->call('changeEvent', [], $this->adminCookieFor(), ['id' => 1, 'action' => 'update', 'name' => '', 'start' => '2026-12-20T16:00:00Z', 'end' => '2026-12-20T16:30:00Z']);
        $this->addImage('b.jpg', (new \DateTimeImmutable('2026-12-20 20:00', $la))->getTimestamp());

        $slugs = array_column($this->decode($this->call('listEvents', cookie: $this->adminCookieFor()))['events'], 'slug', 'id');

        $this->assertSame([2 => '2026-12-20-2', 1 => '2026-12-20'], $slugs);
    }

    public function testRenamingKeepsEveryOldSlugAsAPermanentAlias(): void
    {
        $this->addImage('a.jpg', 1_700_000_000);
        $this->addImage('a2.jpg', 1_700_000_100);
        $this->addImage('b.jpg', 1_700_500_000);
        $this->call('listEvents');
        $original = $this->resolve('1')['slug'];

        $renamed = $this->rename(1, "Robb's Cool Event");
        $this->assertSame(200, $renamed->status, $renamed->body);
        $this->assertSame(200, $this->rename(1, 'robbs-rad-event')->status);

        foreach (['1', $original, 'robbs-cool-event', 'robbs-rad-event'] as $ref) {
            $this->assertSame(['id' => 1, 'slug' => 'robbs-rad-event'], $this->resolve($ref), $ref);
        }
        $admin = $this->decode($this->call('listEvents', cookie: $this->adminCookieFor()))['events'][1];
        $this->assertSame([$original, 'robbs-cool-event', 'robbs-rad-event'], $admin['slugs']);

        $this->assertSame(400, $this->rename(2, 'robbs-cool-event')->status, 'historical slugs never move to another event');
        $this->assertSame(400, $this->rename(2, '12345')->status, 'numeric slugs would clash with /events/{id}');
        $this->assertSame(400, $this->rename(2, 'photo')->status, 'reserved');
        $this->assertSame(200, $this->rename(1, 'robbs-cool-event')->status, 'an alias can become current again');
        $this->assertSame('robbs-cool-event', $this->resolve('robbs-rad-event')['slug']);
        $this->assertSame(200, $this->call('listPhotos', ['event' => 'robbs-rad-event'], $this->adminCookieFor())->status, 'photos load by any slug');
        $this->assertNull($this->resolve('nope'));
        $this->assertSame(400, $this->call('changeEvent', ['ref' => '../x'])->status);
    }

    public function testRenamingDoesNotAffectSessionsOrTokens(): void
    {
        $credential = $this->device();
        $this->upload($credential, ['photo_share_token_hash' => hash('sha256', str_repeat('s', 43))]);
        $guest = self::cookieOf($this->call('share', [], null, ['token' => str_repeat('s', 43)]));

        $this->rename(1, 'party');

        $this->assertSame(200, $this->call('listPhotos', ['event' => 'party'], $guest)->status);
        $this->assertSame('party', $this->decode($this->call('share', [], null, ['token' => str_repeat('s', 43)]))['slug']);
    }

    public function testNormalisation(): void
    {
        $this->assertSame('robbs-cool-event', Slugs::normalize("  Robb's Cool_Event!! "));
        $this->assertTrue(Slugs::isValid('2026-12-22'));
        $this->assertFalse(Slugs::isValid('-x'));
        $this->assertFalse(Slugs::isValid(str_repeat('a', 61)));
    }
}
