<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\Api;
use Photoz\Config;
use Photoz\DeviceRegistry;
use Photoz\EventStore;
use Photoz\GallerySyncApi;
use Photoz\JsonFile;
use Photoz\MetadataCache;
use Photoz\PhotoLibrary;
use Photoz\PinGuard;
use Photoz\Settings;
use Photoz\Thumbnailer;

/**
 * Creates a throw-away media directory with generated images for each test.
 */
trait MediaFixtures
{
    private string $root;
    private string $mediaDir;
    private string $cacheDir;
    /** Simulated "now"; files are settled unless a test moves this back. */
    private int $now;
    private int $pinCounter = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/photoz-test-' . bin2hex(random_bytes(6));
        $this->mediaDir = $this->root . '/photobooth/media/processed_full';
        $this->cacheDir = $this->root . '/cache';
        mkdir($this->mediaDir, 0777, true);
        $this->now = time() + 60;
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function config(array $overrides = []): Config
    {
        return Config::fromArray(Settings::apply($overrides + [
            'mediaDir' => $this->mediaDir,
            'apiUrl' => 'api',
            'cacheDir' => $this->cacheDir,
            'dataDir' => $this->root . '/data',
            'archiveDir' => $this->root . '/archive',
            'settleSeconds' => 2,
            'minBytes' => 100,
        ]));
    }

    private function library(array $overrides = []): PhotoLibrary
    {
        $config = $this->config($overrides);

        return new PhotoLibrary($config, new MetadataCache($config->cacheDir), fn (): int => $this->now);
    }

    private function eventStore(array $overrides = []): EventStore
    {
        $config = $this->config($overrides);

        // Predictable PINs (1001, 1002, ...) shared by all stores within a test.
        return new EventStore($config, new JsonFile($config->dataDir . '/events.json'), fn (): string => sprintf('%04d', 1000 + ++$this->pinCounter));
    }

    private function api(array $overrides = []): Api
    {
        $config = $this->config($overrides);

        return new Api(
            $config,
            $this->library($overrides),
            new Thumbnailer($config),
            $this->eventStore($overrides),
            PinGuard::forConfig($config),
            PinGuard::forShareTokens($config),
            DeviceRegistry::forConfig($config),
        );
    }

    private function syncApi(array $overrides = []): GallerySyncApi
    {
        $config = $this->config($overrides);

        return new GallerySyncApi($config, $this->eventStore($overrides), DeviceRegistry::forConfig($config), $this->library($overrides), PinGuard::forDevices($config));
    }

    /** Creates a real JPEG or PNG (unique content per name) and sets its modification time. */
    private function addImage(string $name, int $mtime = 1_700_000_000, int $width = 64, int $height = 48): string
    {
        $path = $this->mediaDir . '/' . $name;
        file_put_contents($path, self::imageBytes(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $width, $height, crc32($name)));
        touch($path, $mtime);

        return $path;
    }

    private static function imageBytes(string $extension, int $width = 64, int $height = 48, int $seed = 0): string
    {
        $image = imagecreatetruecolor($width, $height);
        for ($x = 0; $x < $width; $x += 4) {
            imagefilledrectangle($image, $x, 0, $x + 3, $height, (int) imagecolorallocate($image, ($x * 7) % 256, 120, 200));
        }
        imagefilledrectangle($image, 0, 0, 7, 7, (int) imagecolorallocate($image, ($seed * 53) % 256, ($seed * 97) % 256, ($seed * 193) % 256));
        ob_start();
        match ($extension) {
            'png' => imagepng($image),
            'gif' => imagegif($image),
            default => imagejpeg($image, null, 90),
        };

        return (string) ob_get_clean();
    }

    /** @return list<string> */
    private function listedNames(?PhotoLibrary $library = null): array
    {
        return array_map(static fn ($p): string => $p->filename, ($library ?? $this->library())->listPhotos());
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
