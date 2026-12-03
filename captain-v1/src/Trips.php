<?php

/**
 * Today's trip and passengers for the new driver app (WizzShare).
 *
 * Hybrid: the old live pages do the real work, so all their rules stay exactly as they are
 * (trip shows 90 min before departure, next trip locked until the last one is rated,
 * Firebase live status, change log). This file only checks the token, checks the PNR is
 * on THIS driver's list, and never sends passenger phone numbers to the app.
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

/** The driver's 10-digit number, as the old tables store it in pdf_details.DRIVER_CONTACT. */
function cap_driver_phone(array $driver): string
{
    return (string) app_normalize_phone((string) $driver['driver_contact']);
}

/** Old rows for the driver's current trip (the old page decides which trip that is). */
function cap_rows(array $driver): array
{
    $rows = cap_legacy('fetchpassengerlist', ['driverID' => cap_driver_phone($driver)]);
    return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
}

function cap_status(array $row): string
{
    if (($row['CUSTOMERREVIEW'] ?? '') === 'Y') {
        return 'dropped';
    }
    return strtoupper((string) ($row['BOARDINGSTATUS'] ?? '')) === 'BOARDED' ? 'boarded' : 'waiting';
}

/** What the app may see about one passenger. No phone numbers, ever. */
function cap_passenger(array $row): array
{
    $rating = $row['CUSTOMERRATING'] ?? null;
    return [
        'pnr' => (string) $row['PNR'],
        'name' => trim((string) ($row['PASSENGERNAME'] ?? '')),
        'seat' => (string) ($row['SEATNO'] ?? ''),
        'pickup' => trim((string) ($row['PICKUPLOC'] ?? '')),
        'drop' => trim((string) ($row['DROPLOC'] ?? '')),
        'time' => trim((string) ($row['DEPARTURETIME'] ?? '')),
        'status' => cap_status($row),
        'rating' => is_numeric($rating) ? round((float) $rating, 1) : null,
    ];
}

/** A PNR from a typed code or a scanned ticket QR (same rules as the old udpateShareBoardingStatus). */
function cap_pnr_from_scan(string $raw): string
{
    $raw = trim($raw);
    if (strlen($raw) <= 6) {
        return strtoupper($raw);
    }
    $first = explode('.', $raw)[0];
    if (strlen($first) > 6) {
        $first = (string) (explode('://', $first)[1] ?? $first);
    }
    return strtoupper($first);
}

/** The driver's row for a PNR, or a 404. */
function cap_find_row(array $driver, string $pnr): array
{
    foreach (cap_rows($driver) as $row) {
        if (strcasecmp((string) $row['PNR'], $pnr) === 0) {
            return $row;
        }
    }
    Response::error('NOT_ON_YOUR_TRIP', 'This ticket is not on your trip.', 404);
}

function cap_require_pnr(): array
{
    $driver = app_require_driver();
    $body = app_json_body();
    $pnr = cap_pnr_from_scan((string) ($body['pnr'] ?? ''));
    if (preg_match('/^[A-Z0-9]{4,12}$/', $pnr) !== 1) {
        Response::error('INVALID_INPUT', 'Ticket number is missing.', 422);
    }
    return [$driver, cap_find_row($driver, $pnr), $body];
}

/** GET /trips/today */
function cap_trips_today(): void
{
    $rows = cap_rows(app_require_driver());
    $passengers = array_map('cap_passenger', $rows);
    usort($passengers, static fn ($a, $b) => strtotime($a['time'] ?: '0:00') <=> strtotime($b['time'] ?: '0:00'));
    $trip = null;
    if ($rows !== []) {
        $count = static fn (array $statuses) => count(array_filter($passengers, static fn ($p) => in_array($p['status'], $statuses, true)));
        $trip = [
            'type' => 'wizzshare',
            'route' => trim((string) ($rows[0]['ROUTENAME'] ?? '')),
            'from' => $passengers[0]['pickup'],
            'to' => $passengers[0]['drop'],
            'departure' => $passengers[0]['time'],
            'total' => count($passengers),
            'boarded' => $count(['boarded', 'dropped']),
            'dropped' => $count(['dropped']),
        ];
    }
    Response::success(['trip' => $trip, 'passengers' => $passengers]);
}

/** POST /trips/board {pnr} — pnr may be the raw QR text */
function cap_trips_board(): void
{
    [$driver, $row] = cap_require_pnr();
    if (cap_status($row) !== 'waiting') {
        Response::success(['passenger' => cap_passenger($row)]); // already boarded: fine, nothing to do
    }
    $r = cap_legacy('updateboadringstatus', ['PNR' => (string) $row['PNR'], 'status' => 'BOARDED', 'driverID' => cap_driver_phone($driver)]);
    if ($r !== 'UPDATED') {
        Response::error('NOT_UPDATED', 'Could not mark the passenger as boarded. Please try again.', 502);
    }
    $row['BOARDINGSTATUS'] = 'BOARDED';
    Response::success(['passenger' => cap_passenger($row)]);
}

/** POST /trips/drop {pnr, rating 1-5, comments} — in the old system the rating IS the drop */
function cap_trips_drop(): void
{
    [, $row, $body] = cap_require_pnr();
    $rating = (int) ($body['rating'] ?? 0);
    $comments = trim(strip_tags((string) ($body['comments'] ?? '')));
    if ($rating < 1 || $rating > 5 || mb_strlen($comments) > 300) {
        Response::error('INVALID_INPUT', 'Give a rating from 1 to 5.', 422);
    }
    if (cap_status($row) === 'waiting') {
        Response::error('NOT_BOARDED', 'This passenger has not boarded yet.', 409);
    }
    $r = cap_legacy('insertreviewandupdatedropstatus', ['PNR' => (string) $row['PNR'], 'rating' => (string) $rating, 'comments' => $comments]);
    if ($r !== 'UPDATED' && $r !== 'ERROR_REVIEW_EXISTS') {
        Response::error('NOT_UPDATED', 'Could not save the drop. Please try again.', 502);
    }
    $row['CUSTOMERREVIEW'] = 'Y';
    Response::success(['passenger' => cap_passenger($row)]);
}

/** POST /trips/no-show {pnr} — tells customer support by email, like the old app */
function cap_trips_no_show(): void
{
    [$driver, $row] = cap_require_pnr();
    if (cap_status($row) !== 'waiting') {
        Response::error('ALREADY_BOARDED', 'This passenger has already boarded.', 409);
    }
    $e = static fn ($v) => htmlspecialchars(trim((string) $v), ENT_QUOTES);
    $message = 'ATTENTION Team !!! <br><br><br>Wizzride driver is informing about a passenger who might NOT travel.<br>'
        . 'Please confirm with the passenger &amp; do a NO SHOW &amp; release the seat.<br><br><br>'
        . 'Driver Details :<br><br>' . $e($driver['driver_fname'] . ' ' . $driver['driver_lname']) . '<br>' . $e(cap_driver_phone($driver)) . '<br>(sent from the new Captain app)<br><br><br>'
        . 'Pick Up Details :<br><br>PNR : ' . $e($row['PNR']) . '<br>Passenger Name : ' . $e($row['PASSENGERNAME'] ?? '')
        . '<br>Passenger No. : ' . $e($row['PASSENGERNUM'] ?? '') . '<br>Passenger Alt No. : ' . $e($row['PASSENGERALTNUM'] ?? '')
        . '<br>Seat No. : ' . $e($row['SEATNO'] ?? '') . '<br>Pick Up Point : ' . $e($row['PICKUPLOC'] ?? '')
        . '<br>Drop Point : ' . $e($row['DROPLOC'] ?? '') . '<br>Pick Up Time : ' . $e($row['DEPARTURETIME'] ?? '')
        . '<br><br><br>Please call the passenger immediately.<br><br>Thanks &amp; Regards,<br>Wizzy';
    cap_legacy('sendemail', [
        'message' => $message,
        'subjectname' => 'URGENT- Driver says Potential NO-SHOW. Call Passenger ' . trim((string) ($row['PASSENGERNAME'] ?? '')),
        'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride App Notification',
        'toaddress' => 'customersupport@wizzride.com', 'toname' => 'Customer Support Team',
        'ccaddress' => 'attentionmail@wizzride.com', 'ccname' => 'Attention Mail',
        'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
    ]);
    Response::success(['reported' => true]);
}

/**
 * POST /trips/call {pnr} — Exotel rings the driver first, then connects the passenger.
 * Both only ever see the ExoPhone number.
 */
function cap_trips_call(): void
{
    [$driver, $row] = cap_require_pnr();
    if (cap_status($row) === 'dropped') {
        Response::error('TRIP_OVER', 'This passenger has already been dropped.', 409);
    }
    $to = app_normalize_phone((string) ($row['PASSENGERNUM'] ?? '')) ?? app_normalize_phone((string) ($row['PASSENGERALTNUM'] ?? ''));
    if ($to === null) {
        Response::error('NO_NUMBER', 'This passenger has no phone number. Please call support.', 409);
    }
    $from = cap_driver_phone($driver);
    $log = getenv('APP_API_CALL_LOG'); // tests only
    if (is_string($log) && $log !== '') {
        file_put_contents($log, "$from $to\n", FILE_APPEND);
        Response::success(['calling' => true]);
    }
    $ex = (array) (app_config()['exotel'] ?? []);
    if (($ex['caller_id'] ?? '') === '') {
        Response::error('CALLS_NOT_SET_UP', 'Calling is not set up yet. Please call support.', 503);
    }
    $ch = curl_init('https://' . ($ex['subdomain'] ?? 'api.exotel.com') . '/v1/Accounts/' . $ex['sid'] . '/Calls/connect');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query(['From' => '0' . $from, 'To' => '0' . $to, 'CallerId' => $ex['caller_id'], 'TimeLimit' => 900, 'Record' => 'false']),
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERPWD => $ex['api_key'] . ':' . $ex['api_token'],
        CURLOPT_TIMEOUT => 20,
    ]);
    $ok = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) < 300;
    curl_close($ch);
    if (!$ok) {
        Response::error('CALL_FAILED', 'Could not start the call. Please try again.', 502);
    }
    Response::success(['calling' => true]);
}
