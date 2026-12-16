<?php

/**
 * Cron, Sundays 20:00:  php /path/to/app/api/captain-v1/bin/digest.php
 * Emails the week's digest (Monday to today) to config digest_email. `--print` writes the HTML instead of sending.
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
foreach (['Trips', 'Checklist', 'Points', 'Training', 'Late', 'Digest'] as $f) {
    require_once __DIR__ . "/../src/$f.php";
}

try {
    if (in_array('--print', $argv, true)) {
        [$from, $to] = cap_week(cap_today());
        echo cap_digest($from, $to)[1], "\n";
    } else {
        echo json_encode(cap_digest_send()), "\n";
    }
} catch (Throwable $e) {
    error_log('digest: ' . get_class($e) . ' ' . $e->getMessage());
    exit(1);
}
