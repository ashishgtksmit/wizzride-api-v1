<?php

/**
 * Car GPS (WheelsEye): one request a minute for all cars, run by bin/car_gps.php from cron.
 * Keeps one row per car per day (km, last position, driving since the last break, speeding count) — no track
 * history — and logs speeding (2 readings in a row over limit + over_by, at most 1 per 10 min) and 4 h without
 * a 15-min break into app_safety_events (source 'car'), even when the driver's app is closed.
 * Also used by the checklist: is the phone near the car, and does the odometer agree with the GPS km?
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

/** "SK 01 P-1234" → "SK01P1234", so car_details and WheelsEye plates match. */
function cap_plate(string $s): string
{
    return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($s));
}

function cap_gps_dt(int $t): string
{
    return (new DateTimeImmutable('@' . $t))->setTimezone(cap_now()->getTimezone())->format('Y-m-d H:i:s');
}

function cap_gps_ts(?string $dt): ?int
{
    return $dt === null ? null : (new DateTimeImmutable($dt, cap_now()->getTimezone()))->getTimestamp();
}

/** Fetches WheelsEye's current positions; [] if not set up or not answering. */
function cap_gps_fetch(): array
{
    $url = (string) (app_config()['wheelseye_url'] ?? '');
    if ($url === '') {
        return [];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
    $body = curl_exec($ch);
    $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    curl_close($ch);
    $j = $ok && is_string($body) ? json_decode($body, true) : null;
    $list = $j['data']['list'] ?? null;
    return is_array($list) ? $list : [];
}

function cap_gps_event(int $driverId, string $car, string $kind, int $t, array $extra): void
{
    app_query("INSERT INTO app_safety_events (driver_id, kind, happened_at, speed, speed_limit, lat, lng, minutes, created_at, source, car_number)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'car', ?)", 'issdddddss', [$driverId, $kind, cap_gps_dt($t), $extra['speed'] ?? null,
        $extra['limit'] ?? null, $extra['lat'], $extra['lng'], $extra['minutes'] ?? null, cap_now()->format('Y-m-d H:i:s'), $car]);
}

/** One run of the minute job. Returns counts for the log. */
function cap_gps_poll(): array
{
    $list = cap_gps_fetch();
    if ($list === []) {
        return ['cars' => 0];
    }
    $rules = cap_safety_payload();
    $d = $rules['defaults'];
    $drivers = [];
    foreach (app_query("SELECT car_number, driver_id FROM car_details WHERE STATUS = 'ACTIVE'") as $r) {
        $drivers[cap_plate((string) $r['car_number'])] = (int) $r['driver_id'];
    }
    $rows = [];
    foreach (app_query('SELECT * FROM app_car_gps_day WHERE day >= ? - INTERVAL 1 DAY', 's', [cap_today()]) as $r) {
        $rows[$r['car_number'] . '|' . $r['day']] = $r;
    }
    $now = time();
    $done = 0;
    $events = 0;
    foreach ($list as $v) {
        $car = cap_plate((string) ($v['vehicleNumber'] ?? ''));
        $t = (int) ($v['dttimeInEpoch'] ?? 0);
        $lat = (float) ($v['latitude'] ?? 0);
        $lng = (float) ($v['longitude'] ?? 0);
        $speed = max(0.0, (float) ($v['speed'] ?? 0));
        if ($car === '' || $t < $now - 900 || $t > $now + 300 || ($lat == 0.0 && $lng == 0.0)) {
            continue; // stale, from the future, or no fix
        }
        $day = substr(cap_gps_dt($t), 0, 10);
        $r = $rows["$car|$day"] ?? ['km' => 0, 'last_lat' => null, 'last_lng' => null, 'last_at' => null, 'drive_start' => null,
            'last_moving' => null, 'over_count' => 0, 'last_speeding' => null, 'speeding_count' => 0, 'long_drive_at' => null, 'long_drive_count' => 0];
        $lastAt = cap_gps_ts($r['last_at']);
        if ($lastAt !== null && $t <= $lastAt) {
            continue; // no new reading since the last run
        }
        $km = (float) $r['km'];
        if ($lastAt !== null && $t - $lastAt <= 600) {
            $m = cap_metres((float) $r['last_lat'], (float) $r['last_lng'], $lat, $lng);
            if ($m / ($t - $lastAt) <= 42) { // ≤ 150 km/h: anything faster is a GPS jump, not driving
                $km += $m / 1000;
            }
        }
        $driverId = $drivers[$car] ?? 0;
        $where = ['lat' => $lat, 'lng' => $lng];

        // 2 readings in a row over the limit (about a minute) = speeding; at most 1 per 10 min
        $limit = cap_limit_at($rules, $lat, $lng);
        $over = $speed > $limit + $d['over_by'] ? (int) $r['over_count'] + 1 : 0;
        $lastSpeeding = cap_gps_ts($r['last_speeding']);
        $speeding = (int) $r['speeding_count'];
        if ($over >= 2 && ($lastSpeeding === null || $t - $lastSpeeding >= 600)) {
            cap_gps_event($driverId, $car, 'speeding', $t, $where + ['speed' => $speed, 'limit' => $limit]);
            $lastSpeeding = $t;
            $speeding++;
            $events++;
        }

        // driving time: moving = ignition on and ≥ 10 km/h; a gap of break_minutes without moving resets it
        $lastMoving = cap_gps_ts($r['last_moving']);
        $start = cap_gps_ts($r['drive_start']);
        if ($lastMoving !== null && $t - $lastMoving >= $d['break_minutes'] * 60) {
            $start = null;
        }
        $longAt = cap_gps_ts($r['long_drive_at']);
        $long = (int) $r['long_drive_count'];
        if (!empty($v['ignition']) && $speed >= 10) {
            $start ??= $t;
            $lastMoving = $t;
            if ($t - $start >= $d['drive_hours'] * 3600 && ($longAt === null || $t - $longAt >= 1800)) {
                cap_gps_event($driverId, $car, 'long_drive', $t, $where + ['minutes' => round(($t - $start) / 60)]);
                $longAt = $t;
                $long++;
                $events++;
            }
        }

        $dt = static fn (?int $x) => $x === null ? null : cap_gps_dt($x);
        app_query('INSERT INTO app_car_gps_day (car_number, day, driver_id, km, last_lat, last_lng, last_at, last_speed, ignition, drive_start,
              last_moving, over_count, last_speeding, speeding_count, long_drive_at, long_drive_count, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE driver_id = VALUES(driver_id), km = VALUES(km), last_lat = VALUES(last_lat), last_lng = VALUES(last_lng),
              last_at = VALUES(last_at), last_speed = VALUES(last_speed), ignition = VALUES(ignition), drive_start = VALUES(drive_start),
              last_moving = VALUES(last_moving), over_count = VALUES(over_count), last_speeding = VALUES(last_speeding),
              speeding_count = VALUES(speeding_count), long_drive_at = VALUES(long_drive_at), long_drive_count = VALUES(long_drive_count),
              updated_at = NOW()',
            'ssidddsdississsi', [$car, $day, $driverId, round($km, 2), $lat, $lng, cap_gps_dt($t), $speed, empty($v['ignition']) ? 0 : 1,
                $dt($start), $dt($lastMoving), $over, $dt($lastSpeeding), $speeding, $dt($longAt), $long]);
        $done++;
    }
    return ['cars' => $done, 'events' => $events];
}

/** The car's latest WheelsEye position if under 10 minutes old, else null (not in WheelsEye, or no signal). */
function cap_car_position(?string $car): ?array
{
    if ($car === null) {
        return null;
    }
    $r = app_query('SELECT last_lat, last_lng, last_at FROM app_car_gps_day WHERE car_number = ? AND day = ? AND last_at >= ?', 'sss',
        [cap_plate($car), cap_today(), cap_now()->modify('-10 minutes')->format('Y-m-d H:i:s')]);
    return $r === [] ? null : ['lat' => (float) $r[0]['last_lat'], 'lng' => (float) $r[0]['last_lng']];
}

/** Metres between the phone and the car when more than 300 m apart (flag it), else null. Never blocks. */
function cap_far_from_car(?string $car, mixed $lat, mixed $lng): ?int
{
    $lat = filter_var($lat, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($lng, FILTER_VALIDATE_FLOAT);
    $pos = $lat === false || $lng === false ? null : cap_car_position($car);
    if ($pos === null) {
        return null; // shortcut: phone without location isn't flagged; add if drivers start turning location off
    }
    $m = (int) round(cap_metres($lat, $lng, $pos['lat'], $pos['lng']));
    return $m > (int) (app_config()['far_from_car_m'] ?? 300) ? $m : null;
}

/** Today's GPS summary for the car ({km, last_at}), or null if the car isn't in WheelsEye. */
function cap_car_gps_today(?string $car): ?array
{
    $r = $car === null ? [] : app_query('SELECT km, last_at FROM app_car_gps_day WHERE car_number = ? AND day = ?', 'ss', [cap_plate($car), cap_today()]);
    return $r === [] ? null : ['km' => (float) $r[0]['km'], 'last_at' => $r[0]['last_at']];
}

/** GPS km for the car today, or null if the car isn't in WheelsEye. */
function cap_car_gps_km(?string $car): ?float
{
    if ($car === null) {
        return null;
    }
    $r = app_query('SELECT km FROM app_car_gps_day WHERE car_number = ? AND day = ?', 'ss', [cap_plate($car), cap_today()]);
    return $r === [] ? null : (float) $r[0]['km'];
}

/** Speeding / long drives the car GPS logged today for this driver (shown on Home). */
function cap_car_alerts_today(array $driver): array
{
    $out = ['speeding' => 0, 'long_drive' => 0];
    foreach (app_query("SELECT kind, COUNT(*) AS n FROM app_safety_events WHERE driver_id = ? AND source = 'car' AND happened_at >= ?
        GROUP BY kind", 'is', [(int) $driver['driver_id'], cap_today() . ' 00:00:00']) as $r) {
        $out[$r['kind']] = (int) $r['n'];
    }
    return $out;
}
