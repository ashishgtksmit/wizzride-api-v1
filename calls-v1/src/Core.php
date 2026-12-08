<?php

/**
 * Shared core for calls-v1 and captain-v1: config, main-database connection, routing, JSON body.
 *
 * Hybrid rule: never edit old code. Credentials are read from the existing app/api/dbcon.php
 * (parsed, never copied) using the existing sightseeing-v2 parser. Responses reuse sightseeing-v2's Response.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../sightseeing-v2/helpers/Response.php';
require_once __DIR__ . '/../../sightseeing-v2/config/database.php'; // for ss_v2_parse_mysqli_constructor()

const APP_API_VERSION = '0.1.0';
const APP_MAIN_DB = 'wizzride_wizzrnb5_dbtest';

/**
 * One config file for both modules: calls-v1/config/local.production.php (never in git).
 * Every feature flag defaults to off.
 *
 * @return array<string, mixed>
 */
function app_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $defaults = [
        'flags' => [
            'captain_app' => false, // new driver app API open to all drivers (else only early_access_phones)
        ],
        'early_access_phones' => [],
    ];
    $file = getenv('APP_API_CONFIG') ?: __DIR__ . '/../config/local.production.php';
    $local = is_file($file) ? require $file : [];
    return $config = array_replace_recursive($defaults, is_array($local) ? $local : []);
}

function app_flag(string $name): bool
{
    return (app_config()['flags'][$name] ?? false) === true;
}

function app_db(): mysqli
{
    return app_connect(getenv('APP_API_DBCON_PATH') ?: dirname(__DIR__, 2) . '/dbcon.php', APP_MAIN_DB);
}

/** WizzBlack / reserved bookings database (old dbconfb.php). */
function app_fb_db(): mysqli
{
    return app_connect(getenv('APP_API_DBCONFB_PATH') ?: dirname(__DIR__, 2) . '/dbconfb.php', 'wizzride_wizzrnb5_fullbooking');
}

/** Connects with the credentials in an old connection file (never copied into new code). One connection per file. */
function app_connect(string $path, string $database): mysqli
{
    static $open = [];
    if (($open[$path] ?? null) instanceof mysqli) {
        return $open[$path];
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $source = is_readable($path) ? file_get_contents($path) : false;
        $c = $source === false ? null : ss_v2_parse_mysqli_constructor($source);
        if ($c === null || $c['database'] !== $database) {
            throw new RuntimeException('connection file not usable');
        }
        $mysqli = mysqli_init();
        $mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $mysqli->real_connect($c['host'], $c['user'], $c['password'], $c['database']);
        $mysqli->set_charset('utf8mb4');
        $mysqli->query("SET time_zone = '+05:30'");
        return $open[$path] = $mysqli;
    } catch (Throwable $e) {
        error_log('app-api database connection failed [' . $e->getCode() . ']');
        throw new RuntimeException('DATABASE_UNAVAILABLE', 503);
    }
}

/**
 * Prepared query. Returns rows for SELECT, [] otherwise.
 *
 * @param array<int, int|string|float|null> $params
 * @return array<int, array<string, mixed>>
 */
function app_query(string $sql, string $types = '', array $params = [], ?mysqli $db = null): array
{
    $stmt = ($db ?? app_db())->prepare($sql);
    try {
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        return $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    } finally {
        $stmt->close();
    }
}

/** @return array<string, mixed> */
function app_json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    return is_array($data) ? $data : [];
}

function app_request_path(): string
{
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    if ($base !== '' && strncmp($path, $base, strlen($base)) === 0) {
        $path = substr($path, strlen($base));
    }
    if (strncmp($path, '/index.php', 10) === 0) {
        $path = substr($path, 10);
    }
    return '/' . trim($path, '/');
}

/** @return array<string, string>|null Params for {name} parts, or null when the path doesn't match. */
function app_match_path(string $pattern, string $path): ?array
{
    $want = array_values(array_filter(explode('/', $pattern), 'strlen'));
    $got = array_values(array_filter(explode('/', $path), 'strlen'));
    if (count($want) !== count($got)) {
        return null;
    }
    $params = [];
    foreach ($want as $i => $part) {
        if ($part[0] === '{' && substr($part, -1) === '}') {
            $params[substr($part, 1, -1)] = rawurldecode($got[$i]);
        } elseif ($part !== $got[$i]) {
            return null;
        }
    }
    return $params;
}

/** @param list<array{0:string,1:string,2:callable}> $routes [method, path, handler(params)] */
function app_dispatch(array $routes): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $method = $method === 'HEAD' ? 'GET' : $method;
    $path = app_request_path();
    $allowed = false;
    foreach ($routes as [$m, $pattern, $handler]) {
        $params = app_match_path($pattern, $path);
        if ($params === null) {
            continue;
        }
        if ($m === $method) {
            $handler($params);
            return;
        }
        $allowed = true;
    }
    $allowed
        ? Response::error('METHOD_NOT_ALLOWED', 'Method not allowed.', 405)
        : Response::error('NOT_FOUND', 'Not found.', 404);
}

function app_run(string $service, array $routes): void
{
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('serialize_precision', '-1'); // 4.7 stays 4.7 in JSON (the server's php.ini prints 17 digits)
    date_default_timezone_set('Asia/Kolkata');
    set_exception_handler(static function (Throwable $e) use ($service): void {
        error_log($service . ' unhandled ' . get_class($e) . ' [' . $e->getCode() . ']');
        $down = $e->getMessage() === 'DATABASE_UNAVAILABLE';
        Response::error($down ? 'DATABASE_UNAVAILABLE' : 'INTERNAL_ERROR', $down ? 'Service temporarily unavailable.' : 'Something went wrong.', $down ? 503 : 500);
    });
    app_dispatch($routes);
}

/** GET /health — proves the upload works and the main database is reachable. */
function app_health(string $service): callable
{
    return static function () use ($service): void {
        app_query('SELECT 1');
        Response::success(['service' => $service, 'version' => APP_API_VERSION]);
    };
}

/**
 * Exotel masked call: rings $from first, then connects $to; each sees only the Wizzride number.
 * Returns false when Exotel refuses. Throws when calling is not set up.
 */
function app_exotel_connect(string $from, string $to): bool
{
    $log = getenv('APP_API_CALL_LOG'); // tests only
    if (is_string($log) && $log !== '') {
        file_put_contents($log, "$from $to\n", FILE_APPEND);
        return true;
    }
    $ex = (array) (app_config()['exotel'] ?? []);
    if (($ex['caller_id'] ?? '') === '') {
        throw new RuntimeException('exotel not configured');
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
    return $ok;
}
