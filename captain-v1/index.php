<?php

/**
 * captain-v1 — the new driver app's features (trips, checklist, odometer, fuel, Wall, safety, points).
 * Shares config, database and routing with calls-v1 (uploaded next to it in app/api).
 */

declare(strict_types=1);

require_once __DIR__ . '/../calls-v1/src/Core.php';

app_run('captain-v1', [
    ['GET', '/health', app_health('captain-v1')],
]);
