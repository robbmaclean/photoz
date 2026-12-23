<?php

declare(strict_types=1);

/*
 * Shared setup for the public endpoints. Never shows internal errors or paths
 * to visitors.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Photoz\\')) {
        $file = __DIR__ . '/' . substr($class, 7) . '.php';
        if (preg_match('/^[A-Za-z0-9]+$/', substr($class, 7)) && is_file($file)) {
            require_once $file;
        }
    }
});

set_exception_handler(static function (\Throwable $e): void {
    // Never log request data: URLs and bodies can contain share tokens or device credentials.
    error_log('Photoz: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        \Photoz\Response::error(500, 'internal_error', 'Something went wrong. Please try again.')->send();
    }
});

function photoz_config(): \Photoz\Config
{
    return \Photoz\Config::fromArray(\Photoz\Settings::apply(require dirname(__DIR__) . '/config.php'));
}

function photoz_api(): \Photoz\Api
{
    $config = photoz_config();

    return new \Photoz\Api(
        $config,
        new \Photoz\PhotoLibrary($config, new \Photoz\MetadataCache($config->cacheDir)),
        new \Photoz\Thumbnailer($config),
        \Photoz\EventStore::forConfig($config),
        \Photoz\PinGuard::forConfig($config),
        \Photoz\PinGuard::forShareTokens($config),
        \Photoz\DeviceRegistry::forConfig($config),
    );
}

/** Builds the request, runs one Api method and sends the response. */
function photoz_handle(string $method): void
{
    $request = \Photoz\Request::fromGlobals();
    $response = photoz_api()->{$method}($request);
    header('X-Robots-Tag: noindex, nofollow, noimageindex');
    $response->send($request->method !== 'HEAD');
}

/** GallerySync device API (api/v1/...). */
function photoz_handle_v1(): void
{
    $config = photoz_config();
    $request = \Photoz\Request::fromGlobals();
    $api = new \Photoz\GallerySyncApi(
        $config,
        \Photoz\EventStore::forConfig($config),
        \Photoz\DeviceRegistry::forConfig($config),
        new \Photoz\PhotoLibrary($config, new \Photoz\MetadataCache($config->cacheDir)),
        \Photoz\PinGuard::forDevices($config),
    );
    $response = $api->handle($request);
    header('X-Robots-Tag: noindex, nofollow, noimageindex');
    $response->send($request->method !== 'HEAD');
}