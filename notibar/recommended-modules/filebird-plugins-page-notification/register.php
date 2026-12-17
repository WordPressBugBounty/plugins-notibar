<?php

defined( 'ABSPATH' ) || exit;

// Bump version on every init.php behavior change. Newest wins across consumers.
\YayRecommendedModules\Registry::register(
    'filebird-plugins-page-notification',
    '1.2.2',
    __DIR__ . '/init.php'
);
