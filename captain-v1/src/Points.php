<?php

/**
 * Item 8d: points, streak, badges, weekly leaderboard and the mileage card (decided with Ashish 2026-12-04).
 *
 * Week = Monday–Sunday, never below 0. Per day: checklist done +10; clean driving day (≥ 20 km, no speeding,
 * no 4 h drive) +10; speeding −5 each; 4 h without a break −5 each. Ratings: 5★ +3, 4★ +1, 1–2★ −3. Fuel receipt +2.
 * Full-tank mileage at/above the car model's average +10, ≥ 10% above +20. Training quiz +20/+10 (item 8e).
 * Speeding counts from the car GPS when the car is in WheelsEye that day, else from the phone.
 * Everything counts from config points_start (launch day). Flags never cost points (the weekly digest shows them).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

const CAP_BADGES = ['first_week', 'on_a_roll', 'iron_streak', 'safe_hands', 'crowd_favourite', 'fuel_keeper', 'road_guardian', 'top3'];
const CAP_BADGES_ANNOUNCED = ['iron_streak' => 'Iron streak', 'safe_hands' => 'Safe hands', 'crowd_favourite' => 'Crowd favourite',
    'top3' => 'Top 3 of the week'];

function cap_points_start(): string
{
    return (string) (app_config()['points_start'] ?? '2026-12-04');
}

/** [monday, sunday] of the week that holds $day. */
function cap_week(string $day): array
{
    $d = new DateTimeImmutable($day);
    $mon = $d->modify('-' . ((int) $d->format('N') - 1) . ' days');
    return [$mon->format('Y-m-d'), $mon->modify('+6 days')->format('Y-m-d')];
}

/** Drivers who take part: everyone once the app is open to all, else the early-access phones. [id => row] */
function cap_point_drivers(): array
{
    $out = [];
    foreach (app_query("SELECT driver_id, driver_fname, driver_lname, driver_contact FROM driver_details WHERE driver_Status = 'ACTIVE'") as $r) {
        $phone = app_normalize_phone((string) $r['driver_contact']);
        if ($phone !== null && app_has_early_access($phone)) {
            $out[(int) $r['driver_id']] = $r + ['phone' => $phone];
        }
    }
    return $out;
}

/**
 * Per driver per day: checklist done, km driven (meter, else car GPS), speeding and long drives (car GPS if the
 * car was in WheelsEye that day, else the phone). [driver_id => [day => facts]]
 */
function cap_day_facts(string $from, string $to, ?int $only = null): array
{
    $from = max($from, cap_points_start());
    $w = $only === null ? '' : ' AND driver_id = ' . $only;
    $f = [];
    $day = static function (int $id, string $d) use (&$f): void {
        $f[$id][$d] ??= ['checklist' => false, 'odo' => null, 'gps' => null, 'car' => [0, 0], 'phone' => [0, 0]];
    };
    foreach (app_query("SELECT driver_id, day, ((selfie_at IS NOT NULL AND vehicle_at IS NOT NULL) OR skipped_at IS NOT NULL) AS ok
        FROM app_checklist WHERE day BETWEEN ? AND ?$w", 'ss', [$from, $to]) as $r) {
        $day((int) $r['driver_id'], $r['day']);
        $f[(int) $r['driver_id']][$r['day']]['checklist'] = (bool) $r['ok'];
    }
    foreach (app_query("SELECT driver_id, day, MAX(CASE WHEN kind = 'start' THEN reading END) AS s, MAX(CASE WHEN kind = 'end' THEN reading END) AS e
        FROM app_odometer WHERE day BETWEEN ? AND ?$w GROUP BY driver_id, day", 'ss', [$from, $to]) as $r) {
        $id = (int) $r['driver_id'];
        $day($id, $r['day']);
        // checklist counts only with the start reading (the third step)
        $f[$id][$r['day']]['started'] = $r['s'] !== null;
        $f[$id][$r['day']]['odo'] = $r['s'] !== null && $r['e'] !== null && $r['e'] >= $r['s'] ? (int) $r['e'] - (int) $r['s'] : null;
    }
    foreach (app_query("SELECT driver_id, day, km FROM app_car_gps_day WHERE driver_id > 0 AND day BETWEEN ? AND ?$w", 'ss', [$from, $to]) as $r) {
        $day((int) $r['driver_id'], $r['day']);
        $f[(int) $r['driver_id']][$r['day']]['gps'] = (float) $r['km'];
    }
    foreach (app_query("SELECT driver_id, DATE(happened_at) AS d, source, SUM(kind = 'speeding') AS sp, SUM(kind = 'long_drive') AS ld
        FROM app_safety_events WHERE driver_id > 0 AND happened_at BETWEEN ? AND ?$w GROUP BY driver_id, d, source", 'ss',
        [$from . ' 00:00:00', $to . ' 23:59:59']) as $r) {
        $day((int) $r['driver_id'], $r['d']);
        $f[(int) $r['driver_id']][$r['d']][$r['source'] === 'car' ? 'car' : 'phone'] = [(int) $r['sp'], (int) $r['ld']];
    }
    foreach ($f as $id => $days) {
        foreach ($days as $d => $x) {
            [$sp, $ld] = $x['gps'] !== null ? $x['car'] : $x['phone']; // car GPS wins; phone only for cars without it
            $f[$id][$d] = ['checklist' => $x['checklist'] && ($x['started'] ?? false), 'km' => $x['odo'] ?? $x['gps'],
                'speeding' => $sp, 'long_drive' => $ld];
        }
    }
    return $f;
}

/** Fleet average km/l per car model over the last 60 days of full-tank fills (null under 5 fills). */
function cap_model_averages(): array
{
    $out = [];
    foreach (app_query('SELECT car_type, SUM(fill_km) AS km, SUM(fill_litres) AS l, COUNT(*) AS n FROM app_fuel
        WHERE km_per_litre IS NOT NULL AND day >= ? - INTERVAL 60 DAY GROUP BY car_type', 's', [cap_today()]) as $r) {
        $out[(string) $r['car_type']] = (int) $r['n'] >= 5 && (float) $r['l'] > 0 ? round((float) $r['km'] / (float) $r['l'], 2) : null;
    }
    return $out;
}

/** Points for the week [from, to], per driver: [id => ['total' => n, 'parts' => [...]]]. */
function cap_points_week(string $from, string $to, array $drivers, ?int $only = null): array
{
    $start = cap_points_start();
    $from2 = max($from, $start);
    $out = [];
    foreach ($drivers as $id => $_) {
        if ($only === null || $id === $only) {
            $out[$id] = ['checklist' => 0, 'clean' => 0, 'ratings' => 0, 'fuel' => 0, 'mileage' => 0, 'training' => 0, 'speeding' => 0, 'long_drive' => 0];
        }
    }
    if ($from2 > $to) {
        return array_map(static fn ($p) => ['total' => 0, 'parts' => $p], $out);
    }
    foreach (cap_day_facts($from2, $to, $only) as $id => $days) {
        if (!isset($out[$id])) {
            continue;
        }
        foreach ($days as $x) {
            $out[$id]['checklist'] += $x['checklist'] ? 10 : 0;
            $out[$id]['clean'] += ($x['km'] ?? 0) >= 20 && $x['speeding'] === 0 && $x['long_drive'] === 0 ? 10 : 0;
            $out[$id]['speeding'] -= 5 * $x['speeding'];
            $out[$id]['long_drive'] -= 5 * $x['long_drive'];
        }
    }
    // ratings (old WizzShare tables, by the driver's phone; TRAVEL_DATE is m/d/Y text)
    $byPhone = [];
    foreach ($out as $id => $_) {
        $byPhone[$drivers[$id]['phone']] = $id;
    }
    if ($byPhone !== []) {
        $in = implode(',', array_fill(0, count($byPhone), '?'));
        foreach (app_query("SELECT pd.DRIVER_CONTACT AS phone, ROUND(rcd.STAFFRATING) AS s, COUNT(*) AS n
            FROM rating_comment_details rcd INNER JOIN pdf_details pd ON pd.PNR = rcd.PNR
            WHERE pd.DRIVER_CONTACT IN ($in) AND STR_TO_DATE(pd.TRAVEL_DATE, '%m/%d/%Y') BETWEEN ? AND ?
            GROUP BY pd.DRIVER_CONTACT, s", str_repeat('s', count($byPhone)) . 'ss', [...array_keys($byPhone), $from2, $to]) as $r) {
            $id = $byPhone[(string) app_normalize_phone((string) $r['phone'])] ?? null;
            if ($id !== null) {
                $out[$id]['ratings'] += (int) $r['n'] * match ((int) $r['s']) { 5 => 3, 4 => 1, 1, 2 => -3, default => 0 };
            }
        }
    }
    $avg = cap_model_averages();
    $w = $only === null ? '' : ' AND driver_id = ' . $only;
    foreach (app_query("SELECT driver_id, car_type, km_per_litre FROM app_fuel WHERE day BETWEEN ? AND ?$w", 'ss', [$from2, $to]) as $r) {
        $id = (int) $r['driver_id'];
        if (!isset($out[$id])) {
            continue;
        }
        $out[$id]['fuel'] += 2;
        $a = $avg[(string) $r['car_type']] ?? null;
        if ($r['km_per_litre'] !== null && $a !== null && (float) $r['km_per_litre'] >= $a) {
            $out[$id]['mileage'] += (float) $r['km_per_litre'] >= $a * 1.1 ? 20 : 10;
        }
    }
    foreach (app_query("SELECT driver_id, first_try FROM app_training WHERE passed_at BETWEEN ? AND ?$w", 'ss',
        ["$from2 00:00:00", "$to 23:59:59"]) as $r) {
        if (isset($out[(int) $r['driver_id']])) {
            $out[(int) $r['driver_id']]['training'] += $r['first_try'] ? 20 : 10;
        }
    }
    return array_map(static fn ($p) => ['total' => max(0, array_sum($p)), 'parts' => $p], $out);
}

/** Days in a row that were "safe and ready" (checklist done, no speeding). Days without driving are skipped. */
function cap_streak(int $id, ?array $facts = null): int
{
    $today = cap_today();
    $facts ??= cap_day_facts((new DateTimeImmutable($today))->modify('-120 days')->format('Y-m-d'), $today, $id)[$id] ?? [];
    $n = 0;
    for ($d = new DateTimeImmutable($today), $i = 0; $i <= 120 && $d->format('Y-m-d') >= cap_points_start(); $d = $d->modify('-1 day'), $i++) {
        $x = $facts[$d->format('Y-m-d')] ?? null;
        if ($x === null || (!$x['checklist'] && ($x['km'] ?? 0) < 5 && $x['speeding'] === 0)) {
            continue; // day off
        }
        if ($x['checklist'] && $x['speeding'] === 0) {
            $n++;
        } elseif ($i === 0 && $x['speeding'] === 0) {
            continue; // today, checklist not done yet: doesn't break the streak
        } else {
            break;
        }
    }
    return $n;
}

/** Short public name, as on the Wall. */
function cap_short_name(array $d): string
{
    $first = ucfirst(strtolower(trim((string) $d['driver_fname'])));
    $last = strtoupper(substr(trim((string) $d['driver_lname']), 0, 1));
    return trim($first . ($last !== '' ? " $last." : ''));
}

function cap_award(array $d, string $badge, string $period = ''): void
{
    $id = (int) $d['driver_id'];
    if (app_query('SELECT 1 AS x FROM app_badges WHERE driver_id = ? AND badge = ? AND period = ?', 'iss', [$id, $badge, $period]) !== []) {
        return;
    }
    app_query('INSERT IGNORE INTO app_badges (driver_id, badge, period, earned_at) VALUES (?, ?, ?, NOW())', 'iss', [$id, $badge, $period]);
    if (isset(CAP_BADGES_ANNOUNCED[$badge])) {
        app_query("INSERT INTO app_wall_posts (driver_id, kind, text, created_at) VALUES (0, 'hq', ?, NOW())", 's',
            [cap_short_name($d) . ' earned the "' . CAP_BADGES_ANNOUNCED[$badge] . '" badge. Well done!']);
    }
}

/** Checks the driver's badges (called when they open Home) and gives last week's Top 3 once. */
function cap_check_badges(array $d, int $streak, array $facts): void
{
    $id = (int) $d['driver_id'];
    $start = cap_points_start();
    if (count(array_filter($facts, fn ($x) => $x['checklist'])) >= 7
        || (int) app_query('SELECT COUNT(*) AS n FROM app_checklist WHERE driver_id = ? AND day >= ?', 'is', [$id, $start])[0]['n'] >= 7) {
        cap_award($d, 'first_week');
    }
    if ($streak >= 7) {
        cap_award($d, 'on_a_roll');
    }
    if ($streak >= 30) {
        cap_award($d, 'iron_streak');
    }
    // 30 days in a row with no speeding, having driven on at least 10 of them
    $days = array_filter($facts, fn ($x, $day) => $day >= cap_now()->modify('-30 days')->format('Y-m-d'), ARRAY_FILTER_USE_BOTH);
    $first = array_key_first($facts);
    if ($first !== null && $first <= cap_now()->modify('-30 days')->format('Y-m-d') && count(array_filter($days, fn ($x) => ($x['km'] ?? 0) >= 5)) >= 10
        && array_sum(array_column($days, 'speeding')) === 0) {
        cap_award($d, 'safe_hands');
    }
    $five = app_query("SELECT COUNT(*) AS n FROM rating_comment_details rcd INNER JOIN pdf_details pd ON pd.PNR = rcd.PNR
        WHERE pd.DRIVER_CONTACT = ? AND ROUND(rcd.STAFFRATING) = 5 AND STR_TO_DATE(pd.TRAVEL_DATE, '%m/%d/%Y') >= ?", 'ss', [$d['phone'], $start]);
    if ((int) $five[0]['n'] >= 100) {
        cap_award($d, 'crowd_favourite');
    }
    if ((int) app_query('SELECT COUNT(*) AS n FROM app_fuel WHERE driver_id = ? AND day >= ?', 'is', [$id, $start])[0]['n'] >= 20) {
        cap_award($d, 'fuel_keeper');
    }
    if ((int) app_query("SELECT COUNT(*) AS n FROM app_wall_posts WHERE driver_id = ? AND kind = 'alert' AND created_at >= ?", 'is',
        [$id, "$start 00:00:00"])[0]['n'] >= 10) {
        cap_award($d, 'road_guardian');
    }
}

/** Last week's Top 3, given once per week (whoever opens the app first in the new week triggers it). */
function cap_award_top3(array $drivers): void
{
    [$from, $to] = cap_week((new DateTimeImmutable(cap_today()))->modify('-7 days')->format('Y-m-d'));
    if ($to < cap_points_start() || app_query("SELECT 1 AS x FROM app_badges WHERE badge = 'top3' AND period = ? LIMIT 1", 's', [$from]) !== []) {
        return;
    }
    $week = cap_points_week($from, $to, $drivers);
    uasort($week, fn ($a, $b) => $b['total'] <=> $a['total']);
    foreach (array_slice($week, 0, 3, true) as $id => $p) {
        if ($p['total'] > 0) {
            cap_award($drivers[$id], 'top3', $from);
        }
    }
}

/** All drivers' points this week, kept 10 minutes in storage/ (the ratings query scans the old tables). */
function cap_leaderboard_week(string $from, string $to, array $drivers): array
{
    $file = cap_storage_root() . "/points_$from.json";
    if (is_file($file) && filemtime($file) > time() - 600 && is_array($c = json_decode((string) file_get_contents($file), true))) {
        return $c;
    }
    $week = array_map(static fn ($p) => $p['total'], cap_points_week($from, $to, $drivers));
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, json_encode($week), LOCK_EX);
    return $week;
}

/** Home's mileage card: today's km, last full-tank km/l, this month's km/l, the car model's average. */
function cap_mileage_card(array $driver): ?array
{
    $car = cap_car($driver);
    if ($car === null) {
        return null;
    }
    $odo = cap_odometer_today($driver);
    $gps = cap_car_gps_km($car['number']);
    $today = $odo['start'] !== null && $odo['end'] !== null ? $odo['end']['reading'] - $odo['start']['reading'] : ($gps === null ? null : round($gps));
    $last = app_query('SELECT km_per_litre FROM app_fuel WHERE car_number = ? AND km_per_litre IS NOT NULL ORDER BY created_at DESC LIMIT 1',
        's', [$car['number']]);
    $month = app_query("SELECT SUM(fill_km) AS km, SUM(fill_litres) AS l FROM app_fuel WHERE car_number = ? AND km_per_litre IS NOT NULL
        AND day >= DATE_FORMAT(?, '%Y-%m-01')", 'ss', [$car['number'], cap_today()])[0];
    return ['car' => $car['number'], 'car_type' => $car['type'], 'today_km' => $today,
        'last_fill' => $last === [] ? null : (float) $last[0]['km_per_litre'],
        'month' => (float) ($month['l'] ?? 0) > 0 ? round((float) $month['km'] / (float) $month['l'], 2) : null,
        'model_avg' => cap_model_averages()[$car['type']] ?? null];
}

/** GET /points — everything for Home and the Achievements screen. */
function cap_points(): void
{
    $driver = app_require_driver();
    $id = (int) $driver['driver_id'];
    $drivers = cap_point_drivers();
    $me = $drivers[$id] ?? $driver + ['phone' => cap_driver_phone($driver)];
    $drivers[$id] = $me; // view-only logins and drivers outside early access still see their own numbers
    [$from, $to] = cap_week(cap_today());
    $mine = cap_points_week($from, $to, $drivers, $id)[$id];
    $facts = cap_day_facts(cap_now()->modify('-120 days')->format('Y-m-d'), cap_today(), $id)[$id] ?? [];
    $streak = cap_streak($id, $facts);
    cap_check_badges($me, $streak, $facts);
    cap_award_top3($drivers);

    $board = cap_leaderboard_week($from, $to, $drivers);
    $board[$id] = $mine['total']; // my own number is always fresh
    arsort($board);
    $rank = 0;
    $top = [];
    $myRank = null;
    foreach ($board as $did => $pts) {
        $rank++;
        if ((int) $did === $id) {
            $myRank = $rank;
        }
        if ($rank <= 10 && isset($drivers[(int) $did])) {
            $d = $drivers[(int) $did];
            $top[] = ['rank' => $rank, 'name' => cap_short_name($d), 'points' => $pts, 'me' => (int) $did === $id];
        }
    }
    $badges = [];
    foreach (app_query('SELECT badge, period, earned_at FROM app_badges WHERE driver_id = ? ORDER BY earned_at', 'i', [$id]) as $b) {
        $badges[] = ['badge' => $b['badge'], 'period' => $b['period'] === '' ? null : $b['period'], 'earned_at' => $b['earned_at']];
    }
    Response::success([
        'week' => ['from' => $from, 'to' => $to, 'points' => $mine['total'], 'parts' => $mine['parts']],
        'streak' => $streak,
        'badges' => $badges,
        'all_badges' => CAP_BADGES,
        'leaderboard' => ['top' => $top, 'my_rank' => $myRank, 'drivers' => count($board)],
        'mileage' => cap_mileage_card($driver),
    ]);
}
