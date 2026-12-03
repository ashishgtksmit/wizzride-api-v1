<?php

/**
 * calls-v1 — login, OTP and calling for the driver and customer apps.
 * Every request lands here (.htaccess). Routes are added per build item.
 */

declare(strict_types=1);

require_once __DIR__ . '/src/Core.php';

app_run('calls-v1', [
    ['GET', '/health', app_health('calls-v1')],
]);
