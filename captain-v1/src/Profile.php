<?php

/**
 * Item 6: profile + documents, ratings, leave, SOS.
 * Hybrid: old tables are read directly; leave requests and SOS emails go through the old live pages
 * (applydriverleave, sendemail), exactly as the old app did, so the team's admin tools keep working.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

const CAP_DOCS = [
    'rcBookExpiry' => 'RC book', 'insuranceExpiry' => 'Insurance', 'roadPermitExpiry' => 'Road permit',
    'pollutionExpiry' => 'Pollution (PUC)', 'fitnessExpiry' => 'Fitness', 'mvTaxExpiry' => 'MV tax',
    'counterSignExpiry' => 'Counter sign',
];

/** One document's state on a given day: missing, expired, soon (≤ 30 days) or ok. */
function cap_doc_state(?string $expiry, string $today): array
{
    if ($expiry === null || $expiry === '' || $expiry === '0000-00-00') {
        return ['expiry' => null, 'days_left' => null, 'state' => 'missing'];
    }
    $days = (int) round((strtotime($expiry) - strtotime($today)) / 86400);
    return ['expiry' => $expiry, 'days_left' => $days, 'state' => $days < 0 ? 'expired' : ($days <= 30 ? 'soon' : 'ok')];
}

/** GET /me — the driver's own profile, car and document expiry dates. No phone numbers. */
function cap_me(): void
{
    $driver = app_require_driver();
    $d = app_query('SELECT driver_fname, driver_lname, driver_photo, tripsCompleted, joiningDate, drivingLicense, bloodGroup,
            emergencycontactname, emergencycontactrelation FROM driver_details WHERE driver_id = ?', 'i', [(int) $driver['driver_id']])[0] ?? [];
    $car = app_query("SELECT car_number, car_type, " . implode(', ', array_keys(CAP_DOCS)) . " FROM car_details
            WHERE driver_id = ? ORDER BY (STATUS = 'ACTIVE') DESC, car_id DESC LIMIT 1", 'i', [(int) $driver['driver_id']])[0] ?? null;
    $today = cap_today();
    $docs = [];
    foreach (CAP_DOCS as $col => $label) {
        if ($car !== null) {
            $docs[] = ['key' => $col, 'label' => $label] + cap_doc_state($car[$col] ?? null, $today);
        }
    }
    $prefix = (string) (app_config()['driver_docs_url'] ?? 'https://www.wizzride.com/app/api/driverDocs/');
    $photo = (string) ($d['driver_photo'] ?? '');
    Response::success([
        'name' => trim(($d['driver_fname'] ?? '') . ' ' . ($d['driver_lname'] ?? '')),
        'photo' => str_starts_with($photo, $prefix) ? $photo : null,
        'captain_id' => 'WZ-C-' . str_pad((string) $driver['driver_id'], 4, '0', STR_PAD_LEFT),
        'trips_completed' => (int) ($d['tripsCompleted'] ?? 0),
        'joined' => $d['joiningDate'] ?? null,
        'licence_no' => $d['drivingLicense'] ?? null,
        'blood_group' => $d['bloodGroup'] ?? null,
        'emergency_contact' => trim((string) ($d['emergencycontactname'] ?? '')) === '' ? null
            : trim($d['emergencycontactname'] . (trim((string) ($d['emergencycontactrelation'] ?? '')) !== '' ? ' (' . trim($d['emergencycontactrelation']) . ')' : '')),
        'car' => $car === null ? null : ['number' => strtoupper(trim((string) $car['car_number'])), 'type' => trim((string) $car['car_type'])],
        'documents' => $docs,
    ]);
}

/** GET /me/ratings — WizzShare passenger ratings: averages per category + the latest comments (first names only). */
function cap_ratings(): void
{
    $driver = app_require_driver();
    $rows = app_query("SELECT pd.PASSENGER_NAME, pd.TRAVEL_DATE, rcd.STAFFRATING, rcd.TIMERATING, rcd.CLEANRATING, rcd.CONDITIONRATING, rcd.COMMENTS
        FROM pdf_details pd INNER JOIN rating_comment_details rcd ON rcd.PNR = pd.PNR
        WHERE pd.DRIVER_CONTACT = ? ORDER BY STR_TO_DATE(pd.TRAVEL_DATE, '%m/%d/%Y') DESC LIMIT 300", 's', [cap_driver_phone($driver)]);
    $cats = ['STAFFRATING' => 'behaviour', 'TIMERATING' => 'punctuality', 'CLEANRATING' => 'cleanliness', 'CONDITIONRATING' => 'car_condition'];
    $sum = array_fill_keys(array_values($cats), 0.0);
    $n = array_fill_keys(array_values($cats), 0);
    $stars = array_fill(1, 5, 0);
    $recent = [];
    foreach ($rows as $r) {
        foreach ($cats as $col => $key) {
            $v = (float) $r[$col];
            if ($v >= 1 && $v <= 5) {
                $sum[$key] += $v;
                $n[$key]++;
            }
        }
        $staff = (int) round((float) $r['STAFFRATING']);
        if ($staff >= 1 && $staff <= 5) {
            $stars[$staff]++;
        }
        if (count($recent) < 20 && trim((string) $r['COMMENTS']) !== '') {
            $date = DateTime::createFromFormat('m/d/Y', (string) $r['TRAVEL_DATE']);
            $recent[] = ['name' => strtok(trim((string) $r['PASSENGER_NAME']), ' ') ?: 'Passenger', 'date' => $date ? $date->format('Y-m-d') : null,
                'rating' => $staff ?: null, 'comment' => trim((string) $r['COMMENTS'])];
        }
    }
    $avg = [];
    foreach ($sum as $k => $s) {
        $avg[$k] = $n[$k] ? round($s / $n[$k], 1) : null;
    }
    $all = array_filter($avg, fn ($v) => $v !== null);
    Response::success(['count' => count($rows), 'overall' => $all ? round(array_sum($all) / count($all), 1) : null,
        'categories' => $avg, 'stars' => $stars, 'recent' => $recent]);
}

/** The driver's leave requests, newest first (the old app stores the driver's phone as driverId). */
function cap_leave_list(array $driver): array
{
    return array_map(fn ($r) => ['start' => $r['startDate'], 'end' => $r['endDate'],
        'days' => (int) ((strtotime($r['endDate']) - strtotime($r['startDate'])) / 86400) + 1,
        'reason' => (string) $r['reason'], 'status' => strtoupper((string) $r['status']), 'applied' => $r['tableTimestamp']],
        app_query('SELECT startDate, endDate, reason, status, tableTimestamp FROM driverLeaveTracker WHERE driverId = ? ORDER BY startDate DESC LIMIT 50',
            's', [cap_driver_phone($driver)]));
}

/** GET /leave */
function cap_leave(): void
{
    Response::success(['leaves' => cap_leave_list(app_require_driver())]);
}

/** POST /leave {start, end, reason} — through the old applydriverleave page (overlap check, manager, notifications). */
function cap_leave_apply(): void
{
    $driver = app_require_driver();
    $b = app_json_body();
    $start = (string) ($b['start'] ?? '');
    $end = (string) ($b['end'] ?? '');
    $reason = trim((string) ($b['reason'] ?? ''));
    $ok = static fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && DateTime::createFromFormat('Y-m-d', $d)?->format('Y-m-d') === $d;
    if (!$ok($start) || !$ok($end) || $end < $start || $start < cap_today() || mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
        Response::error('INVALID_INPUT', 'Pick the dates (from today on) and write a short reason.', 422);
    }
    if ((strtotime($end) - strtotime($start)) / 86400 >= 31) {
        Response::error('TOO_LONG', 'A leave request can be up to 31 days. Please call the team for longer leave.', 422);
    }
    $res = cap_legacy('applydriverleave', ['phone' => cap_driver_phone($driver), 'startDate' => $start, 'endDate' => $end,
        'reason' => $reason, 'soundFile' => null]);
    if (!is_array($res) || strtoupper((string) ($res['status'] ?? '')) !== 'SUCCESS') {
        $msg = trim(preg_replace('/[^\p{L}\p{N}\p{P}\p{Zs}]/u', '', (string) ($res['message'] ?? '')));
        Response::error('LEAVE_REFUSED', $msg !== '' ? $msg : 'The leave request was not saved. Please try again.', 409);
    }
    Response::success(['leaves' => cap_leave_list($driver)]);
}

const CAP_SOS = [
    'emergency' => ['EMERGENCY / SAFETY', 'needs help right now (safety emergency)'],
    'accident' => ['ACCIDENT', 'reports an ACCIDENT'],
    'breakdown' => ['BREAKDOWN', 'reports that his CAR has a BREAKDOWN'],
    'landslide' => ['LANDSLIDE', 'reports a LANDSLIDE / road block'],
    'delay' => ['DELAY', 'reports a DELAY in pick up'],
];

/**
 * POST /sos {kind, lat?, lng?} — urgent email to the support team (same recipients as the old app's SOS page),
 * with the driver's car, today's trip and a map link. The app also offers a direct call to the control room.
 * shortcut: no repeat limit or SOS log table yet, add one with the weekly digest (item 9)
 */
function cap_sos(): void
{
    $driver = app_require_driver();
    $b = app_json_body();
    $kind = (string) ($b['kind'] ?? '');
    if (!isset(CAP_SOS[$kind])) {
        Response::error('INVALID_INPUT', 'Pick what happened.', 422);
    }
    $lat = is_numeric($b['lat'] ?? null) ? (float) $b['lat'] : null;
    $lng = is_numeric($b['lng'] ?? null) ? (float) $b['lng'] : null;
    $e = static fn ($v) => htmlspecialchars(trim((string) $v), ENT_QUOTES);
    $name = trim(($driver['driver_fname'] ?? '') . ' ' . ($driver['driver_lname'] ?? ''));
    $car = cap_car($driver);
    $trip = '';
    try {
        foreach (cap_trips($driver) as $t) {
            $trip .= '<br>' . $e($t['title'] . ' · ' . $t['departure'] . ' · ' . $t['boarded'] . ' of ' . $t['total'] . ' boarded');
        }
    } catch (Throwable $ex) {
        $trip = '<br>(trips could not be loaded)';
    }
    $hasLoc = $lat !== null && $lng !== null && abs($lat) <= 90 && abs($lng) <= 180;
    $map = $hasLoc
        ? '<br>Location: https://maps.google.com/?q=' . round($lat, 6) . ',' . round($lng, 6) : '<br>Location: not shared';
    [$title, $what] = CAP_SOS[$kind];
    try { // for the weekly digest; points and refreshers only count 'speeding' / 'long_drive'
        app_query("INSERT INTO app_safety_events (driver_id, kind, happened_at, lat, lng, created_at, source, car_number)
            VALUES (?, ?, ?, ?, ?, ?, 'phone', ?)", 'issddss', [(int) $driver['driver_id'], "sos_$kind", cap_now()->format('Y-m-d H:i:s'),
            $hasLoc ? $lat : null, $hasLoc ? $lng : null,
            cap_now()->format('Y-m-d H:i:s'), $car['number'] ?? null]);
    } catch (Throwable $ex) {
        error_log('captain sos log failed: ' . $ex->getMessage()); // never stop the SOS email
    }
    cap_legacy('sendemail', [
        'message' => 'ATTENTION Team !!! <br><br><br>Wizzride driver ' . $e($name) . ' ' . $what . '.<br><br>'
            . 'Driver: ' . $e($name) . ' (ID ' . (int) $driver['driver_id'] . ')<br>Phone: ' . $e(cap_driver_phone($driver))
            . '<br>Car: ' . $e(($car['number'] ?? '-') . ' ' . ($car['type'] ?? '')) . $map . '<br><br>Today:' . ($trip ?: '<br>No trip now')
            . '<br><br><br>Please call the driver immediately.<br><br>Thanks &amp; Regards,<br>Wizzy',
        'subjectname' => 'URGENT- SOS ' . $title . ' from driver ' . $name,
        'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride Captain App',
        'toaddress' => 'customersupport@wizzride.com', 'toname' => 'Customer Support Team',
        'ccaddress' => 'attentionmail@wizzride.com', 'ccname' => 'Attention Mail',
        'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
    ]);
    Response::success(['sent' => true]);
}
