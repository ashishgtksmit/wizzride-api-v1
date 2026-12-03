<?php

/**
 * Plain tests for the shared core (no PHPUnit needed): php calls-v1/tests/run.php
 * Expects sightseeing-v2/ next to calls-v1/ (as on the server).
 */

declare(strict_types=1);

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $what\n");
        exit(1);
    }
}

$tmp = tempnam(sys_get_temp_dir(), 'cfg');
file_put_contents($tmp, "<?php return ['flags' => ['captain_app' => true], 'early_access_phones' => ['8637554387']];");
putenv('APP_API_CONFIG=' . $tmp);

require __DIR__ . '/../src/Core.php';

// Routing
check(app_match_path('/health', '/health') === [], 'plain path matches');
check(app_match_path('/trips/{id}', '/trips/42') === ['id' => '42'], 'param is captured');
check(app_match_path('/trips/{id}', '/trips/42/x') === null, 'longer path does not match');
check(app_match_path('/trips/{id}', '/trip/42') === null, 'different word does not match');
check(app_match_path('/', '/') === [], 'root matches');

// Config: local file overrides defaults, unknown flags stay off
check(app_flag('captain_app') === true, 'flag from local config');
check(app_flag('does_not_exist') === false, 'unknown flag is off');
check(app_config()['early_access_phones'] === ['8637554387'], 'early access phones from local config');

// Credentials come from dbcon.php's constructor line, never copied
$parsed = ss_v2_parse_mysqli_constructor('<?php $mysqli_dbtest = new mysqli("h", "u", "p", "' . APP_MAIN_DB . '");');
check($parsed === ['host' => 'h', 'user' => 'u', 'password' => 'p', 'database' => APP_MAIN_DB], 'dbcon.php line is parsed');

unlink($tmp);
echo "calls-v1 core: all tests passed\n";
