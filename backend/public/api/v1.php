<?php

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

// GallerySync device API; reached through the /api/v1/... rewrite in the site .htaccess.
photoz_handle_v1();
