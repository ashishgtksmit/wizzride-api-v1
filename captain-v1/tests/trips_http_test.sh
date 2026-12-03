#!/usr/bin/env bash
# Trips API test against a throwaway MySQL/MariaDB database and a fake old API (never production).
#   bash captain-v1/tests/trips_http_test.sh /path/to/schema.sql
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; ROOT="$(dirname "$HERE")"; SCHEMA="${1:?pass the structure dump}"
DB=wizzride_wizzrnb5_dbtest; PORT=8098; LPORT=8097
TOK=$(printf 'a%.0s' $(seq 64)); STATE=$(mktemp); CALLS=$(mktemp); CFG=$(mktemp --suffix=.php)
fail() { echo "FAIL: $*"; exit 1; }

mysql -uroot -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB; CREATE USER IF NOT EXISTS 't'@'localhost' IDENTIFIED BY 't'; GRANT ALL ON $DB.* TO 't'@'localhost';"
awk '/CREATE TABLE `driver_details`/,/;$/' "$SCHEMA" | mysql -uroot $DB
awk '/ALTER TABLE `driver_details`/,/;$/' "$SCHEMA" | mysql -uroot $DB
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_001_auth.sql"
mysql -uroot $DB -e "INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES ('ASHISH','MITTAL','8637554387','ACTIVE');"
mysql -uroot $DB -e "INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
  SELECT SHA2('$TOK',256), 'driver', driver_id, 'A', NOW(), NOW(), NOW() + INTERVAL 1 DAY FROM driver_details;"
printf '<?php\n$mysqli_dbtest = new mysqli("localhost", "t", "t", "%s");\n' $DB > "$ROOT/dbcon.php"
cat > "$STATE" <<'J'
{"calls":[],"rows":{
 "AB1234":{"PNR":"AB1234","PASSENGERNAME":"Ravi Kumar","PASSENGERNUM":"9800000001","PASSENGERALTNUM":"","SEATNO":"3","PICKUPLOC":"Njp","DROPLOC":"Gangtok","DEPARTURETIME":"07:30:00 AM","ROUTEID":"5","ROUTENAME":"SLG-GTK","BOARDINGSTATUS":null,"CUSTOMERREVIEW":"N","CUSTOMERRATING":4.56},
 "CD5678":{"PNR":"CD5678","PASSENGERNAME":"Mina Rai","PASSENGERNUM":"","PASSENGERALTNUM":"","SEATNO":"4","PICKUPLOC":"Sevoke Road","DROPLOC":"Gangtok","DEPARTURETIME":"07:45:00 AM","ROUTEID":"5","ROUTENAME":"SLG-GTK","BOARDINGSTATUS":null,"CUSTOMERREVIEW":"N","CUSTOMERRATING":null}}}
J
echo "<?php return ['early_access_phones' => ['8637554387'], 'legacy_api' => 'http://127.0.0.1:$LPORT/'];" > "$CFG"

FAKE_LEGACY_STATE="$STATE" php -S 127.0.0.1:$LPORT "$HERE/tests/fake_legacy.php" >/dev/null 2>&1 & LPID=$!
APP_API_CONFIG="$CFG" APP_API_CALL_LOG="$CALLS" php -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
trap 'kill $PID $LPID 2>/dev/null; rm -f "$STATE" "$CALLS" "$CFG" "$ROOT/dbcon.php"' EXIT; sleep 1
U=http://127.0.0.1:$PORT
post() { curl -s -X POST "$U$1" -H 'Content-Type: application/json' -H "Authorization: Bearer ${3:-$TOK}" -d "$2"; }
get() { curl -s "$U$1" -H "Authorization: Bearer ${2:-$TOK}"; }
expect() { echo "$1" | grep -q -- "$2" || fail "$3 — got: $1"; }
reject() { echo "$1" | grep -q -- "$2" && fail "$3 — got: $1" || true; }

expect "$(get /trips/today nope)" UNAUTHENTICATED "token required"
T=$(get /trips/today)
expect "$T" '"total":2' "trip with 2 passengers"
expect "$T" '"route":"SLG-GTK"' "route name"
expect "$T" '"departure":"07:30:00 AM"' "first pickup time"
expect "$T" '"rating":4.6' "rating rounded"
reject "$T" 9800000001 "no passenger phone numbers in the app response"
reject "$T" PASSENGERNUM "no raw old fields"
expect "$(grep -c '"driverID":"8637554387"' "$STATE")" 1 "old page asked with the driver's own number"

expect "$(post /trips/drop '{"pnr":"AB1234","rating":5}')" NOT_BOARDED "can't drop before boarding"
expect "$(post /trips/board '{"pnr":"ZZ9999"}')" NOT_ON_YOUR_TRIP "other tickets refused"
expect "$(post /trips/board '{"pnr":"http://ab1234.wizzride.com"}')" '"status":"boarded"' "QR scan boards"
expect "$(get /trips/today)" '"boarded":1' "boarded count"
expect "$(post /trips/no-show '{"pnr":"AB1234"}')" ALREADY_BOARDED "no-show only before boarding"
expect "$(post /trips/no-show '{"pnr":"CD5678"}')" '"reported":true' "no-show emailed"
expect "$(grep -c 'NO-SHOW' "$STATE")" 1 "support email sent"
expect "$(post /trips/call '{"pnr":"AB1234"}')" '"calling":true' "call starts"
expect "$(cat "$CALLS")" "8637554387 9800000001" "Exotel connects driver to passenger"
expect "$(post /trips/call '{"pnr":"CD5678"}')" NO_NUMBER "no number, no call"
expect "$(post /trips/drop '{"pnr":"AB1234","rating":9}')" INVALID_INPUT "rating 1-5"
expect "$(post /trips/drop '{"pnr":"AB1234","rating":5,"comments":"<b>Polite</b>"}')" '"status":"dropped"' "drop with rating"
expect "$(get /trips/today)" '"dropped":1' "dropped count"
expect "$(post /trips/call '{"pnr":"AB1234"}')" TRIP_OVER "no calls after drop"
echo "trips http test: all checks passed"
