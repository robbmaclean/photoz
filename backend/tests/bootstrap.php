<?php

declare(strict_types=1);

$lib = dirname(__DIR__) . '/public/api/lib';
foreach (['Config', 'Photo', 'MediaUnavailableException', 'ImageValidator', 'MetadataCache', 'PhotoLibrary', 'Response', 'Thumbnailer', 'JsonFile', 'Event', 'EventCatalog', 'EventStore', 'CollageGrouper', 'Session', 'PinGuard', 'Request', 'Settings', 'Api'] as $class) {
    require_once "{$lib}/{$class}.php";
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/MediaFixtures.php';
