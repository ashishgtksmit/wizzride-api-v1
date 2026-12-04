<?php

/**
 * Item 8a: fuel log from a receipt photo, plus the daily totals in the office's daily_vehicle_mileage
 * (company cars only — owner config mileage_owner_id, default 136 — exactly like the office screen).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

const CAP_FUEL_PER_DAY = 5;

/**
 * Puts the day's app data into daily_vehicle_mileage: fuel totals from app_fuel, final_km from the end reading
 * (else the highest reading the app has that day). Office-entered fuel for that car and day is replaced by the
 * receipts' totals once a receipt exists. Never throws: the driver's save must not fail because of this.
 */
function cap_mileage_sync(string $car, string $day): void
{
    try {
        $owner = (int) (app_config()['mileage_owner_id'] ?? 136);
        if (app_query("SELECT 1 AS x FROM car_details WHERE car_number = ? AND owner_id = ? AND STATUS = 'ACTIVE' LIMIT 1", 'si', [$car, $owner]) === []) {
            return;
        }
        $f = app_query('SELECT SUM(litres) AS l, SUM(amount) AS a, MAX(odometer) AS o FROM app_fuel WHERE car_number = ? AND day = ?', 'ss', [$car, $day])[0];
        $odo = app_query("SELECT MAX(CASE WHEN kind = 'end' THEN reading END) AS e, MAX(reading) AS m FROM app_odometer WHERE car_number = ? AND day = ?", 'ss', [$car, $day])[0];
        $km = $odo['e'] ?? max((int) ($odo['m'] ?? 0), (int) ($f['o'] ?? 0));
        if (!$km) {
            return; // final_km is required and we have no reading for this day
        }
        $litres = $f['l'] === null ? null : (float) $f['l'];
        $amount = $f['a'] === null ? null : (float) $f['a'];
        $rate = $litres ? round($amount / $litres, 2) : null;
        app_query('INSERT INTO daily_vehicle_mileage (car_number, record_date, final_km, diesel_litres, total_amount, per_litre_rate, updated_by, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, \'captain-app\', NOW())
            ON DUPLICATE KEY UPDATE final_km = GREATEST(final_km, VALUES(final_km)),
              diesel_litres = COALESCE(VALUES(diesel_litres), diesel_litres), total_amount = COALESCE(VALUES(total_amount), total_amount),
              per_litre_rate = COALESCE(VALUES(per_litre_rate), per_litre_rate), updated_by = \'captain-app\', updated_at = NOW()',
            'ssdddd', [$car, $day, (float) $km, $litres, $amount, $rate]);
    } catch (Throwable $e) {
        error_log('captain mileage sync failed: ' . $e->getMessage());
    }
}

function cap_fuel_list(array $driver): array
{
    $rows = app_query('SELECT id, day, car_number, litres, rate, amount, odometer, flag, created_at FROM app_fuel WHERE driver_id = ?
        ORDER BY created_at DESC LIMIT 30', 'i', [(int) $driver['driver_id']]);
    $month = app_query("SELECT COALESCE(SUM(litres), 0) AS l, COALESCE(SUM(amount), 0) AS a, COUNT(*) AS n FROM app_fuel
        WHERE driver_id = ? AND day >= DATE_FORMAT(?, '%Y-%m-01')", 'is', [(int) $driver['driver_id'], cap_today()])[0];
    return [
        'entries' => array_map(fn ($r) => ['id' => (int) $r['id'], 'day' => $r['day'], 'car' => $r['car_number'], 'litres' => (float) $r['litres'],
            'rate' => (float) $r['rate'], 'amount' => (float) $r['amount'], 'odometer' => $r['odometer'] === null ? null : (int) $r['odometer'],
            'flag' => $r['flag'], 'created_at' => $r['created_at']], $rows),
        'month' => ['litres' => (float) $month['l'], 'amount' => (float) $month['a'], 'count' => (int) $month['n']],
    ];
}

/** GET /fuel — the driver's last 30 fill-ups and this month's totals. */
function cap_fuel(): void
{
    Response::success(cap_fuel_list(app_require_driver()));
}

/**
 * POST /fuel (multipart: photo, litres, rate, amount, odometer?, source, ocr_text?)
 * The phone reads the receipt; the driver confirms the three numbers. Odd numbers are saved with a flag, never refused,
 * except impossible ones.
 */
function cap_fuel_add(): void
{
    $driver = app_require_driver();
    $car = cap_car($driver);
    if ($car === null) {
        Response::error('NO_CAR', 'No car is linked to your account. Please call the team.', 409);
    }
    $num = static fn ($k) => filter_var($_POST[$k] ?? null, FILTER_VALIDATE_FLOAT);
    [$litres, $rate, $amount] = [$num('litres'), $num('rate'), $num('amount')];
    $odo = ($_POST['odometer'] ?? '') === '' ? null : filter_var($_POST['odometer'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999999]]);
    if ($litres === false || $rate === false || $amount === false || $odo === false
        || $litres < 1 || $litres > 200 || $rate < 30 || $rate > 250 || $amount < 30 || $amount > 50000) {
        Response::error('INVALID_INPUT', 'Please check the litres, rate and amount.', 422);
    }
    $today = (int) app_query('SELECT COUNT(*) AS n FROM app_fuel WHERE driver_id = ? AND day = ?', 'is', [(int) $driver['driver_id'], cap_today()])[0]['n'];
    if ($today >= CAP_FUEL_PER_DAY) {
        Response::error('TOO_MANY_FILLS', 'Only 5 fuel entries a day. Please call the team.', 429);
    }
    $flags = [];
    if (abs($litres * $rate - $amount) > max(10, $amount * 0.03)) {
        $flags[] = 'math'; // litres × rate doesn't give the amount
    }
    $last = app_query('SELECT MAX(reading) AS r FROM app_odometer WHERE car_number = ?', 's', [$car['number']])[0]['r'] ?? null;
    if ($odo !== null && $last !== null && $odo < (int) $last) {
        $flags[] = 'odo_below_' . $last;
    }
    // Mileage, fill to fill: km since the car's last full tank ÷ litres put in since then (part fills included)
    $full = ($_POST['full_tank'] ?? '1') !== '0';
    $fillKm = $fillLitres = $kmpl = null;
    $prev = $full && $odo !== null ? app_query('SELECT id, odometer FROM app_fuel WHERE car_number = ? AND full_tank = 1
        AND odometer IS NOT NULL ORDER BY id DESC LIMIT 1', 's', [$car['number']]) : [];
    if ($prev !== [] && $odo > (int) $prev[0]['odometer']) {
        $fillKm = $odo - (int) $prev[0]['odometer'];
        $fillLitres = $litres + (float) app_query('SELECT COALESCE(SUM(litres), 0) AS l FROM app_fuel WHERE car_number = ? AND id > ?',
            'si', [$car['number'], (int) $prev[0]['id']])[0]['l'];
        $kmpl = round($fillKm / $fillLitres, 2);
        if ($kmpl < 3 || $kmpl > 30) {
            $flags[] = 'kmpl_' . $kmpl; // a missed fill or a wrong reading: not counted in mileage or points
            $fillKm = $fillLitres = $kmpl = null;
        }
    }
    $photo = cap_save_photo('photo', (int) $driver['driver_id'], 'fuel');
    app_query('INSERT INTO app_fuel (driver_id, car_number, car_type, day, litres, rate, amount, odometer, full_tank, fill_km, fill_litres, km_per_litre,
        photo_path, source, ocr_text, flag, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())', 'isssdddiidddssss', [
        (int) $driver['driver_id'], $car['number'], $car['type'], cap_today(), round($litres, 2), round($rate, 2), round($amount, 2), $odo, $full ? 1 : 0,
        $fillKm, $fillLitres === null ? null : round($fillLitres, 2), $kmpl, $photo,
        ($_POST['source'] ?? '') === 'manual' ? 'manual' : 'ocr', mb_substr(trim((string) ($_POST['ocr_text'] ?? '')), 0, 2000) ?: null,
        $flags ? implode(',', $flags) : null,
    ]);
    cap_mileage_sync($car['number'], cap_today());
    Response::success(cap_fuel_list($driver) + ['flag' => $flags ? implode(',', $flags) : null, 'km_per_litre' => $kmpl]);
}
