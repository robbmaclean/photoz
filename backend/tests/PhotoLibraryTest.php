<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\MediaUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhotoLibraryTest extends TestCase
{
    use MediaFixtures;

    public function testDiscoversJpegAndPngNewestFirst(): void
    {
        $this->addImage('old.jpg', 1_700_000_000);
        $this->addImage('newest.png', 1_700_000_200);
        $this->addImage('middle.JPEG', 1_700_000_100);

        $this->assertSame(['newest.png', 'middle.JPEG', 'old.jpg'], $this->listedNames());
    }

    public function testIdenticalTimestampsAreSortedByFilenameDescending(): void
    {
        $this->addImage('a.jpg', 1_700_000_000);
        $this->addImage('c.jpg', 1_700_000_000);
        $this->addImage('b.jpg', 1_700_000_000);

        $this->assertSame(['c.jpg', 'b.jpg', 'a.jpg'], $this->listedNames());
    }

    public function testEmptyDirectoryReturnsNoPhotos(): void
    {
        $this->assertSame([], $this->listedNames());
    }

    public function testMissingDirectoryThrows(): void
    {
        $this->expectException(MediaUnavailableException::class);
        $this->library(['mediaDir' => $this->root . '/does-not-exist'])->listPhotos();
    }

    public function testIgnoresUnapprovedFilesAndDirectories(): void
    {
        $this->addImage('good.jpg');
        $jpeg = file_get_contents($this->mediaDir . '/good.jpg');
        foreach (['.hidden.jpg', 'good.jpg.a1b2c3.partial', 'shell.php', 'notes.txt', 'photo.gif', 'config.json', 'photo.jpg.tmp'] as $name) {
            file_put_contents($this->mediaDir . '/' . $name, $jpeg);
            touch($this->mediaDir . '/' . $name, 1_700_000_000);
        }
        mkdir($this->mediaDir . '/nested.jpg');
        symlink($this->mediaDir . '/good.jpg', $this->mediaDir . '/link.jpg');

        $this->assertSame(['good.jpg'], $this->listedNames());
    }

    public function testIgnoresFilesThatAreNotImagesDespiteTheirExtension(): void
    {
        file_put_contents($this->mediaDir . '/fake.jpg', str_repeat('not an image ', 50));
        touch($this->mediaDir . '/fake.jpg', 1_700_000_000);

        $this->assertSame([], $this->listedNames());
    }

    public function testTruncatedJpegIsHiddenUntilComplete(): void
    {
        $bytes = self::imageBytes('jpg', 400, 300);
        $path = $this->mediaDir . '/upload.jpg';
        file_put_contents($path, substr($bytes, 0, (int) (strlen($bytes) * 0.6)));
        touch($path, 1_700_000_000);
        $this->assertSame([], $this->listedNames(), 'partially written JPEG must be hidden');

        // Second write stage completes the file (in-place upload).
        file_put_contents($path, substr($bytes, (int) (strlen($bytes) * 0.6)), FILE_APPEND);
        touch($path, 1_700_000_000);
        clearstatcache();
        $this->assertSame(['upload.jpg'], $this->listedNames(), 'completed JPEG must appear');
    }

    public function testTruncatedPngIsHidden(): void
    {
        $bytes = self::imageBytes('png', 400, 300);
        file_put_contents($this->mediaDir . '/upload.png', substr($bytes, 0, -20));
        touch($this->mediaDir . '/upload.png', 1_700_000_000);

        $this->assertSame([], $this->listedNames());
    }

    public function testRecentlyChangedFileWaitsForSettlePeriod(): void
    {
        $this->addImage('fresh.jpg', 1_500_000_000); // rclone preserves an old mtime...
        $this->now = time();                          // ...but ctime is "now".
        $this->assertSame([], $this->listedNames(), 'file changed under settleSeconds ago must wait');

        $this->now = time() + 3;
        $this->assertSame(['fresh.jpg'], $this->listedNames());
    }

    public function testIncompleteResultIsNotCachedForRecentlyChangedFiles(): void
    {
        $path = $this->mediaDir . '/late.jpg';
        file_put_contents($path, str_repeat("\0", 2000));
        touch($path, 1_700_000_000);

        $this->now = time() + 5; // settled, but changed less than a minute ago
        $this->assertSame([], $this->listedNames());
        $cache = json_decode((string) @file_get_contents($this->cacheDir . '/metadata-v1.json'), true) ?? [];
        $this->assertArrayNotHasKey('late.jpg', $cache, 'must be re-validated on the next poll');

        $this->now = time() + 120;
        $this->listedNames();
        $cache = json_decode((string) file_get_contents($this->cacheDir . '/metadata-v1.json'), true);
        $this->assertFalse($cache['late.jpg']['valid'], 'older broken files are cached to avoid re-reading them');
    }

    public function testRemovedFilesDisappear(): void
    {
        $this->addImage('a.jpg');
        $this->addImage('b.jpg');
        $this->assertCount(2, $this->listedNames());

        unlink($this->mediaDir . '/a.jpg');
        $this->assertSame(['b.jpg'], $this->listedNames());
    }

    public function testReportsDimensionsSizeAndRevision(): void
    {
        $path = $this->addImage('strip.png', 1_700_000_000, 40, 120);
        $photo = $this->library()->findPhoto('strip.png');

        $this->assertNotNull($photo);
        $this->assertSame([40, 120, 'image/png', filesize($path)], [$photo->width, $photo->height, $photo->contentType, $photo->size]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $photo->revision);
    }

    public function testRevisionChangesWhenFileIsReplaced(): void
    {
        $this->addImage('a.jpg', 1_700_000_000, 64, 48);
        $before = $this->library()->findPhoto('a.jpg')?->revision;

        $this->addImage('a.jpg', 1_700_000_000, 80, 48);
        clearstatcache();
        $after = $this->library()->findPhoto('a.jpg');

        $this->assertNotSame($before, $after?->revision);
        $this->assertSame(80, $after?->width);
    }

    public function testMetadataCacheLivesOutsideMediaDirectory(): void
    {
        $this->addImage('a.jpg');
        $this->listedNames();

        $this->assertFileExists($this->cacheDir . '/metadata-v1.json');
        $this->assertSame(['a.jpg'], array_values(array_diff(scandir($this->mediaDir), ['.', '..'])));
    }

    public function testWorksWithoutWritableCache(): void
    {
        $this->addImage('a.jpg');
        $this->assertSame(['a.jpg'], $this->listedNames($this->library(['cacheDir' => null])));
    }

    #[DataProvider('unsafeNames')]
    public function testRejectsUnsafeFilenames(mixed $name): void
    {
        $this->addImage('a.jpg');
        $library = $this->library();

        $this->assertFalse($library->isSafeFilename($name));
        $this->assertNull($library->findPhoto($name));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unsafeNames(): iterable
    {
        yield 'parent traversal' => ['../a.jpg'];
        yield 'deep traversal' => ['../../../../etc/passwd'];
        yield 'encoded traversal' => ['..%2Fa.jpg'];
        yield 'absolute path' => ['/etc/hosts.jpg'];
        yield 'subdirectory' => ['sub/a.jpg'];
        yield 'backslash' => ['..\\a.jpg'];
        yield 'null byte' => ["a.jpg\0.png"];
        yield 'dotfile' => ['.a.jpg'];
        yield 'double dot' => ['a..jpg'];
        yield 'php' => ['a.php'];
        yield 'partial upload' => ['a.jpg.123.partial'];
        yield 'empty' => [''];
        yield 'array' => [['a.jpg']];
        yield 'null' => [null];
    }
}
