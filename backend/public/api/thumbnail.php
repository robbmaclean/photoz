<?php

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

photoz_send(photoz_api()->thumbnail(photoz_method(), $_GET['photo'] ?? null));
