<?php

/**
 * In-app calling between a captain and the passenger of one booking (stage 2: server side).
 * WebRTC audio; the two phones swap their connection details through these endpoints (no Firebase
 * database), Firebase / Apple push only makes the other phone ring. Exotel masked call is the fallback.
 * Calling is open from 90 min before departure until 30 min after drop. No phone numbers are shown.
 * Key files live in calls-v1/config (never in git, not web-reachable): see APP_CALL_APPS and app_key_dir().
 */

declare(strict_types=1);

const APP_CALL_RING_S = 45;
const APP_CALL_SILENT_S = 20;
const APP_CALL_PUSH_TTL_S = 20; // an incoming-call push older than this is useless: the caller has given up or fallen back // a connected call ends when one phone hasn't checked in for this long (both poll every 1-2 s)
const APP_CALL_AUDIO_DAYS = 7;
const APP_CALL_AUDIO_MAX_BYTES = 25 * 1024 * 1024;
const APP_APNS_KEY_ID = '33R3HV435G';
const APP_APNS_TEAM = 'U29TMT4J5Q';
const APP_CALL_APPS = [
    'driver' => ['firebase' => 'firebase_wizzdriber.json', 'bundle' => 'com.wizzride.wizzridedriverapp'],
    'customer' => ['firebase' => 'firebase_wizzapp.json', 'bundle' => 'com.wizzride.wizzrideApp'],
];

function app_key_dir(): string
{
    return rtrim(getenv('APP_API_KEY_DIR') ?: dirname(__DIR__) . '/config', '/');
}

/** Same private folder captain-v1 uses (config storage_dir). */
function app_storage_dir(): string
{
    return rtrim((string) (app_config()['storage_dir'] ?? dirname(__DIR__, 2) . '/captain-v1/storage'), '/');
}

/** A value kept in a small file until it is $ttl seconds old (access tokens, TURN credentials). */
function app_cache(string $name, int $ttl, callable $make)
{
    $dir = app_storage_dir() . '/call_cache';
    $file = "$dir/$name.json";
    $c = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($c) && ($c['until'] ?? 0) > time()) {
        return $c['value'];
    }
    $value = $make();
    @mkdir($dir, 0700, true);
    file_put_contents($file, json_encode(['until' => time() + $ttl, 'value' => $value]), LOCK_EX);
    return $value;
}

/** @return array{0:int,1:string} [http code, body] */
function app_http(string $url, array $headers, ?string $body, bool $http2 = false): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 10,
    ] + ($body === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body])
      + ($http2 ? [CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0] : []));
    $out = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, is_string($out) ? $out : ''];
}

function app_b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Signed JWT. ES256 needs the raw r||s signature, openssl gives DER. */
function app_jwt(array $header, array $claims, string $pem, string $alg): string
{
    $input = app_b64url(json_encode($header)) . '.' . app_b64url(json_encode($claims));
    if (!openssl_sign($input, $sig, $pem, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('jwt sign failed');
    }
    if ($alg === 'ES256') {
        $off = 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($sig[$off + 1]);
            $raw .= str_pad(ltrim(substr($sig, $off + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
            $off += 2 + $len;
        }
        $sig = $raw;
    }
    return $input . '.' . app_b64url($sig);
}

/** FCM HTTP v1 data message. $keyFile is the Firebase service-account JSON. */
function app_fcm_send(string $keyFile, string $token, array $data, bool $ios): bool
{
    $sa = json_decode((string) file_get_contents($keyFile), true);
    $access = app_cache('fcm_' . md5($keyFile), 3000, static function () use ($sa): string {
        $now = time();
        $jwt = app_jwt(['alg' => 'RS256', 'typ' => 'JWT'], [
            'iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
        ], (string) $sa['private_key'], 'RS256');
        [$code, $body] = app_http('https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]));
        $t = json_decode($body, true)['access_token'] ?? '';
        if ($code !== 200 || $t === '') {
            throw new RuntimeException("google token $code");
        }
        return $t;
    });
    $msg = ['token' => $token, 'data' => array_map('strval', $data), 'android' => ['priority' => 'HIGH', 'ttl' => APP_CALL_PUSH_TTL_S . 's']];
    if ($ios && ($data['type'] ?? '') === 'incoming_call') { // iPhone without a VoIP token: a plain alert at least
        $msg['apns'] = ['payload' => ['aps' => ['alert' => ['title' => 'Wizzride call', 'body' => (string) $data['caller_name']], 'sound' => 'default']]];
    }
    [$code] = app_http('https://fcm.googleapis.com/v1/projects/' . $sa['project_id'] . '/messages:send',
        ['Authorization: Bearer ' . $access, 'Content-Type: application/json'], json_encode(['message' => $msg]));
    return $code === 200;
}

/** iOS PushKit (rings CallKit even when the app is closed). Development builds need the sandbox host. */
function app_apns_voip(string $bundle, string $token, array $data): bool
{
    $jwt = app_cache('apns_jwt', 3000, static fn (): string => app_jwt(['alg' => 'ES256', 'kid' => APP_APNS_KEY_ID],
        ['iss' => APP_APNS_TEAM, 'iat' => time()], (string) file_get_contents(app_key_dir() . '/apns_' . APP_APNS_KEY_ID . '.p8'), 'ES256'));
    foreach (['api.push.apple.com', 'api.sandbox.push.apple.com'] as $host) {
        [$code, $body] = app_http("https://$host/3/device/$token", [
            'authorization: bearer ' . $jwt, "apns-topic: $bundle.voip", 'apns-push-type: voip',
            'apns-priority: 10', 'apns-expiration: 0', 'content-type: application/json',
        ], json_encode(['aps' => new stdClass()] + $data), true);
        if ($code === 200) {
            return true;
        }
        if (strpos($body, 'BadDeviceToken') === false) {
            error_log("calls-v1 apns $code $body");
            return false;
        }
    }
    return false;
}

/** Rings / notifies one side's registered phone. False when it has no phone or the push failed. */
function app_call_push(string $type, int $id, array $data): bool
{
    $d = app_query('SELECT platform, fcm_token, voip_token FROM app_call_devices WHERE user_type = ? AND user_id = ?', 'si', [$type, $id])[0] ?? null;
    if ($d === null) {
        return false;
    }
    $log = getenv('APP_API_PUSH_LOG'); // tests only
    if (is_string($log) && $log !== '') {
        file_put_contents($log, "$type $id {$data['type']} {$data['call_id']}\n", FILE_APPEND);
        return true;
    }
    $app = APP_CALL_APPS[$type];
    try {
        if ($d['platform'] === 'ios' && (string) $d['voip_token'] !== '' && ($data['type'] ?? '') === 'incoming_call') {
            return app_apns_voip($app['bundle'], (string) $d['voip_token'], $data);
        }
        return (string) $d['fcm_token'] !== '' && app_fcm_send(app_key_dir() . '/' . $app['firebase'], (string) $d['fcm_token'], $data, $d['platform'] === 'ios');
    } catch (Throwable $e) {
        error_log('calls-v1 push failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * @param bool $write true for anything that rings, answers or saves: view-only test logins (config view_only_logins) are refused
 * @return array{type:string,id:int,phone:string,name:string} the logged-in driver or customer
 */
function app_call_me(bool $write = false): array
{
    $token = app_bearer_token();
    $type = $token === '' ? null : (app_query('SELECT user_type FROM app_sessions WHERE token_hash = ?', 's', [hash('sha256', $token)])[0]['user_type'] ?? null);
    if ($type === 'customer') {
        $phone = app_require_customer();
        return ['type' => 'customer', 'id' => (int) $phone, 'phone' => $phone, 'name' => ''];
    }
    $d = app_require_driver();
    if ($write && app_view_only_otp_phone((string) app_normalize_phone((string) $d['driver_contact'])) !== null) {
        Response::error('VIEW_ONLY', 'This is a view-only test login. Nothing was changed.', 403);
    }
    return ['type' => 'driver', 'id' => (int) $d['driver_id'], 'phone' => (string) app_normalize_phone((string) $d['driver_contact']),
        'name' => 'Captain ' . ucfirst(strtolower(trim((string) $d['driver_fname'])))];
}

/** The booking behind a PNR (WizzShare, else WizzBlack), or null when there is no live one. */
function app_call_trip(string $pnr): ?array
{
    $r = app_query('SELECT DRIVER_CONTACT AS d, PASSENGER_NAME AS name, PASSENGER_NUMBER AS p1, PASSENGER_ALT_NUMBER AS p2, APPID AS booker,
        TRAVEL_DATE AS dt, DEPARTURE_TIME AS t, dropStatusTimestamp AS dropped, status FROM pdf_details WHERE PNR = ? LIMIT 1', 's', [$pnr])[0] ?? null;
    if ($r === null) {
        try {
            $r = app_query('SELECT drivernumber AS d, PASSENGER_NAME AS name, PASSENGER_NUMBER AS p1, PASSENGER_ALT_NUMBER AS p2, APPID AS booker,
                TRAVEL_DATE AS dt, DEPARTURE_TIME AS t, dropTime AS dropped, STATUS AS status FROM booking_details WHERE PNR = ? LIMIT 1', 's', [$pnr], app_fb_db())[0] ?? null;
        } catch (Throwable $e) {
            error_log('calls-v1 WizzBlack lookup failed: ' . $e->getMessage());
        }
    }
    $start = $r === null ? false : strtotime(trim((string) $r['dt']) . ' ' . trim((string) $r['t']));
    if ($r === null || $start === false || stripos(trim((string) $r['status']), 'CANCEL') === 0) {
        return null;
    }
    $drop = (string) $r['dropped'] === '' ? false : strtotime((string) $r['dropped']);
    // shortcut: a trip without a drop time stays callable 12 h after departure; use the route's duration if trips run longer
    $closes = $drop !== false && $drop >= $start ? $drop + 1800 : $start + 12 * 3600;
    // the traveller (main + alternate number) and the person who booked (app account), who may be someone else
    $traveller = app_normalize_phone((string) $r['p1']);
    $alt = app_normalize_phone((string) $r['p2']);
    $alt = $alt === $traveller ? null : $alt;
    $booker = app_normalize_phone((string) ($r['booker'] ?? ''));
    $booker = in_array($booker, [$traveller, $alt], true) ? null : $booker;
    return [
        'driver_phone' => app_normalize_phone((string) $r['d']),
        'traveller' => $traveller,
        'alt' => $alt,
        'booker' => $booker,
        'customer_phones' => array_values(array_filter([$traveller, $alt, $booker])),
        'name' => ucwords(strtolower(trim((string) $r['name']))),
        'opens' => $start - 5400,
        'closes' => $closes,
    ];
}

/**
 * Checks the logged-in user may call about this PNR right now. A captain calls the traveller ($to 'traveller'),
 * or after no answer the alternate number ('alt') or the person who booked ('booker'). Customers: traveller or booker.
 *
 * @return array{driver_id:int,driver_phone:string,customer_phone:string,trip:array}
 */
function app_call_access(array $me, string $pnr, string $to = 'traveller'): array
{
    $trip = $pnr === '' ? null : app_call_trip($pnr);
    if ($trip === null) {
        Response::error('NO_TRIP', 'This booking was not found or is cancelled.', 404);
    }
    if ($me['type'] === 'driver') {
        if ($trip['driver_phone'] !== $me['phone']) {
            Response::error('NOT_YOUR_TRIP', 'You can only call passengers of your own trips.', 403);
        }
        if ($to === 'traveller') {
            $customer = null;
            foreach (array_filter([$trip['traveller'], $trip['alt']]) as $p) { // ring the traveller's number that has the app, else the main one
                if (app_query("SELECT 1 FROM app_call_devices WHERE user_type = 'customer' AND user_id = ?", 'i', [(int) $p]) !== []) {
                    $customer = $p;
                    break;
                }
            }
            $customer = $customer ?? $trip['traveller'] ?? $trip['alt'];
        } elseif ($to === 'alt' || $to === 'booker') {
            $customer = $trip[$to];
        } else {
            Response::error('INVALID_INPUT', 'Unknown number to call.', 422);
        }
        if ($customer === null) {
            Response::error('NO_NUMBER', 'This passenger has no phone number. Please call support.', 409);
        }
        $driverId = $me['id'];
    } else {
        if (!in_array($me['phone'], $trip['customer_phones'], true)) { // the traveller or the person who booked
            Response::error('NOT_YOUR_TRIP', 'You can only call the captain of your own booking.', 403);
        }
        $driver = $trip['driver_phone'] === null ? null : app_find_active_driver($trip['driver_phone']);
        if ($driver === null) {
            Response::error('NO_CAPTAIN', 'No captain is assigned to this booking yet.', 409);
        }
        $customer = $me['phone'];
        $driverId = (int) $driver['driver_id'];
    }
    if (time() < $trip['opens']) {
        Response::error('TOO_EARLY', 'Calling opens 90 minutes before departure.', 409);
    }
    if (time() > $trip['closes']) {
        Response::error('TRIP_OVER', 'Calling closed 30 minutes after the trip ended.', 409);
    }
    return ['driver_id' => $driverId, 'driver_phone' => (string) $trip['driver_phone'], 'customer_phone' => $customer, 'trip' => $trip];
}

/** Deletes call audio older than 7 days, turns unanswered rings into missed calls and ends calls one phone has left silently. */
function app_call_cleanup(): void
{
    app_query("UPDATE app_calls SET state = 'missed', ended_at = NOW(), end_reason = 'no_answer'
        WHERE state = 'ringing' AND created_at < NOW() - INTERVAL " . APP_CALL_RING_S . ' SECOND');
    $silent = 'NOW() - INTERVAL ' . APP_CALL_SILENT_S . ' SECOND';
    app_query("UPDATE app_calls SET state = 'failed', ended_at = NOW(), end_reason = 'lost',
        duration_s = TIMESTAMPDIFF(SECOND, answered_at, NOW())
        WHERE state = 'answered' AND (COALESCE(driver_seen_at, answered_at) < $silent OR COALESCE(customer_seen_at, answered_at) < $silent)");
    // shortcut: cleanup runs on call requests, not on a timer; add a cron job if calls ever stop for a week+
    foreach (app_query('SELECT id, path FROM app_call_audio WHERE expires_at < NOW() LIMIT 100') as $a) {
        @unlink(app_storage_dir() . '/' . $a['path']);
        app_query('DELETE FROM app_call_audio WHERE id = ?', 'i', [(int) $a['id']]);
    }
}

/** The call if the logged-in user is in it, else 404. */
function app_call_load(array $me, string $id): array
{
    app_call_cleanup();
    $c = app_query('SELECT * FROM app_calls WHERE id = ?', 's', [$id])[0] ?? null;
    $mine = $c !== null && ($me['type'] === 'driver' ? (int) $c['driver_id'] === $me['id'] : $c['customer_phone'] === $me['phone']);
    if (!$mine) {
        Response::error('NOT_FOUND', 'Call not found.', 404);
    }
    app_query('UPDATE app_calls SET ' . ($me['type'] === 'driver' ? 'driver_seen_at' : 'customer_seen_at') . ' = NOW() WHERE id = ?', 's', [$id]); // heartbeat
    return $c;
}

/** [type, id] of the other person in the call. */
function app_call_peer(array $me, array $c): array
{
    return $me['type'] === 'driver' ? ['customer', (int) $c['customer_phone']] : ['driver', (int) $c['driver_id']];
}

/** POST /calls/device {platform: android|ios, fcm_token, voip_token} */
function app_calls_device(): void
{
    $me = app_call_me(true);
    $b = app_json_body();
    $platform = (string) ($b['platform'] ?? '');
    $fcm = substr(trim((string) ($b['fcm_token'] ?? '')), 0, 255);
    $voip = substr(trim((string) ($b['voip_token'] ?? '')), 0, 200);
    if (!in_array($platform, ['android', 'ios'], true) || ($fcm === '' && $voip === '')) {
        Response::error('INVALID_INPUT', 'Platform and a push token are required.', 422);
    }
    app_query('INSERT INTO app_call_devices (user_type, user_id, platform, fcm_token, voip_token, updated_at) VALUES (?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE platform = VALUES(platform), fcm_token = VALUES(fcm_token), voip_token = VALUES(voip_token), updated_at = NOW()',
        'sisss', [$me['type'], $me['id'], $platform, $fcm === '' ? null : $fcm, $voip === '' ? null : $voip]);
    Response::success(['registered' => true]);
}

/** GET /calls/ice → STUN + Cloudflare TURN servers (TURN only when config/cloudflare_turn.txt is there). */
function app_calls_ice(): void
{
    app_call_me();
    $servers = [['urls' => ['stun:stun.cloudflare.com:3478']]];
    $file = app_key_dir() . '/cloudflare_turn.txt';
    if (is_file($file)) {
        try {
            // shortcut: one 24 h TURN credential shared by all calls for 6 h; make it per call if Cloudflare usage needs tracing
            $servers = app_cache('turn', 6 * 3600, static function () use ($file): array {
                [$tokenId, $apiToken] = array_map('trim', file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) + ['', ''];
                [$code, $body] = app_http("https://rtc.live.cloudflare.com/v1/turn/keys/$tokenId/credentials/generate-ice-servers",
                    ['Authorization: Bearer ' . $apiToken, 'Content-Type: application/json'], '{"ttl":86400}');
                $ice = json_decode($body, true)['iceServers'] ?? null;
                if ($code >= 300 || !is_array($ice) || $ice === []) {
                    throw new RuntimeException("cloudflare turn $code");
                }
                return isset($ice['urls']) ? [$ice] : $ice;
            });
        } catch (Throwable $e) {
            error_log('calls-v1 TURN failed: ' . $e->getMessage());
        }
    }
    Response::success(['ice_servers' => $servers]);
}

/** POST /calls/start {pnr, sdp, to?: traveller|alt|booker (captain only)} → rings the other side. */
function app_calls_start(): void
{
    $me = app_call_me(true);
    $b = app_json_body();
    $sdp = (string) ($b['sdp'] ?? '');
    if ($sdp === '' || strlen($sdp) > 100000) {
        Response::error('INVALID_INPUT', 'Call details are missing.', 422);
    }
    $a = app_call_access($me, trim((string) ($b['pnr'] ?? '')), (string) ($b['to'] ?? 'traveller'));
    app_call_cleanup();
    $id = bin2hex(random_bytes(16));
    $rider = $a['trip']['name'] !== '' ? $a['trip']['name'] : 'Your passenger';
    $name = $me['type'] === 'driver' ? $me['name'] : ($me['phone'] === $a['trip']['booker'] ? "Booked for $rider" : $rider);
    app_query("INSERT INTO app_calls (id, pnr, driver_id, customer_phone, caller, caller_name, state, offer_sdp, created_at)
        VALUES (?, ?, ?, ?, ?, ?, 'ringing', ?, NOW())", 'ssissss',
        [$id, trim((string) $b['pnr']), $a['driver_id'], $a['customer_phone'], $me['type'], $name, $sdp]);
    [$peerType, $peerId] = $me['type'] === 'driver' ? ['customer', (int) $a['customer_phone']] : ['driver', $a['driver_id']];
    if (!app_call_push($peerType, $peerId, ['type' => 'incoming_call', 'call_id' => $id, 'caller_name' => $name, 'pnr' => trim((string) $b['pnr']),
        'ack' => app_call_ring_key($id)])) {
        app_query("UPDATE app_calls SET state = 'failed', ended_at = NOW(), end_reason = 'callee_offline' WHERE id = ?", 's', [$id]);
        Response::error('CALLEE_OFFLINE', 'They don\'t have the app right now. Use a normal phone call instead.', 409);
    }
    Response::success(['call_id' => $id, 'ring_seconds' => APP_CALL_RING_S]);
}

/** GET /calls/{id} → state; the offer for the callee while ringing, the answer for the caller once answered. */
function app_calls_get(array $p): void
{
    $me = app_call_me();
    $c = app_call_load($me, (string) $p['id']);
    $isCaller = $c['caller'] === $me['type'];
    $out = ['call_id' => $c['id'], 'pnr' => $c['pnr'], 'state' => $c['state'], 'you_called' => $isCaller, 'caller_name' => $c['caller_name']];
    if ($isCaller) { // the other phone has really shown the ringing screen (Google/Apple accepting the push isn't enough)
        $out['reached'] = $c[$c['caller'] === 'driver' ? 'customer_seen_at' : 'driver_seen_at'] !== null;
    }
    if (!$isCaller && $c['state'] === 'ringing') {
        $out['offer_sdp'] = $c['offer_sdp'];
    }
    if ($isCaller && $c['state'] === 'answered') {
        $out['answer_sdp'] = $c['answer_sdp'];
    }
    if ($isCaller && $me['type'] === 'driver' && in_array($c['state'], ['missed', 'declined', 'failed'], true)) {
        $trip = app_call_trip((string) $c['pnr']); // no answer: which other numbers the captain can try
        $out['can_try'] = $trip === null ? [] : array_keys(array_filter(['alt' => $trip['alt'], 'booker' => $trip['booker']],
            static fn ($p) => $p !== null && $p !== $c['customer_phone']));
    }
    Response::success($out);
}

/** Proof inside the push that the phone got it (no login needed: the background handler or iOS may not have one at hand). */
function app_call_ring_key(string $id): string
{
    return substr(hash_hmac('sha256', "ring:$id", app_call_audio_key()), 0, 32);
}

/** POST /calls/{id}/ringing {ack} — the called phone received the push and is ringing; answers whether it still should. */
function app_calls_ringing(array $p): void
{
    $id = (string) $p['id'];
    $c = app_query('SELECT caller, state FROM app_calls WHERE id = ?', 's', [$id])[0] ?? null;
    if ($c === null || !hash_equals(app_call_ring_key($id), (string) (app_json_body()['ack'] ?? ''))) {
        Response::error('NOT_FOUND', 'Call not found.', 404);
    }
    if ($c['state'] === 'ringing') {
        app_query('UPDATE app_calls SET ' . ($c['caller'] === 'driver' ? 'customer_seen_at' : 'driver_seen_at') . ' = NOW() WHERE id = ?', 's', [$id]);
    }
    Response::success(['state' => $c['state']]);
}

/** POST /calls/{id}/answer {sdp} */
function app_calls_answer(array $p): void
{
    $me = app_call_me(true);
    $c = app_call_load($me, (string) $p['id']);
    $sdp = (string) (app_json_body()['sdp'] ?? '');
    if ($c['caller'] === $me['type'] || $sdp === '' || strlen($sdp) > 100000) {
        Response::error('INVALID_INPUT', 'Only the person being called can answer, with call details.', 422);
    }
    if ($c['state'] !== 'ringing') {
        Response::error('CALL_OVER', 'This call has already ended.', 409);
    }
    app_query("UPDATE app_calls SET state = 'answered', answer_sdp = ?, answered_at = NOW() WHERE id = ? AND state = 'ringing'", 'ss', [$sdp, $c['id']]);
    Response::success(['state' => 'answered']);
}

/** POST /calls/{id}/end {reason} — hang up, decline or cancel; tells the other phone. */
function app_calls_end(array $p): void
{
    $me = app_call_me(true);
    $c = app_call_load($me, (string) $p['id']);
    $reason = substr(preg_replace('/[^a-z_]/', '', (string) (app_json_body()['reason'] ?? 'hangup')) ?? '', 0, 40);
    if (!in_array($c['state'], ['ringing', 'answered'], true)) {
        Response::success(['state' => $c['state']]); // already over: ending twice is fine
    }
    $state = $reason === 'failed' ? 'failed' : ($c['state'] === 'answered' ? 'ended' : ($c['caller'] === $me['type'] ? 'cancelled' : 'declined'));
    app_query("UPDATE app_calls SET state = ?, ended_at = NOW(), end_reason = ?,
        duration_s = IF(answered_at IS NULL, NULL, TIMESTAMPDIFF(SECOND, answered_at, NOW())) WHERE id = ?", 'sss', [$state, $reason ?: 'hangup', $c['id']]);
    [$peerType, $peerId] = app_call_peer($me, $c);
    app_call_push($peerType, $peerId, ['type' => 'call_ended', 'call_id' => $c['id']]);
    Response::success(['state' => $state]);
}

function app_call_audio_key(): string
{
    $file = app_key_dir() . '/call_audio.key';
    if (!is_file($file) && ($h = @fopen($file, 'x')) !== false) { // first upload makes the key
        fwrite($h, base64_encode(random_bytes(32)));
        fclose($h);
        @chmod($file, 0600);
    }
    $key = base64_decode(trim((string) @file_get_contents($file)), true);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('call audio key missing');
    }
    return $key;
}

/** Plain audio from a saved file (for complaint review / transcription later). */
function app_call_audio_decrypt(string $path): string
{
    $raw = (string) file_get_contents(app_storage_dir() . '/' . $path);
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_call_audio_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($plain === false) {
        throw new RuntimeException('call audio decrypt failed');
    }
    return $plain;
}

/** POST /calls/{id}/audio (multipart: audio, seconds) — this phone's own microphone, kept 7 days, encrypted. */
function app_calls_audio(array $p): void
{
    $me = app_call_me(true);
    $c = app_call_load($me, (string) $p['id']);
    $f = $_FILES['audio'] ?? null;
    if ($c['answered_at'] === null) {
        Response::error('NOT_ANSWERED', 'This call was never answered.', 409);
    }
    if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || (int) $f['size'] <= 0 || (int) $f['size'] > APP_CALL_AUDIO_MAX_BYTES) {
        Response::error('INVALID_AUDIO', 'Audio file missing or too large.', 422);
    }
    $iv = random_bytes(12);
    $cipher = openssl_encrypt((string) file_get_contents($f['tmp_name']), 'aes-256-gcm', app_call_audio_key(), OPENSSL_RAW_DATA, $iv, $tag);
    $rel = 'call_audio/' . substr((string) $c['created_at'], 0, 7) . "/{$c['id']}_{$me['type']}.enc";
    $abs = app_storage_dir() . '/' . $rel;
    if ($cipher === false || (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0700, true)) || file_put_contents($abs, $iv . $tag . $cipher) === false) {
        Response::error('SAVE_FAILED', 'Could not save the audio. Please try again.', 500);
    }
    $seconds = isset($_POST['seconds']) ? max(0, (int) $_POST['seconds']) : null;
    app_query('INSERT INTO app_call_audio (call_id, side, path, bytes, seconds, uploaded_at, expires_at)
        VALUES (?, ?, ?, ?, ?, NOW(), NOW() + INTERVAL ' . APP_CALL_AUDIO_DAYS . ' DAY)
        ON DUPLICATE KEY UPDATE path = VALUES(path), bytes = VALUES(bytes), seconds = VALUES(seconds), uploaded_at = NOW()',
        'sssii', [$c['id'], $me['type'], $rel, (int) $f['size'], $seconds]);
    Response::success(['saved' => true, 'keep_days' => APP_CALL_AUDIO_DAYS]);
}

/** POST /calls/fallback {pnr, to?} — normal masked phone call through Exotel (rings the caller's phone first). */
function app_calls_fallback(): void
{
    $me = app_call_me(true);
    $b = app_json_body();
    $pnr = trim((string) ($b['pnr'] ?? ''));
    $a = app_call_access($me, $pnr, (string) ($b['to'] ?? 'traveller'));
    $to = $me['type'] === 'driver' ? $a['customer_phone'] : $a['driver_phone'];
    try {
        $ok = app_exotel_connect($me['phone'], $to);
    } catch (RuntimeException $e) {
        Response::error('CALLS_NOT_SET_UP', 'Calling is not set up yet. Please call support.', 503);
    }
    if (!$ok) {
        Response::error('CALL_FAILED', 'Could not start the call. Please try again.', 502);
    }
    app_query("INSERT INTO app_calls (id, pnr, driver_id, customer_phone, caller, caller_name, via, state, created_at, ended_at, end_reason)
        VALUES (?, ?, ?, ?, ?, '', 'exotel', 'ended', NOW(), NOW(), 'exotel')", 'ssiss',
        [bin2hex(random_bytes(16)), $pnr, $a['driver_id'], $a['customer_phone'], $me['type']]);
    Response::success(['calling' => true]);
}
