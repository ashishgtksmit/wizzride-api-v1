<?php

/**
 * Cron, every minute:  php /path/to/app/api/captain-v1/bin/car_gps.php
 * Reads all cars' positions from WheelsEye once (config wheelseye_url) and updates app_car_gps_day.
 * Command line only; the web server never runs this file (captain-v1/.htaccess sends everything to index.php).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/../../calls-v1/src/Core.php';
require_once __DIR__ . '/../../calls-v1/src/Auth.php';
require_once __DIR__ . '/../src/Trips.php';
require_once __DIR__ . '/../src/Checklist.php';
require_once __DIR__ . '/../src/Safety.php';
require_once __DIR__ . '/../src/Gps.php';
require_once __DIR__ . '/../src/Late.php';

// one run at a time: the first run of the month may wait up to 2 min for OpenStreetMap
$lock = fopen(sys_get_temp_dir() . '/wizzride_car_gps.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
try {
    echo json_encode(cap_gps_poll()), "\n";
} catch (Throwable $e) {
    error_log('car_gps: ' . get_class($e) . ' ' . $e->getMessage());
}
if ((int) date('i') % 5 === 0) { // late pickup alarm, every 5 minutes
    try {
        echo json_encode(['late_alerts' => cap_late_pickups_check()]), "\n";
    } catch (Throwable $e) {
        error_log('late pickups: ' . get_class($e) . ' ' . $e->getMessage());
    }
}
