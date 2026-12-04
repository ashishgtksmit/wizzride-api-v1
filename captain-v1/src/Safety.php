<?php

/**
 * Item 8c: safety alerts. The phone does the watching (speed vs limit, 4 h of driving without a break);
 * the server gives it the limits and keeps a log of alerts for the weekly digest.
 *
 * Limits: OpenStreetMap maxspeed roads in our areas (points every 100 m, fetched from Overpass and kept for
 * 30 days in storage/), corrections from config speed_zones, and defaults (40 km/h inside a hill area,
 * 60 outside; config hill_areas). The same rule is used by the phone and by the car GPS job (Gps.php).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

// south,west,north,east: Siliguri plains to North Sikkim; Guwahati to the Shillong plateau
const CAP_SAFETY_BOXES = ['26.55,87.95,28.15,89.05', '25.10,89.80,26.40,92.90'];
// Darjeeling hills (Sukna/Mirik/Kurseong up), Kalimpong + Sikkim (Sevoke northwards), Shillong plateau
const CAP_HILL_AREAS = [[26.80, 87.95, 27.15, 88.45], [26.92, 88.40, 28.20, 89.00], [25.20, 90.80, 25.95, 92.80]];
const CAP_SAFETY_EVENTS_PER_DAY = 50;

/** Equirectangular distance in metres; plenty for 100 m spacing. */
function cap_metres(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $x = deg2rad($lng2 - $lng1) * cos(deg2rad(($lat1 + $lat2) / 2));
    return hypot($x, deg2rad($lat2 - $lat1)) * 6371000;
}

/** Overpass ways (out geom) → [[lat, lng, limit], ...] every 100 m along each road. */
function cap_osm_points(array $ways): array
{
    $pts = [];
    $add = static function (float $lat, float $lng, int $lim) use (&$pts): void {
        $pts[] = [round($lat, 5), round($lng, 5), $lim];
    };
    foreach ($ways as $w) {
        $ms = (string) ($w['tags']['maxspeed'] ?? '');
        $g = $w['geometry'] ?? [];
        // plain km/h numbers only; under 20 is parking/service roads, which would trip alerts at junctions
        if (!preg_match('/^\d+$/', $ms) || (int) $ms < 20 || (int) $ms > 120 || count($g) < 1) {
            continue;
        }
        $lim = (int) $ms;
        $add((float) $g[0]['lat'], (float) $g[0]['lon'], $lim);
        $since = 0.0;
        for ($i = 1, $n = count($g); $i < $n; $i++) {
            $a = $g[$i - 1];
            $b = $g[$i];
            $seg = cap_metres((float) $a['lat'], (float) $a['lon'], (float) $b['lat'], (float) $b['lon']);
            $s = 100 - $since;
            while ($s <= $seg) {
                $f = $s / $seg;
                $add($a['lat'] + ($b['lat'] - $a['lat']) * $f, $a['lon'] + ($b['lon'] - $a['lon']) * $f, $lim);
                $s += 100;
            }
            $since = $seg - ($s - 100);
        }
        $last = $g[count($g) - 1];
        $add((float) $last['lat'], (float) $last['lon'], $lim);
    }
    return $pts;
}

/** OSM points, refreshed from Overpass at most every 30 days; the old copy is used if Overpass is down. */
function cap_osm_limits(): array
{
    $file = cap_storage_root() . '/osm_speed_limits_v2.json'; // v2: Assam + Meghalaya added
    $old = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($old) && filemtime($file) > time() - 30 * 86400) {
        return $old;
    }
    $url = (string) (app_config()['overpass_url'] ?? 'https://overpass-api.de/api/interpreter');
    $q = '[out:json][timeout:120];(' . implode('', array_map(static fn ($b) => 'way["highway"]["maxspeed"](' . $b . ');', CAP_SAFETY_BOXES))
        . ');out tags geom;';
    ignore_user_abort(true); // the first fetch can take a minute; finish and keep it even if the phone gives up
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['data' => $q]),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 100, CURLOPT_USERAGENT => 'Wizzride-Captain/1 (+https://www.wizzride.com)']);
    $body = curl_exec($ch);
    $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    curl_close($ch);
    $j = $ok && is_string($body) ? json_decode($body, true) : null;
    if (!is_array($j) || !isset($j['elements'])) {
        if (is_array($old)) {
            touch($file, time() - 29 * 86400); // try Overpass again tomorrow, not on every request
            return $old;
        }
        return ['date' => null, 'points' => []];
    }
    $data = ['date' => $j['osm3s']['timestamp_osm_base'] ?? null, 'points' => cap_osm_points($j['elements'])];
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, json_encode($data), LOCK_EX);
    return $data;
}

/** All the speed rules in one array: sent to the phone, and used by the car GPS job. */
function cap_safety_payload(): array
{
    $c = app_config();
    $osm = cap_osm_limits();
    return [
        'defaults' => ['hill' => (int) ($c['speed_default_hill'] ?? 40), 'plain' => (int) ($c['speed_default_plain'] ?? 60),
            'over_by' => (int) ($c['speed_over_by'] ?? 5), 'drive_hours' => (float) ($c['drive_hours'] ?? 4),
            'break_minutes' => (int) ($c['break_minutes'] ?? 15)],
        'hill_areas' => $c['hill_areas'] ?? CAP_HILL_AREAS, // [[south, west, north, east], ...]
        // corrections win over OSM: [{name, lat, lng, radius_m, limit}]
        'zones' => array_values(array_map(static fn (array $z) => ['name' => (string) ($z['name'] ?? ''), 'lat' => (float) $z['lat'],
            'lng' => (float) $z['lng'], 'radius_m' => (int) ($z['radius_m'] ?? 300), 'limit' => (int) $z['limit']], $c['speed_zones'] ?? [])),
        'osm_date' => $osm['date'],
        'points' => $osm['points'],
    ];
}

/** The limit at a place: correction zone, else the nearest OSM road point within 60 m, else hill/plain default. */
function cap_limit_at(array $p, float $lat, float $lng): int
{
    foreach ($p['zones'] as $z) {
        if (cap_metres($lat, $lng, $z['lat'], $z['lng']) <= $z['radius_m']) {
            return $z['limit'];
        }
    }
    $best = 60.0;
    $limit = null;
    foreach ($p['points'] as [$plat, $plng, $plim]) {
        if (abs($plat - $lat) > 0.001 || abs($plng - $lng) > 0.001) {
            continue; // ~100 m box first: cheap
        }
        $d = cap_metres($lat, $lng, (float) $plat, (float) $plng);
        if ($d <= $best) {
            $best = $d;
            $limit = (int) $plim;
        }
    }
    if ($limit !== null) {
        return $limit;
    }
    foreach ($p['hill_areas'] as [$s, $w, $n, $e]) {
        if ($lat >= $s && $lat <= $n && $lng >= $w && $lng <= $e) {
            return $p['defaults']['hill'];
        }
    }
    return $p['defaults']['plain'];
}

/** GET /safety/limits — everything the phone needs to check speed, saved on the phone for offline use. */
function cap_safety_limits(): void
{
    app_require_driver();
    Response::success(cap_safety_payload());
}

/** POST /safety/event {kind: speeding|long_drive, speed, limit, lat, lng, minutes, at} — for the weekly digest. */
function cap_safety_event(): void
{
    $driver = app_require_driver();
    $b = app_json_body();
    $kind = (string) ($b['kind'] ?? '');
    if (!in_array($kind, ['speeding', 'long_drive'], true)) {
        Response::error('INVALID_INPUT', 'Unknown alert.', 422);
    }
    $num = static fn ($k, $min, $max) => isset($b[$k]) && is_numeric($b[$k]) && $b[$k] >= $min && $b[$k] <= $max ? (float) $b[$k] : null;
    // the phone may send it hours later (offline); keep when it happened, if it is believable
    $t = isset($b['at']) ? strtotime((string) $b['at']) : false;
    $at = ($t !== false && $t <= time() + 300 && $t > time() - 3 * 86400 ? (new DateTimeImmutable('@' . $t))->setTimezone(cap_now()->getTimezone())
        : cap_now())->format('Y-m-d H:i:s'); // phone sends UTC; stored in IST like every other time
    $today = app_query('SELECT COUNT(*) AS n FROM app_safety_events WHERE driver_id = ? AND created_at >= ?', 'is',
        [(int) $driver['driver_id'], cap_today() . ' 00:00:00'])[0];
    if ((int) $today['n'] >= CAP_SAFETY_EVENTS_PER_DAY) {
        Response::success(['saved' => false]); // enough for the digest; don't fill the table
    }
    app_query("INSERT INTO app_safety_events (driver_id, kind, happened_at, speed, speed_limit, lat, lng, minutes, created_at, source)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'phone')", 'issddddds', [(int) $driver['driver_id'], $kind, $at, $num('speed', 0, 250),
        $num('limit', 0, 150), $num('lat', -90, 90), $num('lng', -180, 180), $num('minutes', 0, 2000), cap_now()->format('Y-m-d H:i:s')]);
    Response::success(['saved' => true]);
}
