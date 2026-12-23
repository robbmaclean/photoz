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
 *   <site root>/../photoz-data/                      (app-owned state: events, tokens, devices, settings)
 *   <site root>/../photoz-archive/                   (GallerySync uploads, outside the web root)
 *
 * The deploy workflow also writes api/config.instance.php (storage folders per deploy target).
 * To override values on a server without editing this file, create
 * api/config.local.php returning an array with only the keys to change.
 * config.local.php is not part of the deployment artifact, so redeploying
 * never overwrites it.
 *
 * Some values can also be changed by admins on the App settings page; those are saved in
 * <dataDir>/settings.json and take precedence over this file and config.local.php:
 * adminPin, adminSessionMinutes, eventSessionDays, eventEndHour, collageWindowSeconds, newEventPin,
 * photoboothVersion.
 */

$siteRoot = dirname(__DIR__);

$config = [
    // Directory containing processed photos and collages (read-only for this app).
    'mediaDir' => $siteRoot . '/photobooth/media/processed_full',

    // URL path (relative to the site root) of the PHP API.
    'apiUrl' => 'api',

    // Application-owned cache (image metadata + generated thumbnails).
    // Must NOT be inside the photobooth/ directory. Set to null to disable.
    'cacheDir' => dirname($siteRoot) . '/photoz-cache',

    // Application-owned persistent data (event definitions, deleted-photo list,
    // session signing key, PIN attempt log). Must NOT be inside photobooth/ or the web root.
    'dataDir' => dirname($siteRoot) . '/photoz-data',

    // Files uploaded by photo booths through the GallerySync API (content-addressed, immutable).
    // Must NOT be inside photobooth/ or the web root. Back it up together with photoz-data.
    'archiveDir' => dirname($siteRoot) . '/photoz-archive',

    // Installed photobooth-app major version (App settings page). Selects the metadata adapter.
    'photoboothVersion' => 'v9',

    // Largest file a photo booth may upload (bytes). PHP's upload_max_filesize/post_max_size must allow it.
    'maxUploadBytes' => 50 * 1024 * 1024,

    // Master PIN: unlocks every event and the admin tools (rename/edit/delete events).
    // Set your own on the server in api/config.local.php, e.g. ['adminPin' => '4826'].
    // The default 1234 is public: on a server it only works during the first 24 hours
    // (from local/private network addresses it always works, for development).
    'adminPin' => '1234',

    // Events ("photo bursts"): a photo taken after the newest event's end starts a new event,
    // which ends at eventEndHour:00 on the following morning in this time zone.
    'timeZone' => 'America/Los_Angeles',
    'eventEndHour' => 6,
    'eventPinDigits' => 6,

    // PIN for new events. Empty = a random eventPinDigits PIN per event. Setting a fixed PIN lets
    // you print it (or put it in the QR link as &pin=...) before the event starts; you can still
    // change each event's PIN in the archive.
    'newEventPin' => '',

    // Admin sign-ins end automatically after adminSessionMinutes (short, so signing in on a guest's
    // phone is safe if you forget to sign out). Event (guest) unlocks last eventSessionDays
    // (400 days is the longest browsers keep a cookie).
    'adminSessionMinutes' => 15,
    'eventSessionDays' => 400,

    // A photo whose size differs from the event's usual size is a collage when standard-size photos
    // were taken at most this many seconds before it; those are shown as its originals.
    'collageWindowSeconds' => 30,

    // Wrong-PIN throttling: per IP within pinAttemptWindowMinutes, and site-wide per hour.
    // Reaching the site-wide limit locks PIN entry for pinGlobalLockoutMinutes, doubling on repeats.
    'pinAttemptWindowMinutes' => 15,
    'pinAttemptsPerIp' => 8,
    'pinAttemptsGlobal' => 30,
    'pinGlobalLockoutMinutes' => 60,

    // Malformed share tokens per IP per pinAttemptWindowMinutes (unknown well-formed tokens aren't counted:
    // they are QR codes whose photo isn't uploaded yet). Booth sign-in failures have a separate counter.
    'shareAttemptsPerIp' => 1000,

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

// Written by the deploy workflow for each deploy target (production, staging): separate storage
// folders per site, so a staging site never reads or changes production data. Not in the repository.
$instanceConfigFile = __DIR__ . '/config.instance.php';
if (is_file($instanceConfigFile)) {
    $instance = require $instanceConfigFile;
    if (is_array($instance)) {
        $config = array_replace($config, $instance);
    }
}

$localConfigFile = __DIR__ . '/config.local.php';
if (is_file($localConfigFile)) {
    $local = require $localConfigFile;
    if (is_array($local)) {
        $config = array_replace($config, $local);
    }
}

return $config;
