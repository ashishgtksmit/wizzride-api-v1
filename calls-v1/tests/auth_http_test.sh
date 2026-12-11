#!/usr/bin/env bash
# End-to-end login test against a throwaway MySQL/MariaDB database (never production).
# Needs: php, mysql client, a local server where `mysql -uroot` works.
# Layout like the server: <dir>/sightseeing-v2, <dir>/calls-v1, <dir>/dbcon.php (written here).
#   bash calls-v1/tests/auth_http_test.sh /path/to/schema.sql
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; ROOT="$(dirname "$HERE")"; SCHEMA="${1:?pass the structure dump (for driver_details)}"
DB=wizzride_wizzrnb5_dbtest; PORT=8099; SMS=$(mktemp); CFG=$(mktemp --suffix=.php)
fail() { echo "FAIL: $*"; exit 1; }

mysql -uroot -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB; CREATE USER IF NOT EXISTS 't'@'localhost' IDENTIFIED BY 't'; GRANT ALL ON $DB.* TO 't'@'localhost';"
awk '/CREATE TABLE `driver_details`/,/;$/' "$SCHEMA" | mysql -uroot $DB
awk '/ALTER TABLE `driver_details`/,/;$/' "$SCHEMA" | mysql -uroot $DB
mysql -uroot $DB < "$HERE/migrations/2026_12_03_001_auth.sql"
mysql -uroot $DB < "$HERE/migrations/2026_12_08_012_calls.sql" # logout also clears call devices
mysql -uroot $DB < "$HERE/migrations/2026_12_11_013_call_heartbeat.sql"
mysql -uroot $DB -e "INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES
  ('ASHISH','MITTAL','8637554387','ACTIVE'), ('OTHER','DRIVER','9876543210','ACTIVE'), ('OLD','DRIVER','9000000000','INACTIVE');"
printf '<?php\n$mysqli_dbtest = new mysqli("localhost", "t", "t", "%s");\n' $DB > "$ROOT/dbcon.php"
echo "<?php return ['early_access_phones' => ['8637554387'], 'view_only_logins' => ['9876543210' => '8637554387']];" > "$CFG"

APP_API_CONFIG="$CFG" APP_API_SMS_LOG="$SMS" php -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
trap 'kill $PID 2>/dev/null; rm -f "$SMS" "$CFG" "$ROOT/dbcon.php"' EXIT; sleep 1
U=http://127.0.0.1:$PORT
post() { curl -s -X POST "$U$1" -H 'Content-Type: application/json' -d "$2" ${3:+-H "Authorization: Bearer $3"}; }
get() { curl -s "$U$1" ${2:+-H "Authorization: Bearer $2"}; }
expect() { echo "$1" | grep -q "$2" || fail "$3 — got: $1"; }

expect "$(post /auth/driver/otp '{"phone":"123"}')" INVALID_PHONE "bad phone rejected"
expect "$(post /auth/driver/otp '{"phone":"9000000000"}')" NOT_A_DRIVER "inactive driver rejected"
expect "$(post /auth/driver/otp '{"phone":"9123456789"}')" NOT_A_DRIVER "unknown number rejected"
expect "$(post /auth/driver/otp '{"phone":"9876543210"}')" '"success":true' "view-only login: OTP accepted"
expect "$(grep -c '^9876543210 ' "$SMS")" 0 "view-only login: the driver gets no SMS"
VCODE=$(grep -o '^8637554387 [0-9]\{6\}' "$SMS" | tail -1 | cut -d' ' -f2); [ -n "$VCODE" ] || fail "view-only OTP goes to the configured phone"
expect "$(post /auth/driver/verify "{\"phone\":\"9876543210\",\"otp\":\"$VCODE\",\"device_id\":\"V\"}")" '"token"' "view-only login works with that OTP"
: > "$SMS"
expect "$(post /auth/driver/otp '{"phone":"+91 86375 54387"}')" '"success":true' "OTP sent"
CODE=$(grep -o '^8637554387 [0-9]\{6\}' "$SMS" | tail -1 | cut -d' ' -f2); [ -n "$CODE" ] || fail "SMS not written"
expect "$(post /auth/driver/otp '{"phone":"8637554387"}')" TOO_SOON "cooldown"
expect "$(post /auth/driver/verify '{"phone":"8637554387","otp":"000000","device_id":"A"}')" WRONG_OTP "wrong OTP"
R=$(post /auth/driver/verify "{\"phone\":\"8637554387\",\"otp\":\"$CODE\",\"device_id\":\"phone-A\"}")
expect "$R" '"token"' "login works"; T1=$(echo "$R" | sed -E 's/.*"token":"([a-f0-9]{64})".*/\1/')
expect "$(post /auth/driver/verify "{\"phone\":\"8637554387\",\"otp\":\"$CODE\",\"device_id\":\"phone-A\"}")" OTP_EXPIRED "OTP is single use"
expect "$(get /auth/me "$T1")" '"first_name":"Ashish"' "me works"
expect "$(get /auth/me)" UNAUTHENTICATED "no token"
expect "$(mysql -uroot -N $DB -e 'SELECT COUNT(*) FROM app_sessions s JOIN driver_details d ON d.driver_id = s.user_id WHERE d.driver_contact = "8637554387"')" 1 "one session"
mysql -uroot $DB -e "UPDATE app_otp SET last_sent_at = NOW() - INTERVAL 2 MINUTE"
post /auth/driver/otp '{"phone":"8637554387"}' >/dev/null
CODE2=$(grep -o '^8637554387 [0-9]\{6\}' "$SMS" | tail -1 | cut -d' ' -f2)
T2=$(post /auth/driver/verify "{\"phone\":\"8637554387\",\"otp\":\"$CODE2\",\"device_id\":\"phone-B\"}" | sed -E 's/.*"token":"([a-f0-9]{64})".*/\1/')
expect "$(get /auth/me "$T1")" SESSION_ENDED "second phone signs out the first"
expect "$(get /auth/me "$T2")" '"success":true' "second phone works"
expect "$(post /auth/logout '{}' "$T2")" logged_out "logout"
expect "$(get /auth/me "$T2")" UNAUTHENTICATED "token dead after logout"
mysql -uroot $DB -e "UPDATE driver_details SET driver_Status='INACTIVE' WHERE driver_contact='8637554387'"
expect "$(post /auth/driver/otp '{"phone":"8637554387"}')" NOT_A_DRIVER "deactivated driver can't log in"
mysql -uroot $DB < "$HERE/migrations/2026_12_11_013_call_heartbeat.undo.sql"
mysql -uroot $DB < "$HERE/migrations/2026_12_08_012_calls.undo.sql"
mysql -uroot $DB < "$HERE/migrations/2026_12_03_001_auth.undo.sql"
expect "$(mysql -uroot -N $DB -e "SHOW TABLES LIKE 'app_%'" | wc -l)" 0 "undo removes the tables"
echo "auth http test: all checks passed"
