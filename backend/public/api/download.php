<?php

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

photoz_send(photoz_api()->download(photoz_method(), $_GET['photo'] ?? null));
