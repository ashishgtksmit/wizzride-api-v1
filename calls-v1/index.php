<?php

/**
 * calls-v1 — login, OTP and calling for the driver and customer apps.
 * Every request lands here (.htaccess). Routes are added per build item.
 */

declare(strict_types=1);

require_once __DIR__ . '/src/Core.php';
require_once __DIR__ . '/src/Auth.php';

app_run('calls-v1', [
    ['GET', '/health', app_health('calls-v1')],
    ['POST', '/auth/driver/otp', 'app_driver_request_otp'],
    ['POST', '/auth/driver/verify', 'app_driver_verify_otp'],
    ['GET', '/auth/me', 'app_driver_me'],
    ['POST', '/auth/logout', 'app_logout'],
]);
