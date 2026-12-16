<?php

/**
 * calls-v1 — login, OTP and calling for the driver and customer apps.
 * Every request lands here (.htaccess). Routes are added per build item.
 */

declare(strict_types=1);

require_once __DIR__ . '/src/Core.php';
require_once __DIR__ . '/src/Auth.php';
require_once __DIR__ . '/src/Calls.php';

app_run('calls-v1', [
    ['GET', '/health', app_health('calls-v1')],
    ['POST', '/auth/driver/otp', 'app_driver_request_otp'],
    ['POST', '/auth/driver/verify', 'app_driver_verify_otp'],
    ['GET', '/auth/me', 'app_driver_me'],
    ['POST', '/auth/logout', 'app_logout'],
    ['POST', '/auth/customer/otp', 'app_customer_request_otp'],
    ['POST', '/auth/customer/verify', 'app_customer_verify_otp'],
    ['POST', '/auth/customer/password', 'app_customer_password_login'],
    ['POST', '/calls/device', 'app_calls_device'],
    ['GET', '/calls/ice', 'app_calls_ice'],
    ['POST', '/calls/start', 'app_calls_start'],
    ['POST', '/calls/fallback', 'app_calls_fallback'],
    ['GET', '/calls/{id}', 'app_calls_get'],
    ['POST', '/calls/{id}/ringing', 'app_calls_ringing'],
    ['POST', '/calls/{id}/answer', 'app_calls_answer'],
    ['POST', '/calls/{id}/end', 'app_calls_end'],
    ['POST', '/calls/{id}/audio', 'app_calls_audio'],
]);
