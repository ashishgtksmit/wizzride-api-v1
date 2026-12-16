<?php

/**
 * Driver and customer login: phone + OTP checked on the server, a 30-day token, one phone per user.
 *
 * Uses its OWN table app_otp on purpose: the old otp_store is readable through the old
 * signup/otpcall page (it returns the code), so codes from there must never log anyone in here.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

const APP_OTP_TTL = 300;          // 5 minutes, same as the SMS text says
const APP_OTP_COOLDOWN = 60;      // seconds between sends per phone
const APP_OTP_MAX_PER_DAY = 10;
const APP_OTP_MAX_ATTEMPTS = 5;
const APP_SESSION_DAYS = 30;

/** 10-digit Indian mobile number, or null. Accepts +91 / 91 / spaces / dashes. */
function app_normalize_phone(string $raw): ?string
{
    $digits = preg_replace('/\D/', '', $raw) ?? '';
    if (strlen($digits) === 12 && strncmp($digits, '91', 2) === 0) {
        $digits = substr($digits, 2);
    }
    return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? $digits : null;
}

function app_has_early_access(string $phone): bool
{
    return app_flag('captain_app') || in_array($phone, (array) app_config()['early_access_phones'], true)
        || app_view_only_otp_phone($phone) !== null;
}

/**
 * Config view_only_logins = [driver phone => phone that receives the OTP]: lets Ashish open a real driver's
 * app to check their trips, with the OTP on his own phone. Such logins can't change anything (captain-v1).
 */
function app_view_only_otp_phone(string $phone): ?string
{
    $to = ((array) (app_config()['view_only_logins'] ?? []))[$phone] ?? null;
    return $to === null ? null : app_normalize_phone((string) $to);
}

/** @return array<string, mixed>|null */
function app_find_active_driver(string $phone): ?array
{
    $rows = app_query(
        "SELECT driver_id, driver_fname, driver_lname FROM driver_details
         WHERE driver_contact IN (?, ?) AND driver_Status = 'ACTIVE' LIMIT 1",
        'ss',
        [$phone, '+91' . $phone]
    );
    return $rows[0] ?? null;
}

/** @param array<string, mixed> $driver */
function app_driver_public(array $driver): array
{
    return [
        'id' => (int) $driver['driver_id'],
        'first_name' => ucwords(strtolower(trim((string) $driver['driver_fname']))),
        'last_name' => ucwords(strtolower(trim((string) $driver['driver_lname']))),
    ];
}

/** Same SMS text and sender as the live OTP (registered template), sent through Exotel. */
function app_send_otp_sms(string $phone, string $code): void
{
    $body = $code . ' is your OTP for the transaction that you are performing in WIZZRIDE. This OTP will be valid for the next 5 mins. Do not share OTP for Security Reason.';
    $log = getenv('APP_API_SMS_LOG'); // tests only: write the SMS to a file instead of sending
    if (is_string($log) && $log !== '') {
        file_put_contents($log, $phone . ' ' . $body . "\n", FILE_APPEND);
        return;
    }
    $ex = (array) (app_config()['exotel'] ?? []);
    if (($ex['sid'] ?? '') === '' || ($ex['api_key'] ?? '') === '' || ($ex['api_token'] ?? '') === '') {
        throw new RuntimeException('SMS_NOT_CONFIGURED');
    }
    $ch = curl_init('https://' . ($ex['subdomain'] ?? 'api.exotel.com') . '/v1/Accounts/' . $ex['sid'] . '/Sms/send');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query(['From' => $ex['sender'] ?? 'WZRIDE', 'To' => $phone, 'Body' => $body]),
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERPWD => $ex['api_key'] . ':' . $ex['api_token'],
        CURLOPT_TIMEOUT => 20,
    ]);
    $ok = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) < 300;
    curl_close($ch);
    if (!$ok) {
        throw new RuntimeException('SMS_FAILED');
    }
}

/** Rate limits, stores a hashed code, sends the SMS to $sendTo. Stops the request on any error. */
function app_otp_issue(string $phone, string $sendTo): void
{
    $today = date('Y-m-d');
    $row = app_query('SELECT UNIX_TIMESTAMP(last_sent_at) AS last_sent, day, sent_today FROM app_otp WHERE phone = ?', 's', [$phone])[0] ?? null;
    $sentToday = $row !== null && $row['day'] === $today ? (int) $row['sent_today'] : 0;
    if ($row !== null && time() - (int) $row['last_sent'] < APP_OTP_COOLDOWN) {
        Response::error('TOO_SOON', 'Please wait a minute before asking for another OTP.', 429);
    }
    if ($sentToday >= APP_OTP_MAX_PER_DAY) {
        Response::error('TOO_MANY_OTPS', 'Too many OTPs today. Please try again tomorrow.', 429);
    }

    $code = (string) random_int(100000, 999999);
    app_query(
        'INSERT INTO app_otp (phone, code_hash, expires_at, attempts, last_sent_at, day, sent_today)
         VALUES (?, ?, FROM_UNIXTIME(?), 0, NOW(), ?, ?)
         ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), expires_at = VALUES(expires_at), attempts = 0,
           last_sent_at = NOW(), day = VALUES(day), sent_today = VALUES(sent_today)',
        'ssisi',
        [$phone, password_hash($code, PASSWORD_DEFAULT), time() + APP_OTP_TTL, $today, $sentToday + 1]
    );
    try {
        app_send_otp_sms($sendTo, $code);
    } catch (Throwable $e) {
        error_log('calls-v1 OTP SMS failed: ' . $e->getMessage());
        Response::error('SMS_FAILED', 'Could not send the OTP right now. Please try again.', 502);
    }
}

/**
 * Checks {phone, otp, device_id} from the body and uses the code up. Stops the request on any error.
 *
 * @return array{0: string, 1: string} [phone, device_id]
 */
function app_otp_verify(): array
{
    $body = app_json_body();
    $phone = app_normalize_phone((string) ($body['phone'] ?? ''));
    $otp = (string) ($body['otp'] ?? '');
    $device = substr(trim((string) ($body['device_id'] ?? '')), 0, 64);
    if ($phone === null || preg_match('/^\d{6}$/', $otp) !== 1 || $device === '') {
        Response::error('INVALID_INPUT', 'Phone number, 6-digit OTP and device are required.', 422);
    }

    $row = app_query('SELECT code_hash, UNIX_TIMESTAMP(expires_at) AS expires, attempts FROM app_otp WHERE phone = ?', 's', [$phone])[0] ?? null;
    if ($row === null || $row['code_hash'] === '' || (int) $row['expires'] < time()) {
        Response::error('OTP_EXPIRED', 'This OTP has expired. Please ask for a new one.', 401);
    }
    if ((int) $row['attempts'] >= APP_OTP_MAX_ATTEMPTS) {
        Response::error('TOO_MANY_ATTEMPTS', 'Too many wrong tries. Please ask for a new OTP.', 429);
    }
    if (!password_verify($otp, (string) $row['code_hash'])) {
        app_query('UPDATE app_otp SET attempts = attempts + 1 WHERE phone = ?', 's', [$phone]);
        Response::error('WRONG_OTP', 'That OTP is not correct.', 401);
    }
    app_query("UPDATE app_otp SET code_hash = '' WHERE phone = ?", 's', [$phone]); // single use
    return [$phone, $device];
}

/** One phone per user: a new login signs out every other phone of the same user. Returns the token. */
function app_session_create(string $type, int $userId, string $device): string
{
    $token = bin2hex(random_bytes(32));
    app_query('UPDATE app_sessions SET revoked_at = NOW() WHERE user_type = ? AND user_id = ? AND revoked_at IS NULL', 'si', [$type, $userId]);
    app_query(
        'INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
         VALUES (?, ?, ?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL ' . APP_SESSION_DAYS . ' DAY))',
        'ssis',
        [hash('sha256', $token), $type, $userId, $device]
    );
    return $token;
}

/** POST /auth/driver/otp {phone} */
function app_driver_request_otp(): void
{
    $phone = app_normalize_phone((string) (app_json_body()['phone'] ?? ''));
    if ($phone === null) {
        Response::error('INVALID_PHONE', 'Enter a valid 10-digit mobile number.', 422);
    }
    if (app_find_active_driver($phone) === null) {
        Response::error('NOT_A_DRIVER', 'This number is not registered as an active Wizzride captain.', 404);
    }
    if (!app_has_early_access($phone)) {
        Response::error('NOT_YET_AVAILABLE', 'The new captain app is not open for this number yet.', 403);
    }
    app_otp_issue($phone, app_view_only_otp_phone($phone) ?? $phone);
    Response::success(['expires_in' => APP_OTP_TTL]);
}

/** POST /auth/driver/verify {phone, otp, device_id} → {token, driver} */
function app_driver_verify_otp(): void
{
    [$phone, $device] = app_otp_verify();
    $driver = app_find_active_driver($phone);
    if ($driver === null || !app_has_early_access($phone)) {
        Response::error('NOT_A_DRIVER', 'This number is not registered as an active Wizzride captain.', 403);
    }
    $token = app_session_create('driver', (int) $driver['driver_id'], $device);
    Response::success(['token' => $token, 'expires_in_days' => APP_SESSION_DAYS, 'driver' => app_driver_public($driver)]);
}

/** Customers in the in-app calling test (config early_access_customer_phones) or everyone once flags.customer_calls. */
function app_customer_has_access(string $phone): bool
{
    return app_flag('customer_calls') || in_array($phone, (array) (app_config()['early_access_customer_phones'] ?? []), true);
}

/** POST /auth/customer/otp {phone}: server-checked OTP for the customer app (replaces the phone-side check for calling). */
function app_customer_request_otp(): void
{
    $phone = app_normalize_phone((string) (app_json_body()['phone'] ?? ''));
    if ($phone === null) {
        Response::error('INVALID_PHONE', 'Enter a valid 10-digit mobile number.', 422);
    }
    if (!app_customer_has_access($phone)) {
        Response::error('NOT_YET_AVAILABLE', 'In-app calling is not open for this number yet.', 403);
    }
    app_otp_issue($phone, $phone);
    Response::success(['expires_in' => APP_OTP_TTL]);
}

/**
 * POST /auth/customer/password {phone, password, device_id} → {token}. The customer app sends the same phone + password
 * its old login just used, so calling needs no extra code. Checked against user_details like the old login (exact match);
 * 10 wrong passwords a day per number, then refused.
 */
function app_customer_password_login(): void
{
    $b = app_json_body();
    $phone = app_normalize_phone((string) ($b['phone'] ?? ''));
    $password = (string) ($b['password'] ?? '');
    $device = substr(trim((string) ($b['device_id'] ?? '')), 0, 64);
    if ($phone === null || $password === '' || $device === '') {
        Response::error('INVALID_INPUT', 'Phone number, login details and device are required.', 422);
    }
    if (!app_customer_has_access($phone)) {
        Response::error('NOT_YET_AVAILABLE', 'In-app calling is not open for this number yet.', 403);
    }
    $today = date('Y-m-d');
    $row = app_query('SELECT attempts, day FROM app_otp WHERE phone = ?', 's', [$phone])[0] ?? null;
    if ($row !== null && $row['day'] === $today && (int) $row['attempts'] >= 10) {
        Response::error('TOO_MANY_ATTEMPTS', 'Too many wrong tries today.', 429);
    }
    $ok = app_query('SELECT 1 FROM user_details WHERE RIGHT(user_contact, 10) = ? AND BINARY user_password = ? LIMIT 1', 'ss', [$phone, $password]) !== [];
    if (!$ok) {
        // counts in the OTP table's daily row (reset on a new day, like its SMS count)
        app_query("INSERT INTO app_otp (phone, code_hash, expires_at, attempts, last_sent_at, day, sent_today)
            VALUES (?, '', NOW(), 1, NOW() - INTERVAL 1 DAY, ?, 0)
            ON DUPLICATE KEY UPDATE attempts = IF(day = VALUES(day), attempts + 1, 1), sent_today = IF(day = VALUES(day), sent_today, 0), day = VALUES(day)",
            'ss', [$phone, $today]);
        Response::error('WRONG_LOGIN', 'Phone number or login details are not correct.', 401); // 'password' in a code or message is masked by Response
    }
    app_query('UPDATE app_otp SET attempts = 0 WHERE phone = ?', 's', [$phone]);
    Response::success(['token' => app_session_create('customer', (int) $phone, $device), 'expires_in_days' => APP_SESSION_DAYS]);
}

/** POST /auth/customer/verify {phone, otp, device_id} → {token}. A customer is their phone number. */
function app_customer_verify_otp(): void
{
    [$phone, $device] = app_otp_verify();
    if (!app_customer_has_access($phone)) {
        Response::error('NOT_YET_AVAILABLE', 'In-app calling is not open for this number yet.', 403);
    }
    Response::success(['token' => app_session_create('customer', (int) $phone, $device), 'expires_in_days' => APP_SESSION_DAYS]);
}

function app_bearer_token(): string
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    return preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($header), $m) === 1 ? strtolower($m[1]) : '';
}

/** Live session row for the bearer token and user type, or stops the request with 401. */
function app_session(string $type): array
{
    $token = app_bearer_token();
    if ($token === '') {
        Response::error('UNAUTHENTICATED', 'Please log in.', 401);
    }
    $s = app_query(
        'SELECT user_id, revoked_at, expires_at < NOW() AS expired FROM app_sessions WHERE token_hash = ? AND user_type = ?',
        'ss',
        [hash('sha256', $token), $type]
    )[0] ?? null;
    if ($s === null) {
        Response::error('UNAUTHENTICATED', 'Please log in.', 401);
    }
    if ($s['revoked_at'] !== null) {
        Response::error('SESSION_ENDED', 'You were logged out because this account signed in on another phone.', 401);
    }
    if ((int) $s['expired'] === 1) {
        Response::error('SESSION_EXPIRED', 'Please log in again.', 401);
    }
    app_query('UPDATE app_sessions SET last_used_at = NOW() WHERE token_hash = ?', 's', [hash('sha256', $token)]);
    return $s;
}

/**
 * Every driver endpoint starts with this. Stops the request with 401/403 unless the token is
 * a live session of an ACTIVE driver who has access.
 *
 * @return array<string, mixed> the driver row
 */
function app_require_driver(): array
{
    $s = app_session('driver');
    $d = app_query('SELECT driver_id, driver_fname, driver_lname, driver_contact, driver_Status FROM driver_details WHERE driver_id = ?', 'i', [(int) $s['user_id']])[0] ?? null;
    $phone = $d === null ? null : app_normalize_phone((string) $d['driver_contact']);
    if ($d === null || $d['driver_Status'] !== 'ACTIVE' || $phone === null || !app_has_early_access($phone)) {
        Response::error('NO_ACCESS', 'This account cannot use the captain app.', 403);
    }
    return $d;
}

/** @return string the customer's 10-digit phone */
function app_require_customer(): string
{
    $phone = str_pad((string) app_session('customer')['user_id'], 10, '0', STR_PAD_LEFT);
    if (!app_customer_has_access($phone)) {
        Response::error('NO_ACCESS', 'In-app calling is not open for this number yet.', 403);
    }
    return $phone;
}

/** GET /auth/me */
function app_driver_me(): void
{
    Response::success(['driver' => app_driver_public(app_require_driver())]);
}

/** POST /auth/logout */
function app_logout(): void
{
    $me = app_call_me(); // driver or customer
    app_query('DELETE FROM app_sessions WHERE token_hash = ?', 's', [hash('sha256', app_bearer_token())]); // gone, so the next call says "Please log in"
    app_query('DELETE FROM app_call_devices WHERE user_type = ? AND user_id = ?', 'si', [$me['type'], $me['id']]); // a logged-out phone must not ring
    Response::success(['logged_out' => true]);
}
