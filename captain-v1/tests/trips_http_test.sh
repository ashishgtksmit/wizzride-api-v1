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
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_004_checklist.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_005_face.sql"
for t in car_details daily_vehicle_mileage; do awk "/CREATE TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB; done
mysql -uroot $DB -e "INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES ('ASHISH','MITTAL','8637554387','ACTIVE');"
mysql -uroot $DB -e "INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
  SELECT SHA2('$TOK',256), 'driver', driver_id, 'A', NOW(), NOW(), NOW() + INTERVAL 1 DAY FROM driver_details;"
printf '<?php\n$mysqli_dbtest = new mysqli("localhost", "t", "t", "%s");\n' $DB > "$ROOT/dbcon.php"

# WizzBlack (fullbooking) and sightseeing: only the columns the new code reads
FB=wizzride_wizzrnb5_fullbooking; SS=wizzride_wizzrnb5_sightseeing; SSCON=$(mktemp --suffix=.php)
TODAY=$(TZ=Asia/Kolkata date +%F); SOON=$(TZ=Asia/Kolkata date -d '-10 min' '+%I:%M %p'); LATER=$(TZ=Asia/Kolkata date -d '+3 hour' +%T)
mysql -uroot -e "DROP DATABASE IF EXISTS $FB; CREATE DATABASE $FB; GRANT ALL ON $FB.* TO 't'@'localhost'; DROP DATABASE IF EXISTS $SS; CREATE DATABASE $SS; GRANT ALL ON $SS.* TO 't'@'localhost';"
mysql -uroot $FB -e "CREATE TABLE booking_details (PNR varchar(20), TRAVEL_DATE varchar(20), DEPARTURE_TIME varchar(20), SOURCE varchar(100), HOTEL_LANDMARK varchar(200),
  DESTINATION varchar(100), DROP_LANDMARK varchar(200), CAR_TYPE varchar(50), PASSENGER_NAME varchar(100), PASSENGER_NUMBER varchar(20), PASSENGER_ALT_NUMBER varchar(20),
  NOOFADULTS int, NOOFKIDS int, STATUS varchar(30), drivernumber varchar(20), boardingTime varchar(30), dropTime varchar(30));
  INSERT INTO booking_details VALUES ('F123456','$TODAY','$SOON','BAGDOGRA','Bagdogra Airport','GANGTOK','MG Marg','Innova','SONAM LEPCHA','9800000002','',2,1,'ACTIVE','+91 86375 54387',NULL,NULL),
   ('F999999','$TODAY','$SOON','NJP','','DARJEELING','','Innova','OTHER DRIVER JOB','9800000003','',1,0,'ACTIVE','9999999999',NULL,NULL),
   ('F777777','$TODAY','$SOON','NJP','','DARJEELING','','Innova','CANCELLED ONE','9800000004','',1,0,'CANCELLED-VERIFIED','8637554387',NULL,NULL);"
mysql -uroot $SS -e "CREATE TABLE ss_departures (departure_id int, travel_date date);
  CREATE TABLE ss_bookings (booking_id int, booking_reference varchar(30), departure_id int, package_title varchar(200), mode varchar(20), seat_count int, pickup_name varchar(150),
    first_name varchar(100), last_name varchar(100), primary_phone varchar(30), alternate_phone varchar(30), start_time time, confirmed_pickup_time time,
    booking_status varchar(30), travel_date date, travel_end_date date);
  CREATE TABLE ss_shared_ops_assignments (departure_id int, driver_id int, assignment_status varchar(20));
  CREATE TABLE ss_private_ops_assignments (booking_id int, driver_id int, assignment_status varchar(20));
  INSERT INTO ss_departures VALUES (7,'$TODAY');
  INSERT INTO ss_bookings VALUES (1,'SSG-1001',7,'Tsomgo Lake & Baba Mandir','SHARED',2,'MG Marg Taxi Stand','Priya','Sharma','9800000005',NULL,'$LATER',NULL,'CONFIRMED','$TODAY',NULL),
    (2,'SSG-1002',7,'Tsomgo Lake & Baba Mandir','SHARED',1,'MG Marg Taxi Stand','Gone','Away','9800000006',NULL,'$LATER',NULL,'CANCELLED-VERIFIED','$TODAY',NULL),
    (3,'SSP-2001',NULL,'Gangtok City Tour','PRIVATE',4,'Hotel Mayfair','Arjun','Das','9800000007',NULL,'$LATER',NULL,'CONFIRMED','$TODAY','$TODAY');
  INSERT INTO ss_shared_ops_assignments SELECT 7, driver_id, 'ACTIVE' FROM $DB.driver_details WHERE driver_contact='8637554387';
  INSERT INTO ss_private_ops_assignments SELECT 3, driver_id, 'ACTIVE' FROM $DB.driver_details WHERE driver_contact='8637554387';"
printf '<?php\n$mysqli_fb = new mysqli("localhost", "t", "t", "%s");\n' $FB > "$ROOT/dbconfb.php"
printf '<?php\n$con = new mysqli("localhost", "t", "t", "%s");\n' $SS > "$SSCON"
cat > "$STATE" <<'J'
{"calls":[],"rows":{
 "AB1234":{"PNR":"AB1234","PASSENGERNAME":"Ravi Kumar","PASSENGERNUM":"9800000001","PASSENGERALTNUM":"","SEATNO":"3","PICKUPLOC":"Njp","DROPLOC":"Gangtok","DEPARTURETIME":"07:30:00 AM","ROUTEID":"5","ROUTENAME":"SLG-GTK","BOARDINGSTATUS":null,"CUSTOMERREVIEW":"N","CUSTOMERRATING":4.56},
 "CD5678":{"PNR":"CD5678","PASSENGERNAME":"Mina Rai","PASSENGERNUM":"","PASSENGERALTNUM":"","SEATNO":"4","PICKUPLOC":"Sevoke Road","DROPLOC":"Gangtok","DEPARTURETIME":"07:45:00 AM","ROUTEID":"5","ROUTENAME":"SLG-GTK","BOARDINGSTATUS":null,"CUSTOMERREVIEW":"N","CUSTOMERRATING":null}}}
J
echo "<?php return ['early_access_phones' => ['8637554387'], 'legacy_api' => 'http://127.0.0.1:$LPORT/'];" > "$CFG"

FAKE_LEGACY_STATE="$STATE" php -S 127.0.0.1:$LPORT "$HERE/tests/fake_legacy.php" >/dev/null 2>&1 & LPID=$!
SS_V2_LEGACY_DBCON_PATH="$SSCON" APP_API_CONFIG="$CFG" APP_API_CALL_LOG="$CALLS" php -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
trap 'kill $PID $LPID 2>/dev/null; rm -f "$STATE" "$CALLS" "$CFG" "$SSCON" "$ROOT/dbcon.php" "$ROOT/dbconfb.php"' EXIT; sleep 1
U=http://127.0.0.1:$PORT
post() { curl -s -X POST "$U$1" -H 'Content-Type: application/json' -H "Authorization: Bearer ${3:-$TOK}" -d "$2"; }
get() { curl -s "$U$1" -H "Authorization: Bearer ${2:-$TOK}"; }
expect() { echo "$1" | grep -q -- "$2" || fail "$3 — got: $1"; }
reject() { echo "$1" | grep -q -- "$2" && fail "$3 — got: $1" || true; }

expect "$(get /trips/today nope)" UNAUTHENTICATED "token required"
T=$(get /trips/today)
expect "$T" '"key":"wizzshare"' "WizzShare trip"
expect "$T" '"total":2' "WizzShare trip with 2 passengers"
expect "$T" '"unavailable":\[\]' "all sources read"
expect "$T" '"title":"SLG-GTK"' "route name"
expect "$T" '"departure":"07:30 AM"' "first pickup time"
expect "$T" '"rating":4.6' "rating rounded"
reject "$T" 9800000001 "no passenger phone numbers in the app response"
reject "$T" PASSENGERNUM "no raw old fields"
expect "$(grep -c '"driverID":"8637554387"' "$STATE")" 1 "old page asked with the driver's own number"

expect "$(post /trips/drop '{"pnr":"AB1234","rating":5}')" NOT_BOARDED "can't drop before boarding"
expect "$(post /trips/board '{"pnr":"ZZ9999"}')" NOT_ON_YOUR_TRIP "other tickets refused"
expect "$(post /trips/board '{"pnr":"AB1234"}')" CHECKLIST_PENDING "no boarding before the start checklist"
echo "<?php return ['early_access_phones' => ['8637554387'], 'legacy_api' => 'http://127.0.0.1:$LPORT/', 'flags' => ['checklist_required' => false]];" > "$CFG"
expect "$(post /trips/board '{"pnr":"http://ab1234.wizzride.com"}')" '"status":"boarded"' "QR scan boards"
expect "$(get /trips/today)" '"key":"wizzshare","type":"wizzshare","title":"SLG-GTK","from":"Njp","to":"Gangtok","departure":"07:30 AM","total":2,"boarded":1' "boarded count"
expect "$(post /trips/no-show '{"pnr":"AB1234"}')" ALREADY_BOARDED "no-show only before boarding"
expect "$(post /trips/no-show '{"pnr":"CD5678"}')" '"reported":true' "no-show emailed"
expect "$(grep -c 'NO-SHOW' "$STATE")" 1 "support email sent"
expect "$(post /trips/call '{"pnr":"AB1234"}')" '"calling":true' "call starts"
expect "$(cat "$CALLS")" "8637554387 9800000001" "Exotel connects driver to passenger"
expect "$(post /trips/call '{"pnr":"CD5678"}')" NO_NUMBER "no number, no call"
expect "$(post /trips/drop '{"pnr":"AB1234","rating":9}')" INVALID_INPUT "rating 1-5"
expect "$(post /trips/drop '{"pnr":"AB1234","rating":5,"comments":"<b>Polite</b>"}')" '"status":"dropped"' "drop with rating"
expect "$(get /trips/today)" '"total":2,"boarded":1,"dropped":1' "dropped count"
expect "$(post /trips/call '{"pnr":"AB1234"}')" TRIP_OVER "no calls after drop"

# WizzBlack
expect "$T" '"key":"wizzblack:F123456"' "WizzBlack booking for this driver (number stored as +91 with spaces)"
expect "$T" '"name":"Sonam Lepcha"' "WizzBlack passenger"
expect "$T" '"seat":"3"' "adults + kids"
reject "$T" F999999 "other driver's WizzBlack job hidden"
reject "$T" F777777 "cancelled WizzBlack booking hidden"
reject "$T" 9800000002 "no WizzBlack phone numbers"
expect "$(post /trips/drop '{"pnr":"F123456"}')" NOT_BOARDED "WizzBlack drop needs boarding"
expect "$(post /trips/board '{"pnr":"f123456"}')" '"status":"boarded"' "WizzBlack board"
expect "$(mysql -uroot -N $FB -e "SELECT boardingTime IS NOT NULL FROM booking_details WHERE PNR='F123456'")" 1 "boardingTime set, like the admin panel"
expect "$(post /trips/call '{"pnr":"F123456"}')" '"calling":true' "WizzBlack call"
expect "$(tail -1 "$CALLS")" "8637554387 9800000002" "WizzBlack call connects the right passenger"
expect "$(post /trips/drop '{"pnr":"F123456"}')" '"status":"dropped"' "WizzBlack drop (no rating needed)"
expect "$(mysql -uroot -N $FB -e "SELECT dropTime IS NOT NULL FROM booking_details WHERE PNR='F123456'")" 1 "dropTime set"
expect "$(post /trips/board '{"pnr":"F999999"}')" NOT_ON_YOUR_TRIP "can't touch another driver's booking"

# Sightseeing
T=$(get /trips/today)
expect "$T" '"key":"sightseeing:d7","type":"sightseeing","title":"Tsomgo Lake & Baba Mandir"' "shared sightseeing departure"
expect "$T" '"key":"sightseeing:b3"' "private sightseeing booking"
expect "$T" '"name":"Priya Sharma"' "sightseeing passenger"
expect "$T" '"can_board":false' "no boarding for sightseeing yet"
reject "$T" SSG-1002 "cancelled sightseeing booking hidden"
reject "$T" 9800000005 "no sightseeing phone numbers"
expect "$(post /trips/call '{"pnr":"SSG-1001"}')" TOO_EARLY "calls open 90 min before pickup"
expect "$(post /trips/board '{"pnr":"SSG-1001"}')" NOT_SUPPORTED "sightseeing boarding not used"
mysql -uroot $SS -e "DROP TABLE ss_private_ops_assignments"
T=$(get /trips/today)
expect "$T" '"key":"wizzshare"' "a missing sightseeing table doesn't break WizzShare"
expect "$T" '"unavailable":\["sightseeing"\]' "and the response says sightseeing could not be read"
echo "<?php return ['early_access_phones' => [], 'legacy_api' => 'http://127.0.0.1:$LPORT/', 'view_only_logins' => ['8637554387' => '9999999999']];" > "$CFG"
expect "$(get /trips/today)" '"key":"wizzshare"' "view-only test login sees the trips"
expect "$(post /trips/board '{"pnr":"AB1234"}')" VIEW_ONLY "view-only test login can't board"
expect "$(post /trips/call '{"pnr":"AB1234"}')" VIEW_ONLY "view-only test login can't call passengers"
echo "trips http test: all checks passed"
