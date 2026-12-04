<?php

/**
 * Item 5: the daily start checklist — selfie check-in, vehicle check (4 photos + items) and
 * start/end odometer. A driver can't board passengers until today's checklist is done
 * (config flags.checklist_required, default on).
 *
 * Photos arrive as multipart uploads and are saved under captain-v1/storage/ (never web-reachable:
 * every request goes to index.php). The phone reads the odometer and checks there is exactly one
 * face; the server checks the numbers make sense. Nothing ever blocks the drop.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

const CAP_VEHICLE_SIDES = ['front', 'back', 'left', 'right'];
const CAP_VEHICLE_ITEMS = ['tyres', 'lights', 'brakes', 'wipers', 'clean', 'documents', 'first_aid', 'fuel'];
const CAP_MAX_PHOTO_BYTES = 8 * 1024 * 1024;

function cap_today(): string
{
    return cap_now()->format('Y-m-d');
}

/** The driver's car from car_details (active one first), or null. */
function cap_car(array $driver): ?array
{
    $rows = app_query(
        "SELECT car_number, car_type FROM car_details WHERE driver_id = ? ORDER BY (STATUS = 'ACTIVE') DESC, car_id DESC LIMIT 1",
        'i', [(int) $driver['driver_id']]
    );
    return $rows === [] || trim((string) $rows[0]['car_number']) === '' ? null
        : ['number' => strtoupper(trim((string) $rows[0]['car_number'])), 'type' => trim((string) $rows[0]['car_type'])];
}

function cap_checklist_row(array $driver): ?array
{
    $rows = app_query('SELECT * FROM app_checklist WHERE driver_id = ? AND day = ?', 'is', [(int) $driver['driver_id'], cap_today()]);
    return $rows[0] ?? null;
}

/** @return array{start: ?array, end: ?array} today's readings */
function cap_odometer_today(array $driver): array
{
    $out = ['start' => null, 'end' => null];
    foreach (app_query('SELECT kind, reading, flag, created_at FROM app_odometer WHERE driver_id = ? AND day = ?', 'is', [(int) $driver['driver_id'], cap_today()]) as $r) {
        $out[$r['kind']] = ['reading' => (int) $r['reading'], 'flag' => $r['flag'], 'at' => $r['created_at']];
    }
    return $out;
}

/** Highest known reading for the car before today (our readings + the old daily mileage table). */
function cap_last_reading(?array $car): ?int
{
    if ($car === null) {
        return null;
    }
    $a = app_query('SELECT MAX(reading) AS r FROM app_odometer WHERE car_number = ? AND day < ?', 'ss', [$car['number'], cap_today()]);
    $b = app_query('SELECT MAX(final_km) AS r FROM daily_vehicle_mileage WHERE car_number = ? AND record_date < ?', 'ss', [$car['number'], cap_today()]);
    $max = max((int) ($a[0]['r'] ?? 0), (int) ($b[0]['r'] ?? 0));
    return $max > 0 ? $max : null;
}

function cap_skip_used_this_week(array $driver): bool
{
    $rows = app_query('SELECT 1 FROM app_checklist WHERE driver_id = ? AND skipped_at IS NOT NULL AND day > ? - INTERVAL 7 DAY AND day < ?',
        'iss', [(int) $driver['driver_id'], cap_today(), cap_today()]);
    return $rows !== [];
}

/** Today's checklist state, as the app shows it. */
function cap_checklist_state(array $driver): array
{
    $row = cap_checklist_row($driver);
    $odo = cap_odometer_today($driver);
    $skipped = !empty($row['skipped_at']);
    $selfie = !empty($row['selfie_at']) || $skipped;
    $vehicle = !empty($row['vehicle_at']) || $skipped;
    $car = cap_car($driver);
    return [
        'day' => cap_today(),
        'car' => $car,
        'selfie' => $selfie,
        'vehicle' => $vehicle,
        'skipped' => $skipped,
        'can_skip' => !$skipped && !cap_skip_used_this_week($driver),
        'odometer_start' => $odo['start'],
        'odometer_end' => $odo['end'],
        'last_reading' => cap_last_reading($car),
        'selfie_match' => $row['selfie_match'] ?? null,
        'ready' => $selfie && $vehicle && $odo['start'] !== null,
        'car_alerts' => cap_car_alerts_today($driver), // from the car's GPS, even when the app was closed
        'car_gps' => cap_car_gps_today($car['number'] ?? null), // null if the car isn't in WheelsEye
        'training' => cap_training_summary($driver), // {due, blocking}: Home reminder
    ];
}

/** For Trips.php: may this driver board passengers now? */
function cap_checklist_ready(array $driver): bool
{
    if (!((app_config()['flags'] ?? [])['checklist_required'] ?? true)) {
        return true;
    }
    return cap_checklist_state($driver)['ready'];
}

/** Saves one uploaded JPEG/PNG and returns its path relative to the storage folder. */
function cap_save_photo(string $field, int $driverId, string $label): string
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
        Response::error('PHOTO_MISSING', 'Please take the photo again.', 422);
    }
    $info = @getimagesize((string) $f['tmp_name']);
    if ((int) $f['size'] > CAP_MAX_PHOTO_BYTES || $info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
        Response::error('PHOTO_INVALID', 'That photo could not be used. Please take it again.', 422);
    }
    $root = cap_storage_root();
    $rel = cap_today() . '/' . $driverId . '_' . $label . '_' . bin2hex(random_bytes(6)) . ($info[2] === IMAGETYPE_PNG ? '.png' : '.jpg');
    $dir = dirname("$root/$rel");
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('STORAGE_NOT_WRITABLE');
    }
    if (!copy((string) $f['tmp_name'], "$root/$rel")) {
        throw new RuntimeException('STORAGE_NOT_WRITABLE');
    }
    return $rel;
}

function cap_ensure_row(array $driver): void
{
    $car = cap_car($driver);
    app_query('INSERT IGNORE INTO app_checklist (driver_id, day, car_number) VALUES (?, ?, ?)',
        'iss', [(int) $driver['driver_id'], cap_today(), $car['number'] ?? null]);
}

/** GET /checklist/today */
function cap_checklist_today(): void
{
    Response::success(cap_checklist_state(app_require_driver()));
}

/** The driver's enrolled reference face, or null. */
function cap_face_ref(array $driver): ?array
{
    $rows = app_query('SELECT * FROM app_face WHERE driver_id = ?', 'i', [(int) $driver['driver_id']]);
    return $rows[0] ?? null;
}

function cap_storage_root(): string
{
    return rtrim((string) (app_config()['storage_dir'] ?? dirname(__DIR__) . '/storage'), '/');
}

/** Profile + licence photo files from the old driver record (old uploads live in app/api/driverDocs/). */
function cap_profile_photo_files(array $driver): array
{
    $rows = app_query('SELECT driver_photo, driver_license FROM driver_details WHERE driver_id = ?', 'i', [(int) $driver['driver_id']]);
    $prefix = (string) (app_config()['driver_docs_url'] ?? 'https://www.wizzride.com/app/api/driverDocs/');
    $dir = rtrim((string) (app_config()['driver_docs_dir'] ?? dirname(__DIR__, 2) . '/driverDocs'), '/');
    $out = [];
    foreach ([$rows[0]['driver_photo'] ?? '', $rows[0]['driver_license'] ?? ''] as $url) {
        $name = str_starts_with((string) $url, $prefix) ? basename(substr((string) $url, strlen($prefix))) : '';
        if ($name !== '' && is_file("$dir/$name")) {
            $out[] = "$dir/$name"; // only our own uploads, by file name: never a path from elsewhere
        }
    }
    return $out;
}

/** What today's selfie is compared with: reference + the last 2 matched selfies (follows beards, glasses, ageing). */
function cap_face_targets(array $driver, array $ref): array
{
    $root = cap_storage_root();
    $paths = [$ref['photo_path']];
    foreach (app_query("SELECT selfie_path FROM app_checklist WHERE driver_id = ? AND day < ? AND selfie_match IN ('ok','new')
            ORDER BY day DESC LIMIT 2", 'is', [(int) $driver['driver_id'], cap_today()]) as $r) {
        $paths[] = $r['selfie_path'];
    }
    return array_values(array_filter(array_map(fn ($p) => "$root/$p", array_unique($paths)), 'is_file'));
}

/** Best AWS similarity (0–100) of the selfie with any target, or null if AWS couldn't answer. */
function cap_face_best(string $selfie, array $targets): ?float
{
    $best = null;
    foreach ($targets as $t) {
        $s = cap_aws_compare_faces($selfie, (string) file_get_contents($t));
        if ($s === null) {
            return $best; // AWS down or not set up: use what we have
        }
        $best = max($best ?? 0.0, $s);
        if ($best >= cap_face_threshold()) {
            break; // matched: no need to pay for more comparisons
        }
    }
    return $best;
}

function cap_face_threshold(): float
{
    return (float) (app_config()['face_similarity'] ?? 90); // AWS similarity 0–100; tune from app_checklist.selfie_score
}

/** Second "unverified" selfie in a row: email the resource team lead (never blocks the driver). */
function cap_face_alert(array $driver): void
{
    $rows = app_query('SELECT selfie_match FROM app_checklist WHERE driver_id = ? AND selfie_at IS NOT NULL ORDER BY day DESC LIMIT 2',
        'i', [(int) $driver['driver_id']]);
    if (count($rows) < 2 || $rows[1]['selfie_match'] !== 'unverified') {
        return;
    }
    $name = trim(($driver['driver_fname'] ?? '') . ' ' . ($driver['driver_lname'] ?? ''));
    $to = (string) (app_config()['face_alert_email'] ?? 'ashish.mittal@wizzride.com');
    try {
        cap_legacy('sendemail', [
            'message' => "Driver $name (ID {$driver['driver_id']}) did not match their saved face on 2 selfie check-ins in a row. "
                . 'They were allowed to drive; please check today\'s selfie in the checklist records.',
            'subjectname' => "Selfie check: driver $name not verified twice",
            'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride Captain App',
            'toaddress' => $to, 'toname' => 'Resource Team',
            'ccaddress' => '', 'ccname' => '', 'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
        ]);
    } catch (Throwable $e) {
        error_log('captain face alert failed: ' . $e->getMessage()); // the selfie is saved either way
    }
}

/**
 * POST /checklist/selfie (multipart: photo, faces, accept?)
 * The phone checks one face + a head-turn photo (liveness); the server compares the selfie with AWS Rekognition
 * (Mumbai). First selfie: compared with the profile/licence photo and becomes the reference. Later: compared with
 * the reference + last 2 matched selfies. No match → FACE_MISMATCH (retake); accept=1 saves it as "unverified".
 * AWS not set up or down → saved "unchecked" (never blocks the driver).
 */
function cap_checklist_selfie(): void
{
    $driver = app_require_driver();
    if ((int) ($_POST['faces'] ?? 0) !== 1) {
        Response::error('FACE_NOT_CLEAR', 'Keep only your face in the circle, in good light.', 422);
    }
    $path = cap_save_photo('photo', (int) $driver['driver_id'], 'selfie');
    $file = cap_storage_root() . "/$path";
    $ref = cap_face_ref($driver);
    $targets = $ref !== null ? cap_face_targets($driver, $ref) : cap_profile_photo_files($driver);
    $score = $targets === [] ? null : cap_face_best((string) file_get_contents($file), $targets);
    if ($targets === [] && $ref === null) {
        $match = 'new'; // no usable profile photo: the first selfie becomes the reference
    } elseif ($score === null) {
        $match = $ref === null ? 'new' : 'unchecked';
    } elseif ($score >= cap_face_threshold()) {
        $match = $ref === null ? 'new' : 'ok';
    } elseif (($_POST['accept'] ?? '') !== '1') {
        @unlink($file); // the retake replaces it
        Response::error('FACE_MISMATCH', 'This does not look like your saved photo. Retake it in good light.', 422);
    } else {
        $match = 'unverified';
    }
    cap_ensure_row($driver);
    $before = cap_checklist_row($driver)['selfie_match'] ?? null;
    app_query('UPDATE app_checklist SET selfie_path = ?, selfie_at = NOW(), selfie_score = ?, selfie_match = ? WHERE driver_id = ? AND day = ?',
        'sdsis', [$path, $score === null ? null : round($score / 100, 3), $match, (int) $driver['driver_id'], cap_today()]);
    if ($match === 'new') {
        // embedding column is from the first (on-phone) design; AWS works on the photo itself
        app_query("INSERT IGNORE INTO app_face (driver_id, embedding, photo_path, source, score, created_at) VALUES (?, '[]', ?, ?, ?, NOW())",
            'issd', [(int) $driver['driver_id'], $path, $score === null ? 'self' : 'profile', $score === null ? null : round($score / 100, 3)]);
    }
    if ($match === 'unverified' && $before !== 'unverified') {
        cap_face_alert($driver);
    }
    cap_note_far($driver, 'selfie');
    Response::success(cap_checklist_state($driver));
}

/** POST /checklist/vehicle (multipart: front, back, left, right photos + items JSON {tyres: true, ...}) */
function cap_checklist_vehicle(): void
{
    $driver = app_require_driver();
    $items = json_decode((string) ($_POST['items'] ?? ''), true);
    if (!is_array($items) || array_diff(CAP_VEHICLE_ITEMS, array_keys($items)) !== []) {
        Response::error('INVALID_INPUT', 'Please answer every check.', 422);
    }
    $items = array_map(static fn ($k) => (bool) $items[$k], array_combine(CAP_VEHICLE_ITEMS, CAP_VEHICLE_ITEMS));
    $photos = [];
    foreach (CAP_VEHICLE_SIDES as $side) {
        $photos[$side] = cap_save_photo($side, (int) $driver['driver_id'], "car_$side");
    }
    cap_ensure_row($driver);
    app_query('UPDATE app_checklist SET vehicle_photos = ?, vehicle_items = ?, vehicle_at = NOW() WHERE driver_id = ? AND day = ?',
        'ssis', [json_encode($photos), json_encode($items), (int) $driver['driver_id'], cap_today()]);
    cap_note_far($driver, 'vehicle');
    Response::success(cap_checklist_state($driver));
}

/** Phone more than 300 m from the car's GPS: noted for the weekly digest, never blocks (decided 2026-12-04). */
function cap_note_far(array $driver, string $step): void
{
    $m = cap_far_from_car(cap_car($driver)['number'] ?? null, $_POST['lat'] ?? null, $_POST['lng'] ?? null);
    if ($m !== null) {
        app_query("UPDATE app_checklist SET far_from_car = LEFT(CONCAT_WS(', ', far_from_car, ?), 60) WHERE driver_id = ? AND day = ?",
            'sis', ["$step {$m}m", (int) $driver['driver_id'], cap_today()]);
    }
}

/** POST /checklist/skip — the 1-a-week pass when the camera is broken (selfie + vehicle photos). */
function cap_checklist_skip(): void
{
    $driver = app_require_driver();
    $state = cap_checklist_state($driver);
    if (!$state['can_skip']) {
        Response::error('SKIP_USED', 'You have already used this week’s camera pass.', 409);
    }
    cap_ensure_row($driver);
    app_query("UPDATE app_checklist SET skip_reason = 'camera', skipped_at = NOW() WHERE driver_id = ? AND day = ?",
        'is', [(int) $driver['driver_id'], cap_today()]);
    Response::success(cap_checklist_state($driver));
}

/**
 * POST /odometer (multipart: kind start|end, reading, source ocr|manual, ocr_text, lat, lng, photo, confirm)
 * A reading lower than expected is refused once (READING_TOO_LOW); sending it again with confirm=1
 * saves it with a flag for review. The end reading is never blocked otherwise.
 */
function cap_odometer(): void
{
    $driver = app_require_driver();
    $kind = (string) ($_POST['kind'] ?? '');
    $reading = filter_var($_POST['reading'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 9999999]]);
    $source = (string) ($_POST['source'] ?? '');
    if (!in_array($kind, ['start', 'end'], true) || $reading === false || !in_array($source, ['ocr', 'manual'], true)) {
        Response::error('INVALID_INPUT', 'Please check the reading.', 422);
    }
    $state = cap_checklist_state($driver);
    if ($kind === 'start' && $state['odometer_start'] !== null) {
        Response::error('ALREADY_DONE', 'The start reading is already saved for today.', 409);
    }
    if ($kind === 'end' && $state['odometer_start'] === null) {
        Response::error('START_MISSING', 'Take the start reading first.', 409);
    }
    if ($kind === 'end' && $state['odometer_end'] !== null) {
        Response::error('ALREADY_DONE', 'The end reading is already saved for today.', 409);
    }

    $floor = $kind === 'start' ? $state['last_reading'] : $state['odometer_start']['reading'];
    $flag = null;
    if ($floor !== null && $reading < $floor) {
        if (empty($_POST['confirm'])) {
            Response::error('READING_TOO_LOW', "This is lower than the last reading ($floor km). Check it, or confirm it is right.", 409);
        }
        $flag = "below_$floor";
    } elseif ($kind === 'start' && $floor !== null && $reading - $floor > 2000) {
        $flag = 'jump_' . ($reading - $floor) . 'km';
    } elseif ($kind === 'end' && $reading - $floor > 1000) {
        $flag = 'day_' . ($reading - $floor) . 'km';
    }
    $flags = $flag === null ? [] : [$flag];
    $car = $state['car']['number'] ?? null;
    if ($kind === 'start' && ($m = cap_far_from_car($car, $_POST['lat'] ?? null, $_POST['lng'] ?? null)) !== null) {
        $flags[] = "far_{$m}m";
    }
    // end: the meter's km vs the car GPS km; GPS under-counts hairpins, so 25% for now (review after 2 weeks)
    $gps = $kind === 'end' ? cap_car_gps_km($car) : null;
    if ($gps !== null && $gps >= 5 && abs(($reading - $floor) - $gps) / $gps > (float) (app_config()['gps_km_tolerance'] ?? 0.25)) {
        $flags[] = 'gps_' . round($gps) . 'km';
    }
    $flag = $flags === [] ? null : substr(implode(',', $flags), 0, 60);

    // The camera pass also covers the odometer photo; otherwise a live photo is required.
    $photo = !empty($_FILES['photo']) || !$state['skipped'] ? cap_save_photo('photo', (int) $driver['driver_id'], "odo_$kind") : null;
    $lat = filter_var($_POST['lat'] ?? null, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($_POST['lng'] ?? null, FILTER_VALIDATE_FLOAT);
    app_query(
        'INSERT INTO app_odometer (driver_id, day, kind, car_number, reading, photo_path, source, ocr_text, lat, lng, flag, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
        'isssisssdds',
        [(int) $driver['driver_id'], cap_today(), $kind, $state['car']['number'] ?? null, $reading, $photo, $source,
            mb_substr(trim((string) ($_POST['ocr_text'] ?? '')), 0, 100) ?: null,
            $lat === false ? null : $lat, $lng === false ? null : $lng, $flag]
    );
    if (($state['car']['number'] ?? null) !== null) {
        cap_mileage_sync($state['car']['number'], cap_today()); // final_km in the office's daily mileage table
    }
    Response::success(cap_checklist_state($driver) + ['flag' => $flag]);
}
