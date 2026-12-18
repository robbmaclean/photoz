<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\Api;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    use MediaFixtures;

    public function testListReturnsJsonWithEtag(): void
    {
        $this->addImage('a b.jpg', 1_700_000_000);

        $response = $this->api()->listPhotos('GET', null);
        $data = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->status);
        $this->assertSame('application/json; charset=utf-8', $response->headers['Content-Type']);
        $this->assertSame('no-cache', $response->headers['Cache-Control']);
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $response->headers['ETag']);
        $photo = $data['photos'][0];
        $this->assertSame('a b.jpg', $photo['id']);
        $this->assertSame('2023-11-14T22:13:20Z', $photo['takenAt']);
        $this->assertStringStartsWith('photobooth/media/processed_full/a%20b.jpg?v=', $photo['url']);
        $this->assertSame('api/download.php?photo=a%20b.jpg&v=' . $photo['revision'], $photo['downloadUrl']);
        $this->assertStringNotContainsString($this->root, $response->body, 'must not expose filesystem paths');
    }

    public function testMatchingEtagReturns304WithoutBody(): void
    {
        $this->addImage('a.jpg');
        $etag = $this->api()->listPhotos('GET', null)->headers['ETag'];

        $response = $this->api()->listPhotos('GET', $etag);
        $this->assertSame(304, $response->status);
        $this->assertSame('', $response->body);
        $this->assertSame($etag, $response->headers['ETag']);
    }

    public function testEtagChangesWhenPhotosChange(): void
    {
        $this->addImage('a.jpg');
        $etag = $this->api()->listPhotos('GET', null)->headers['ETag'];

        $this->addImage('b.jpg');
        $response = $this->api()->listPhotos('GET', $etag);

        $this->assertSame(200, $response->status);
        $this->assertNotSame($etag, $response->headers['ETag']);
    }

    public function testEtagComparisonToleratesCompressionSuffixesAndWeakTags(): void
    {
        $this->assertTrue(Api::etagMatches('"abc-gzip"', '"abc"'));
        $this->assertTrue(Api::etagMatches('W/"abc"', '"abc"'));
        $this->assertTrue(Api::etagMatches('"x", "abc-br"', '"abc"'));
        $this->assertFalse(Api::etagMatches('"abcd"', '"abc"'));
    }

    public function testEmptyGallery(): void
    {
        $response = $this->api()->listPhotos('GET', null);
        $this->assertSame(['photos' => []], json_decode($response->body, true));
    }

    public function testMissingMediaDirectoryReturns503(): void
    {
        $response = $this->api(['mediaDir' => $this->root . '/missing'])->listPhotos('GET', null);
        $this->assertSame(503, $response->status);
        $this->assertSame('media_unavailable', json_decode($response->body, true)['error']['code']);
        $this->assertStringNotContainsString($this->root, $response->body);
    }

    public function testRejectsNonGetMethods(): void
    {
        $response = $this->api()->listPhotos('POST', null);
        $this->assertSame(405, $response->status);
        $this->assertSame('GET, HEAD', $response->headers['Allow']);
        $this->assertSame(405, $this->api()->download('DELETE', 'a.jpg')->status);
    }

    public function testDownloadStreamsOriginalAsAttachment(): void
    {
        $path = $this->addImage('photo.jpg');

        $response = $this->api()->download('GET', 'photo.jpg');

        $this->assertSame(200, $response->status);
        $this->assertSame(realpath($path), $response->file);
        $this->assertSame('image/jpeg', $response->headers['Content-Type']);
        $this->assertSame((string) filesize($path), $response->headers['Content-Length']);
        $this->assertSame('attachment; filename="photo.jpg"; filename*=UTF-8\'\'photo.jpg', $response->headers['Content-Disposition']);
        $this->assertSame('nosniff', $response->headers['X-Content-Type-Options']);
    }

    public function testDownloadRejectsUnsafeNames(): void
    {
        file_put_contents($this->root . '/secret.jpg', self::imageBytes('jpg'));
        touch($this->root . '/secret.jpg', 1_700_000_000);

        foreach (['../secret.jpg', '../../../../../etc/passwd', 'x.php', null, ['a']] as $name) {
            $response = $this->api()->download('GET', $name);
            $this->assertSame(400, $response->status);
            $this->assertNull($response->file);
        }
    }

    public function testDownloadOfMissingOrIncompletePhotoIs404(): void
    {
        $this->assertSame(404, $this->api()->download('GET', 'missing.jpg')->status);

        file_put_contents($this->mediaDir . '/broken.jpg', substr(self::imageBytes('jpg', 300, 300), 0, 600));
        touch($this->mediaDir . '/broken.jpg', 1_700_000_000);
        $this->assertSame(404, $this->api()->download('GET', 'broken.jpg')->status);
    }

    public function testThumbnailIsGeneratedInCacheDirectory(): void
    {
        $this->addImage('big.png', 1_700_000_000, 1600, 400);

        $response = $this->api(['thumbnailMaxSize' => 200])->thumbnail('GET', 'big.png');

        $this->assertSame(200, $response->status);
        $this->assertSame('image/jpeg', $response->headers['Content-Type']);
        $this->assertStringStartsWith($this->cacheDir . '/thumbnails/', (string) $response->file);
        [$width, $height] = getimagesize((string) $response->file);
        $this->assertSame([200, 50], [$width, $height]);
        $this->assertSame(['big.png'], array_values(array_diff(scandir($this->mediaDir), ['.', '..'])));
    }

    public function testThumbnailFallsBackToOriginalWithoutCache(): void
    {
        $this->addImage('a.jpg');

        $response = $this->api(['cacheDir' => null])->thumbnail('GET', 'a.jpg');

        $this->assertSame(302, $response->status);
        $this->assertStringStartsWith('../photobooth/media/processed_full/a.jpg?v=', $response->headers['Location']);
    }
}
