<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Photoz\\') && !str_starts_with($class, 'Photoz\\Tests\\')) {
        require_once dirname(__DIR__) . '/public/api/lib/' . substr($class, 7) . '.php';
    }
});

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/MediaFixtures.php';
require_once __DIR__ . '/BoothFixtures.php';