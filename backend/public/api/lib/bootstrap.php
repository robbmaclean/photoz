<?php

declare(strict_types=1);

/*
 * Shared setup for the public endpoints. Never shows internal errors or paths
 * to visitors.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Photo.php';
require_once __DIR__ . '/MediaUnavailableException.php';
require_once __DIR__ . '/ImageValidator.php';
require_once __DIR__ . '/MetadataCache.php';
require_once __DIR__ . '/PhotoLibrary.php';
require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/Thumbnailer.php';
require_once __DIR__ . '/Api.php';

set_exception_handler(static function (\Throwable $e): void {
    error_log('Photoz: ' . $e);
    if (!headers_sent()) {
        \Photoz\Response::error(500, 'internal_error', 'Something went wrong. Please try again.')->send();
    }
});

function photoz_api(): \Photoz\Api
{
    $config = \Photoz\Config::fromArray(require dirname(__DIR__) . '/config.php');

    return new \Photoz\Api(
        $config,
        new \Photoz\PhotoLibrary($config, new \Photoz\MetadataCache($config->cacheDir)),
        new \Photoz\Thumbnailer($config),
    );
}

function photoz_method(): string
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function photoz_send(\Photoz\Response $response): void
{
    header('X-Robots-Tag: noindex, nofollow, noimageindex');
    $response->send(photoz_method() !== 'HEAD');
}
