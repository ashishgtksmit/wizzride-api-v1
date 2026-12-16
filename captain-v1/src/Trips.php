<?php

/**
 * Today's trips and passengers for the new driver app: WizzShare, WizzBlack and sightseeing.
 *
 * WizzShare (hybrid): the old live pages do the real work, so their rules stay exactly as they are
 * (trip shows 90 min before departure, next trip locked until the last one is rated, Firebase live
 * status, change log).
 * WizzBlack: read from the fullbooking DB (booking_details.drivernumber); board/drop set the same
 * boardingTime/dropTime columns the admin panel sets.
 * Sightseeing: read from sightseeing-v2 ops assignments (driver_id); view and call only for now.
 *
 * Every action checks the ticket is on THIS driver's list. Passenger phone numbers never leave
 * the server.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

/** POST to the old API (getSrcDestPickDrop.php) and return its decoded JSON. */
function cap_legacy(string $page, array $data)
{
    $url = (string) (app_config()['legacy_api'] ?? 'https://www.wizzride.com/app/api/getSrcDestPickDrop.php');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => json_encode(['page' => $page] + $data),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 25,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code >= 300) {
        throw new RuntimeException("LEGACY_FAILED $page $code");
    }
    return json_decode((string) $body, true);
}

/** The driver's 10-digit number, as the old tables store it. */
function cap_driver_phone(array $driver): string
{
    return (string) app_normalize_phone((string) $driver['driver_contact']);
}

function cap_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
}

/** Seconds since midnight for "07:30 AM", "07:30:00", "19:30" …; null if unreadable. */
function cap_seconds(string $time): ?int
{
    $ts = strtotime('1970-01-01 ' . trim($time) . ' UTC');
    return $ts === false || trim($time) === '' ? null : $ts;
}

/** "07:30 AM" from any time string the old tables use. */
function cap_time_label(string $time): string
{
    $s = cap_seconds($time);
    return $s === null ? trim($time) : gmdate('h:i A', $s);
}

/**
 * One passenger (internal: includes the phone numbers, which cap_public() removes).
 * status: waiting | boarded | dropped
 */
function cap_p(string $type, string $pnr, string $name, string $seat, string $pickup, string $drop, string $time, string $status, $rating, ?string $phone, ?string $alt): array
{
    return [
        'type' => $type, 'pnr' => $pnr, 'name' => ucwords(strtolower(trim($name))), 'seat' => $seat,
        'pickup' => ucwords(strtolower(trim($pickup))), 'drop' => ucwords(strtolower(trim($drop))),
        'time' => cap_time_label($time), 'status' => $status,
        'rating' => is_numeric($rating) ? round((float) $rating, 1) : null,
        '_phone' => $phone, '_alt' => $alt,
    ];
}

/** What the app may see. No phone numbers, ever. */
function cap_public(array $p): array
{
    return array_filter($p, static fn ($k) => $k[0] !== '_', ARRAY_FILTER_USE_KEY);
}

/** @return list<array> WizzShare: the old page decides which trip is current. */
function cap_wizzshare(array $driver): array
{
    $rows = cap_legacy('fetchpassengerlist', ['driverID' => cap_driver_phone($driver)]);
    $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    if ($rows === []) {
        return [];
    }
    $ps = [];
    foreach ($rows as $r) {
        $status = ($r['CUSTOMERREVIEW'] ?? '') === 'Y' ? 'dropped'
            : (strtoupper((string) ($r['BOARDINGSTATUS'] ?? '')) === 'BOARDED' ? 'boarded' : 'waiting');
        $ps[] = cap_p('wizzshare', (string) $r['PNR'], (string) ($r['PASSENGERNAME'] ?? ''), (string) ($r['SEATNO'] ?? ''),
            (string) ($r['PICKUPLOC'] ?? ''), (string) ($r['DROPLOC'] ?? ''), (string) ($r['DEPARTURETIME'] ?? ''), $status,
            $r['CUSTOMERRATING'] ?? null, $r['PASSENGERNUM'] ?? null, $r['PASSENGERALTNUM'] ?? null);
    }
    return [['key' => 'wizzshare', 'type' => 'wizzshare', 'title' => trim((string) ($rows[0]['ROUTENAME'] ?? '')), 'passengers' => $ps]];
}

/** @return list<array> WizzBlack bookings for today with this driver's number on them. */
function cap_wizzblack(array $driver): array
{
    $rows = app_query(
        "SELECT PNR, DEPARTURE_TIME, SOURCE, HOTEL_LANDMARK, DESTINATION, DROP_LANDMARK, CAR_TYPE, PASSENGER_NAME,
                PASSENGER_NUMBER, PASSENGER_ALT_NUMBER, NOOFADULTS, NOOFKIDS, boardingTime, dropTime
         FROM booking_details
         WHERE RIGHT(REPLACE(REPLACE(drivernumber, ' ', ''), '-', ''), 10) = ?
           AND TRAVEL_DATE = ? AND STATUS NOT LIKE 'CANCEL%'",
        'ss',
        [cap_driver_phone($driver), cap_now()->format('Y-m-d')],
        app_fb_db()
    );
    $trips = [];
    foreach ($rows as $r) {
        $status = !empty($r['dropTime']) ? 'dropped' : (!empty($r['boardingTime']) ? 'boarded' : 'waiting');
        $seats = (int) $r['NOOFADULTS'] + (int) $r['NOOFKIDS'];
        $from = trim((string) ($r['HOTEL_LANDMARK'] ?: $r['SOURCE']));
        $to = trim((string) ($r['DROP_LANDMARK'] ?: $r['DESTINATION']));
        $trips[] = ['key' => 'wizzblack:' . $r['PNR'], 'type' => 'wizzblack', 'title' => trim((string) $r['CAR_TYPE']),
            'from' => ucwords(strtolower(trim((string) $r['SOURCE']))), 'to' => ucwords(strtolower(trim((string) $r['DESTINATION']))),
            'passengers' => [cap_p('wizzblack', (string) $r['PNR'], (string) $r['PASSENGER_NAME'], $seats > 0 ? (string) $seats : '',
                $from, $to, (string) $r['DEPARTURE_TIME'], $status, null, $r['PASSENGER_NUMBER'], $r['PASSENGER_ALT_NUMBER'])]];
    }
    return $trips;
}

/** @return list<array> Sightseeing: shared departures and private bookings assigned to this driver today. */
function cap_sightseeing(array $driver): array
{
    $today = cap_now()->format('Y-m-d');
    $db = ss_v2_db();
    $cols = "b.booking_id, b.booking_reference, b.package_title, b.mode, b.seat_count, b.pickup_name, b.first_name, b.last_name,
             b.primary_phone, b.alternate_phone, COALESCE(b.confirmed_pickup_time, b.start_time) AS pickup_time";
    $shared = app_query(
        "SELECT a.departure_id, $cols FROM ss_shared_ops_assignments a
         JOIN ss_departures d ON d.departure_id = a.departure_id
         JOIN ss_bookings b ON b.departure_id = a.departure_id AND b.booking_status = 'CONFIRMED'
         WHERE a.driver_id = ? AND a.assignment_status = 'ACTIVE' AND d.travel_date = ?
         ORDER BY pickup_time",
        'is', [(int) $driver['driver_id'], $today], $db
    ); // shortcut: a departure with 2+ vehicles shows every booking to each driver, until bookings are split per vehicle
    $private = app_query(
        "SELECT NULL AS departure_id, $cols FROM ss_private_ops_assignments a
         JOIN ss_bookings b ON b.booking_id = a.booking_id AND b.booking_status = 'CONFIRMED'
         WHERE a.driver_id = ? AND a.assignment_status = 'ACTIVE'
           AND ? BETWEEN b.travel_date AND COALESCE(b.travel_end_date, b.travel_date)",
        'is', [(int) $driver['driver_id'], $today], $db
    );
    $trips = [];
    foreach (array_merge($shared, $private) as $r) {
        $key = $r['departure_id'] !== null ? 'sightseeing:d' . $r['departure_id'] : 'sightseeing:b' . $r['booking_id'];
        $trips[$key] ??= ['key' => $key, 'type' => 'sightseeing', 'title' => trim((string) $r['package_title']), 'to' => trim((string) $r['package_title']), 'passengers' => []];
        $trips[$key]['passengers'][] = cap_p('sightseeing', (string) $r['booking_reference'], $r['first_name'] . ' ' . $r['last_name'],
            (string) $r['seat_count'], (string) $r['pickup_name'], (string) $r['package_title'], (string) $r['pickup_time'], 'waiting',
            null, (string) $r['primary_phone'], $r['alternate_phone']);
    }
    return array_values($trips);
}

/** All of today's trips. A source that fails (e.g. a table not there yet) is skipped and named in $unavailable. */
function cap_trips(array $driver, array &$unavailable = []): array
{
    $trips = [];
    foreach (['cap_wizzshare', 'cap_wizzblack', 'cap_sightseeing'] as $source) {
        try {
            array_push($trips, ...$source($driver));
        } catch (Throwable $e) {
            error_log("captain-v1 $source failed: " . $e->getMessage());
            $unavailable[] = substr($source, 4);
            if ($source === 'cap_wizzshare') {
                throw $e; // the main product: surface it
            }
        }
    }
    foreach ($trips as &$t) {
        $ps = $t['passengers'];
        usort($ps, static fn ($a, $b) => (cap_seconds($a['time']) ?? 0) <=> (cap_seconds($b['time']) ?? 0));
        $count = static fn (array $s) => count(array_filter($ps, static fn ($p) => in_array($p['status'], $s, true)));
        $t = [
            'key' => $t['key'], 'type' => $t['type'], 'title' => $t['title'],
            'from' => $t['from'] ?? $ps[0]['pickup'], 'to' => $t['to'] ?? $ps[0]['drop'], 'departure' => $ps[0]['time'],
            'total' => count($ps), 'boarded' => $count(['boarded', 'dropped']), 'dropped' => $count(['dropped']),
            'can_board' => $t['type'] !== 'sightseeing', // shortcut: sightseeing has no boarding status yet, add with the ops panel
            'passengers' => $ps,
        ];
    }
    unset($t);
    usort($trips, static fn ($a, $b) => (cap_seconds($a['departure']) ?? 0) <=> (cap_seconds($b['departure']) ?? 0));
    return $trips;
}

/** A PNR from a typed code or a scanned ticket QR (same rules as the old udpateShareBoardingStatus). */
function cap_pnr_from_scan(string $raw): string
{
    $raw = trim($raw);
    if (strlen($raw) <= 7 || preg_match('/^[A-Za-z0-9-]{4,30}$/', $raw) === 1) {
        return strtoupper($raw);
    }
    $first = explode('.', $raw)[0];
    if (strlen($first) > 6) {
        $first = (string) (explode('://', $first)[1] ?? $first);
    }
    return strtoupper($first);
}

/** [driver, passenger, body] for an action on one of this driver's passengers, or a 404. */
function cap_require_passenger(): array
{
    $driver = app_require_driver();
    $body = app_json_body();
    $pnr = cap_pnr_from_scan((string) ($body['pnr'] ?? ''));
    if (preg_match('/^[A-Z0-9-]{4,30}$/', $pnr) !== 1) {
        Response::error('INVALID_INPUT', 'Ticket number is missing.', 422);
    }
    foreach (cap_trips($driver) as $t) {
        foreach ($t['passengers'] as $p) {
            if (strcasecmp($p['pnr'], $pnr) === 0) {
                return [$driver, $p, $body];
            }
        }
    }
    Response::error('NOT_ON_YOUR_TRIP', 'This ticket is not on your trip.', 404);
}

function cap_ist_stamp(): string
{
    return cap_now()->format('Y-m-d H:i:s');
}

/** GET /trips/today */
function cap_trips_today(): void
{
    $unavailable = [];
    $trips = array_map(static function (array $t) {
        $t['passengers'] = array_map('cap_public', $t['passengers']);
        return $t;
    }, cap_trips(app_require_driver(), $unavailable));
    Response::success(['trips' => $trips, 'unavailable' => $unavailable]); // e.g. ["wizzblack"] if that DB could not be read
}

/** POST /trips/board {pnr} — pnr may be the raw QR text */
function cap_trips_board(): void
{
    [$driver, $p] = cap_require_passenger();
    if ($p['status'] !== 'waiting') {
        Response::success(['passenger' => cap_public($p)]); // already boarded: fine, nothing to do
    }
    if (!cap_checklist_ready($driver)) {
        Response::error('CHECKLIST_PENDING', 'Finish today’s start checklist before boarding passengers.', 409);
    }
    if (cap_training_summary($driver)['blocking']) {
        Response::error('TRAINING_PENDING', 'Finish today\'s training module in the app before boarding passengers.', 409);
    }
    $noTicket = (string) (app_json_body()['no_ticket'] ?? '');
    if ($noTicket !== '' && !in_array($noTicket, CAP_NO_TICKET_REASONS, true)) {
        Response::error('INVALID_INPUT', 'Please pick why there is no ticket.', 422);
    }
    if ($p['type'] === 'wizzshare') {
        $r = cap_legacy('updateboadringstatus', ['PNR' => $p['pnr'], 'status' => 'BOARDED', 'driverID' => cap_driver_phone($driver)]);
        if ($r !== 'UPDATED') {
            Response::error('NOT_UPDATED', 'Could not mark the passenger as boarded. Please try again.', 502);
        }
    } elseif ($p['type'] === 'wizzblack') {
        app_query('UPDATE booking_details SET boardingTime = ? WHERE PNR = ? AND (boardingTime IS NULL OR boardingTime = \'\')',
            'ss', [cap_ist_stamp(), $p['pnr']], app_fb_db());
    } else {
        Response::error('NOT_SUPPORTED', 'Boarding is not used for this trip.', 409);
    }
    if ($noTicket !== '') {
        cap_board_no_ticket_alert($driver, $p, $noTicket);
    }
    cap_late_boarded($p['pnr']);
    $p['status'] = 'boarded';
    Response::success(['passenger' => cap_public($p)]);
}

const CAP_NO_TICKET_REASONS = ['phone_dead', 'qr_fails', 'no_ticket', 'other'];

/** Boarded without a ticket scan: logged for the digest and emailed to the team at once. Never stops the boarding. */
function cap_board_no_ticket_alert(array $driver, array $p, string $reason): void
{
    try {
        app_query('INSERT INTO app_board_no_ticket (driver_id, pnr, trip_type, reason, created_at) VALUES (?, ?, ?, ?, NOW())',
            'isss', [(int) $driver['driver_id'], $p['pnr'], $p['type'], $reason]);
        $e = static fn ($v) => htmlspecialchars(trim((string) $v), ENT_QUOTES);
        $why = ['phone_dead' => "Rider's phone is dead or off", 'qr_fails' => "Ticket won't scan", 'no_ticket' => "Rider can't find the ticket",
            'other' => 'Other reason'][$reason];
        cap_legacy('sendemail', [
            'message' => 'A captain boarded a rider <b>without scanning a ticket</b>. Please check the booking.<br><br>'
                . 'Captain: ' . $e($driver['driver_fname'] . ' ' . $driver['driver_lname']) . '<br>'
                . 'Trip type: ' . $e(strtoupper($p['type'])) . '<br>PNR: ' . $e($p['pnr']) . '<br>Passenger: ' . $e($p['name'])
                . '<br>Pick-up: ' . $e($p['pickup']) . ' at ' . $e($p['time']) . '<br>Reason given: ' . $e($why)
                . '<br><br>(sent from the new Captain app)',
            'subjectname' => 'Boarded without ticket: ' . $p['pnr'] . ' (' . $p['name'] . ')',
            'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride App Notification',
            'toaddress' => 'customersupport@wizzride.com', 'toname' => 'Customer Support Team',
            'ccaddress' => 'attentionmail@wizzride.com', 'ccname' => 'Attention Mail',
            'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
        ]);
    } catch (Throwable $e) {
        error_log('captain-v1 no-ticket alert failed: ' . $e->getMessage());
    }
}

/** POST /trips/drop {pnr, rating 1-5, comments} — for WizzShare the rating IS the drop (old rule) */
function cap_trips_drop(): void
{
    [, $p, $body] = cap_require_passenger();
    if ($p['status'] === 'waiting') {
        Response::error('NOT_BOARDED', 'This passenger has not boarded yet.', 409);
    }
    if ($p['type'] === 'wizzshare') {
        $rating = (int) ($body['rating'] ?? 0);
        $comments = trim(strip_tags((string) ($body['comments'] ?? '')));
        if ($rating < 1 || $rating > 5 || mb_strlen($comments) > 300) {
            Response::error('INVALID_INPUT', 'Give a rating from 1 to 5.', 422);
        }
        $r = cap_legacy('insertreviewandupdatedropstatus', ['PNR' => $p['pnr'], 'rating' => (string) $rating, 'comments' => $comments]);
        if ($r !== 'UPDATED' && $r !== 'ERROR_REVIEW_EXISTS') {
            Response::error('NOT_UPDATED', 'Could not save the drop. Please try again.', 502);
        }
    } elseif ($p['type'] === 'wizzblack') {
        app_query('UPDATE booking_details SET dropTime = ? WHERE PNR = ? AND (dropTime IS NULL OR dropTime = \'\')',
            'ss', [cap_ist_stamp(), $p['pnr']], app_fb_db());
    } else {
        Response::error('NOT_SUPPORTED', 'Drop is not used for this trip.', 409);
    }
    $p['status'] = 'dropped';
    Response::success(['passenger' => cap_public($p)]);
}

/** POST /trips/no-show {pnr} — tells customer support by email, like the old app */
function cap_trips_no_show(): void
{
    [$driver, $p] = cap_require_passenger();
    if ($p['status'] !== 'waiting') {
        Response::error('ALREADY_BOARDED', 'This passenger has already boarded.', 409);
    }
    $e = static fn ($v) => htmlspecialchars(trim((string) $v), ENT_QUOTES);
    $message = 'ATTENTION Team !!! <br><br><br>Wizzride driver is informing about a passenger who might NOT travel.<br>'
        . 'Please confirm with the passenger &amp; do a NO SHOW &amp; release the seat.<br><br><br>'
        . 'Driver Details :<br><br>' . $e($driver['driver_fname'] . ' ' . $driver['driver_lname']) . '<br>' . $e(cap_driver_phone($driver))
        . '<br>(sent from the new Captain app)<br><br><br>'
        . 'Pick Up Details :<br><br>Trip type : ' . $e(strtoupper($p['type'])) . '<br>PNR : ' . $e($p['pnr']) . '<br>Passenger Name : ' . $e($p['name'])
        . '<br>Passenger No. : ' . $e($p['_phone']) . '<br>Passenger Alt No. : ' . $e($p['_alt'])
        . '<br>Seat No. : ' . $e($p['seat']) . '<br>Pick Up Point : ' . $e($p['pickup'])
        . '<br>Drop Point : ' . $e($p['drop']) . '<br>Pick Up Time : ' . $e($p['time'])
        . '<br><br><br>Please call the passenger immediately.<br><br>Thanks &amp; Regards,<br>Wizzy';
    cap_legacy('sendemail', [
        'message' => $message,
        'subjectname' => 'URGENT- Driver says Potential NO-SHOW. Call Passenger ' . $p['name'],
        'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride App Notification',
        'toaddress' => 'customersupport@wizzride.com', 'toname' => 'Customer Support Team',
        'ccaddress' => 'attentionmail@wizzride.com', 'ccname' => 'Attention Mail',
        'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
    ]);
    Response::success(['reported' => true]);
}

/**
 * POST /trips/call {pnr} — Exotel rings the driver first, then connects the passenger.
 * Both only ever see the ExoPhone number. Allowed from 90 min before pickup until drop.
 */
function cap_trips_call(): void
{
    [$driver, $p] = cap_require_passenger();
    if ($p['status'] === 'dropped') {
        Response::error('TRIP_OVER', 'This passenger has already been dropped.', 409);
    }
    $pickup = cap_seconds($p['time']);
    $n = cap_now();
    $nowSec = (int) $n->format('H') * 3600 + (int) $n->format('i') * 60;
    // WizzShare: the old page only lists a trip from 90 min before departure, so no extra check
    if ($p['type'] !== 'wizzshare' && $pickup !== null && $nowSec < $pickup - 5400) {
        Response::error('TOO_EARLY', 'You can call the passenger from 90 minutes before pickup.', 409);
    }
    $to = app_normalize_phone((string) $p['_phone']) ?? app_normalize_phone((string) $p['_alt']);
    if ($to === null) {
        Response::error('NO_NUMBER', 'This passenger has no phone number. Please call support.', 409);
    }
    try {
        $ok = app_exotel_connect(cap_driver_phone($driver), $to);
    } catch (RuntimeException $e) {
        Response::error('CALLS_NOT_SET_UP', 'Calling is not set up yet. Please call support.', 503);
    }
    if (!$ok) {
        Response::error('CALL_FAILED', 'Could not start the call. Please try again.', 502);
    }
    Response::success(['calling' => true]);
}
