<?php

defined( 'ABSPATH' ) || exit;

// Bump version on every init.php behavior change. Newest wins across consumers.
\YayRecommendedModules\Registry::register(
    'filebird-sidebar-popup',
    '1.3.2',
    __DIR__ . '/init.php'
);
