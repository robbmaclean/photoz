<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Resolves the adapter for the configured photobooth-app version. The configuration (including
 * dataDir/settings.json) is read on every request, so a changed setting applies immediately.
 */
final class PhotoboothAdapterFactory
{
    public static function for(PhotoboothVersion $version): PhotoboothAdapter
    {
        return match ($version) {
            PhotoboothVersion::V9 => new PhotoboothV9Adapter(),
        };
    }

    public static function forConfig(Config $config): PhotoboothAdapter
    {
        return self::for(PhotoboothVersion::fromSetting($config->photoboothVersion));
    }
}
