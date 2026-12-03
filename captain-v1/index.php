<?php

/**
 * captain-v1 — the new driver app's features (trips, checklist, odometer, fuel, Wall, safety, points).
 * Shares config, database, login and routing with calls-v1 (uploaded next to it in app/api).
 */

declare(strict_types=1);

require_once __DIR__ . '/../calls-v1/src/Core.php';
require_once __DIR__ . '/../calls-v1/src/Auth.php';
require_once __DIR__ . '/src/Trips.php';

app_run('captain-v1', [
    ['GET', '/health', app_health('captain-v1')],
    ['GET', '/trips/today', 'cap_trips_today'],
    ['POST', '/trips/board', 'cap_trips_board'],
    ['POST', '/trips/drop', 'cap_trips_drop'],
    ['POST', '/trips/no-show', 'cap_trips_no_show'],
    ['POST', '/trips/call', 'cap_trips_call'],
]);
