<?php

/**
 * captain-v1 — the new driver app's features (trips, checklist, odometer, fuel, Wall, safety, points).
 * Shares config, database, login and routing with calls-v1 (uploaded next to it in app/api).
 */

declare(strict_types=1);

require_once __DIR__ . '/../calls-v1/src/Core.php';
require_once __DIR__ . '/../calls-v1/src/Auth.php';
require_once __DIR__ . '/src/Trips.php';
require_once __DIR__ . '/src/Aws.php';
require_once __DIR__ . '/src/Checklist.php';
require_once __DIR__ . '/src/Profile.php';
require_once __DIR__ . '/src/Wall.php';
require_once __DIR__ . '/src/Fuel.php';
require_once __DIR__ . '/src/Safety.php';
require_once __DIR__ . '/src/Gps.php';
require_once __DIR__ . '/src/Points.php';
require_once __DIR__ . '/src/Training.php';
require_once __DIR__ . '/src/Late.php';

/** Wraps a handler that changes data: refused for view-only test logins (config view_only_logins). */
function cap_write(callable $handler): Closure
{
    return static function (array $params) use ($handler): void {
        $phone = app_normalize_phone((string) app_require_driver()['driver_contact']);
        if ($phone !== null && app_view_only_otp_phone($phone) !== null) {
            Response::error('VIEW_ONLY', 'This is a view-only test login. Nothing was changed.', 403);
        }
        $handler($params);
    };
}

app_run('captain-v1', [
    ['GET', '/health', app_health('captain-v1')],
    ['GET', '/trips/today', 'cap_trips_today'],
    ['POST', '/trips/board', cap_write('cap_trips_board')],
    ['POST', '/trips/drop', cap_write('cap_trips_drop')],
    ['POST', '/trips/no-show', cap_write('cap_trips_no_show')],
    ['POST', '/trips/call', cap_write('cap_trips_call')],
    ['GET', '/checklist/today', 'cap_checklist_today'],
    ['GET', '/face/check', 'cap_face_check'],
    ['GET', '/me', 'cap_me'],
    ['GET', '/me/ratings', 'cap_ratings'],
    ['GET', '/leave', 'cap_leave'],
    ['POST', '/leave', cap_write('cap_leave_apply')],
    ['POST', '/sos', cap_write('cap_sos')],
    ['GET', '/wall', 'cap_wall'],
    ['POST', '/wall', cap_write('cap_wall_create')],
    ['POST', '/wall/like', cap_write('cap_wall_like')],
    ['POST', '/wall/report', cap_write('cap_wall_report')],
    ['POST', '/wall/delete', cap_write('cap_wall_delete')],
    ['GET', '/wall/moderate', 'cap_wall_moderate'],
    ['GET', '/fuel', 'cap_fuel'],
    ['POST', '/fuel', cap_write('cap_fuel_add')],
    ['GET', '/safety/limits', 'cap_safety_limits'],
    ['GET', '/points', 'cap_points'],
    ['GET', '/training', 'cap_training'],
    ['POST', '/training/video', cap_write('cap_training_video')],
    ['POST', '/training/quiz', cap_write('cap_training_quiz')],
    ['POST', '/safety/event', cap_write('cap_safety_event')],
    ['POST', '/checklist/selfie', cap_write('cap_checklist_selfie')],
    ['POST', '/checklist/vehicle', cap_write('cap_checklist_vehicle')],
    ['POST', '/checklist/skip', cap_write('cap_checklist_skip')],
    ['POST', '/odometer', cap_write('cap_odometer')],
]);
