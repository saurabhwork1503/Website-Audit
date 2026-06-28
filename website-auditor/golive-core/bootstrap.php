<?php

declare(strict_types=1);

$config = require __DIR__ . '/config/config.php';
date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Kolkata');

require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/Database.php';
require_once __DIR__ . '/lib/FileStore.php';
require_once __DIR__ . '/lib/view.php';
require_once __DIR__ . '/classes/Scan.php';
require_once __DIR__ . '/classes/ScanResult.php';
require_once __DIR__ . '/classes/HttpFetchService.php';
require_once __DIR__ . '/classes/SitemapDiscoveryService.php';
require_once __DIR__ . '/classes/Checks/BaseCheckService.php';
require_once __DIR__ . '/classes/Checks/AvailabilityService.php';
require_once __DIR__ . '/classes/Checks/SslSecurityService.php';
require_once __DIR__ . '/classes/Checks/SeoService.php';
require_once __DIR__ . '/classes/Checks/PerformanceService.php';
require_once __DIR__ . '/classes/Checks/AllOtherServices.php';
require_once __DIR__ . '/classes/ScanRunner.php';

if (app_config('db.driver') === 'files') {
    FileStore::init();
} else {
    Database::pdo();
}
