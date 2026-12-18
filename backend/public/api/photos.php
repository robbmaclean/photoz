<?php

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

photoz_send(photoz_api()->listPhotos(photoz_method(), $_SERVER['HTTP_IF_NONE_MATCH'] ?? null));
