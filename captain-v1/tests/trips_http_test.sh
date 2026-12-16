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
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_006_wall.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_008_safety.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_009_car_gps.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_007_fuel.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_010_points.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_011_training.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_16_014_board_no_ticket.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_16_015_late_pickups.sql"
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
SS_V2_LEGACY_DBCON_PATH="$SSCON" APP_API_CONFIG="$CFG" APP_API_CALL_LOG="$CALLS" php -d opcache.revalidate_freq=0 -d serialize_precision=17 -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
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
expect "$(post /trips/board '{"pnr":"f123456","no_ticket":"lost"}')" INVALID_INPUT "no-ticket reason from the list only"
expect "$(post /trips/board '{"pnr":"f123456","no_ticket":"phone_dead"}')" '"status":"boarded"' "WizzBlack board without a ticket"
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT(pnr,' ',reason) FROM app_board_no_ticket")" "F123456 phone_dead" "no-ticket boarding logged"
expect "$(grep -c 'Boarded without ticket' "$STATE")" 1 "team emailed at once"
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

# Item 6: profile, documents, ratings, leave, SOS (back to the normal login)
echo "<?php return ['early_access_phones' => ['8637554387'], 'legacy_api' => 'http://127.0.0.1:$LPORT/'];" > "$CFG"
SOONDOC=$(TZ=Asia/Kolkata date -d '+10 day' +%F); OLDDOC=$(TZ=Asia/Kolkata date -d '-1 day' +%F); TOMORROW=$(TZ=Asia/Kolkata date -d '+1 day' +%F)
mysql -uroot $DB -e "SET @d=(SELECT driver_id FROM driver_details LIMIT 1);
  UPDATE driver_details SET driver_photo='https://www.wizzride.com/app/api/driverDocs/p.png', bloodGroup='B+', tripsCompleted=812, emergencycontactname='Rita', emergencycontactrelation='Wife', emergencycontactnumber='9811111111' WHERE driver_id=@d;
  INSERT INTO car_details (car_id, car_type, rate, car_number, R_ID, driver_id, owner_id, image_path, STATUS, insuranceExpiry, pollutionExpiry) VALUES (1,'Innova',0,'sk01p1234',1,@d,1,'','ACTIVE','$SOONDOC','$OLDDOC');
  CREATE TABLE pdf_details (PNR varchar(30), PASSENGER_NAME varchar(200), TRAVEL_DATE varchar(10), DRIVER_CONTACT varchar(20), PASSENGER_NUMBER varchar(20));
  INSERT INTO pdf_details VALUES ('R1','Ravi Kumar','11/30/2026','8637554387','9800000001'),('R2','Mina Rai','12/01/2026','8637554387','9800000002'),('R3','Other','12/01/2026','9999999999','9800000003');"
for t in rating_comment_details driverLeaveTracker; do awk "/CREATE TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB; done
mysql -uroot $DB -e "INSERT INTO rating_comment_details VALUES (1,'R1','5','4','5','5','5','5','Very safe driving'),(2,'R2','4','4','3','4','5','5',''),(3,'R3','1','1','1','1','1','1','bad');
  INSERT INTO driverLeaveTracker VALUES (1,'8637554387','2026-12-20','2026-12-22','Family function','APPROVED','27',NOW(),''),(2,'9999999999','2026-12-20','2026-12-22','other','PENDING','27',NOW(),'');"
M=$(get /me)
expect "$M" '"name":"ASHISH MITTAL"' "profile name"
expect "$M" '"car":{"number":"SK01P1234"' "profile car"
expect "$M" '"emergency_contact":"Rita (Wife)"' "emergency contact name only"
reject "$M" 9811111111 "no phone numbers in the profile"
expect "$M" '"label":"Insurance","expiry":"'"$SOONDOC"'","days_left":10,"state":"soon"' "insurance due soon"
expect "$M" '"label":"Pollution (PUC)","expiry":"'"$OLDDOC"'","days_left":-1,"state":"expired"' "pollution expired"
expect "$M" '"label":"RC book","expiry":null,"days_left":null,"state":"missing"' "missing date shown as missing"
R=$(get /me/ratings)
expect "$R" '"count":2' "only this driver's ratings"
expect "$R" '"behaviour":4.5' "behaviour average"
expect "$R" '"overall":4.3,' "short decimals even when the server prints 17 digits"
expect "$R" '"comment":"Very safe driving"' "comments"
expect "$R" '"name":"Ravi"' "first names only"
reject "$R" 9800000001 "no passenger phones in ratings"
L=$(get /leave)
expect "$L" '"reason":"Family function","status":"APPROVED"' "own leave list"
reject "$L" '"reason":"other"' "not other drivers' leave"
expect "$(post /leave '{"start":"2020-01-01","end":"2020-01-02","reason":"old dates"}')" INVALID_INPUT "past dates refused"
expect "$(post /leave '{"start":"'"$TOMORROW"'","end":"'"$TOMORROW"'","reason":"overlap please"}')" '"code":"LEAVE_REFUSED","message":"Leave request overlaps' "old page's refusal shown without the emoji"
expect "$(post /leave '{"start":"'"$TOMORROW"'","end":"'"$TOMORROW"'","reason":"Doctor visit"}')" '"leaves":\[' "leave applied through the old page"
grep -q '"page":"applydriverleave","phone":"8637554387","startDate":"'"$TOMORROW"'"' "$STATE" || fail "leave sent to the old page with the driver's phone"
expect "$(post /sos '{"kind":"nope"}')" INVALID_INPUT "unknown SOS kind refused"
expect "$(post /sos '{"kind":"breakdown","lat":27.33,"lng":88.61}')" '"sent":true' "SOS sent"
grep -q 'URGENT- SOS BREAKDOWN from driver ASHISH MITTAL' "$STATE" || fail "SOS email subject"
grep -q 'maps.google.com\\/?q=27.33,88.61' "$STATE" || fail "SOS email has the map link"
expect "$(mysql -uroot -N $DB -e "SELECT kind, lat, source FROM app_safety_events WHERE kind LIKE 'sos%'")" 'sos_breakdown	27.330000	phone' "SOS logged for the weekly digest"
echo "<?php return ['early_access_phones' => [], 'legacy_api' => 'http://127.0.0.1:$LPORT/', 'view_only_logins' => ['8637554387' => '9999999999']];" > "$CFG"
expect "$(post /sos '{"kind":"breakdown"}')" VIEW_ONLY "view-only login can't send SOS"
expect "$(post /leave '{"start":"'"$TOMORROW"'","end":"'"$TOMORROW"'","reason":"Doctor visit"}')" VIEW_ONLY "view-only login can't apply for leave"

# Item 7: the Wall
echo "<?php return ['early_access_phones' => ['8637554387','9800000011','9800000012'], 'legacy_api' => 'http://127.0.0.1:$LPORT/', 'wall_secret' => 'testsecret'];" > "$CFG"
T2=$(printf 'c%.0s' $(seq 64)); T3=$(printf 'd%.0s' $(seq 64))
mysql -uroot $DB -e "INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES ('TENZIN','BHUTIA','9800000011','ACTIVE'),('SONAM','LEPCHA','9800000012','ACTIVE');
  INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
  SELECT SHA2(IF(driver_contact='9800000011','$T2','$T3'),256), 'driver', driver_id, 'B', NOW(), NOW(), NOW() + INTERVAL 1 DAY FROM driver_details WHERE driver_contact IN ('9800000011','9800000012');"
W=$(get /wall)
expect "$W" '"author":"Wizzride HQ","initials":"HQ"' "HQ welcome post"
expect "$W" '"pinned":true' "HQ post pinned"
expect "$(post /wall '{"kind":"post","text":"hi"}')" INVALID_INPUT "too short"
W=$(post /wall '{"kind":"alert","text":"Landslide near Rangpo, call me on 98000 00001 if stuck"}')
expect "$W" '"kind":"alert"' "road alert posted"
expect "$W" 'call me on \[number hidden\] if stuck' "phone numbers hidden"
expect "$W" '"author":"Ashish M."' "author first name + initial"
expect "$(mysql -uroot -N $DB -e "SELECT TIMESTAMPDIFF(MINUTE, created_at, expires_at) FROM app_wall_posts WHERE kind='alert'")" 360 "alert expires in 6 hours"
P=$(post /wall '{"kind":"post","text":"Fuel at Melli pump is back to normal, 52140 km on my Innova"}')
expect "$P" '52140 km' "short numbers stay"
PID=$(mysql -uroot -N $DB -e "SELECT id FROM app_wall_posts WHERE text LIKE 'Fuel%'")
expect "$(post /wall/like '{"id":'$PID'}' $T2)" '"likes":1,"liked":true' "like"
expect "$(post /wall/like '{"id":'$PID'}' $T2)" '"likes":0,"liked":false' "unlike"
expect "$(post /wall/report '{"id":'$PID'}')" CANNOT_REPORT "can't report own post"
expect "$(post /wall/report '{"id":1}' $T2)" CANNOT_REPORT "can't report HQ"
post /wall/report '{"id":'$PID'}' $T2 >/dev/null; post /wall/report '{"id":'$PID'}' $T2 >/dev/null
expect "$(mysql -uroot -N $DB -e "SELECT status FROM app_wall_posts WHERE id=$PID")" live "one captain reporting twice counts once"
reject "$(grep -o 'Wall post reported' "$STATE")" 'reported' "no email after one report"
post /wall/report '{"id":'$PID'}' $T3 >/dev/null
expect "$(mysql -uroot -N $DB -e "SELECT status FROM app_wall_posts WHERE id=$PID")" hidden "2 reports hide the post"
reject "$(get /wall)" 'Fuel at Melli' "hidden post not shown"
grep -q 'Wall post reported' "$STATE" || fail "moderator emailed"
SIGK=$(php -r "echo hash_hmac('sha256', 'wall:$PID:keep', 'testsecret');")
expect "$(curl -s "$U/wall/moderate?id=$PID&action=keep&sig=bad")" 'not valid' "bad signature refused"
expect "$(curl -s "$U/wall/moderate?id=$PID&action=keep&sig=$SIGK")" 'back on the Wall' "keep link works"
expect "$(curl -s "$U/wall/moderate?id=$PID&action=keep&sig=$SIGK")" 'Already decided' "link works once"
expect "$(get /wall)" 'Fuel at Melli' "kept post is back"
grep -q 'moderate?id='$PID'&amp;action=remove&amp;sig='$(php -r "echo hash_hmac('sha256', 'wall:$PID:remove', 'testsecret');") "$STATE" || fail "email has a signed remove link"
expect "$(post /wall/delete '{"id":'$PID'}' $T2)" NOT_YOURS "can't delete others' posts"
reject "$(post /wall/delete '{"id":'$PID'}')" 'Fuel at Melli' "own post deleted"
mysql -uroot $DB -e "UPDATE app_wall_posts SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE kind='alert'"
reject "$(get /wall)" 'Landslide near Rangpo' "expired alert gone"
for i in $(seq 1 10); do post /wall '{"kind":"post","text":"post number '$i'"}' $T2 >/dev/null; done
expect "$(post /wall '{"kind":"post","text":"one too many"}' $T2)" TOO_MANY_POSTS "10 posts a day"
# Late pickup alarm: a WizzBlack rider waiting 20 min after pickup is emailed to the team once; boarding (cap_trips_board) records when
LATE=$(TZ=Asia/Kolkata date -d '-20 min' '+%I:%M %p')
mysql -uroot $FB -e "INSERT INTO booking_details VALUES ('F555555','$TODAY','$LATE','NJP','','GANGTOK','','Innova','LATE RIDER','9800000008','',1,0,'ACTIVE','8637554387',NULL,NULL)"
late() { APP_API_CONFIG="$CFG" php -r 'foreach (["calls-v1/src/Core.php","calls-v1/src/Auth.php","captain-v1/src/Trips.php","captain-v1/src/Checklist.php","captain-v1/src/Gps.php","captain-v1/src/Late.php"] as $f) require "'"$ROOT"'/$f"; echo cap_late_pickups_check();'; }
N=$(late); [ "$N" -ge 1 ] || fail "late alert sent (got $N)"
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT(trip_type,' ',minutes_late) FROM app_late_pickups WHERE pnr='F555555'")" "wizzblack 2[01]" "late rider logged with minutes late"
expect "$(grep -c 'Late pickup (2[01] min): F555555' "$STATE")" 1 "team emailed"
expect "$(late)" '^0$' "alerted only once"
APP_API_CONFIG="$CFG" php -r 'foreach (["calls-v1/src/Core.php","captain-v1/src/Trips.php","captain-v1/src/Checklist.php","captain-v1/src/Late.php"] as $f) require "'"$ROOT"'/$f"; cap_late_boarded("F555555");'
expect "$(mysql -uroot -N $DB -e "SELECT boarded_at IS NOT NULL FROM app_late_pickups WHERE pnr='F555555'")" 1 "boarding time recorded"
echo "trips http test: all checks passed"
