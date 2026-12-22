<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\CollageGrouper;
use Photoz\Config;
use Photoz\EventStore;
use Photoz\Photo;
use PHPUnit\Framework\TestCase;

final class CollageGrouperTest extends TestCase
{
    use MediaFixtures;

    private static function photo(string $name, int $time, int $width = 1800, int $height = 1200): Photo
    {
        return new Photo($name, "/x/{$name}", 1000, $time, $width, $height, 'image/jpeg', 'r');
    }

    public function testStripIsGroupedWithTheShotsTakenJustBeforeIt(): void
    {
        $photos = [
            self::photo('a.jpg', 125),
            self::photo('b.jpg', 130),
            self::photo('c.jpg', 135),
            self::photo('d.jpg', 140),
            self::photo('strip.jpg', 150, 600, 1800),
        ];

        $this->assertSame(['strip.jpg' => ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg']], CollageGrouper::group($photos, 30));
    }

    public function testAnyLayoutAndNumberOfShotsWorks(): void
    {
        $photos = [
            self::photo('x1.jpg', 1000),
            self::photo('x2.jpg', 1005),
            self::photo('grid.jpg', 1020, 2000, 2000), // 2-shot square collage
            self::photo('y1.jpg', 2000),
            self::photo('y2.jpg', 2004),
            self::photo('y3.jpg', 2008),
            self::photo('strip3.jpg', 2015, 600, 1500),
        ];

        $this->assertSame(['grid.jpg' => ['x1.jpg', 'x2.jpg'], 'strip3.jpg' => ['y1.jpg', 'y2.jpg', 'y3.jpg']], CollageGrouper::group($photos, 30));
    }

    public function testOnlyShotsWithinTheWindowAndWithoutGapsCount(): void
    {
        $photos = [
            self::photo('old.jpg', 0),          // 100 s before: too old
            self::photo('a.jpg', 75),
            self::photo('b.jpg', 90),
            self::photo('strip.jpg', 100, 600, 1800),
        ];

        $this->assertSame(['strip.jpg' => ['a.jpg', 'b.jpg']], CollageGrouper::group($photos, 30));
    }

    public function testPortraitAndLandscapeShotsAreTheSameStandardSize(): void
    {
        $photos = [self::photo('a.jpg', 0), self::photo('b.jpg', 5, 1200, 1800), self::photo('s.png', 10, 600, 1800)];

        $this->assertSame(['s.png' => ['a.jpg', 'b.jpg']], CollageGrouper::group($photos, 30));
    }

    public function testNoCollagesWhenAllPhotosHaveTheSameSizeOrNoShotsPrecede(): void
    {
        $this->assertSame([], CollageGrouper::group([self::photo('a.jpg', 0), self::photo('b.jpg', 5)], 30));
        $this->assertSame([], CollageGrouper::group([self::photo('strip.jpg', 0, 600, 1800), self::photo('a.jpg', 5), self::photo('b.jpg', 9)], 30));
    }

    public function testNewEventPinCanBeFixedInConfig(): void
    {
        $this->addImage('a.jpg');
        $config = $this->config(['newEventPin' => '5555']);
        $catalog = EventStore::forConfig($config)->reconcile($this->library()->listPhotos());

        $this->assertSame('5555', $catalog->activeEvent()?->pin);
        $this->assertInstanceOf(Config::class, $config);
    }
}
