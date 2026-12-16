<?php

/**
 * Late pickup alarm (Ashish, 16 Dec). The app turns a waiting rider amber 10 min after the pickup time and red after 20;
 * here, a rider still waiting 15 min after it is logged once and emailed to the team (with the car's GPS position),
 * and the weekly digest lists late pickups per captain. Runs every 5 minutes from bin/car_gps.php.
 * Later: push to the captain, "Your captain is running late" in the customer app, and only alerting when the car is far
 * from the pickup (needs pickup coordinates, step 4).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

const CAP_LATE_ALERT_MIN = 15;

/** Minutes past the pickup time at $now (negative = still to come), or null if the time can't be read. */
function cap_late_minutes(string $time, DateTimeImmutable $now): ?int
{
    $s = cap_seconds($time);
    $nowS = (int) $now->format('G') * 3600 + (int) $now->format('i') * 60 + (int) $now->format('s');
    return $s === null ? null : intdiv($nowS - $s, 60);
}

/** @return int alerts sent. Every captain logged in to the app; WizzShare and WizzBlack only (sightseeing has no boarding yet). */
function cap_late_pickups_check(?DateTimeImmutable $now = null): int
{
    $now ??= cap_now();
    $sent = 0;
    $ids = app_query("SELECT DISTINCT user_id FROM app_sessions WHERE user_type = 'driver' AND expires_at > NOW() AND revoked_at IS NULL");
    foreach ($ids as $row) {
        $driver = app_query('SELECT driver_id, driver_fname, driver_lname, driver_contact FROM driver_details WHERE driver_id = ?',
            'i', [(int) $row['user_id']])[0] ?? null;
        if ($driver === null) {
            continue;
        }
        try {
            $trips = array_merge(cap_wizzshare($driver), cap_wizzblack($driver));
        } catch (Throwable $e) {
            error_log('captain-v1 late check ' . $driver['driver_id'] . ': ' . $e->getMessage());
            continue;
        }
        foreach ($trips as $t) {
            foreach ($t['passengers'] as $p) {
                $late = $p['status'] === 'waiting' ? cap_late_minutes($p['time'], $now) : null;
                if ($late === null || $late < CAP_LATE_ALERT_MIN || $late > 360) {
                    continue; // over 6 h late: bad or old data, not a live trip
                }
                $day = $now->format('Y-m-d');
                if (app_query('SELECT 1 FROM app_late_pickups WHERE day = ? AND pnr = ?', 'ss', [$day, $p['pnr']]) !== []) {
                    continue; // alerted once already
                }
                $pickupAt = $now->modify('-' . $late . ' minutes')->format('Y-m-d H:i:00');
                app_query('INSERT IGNORE INTO app_late_pickups (day, pnr, driver_id, trip_type, pickup_at, alerted_at, minutes_late)
                    VALUES (?, ?, ?, ?, ?, NOW(), ?)', 'ssissi', [$day, $p['pnr'], (int) $driver['driver_id'], $p['type'], $pickupAt, $late]);
                cap_late_email($driver, $p, $late);
                $sent++;
            }
        }
    }
    return $sent;
}

function cap_late_email(array $driver, array $p, int $late): void
{
    $e = static fn ($v) => htmlspecialchars(trim((string) $v), ENT_QUOTES);
    $car = app_query('SELECT car_number FROM app_checklist WHERE driver_id = ? AND day = ?', 'is', [(int) $driver['driver_id'], cap_today()])[0]['car_number'] ?? null;
    $pos = cap_car_position($car);
    $where = $pos === null ? 'not known (car not in WheelsEye, or no signal)'
        : '<a href="https://maps.google.com/?q=' . $pos['lat'] . ',' . $pos['lng'] . '">see on map</a>';
    try {
        cap_legacy('sendemail', [
            'message' => "A rider is still <b>waiting $late minutes after the pickup time</b>. Please check with the captain and the rider.<br><br>"
                . 'Captain: ' . $e($driver['driver_fname'] . ' ' . $driver['driver_lname']) . ' (' . $e(cap_driver_phone($driver)) . ')<br>'
                . 'Car: ' . $e($car ?? 'not known') . " — position: $where<br>"
                . 'Trip type: ' . $e(strtoupper($p['type'])) . '<br>PNR: ' . $e($p['pnr']) . '<br>Passenger: ' . $e($p['name'])
                . '<br>Pick-up: ' . $e($p['pickup']) . ' at ' . $e($p['time'])
                . '<br><br>(sent from the new Captain app)',
            'subjectname' => "Late pickup ($late min): " . $p['pnr'] . ' (' . $p['name'] . ')',
            'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride App Notification',
            'toaddress' => 'customersupport@wizzride.com', 'toname' => 'Customer Support Team',
            'ccaddress' => 'attentionmail@wizzride.com', 'ccname' => 'Attention Mail',
            'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
        ]);
    } catch (Throwable $x) {
        error_log('captain-v1 late email failed: ' . $x->getMessage()); // the row is logged; the digest still shows it
    }
}

/** On boarding: when a late rider was finally picked up (for the digest). Never stops the boarding. */
function cap_late_boarded(string $pnr): void
{
    try {
        app_query('UPDATE app_late_pickups SET boarded_at = NOW() WHERE day = ? AND pnr = ? AND boarded_at IS NULL', 'ss', [cap_today(), $pnr]);
    } catch (Throwable $e) {
        error_log('captain-v1 late boarded: ' . $e->getMessage()); // e.g. migration 015 not run yet
    }
}
