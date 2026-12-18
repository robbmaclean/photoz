<?php

declare(strict_types=1);

/*
 * Photoz backend configuration.
 *
 * Paths are resolved relative to this file so the same configuration works in
 * the Docker development environment and on DreamHost:
 *
 *   <site root>/api/config.php                       (this file)
 *   <site root>/photobooth/media/processed_full/      (Photobooth-App uploads)
 *   <site root>/../photoz-cache/                     (app-owned cache, outside the web root)
 *
 * To override values on a server without editing this file, create
 * api/config.local.php returning an array with only the keys to change.
 * config.local.php is not part of the deployment artifact, so redeploying
 * never overwrites it.
 */

$siteRoot = dirname(__DIR__);

$config = [
    // Directory containing processed photos and collages (read-only for this app).
    'mediaDir' => $siteRoot . '/photobooth/media/processed_full',

    // URL path (relative to the site root) where Apache serves mediaDir.
    'mediaUrl' => 'photobooth/media/processed_full',

    // URL path (relative to the site root) of the PHP API.
    'apiUrl' => 'api',

    // Application-owned cache (image metadata + generated thumbnails).
    // Must NOT be inside the photobooth/ directory. Set to null to disable.
    'cacheDir' => dirname($siteRoot) . '/photoz-cache',

    // Lower-case file extensions that may be published.
    'extensions' => ['jpg', 'jpeg', 'png'],

    // A file must be unchanged for this many seconds before it is published.
    'settleSeconds' => 2,

    // Files smaller than this are treated as incomplete.
    'minBytes' => 1024,

    // Gallery thumbnails are generated on demand (GD) and cached in cacheDir.
    'thumbnails' => true,
    'thumbnailMaxSize' => 720,
    'thumbnailQuality' => 80,
];

$localConfigFile = __DIR__ . '/config.local.php';
if (is_file($localConfigFile)) {
    $local = require $localConfigFile;
    if (is_array($local)) {
        $config = array_replace($config, $local);
    }
}

return $config;
