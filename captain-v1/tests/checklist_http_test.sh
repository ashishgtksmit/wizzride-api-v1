#!/usr/bin/env bash
# Start checklist + odometer test against a throwaway MySQL/MariaDB database (never production).
#   bash captain-v1/tests/checklist_http_test.sh /path/to/schema.sql
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; ROOT="$(dirname "$HERE")"; SCHEMA="${1:?pass the structure dump}"
DB=wizzride_wizzrnb5_dbtest; PORT=8096
TOK=$(printf 'b%.0s' $(seq 64)); CFG=$(mktemp --suffix=.php); STORE=$(mktemp -d); IMG=$(mktemp -d)
LPORT=8097; STATE=$(mktemp); echo '{"rows":{}}' > "$STATE"; APORT=8099; ALOG=$(mktemp)
fail() { echo "FAIL: $*"; exit 1; }

mysql -uroot -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB; CREATE USER IF NOT EXISTS 't'@'localhost' IDENTIFIED BY 't'; GRANT ALL ON $DB.* TO 't'@'localhost';"
for t in driver_details car_details daily_vehicle_mileage; do
  awk "/CREATE TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
  awk "/ALTER TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
done
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_001_auth.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_004_checklist.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_005_face.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_007_fuel.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_008_safety.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_009_car_gps.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_010_points.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_04_011_training.sql"
mysql -uroot $DB -e "INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES ('ASHISH','MITTAL','8637554387','ACTIVE');
  SET @d = LAST_INSERT_ID();
  INSERT INTO car_details (car_id, car_type, rate, car_number, R_ID, driver_id, owner_id, image_path, STATUS) VALUES (1,'Innova',0,'sk01p1234',1,@d,1,'','ACTIVE');
  INSERT INTO daily_vehicle_mileage (DVMID, car_number, record_date, final_km) VALUES (1,'SK01P1234', CURDATE() - INTERVAL 1 DAY, 52000);
  INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
    VALUES (SHA2('$TOK',256), 'driver', @d, 'A', NOW(), NOW(), NOW() + INTERVAL 1 DAY);"
printf '<?php\n$mysqli_dbtest = new mysqli("localhost", "t", "t", "%s");\n' $DB > "$ROOT/dbcon.php"
echo "<?php return ['early_access_phones' => ['8637554387'], 'storage_dir' => '$STORE', 'legacy_api' => 'http://127.0.0.1:$LPORT/'];" > "$CFG"
python3 -c "
from PIL import Image
Image.new('RGB',(64,48),(200,30,30)).save('$IMG/a.jpg')
open('$IMG/not.jpg','w').write('not an image')"

FAKE_LEGACY_STATE="$STATE" php -S 127.0.0.1:$LPORT "$HERE/tests/fake_legacy.php" >/dev/null 2>&1 & LPID=$!
FAKE_AWS_LOG="$ALOG" php -S 127.0.0.1:$APORT "$HERE/tests/fake_aws.php" >/dev/null 2>&1 & APID=$!
APP_API_CONFIG="$CFG" php -d opcache.revalidate_freq=0 -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
trap 'kill $PID $LPID $APID 2>/dev/null; rm -rf "$CFG" "$STORE" "$IMG" "$STATE" "$ALOG" "$ROOT/dbcon.php"' EXIT
for p in $PORT $LPORT $APORT; do for i in $(seq 50); do curl -s -o /dev/null http://127.0.0.1:$p/ && break; sleep 0.1; done; done # servers up
U=http://127.0.0.1:$PORT; A="Authorization: Bearer $TOK"
get() { curl -s "$U$1" -H "$A"; }
form() { local p=$1; shift; curl -s -X POST "$U$p" -H "$A" "$@"; }
expect() { echo "$1" | grep -q -- "$2" || fail "$3 — got: $1"; }

expect "$(curl -s $U/checklist/today)" UNAUTHENTICATED "token required"
S=$(get /checklist/today)
expect "$S" '"car":{"number":"SK01P1234","type":"Innova"}' "driver's car from car_details"
expect "$S" '"last_reading":52000' "last reading from the old daily mileage table"
expect "$S" '"ready":false' "not ready at the start of the day"
expect "$S" '"can_skip":true' "camera pass available"

expect "$(form /checklist/selfie -F faces=2 -F photo=@$IMG/a.jpg)" FACE_NOT_CLEAR "exactly one face"
expect "$(form /checklist/selfie -F faces=1 -F photo=@$IMG/not.jpg)" PHOTO_INVALID "only real images"
expect "$(form /checklist/selfie -F faces=1)" PHOTO_MISSING "photo required"
expect "$(form /checklist/selfie -F faces=1 -F photo=@$IMG/a.jpg)" '"selfie":true' "selfie saved"
expect "$(ls "$STORE"/*/ | grep -c selfie)" 1 "selfie file stored"
rm -f "$STORE"/*/*selfie*

ITEMS='{"tyres":true,"lights":true,"brakes":true,"wipers":true,"clean":true,"documents":true,"first_aid":false,"fuel":true}'
expect "$(form /checklist/vehicle -F items='{"tyres":true}' -F front=@$IMG/a.jpg)" INVALID_INPUT "every item answered"
expect "$(form /checklist/vehicle -F "items=$ITEMS" -F front=@$IMG/a.jpg -F back=@$IMG/a.jpg -F left=@$IMG/a.jpg)" PHOTO_MISSING "all 4 photos"
expect "$(form /checklist/vehicle -F "items=$ITEMS" -F front=@$IMG/a.jpg -F back=@$IMG/a.jpg -F left=@$IMG/a.jpg -F right=@$IMG/a.jpg)" '"vehicle":true' "vehicle check saved"
expect "$(mysql -uroot -N $DB -e "SELECT vehicle_items FROM app_checklist")" '"first_aid":false' "items stored as answered"

expect "$(form /odometer -F kind=end -F reading=52100 -F source=ocr -F photo=@$IMG/a.jpg)" START_MISSING "start before end"
expect "$(form /odometer -F kind=start -F reading=51990 -F source=ocr -F photo=@$IMG/a.jpg)" READING_TOO_LOW "below the last reading is checked"
expect "$(form /odometer -F kind=start -F reading=52040 -F source=ocr)" PHOTO_MISSING "odometer photo required"
S=$(form /odometer -F kind=start -F reading=52040 -F source=ocr -F ocr_text=052040 -F lat=27.33 -F lng=88.61 -F photo=@$IMG/a.jpg)
expect "$S" '"ready":true' "ready after selfie + vehicle + start reading"
expect "$S" '"flag":null' "normal reading not flagged"
expect "$(form /odometer -F kind=start -F reading=52050 -F source=ocr -F photo=@$IMG/a.jpg)" ALREADY_DONE "one start reading a day"
expect "$(form /odometer -F kind=end -F reading=52000 -F source=manual -F photo=@$IMG/a.jpg)" READING_TOO_LOW "end below start is checked"
S=$(form /odometer -F kind=end -F reading=52000 -F source=manual -F confirm=1 -F photo=@$IMG/a.jpg)
expect "$S" '"flag":"below_52040"' "confirmed low reading saved with a flag (never blocks the drop)"
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT(kind,':',reading,':',source,':',IFNULL(flag,'-')) FROM app_odometer ORDER BY id" | tr '\n' ' ')" "start:52040:ocr:- end:52000:manual:below_52040" "both readings stored"

# Next day: camera pass, odometer without photo; a second pass in the same week is refused
mysql -uroot $DB -e "UPDATE app_checklist SET day = day - INTERVAL 1 DAY; UPDATE app_odometer SET day = day - INTERVAL 1 DAY"
expect "$(get /checklist/today)" '"last_reading":52040' "last reading now includes our own readings"
expect "$(form /checklist/skip)" '"skipped":true' "camera pass"
expect "$(form /odometer -F kind=start -F reading=52100 -F source=manual)" '"ready":true' "camera pass covers the odometer photo"
expect "$(form /odometer -F kind=end -F reading=53500 -F source=manual)" '"flag":"day_1400km"' "implausible day distance flagged"
mysql -uroot $DB -e "UPDATE app_checklist SET day = day - INTERVAL 1 DAY; UPDATE app_odometer SET day = day - INTERVAL 1 DAY"
expect "$(get /checklist/today)" '"can_skip":false' "one camera pass a week"
expect "$(form /checklist/skip)" SKIP_USED "second pass refused"
expect "$(form /odometer -F kind=start -F reading=60000 -F source=manual -F photo=@$IMG/a.jpg)" '"flag":"jump_6500km"' "big jump since last reading flagged"

# Face match (5b): AWS CompareFaces (fake). Same image = same face (99.5), a different image = someone else (12).
python3 -c "
from PIL import Image
Image.new('RGB',(64,48),(30,30,200)).save('$IMG/b.jpg')"
DOCS=$(mktemp -d); cp "$IMG/a.jpg" "$DOCS/p.png"
echo "<?php return ['early_access_phones' => ['8637554387'], 'storage_dir' => '$STORE', 'legacy_api' => 'http://127.0.0.1:$LPORT/',
  'driver_docs_dir' => '$DOCS', 'aws' => ['key' => 'TESTKEY', 'secret' => 'x', 'region' => 'ap-south-1', 'endpoint' => 'http://127.0.0.1:$APORT/']];" > "$CFG"
mysql -uroot $DB -e "DELETE FROM app_checklist; DELETE FROM app_odometer; DELETE FROM app_face;
  UPDATE driver_details SET driver_photo='https://www.wizzride.com/app/api/driverDocs/p.png', driver_license='https://evil.example/../../p.png'"
sel() { form /checklist/selfie -F faces=1 -F photo=@$IMG/$1 "${@:2}"; }
calls() { wc -l < "$ALOG" | tr -d ' '; }
expect "$(sel b.jpg)" FACE_MISMATCH "first selfie must match the profile photo"
expect "$(calls)" 1 "only our own driverDocs file is compared (licence link from elsewhere ignored)"
expect "$(ls "$STORE"/*/ | grep -c selfie)" 0 "a refused selfie is not kept"
S=$(sel a.jpg)
expect "$S" '"selfie_match":"new"' "matching first selfie becomes the reference"
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT(source,':',score) FROM app_face")" "profile:0.995" "reference stored with its profile score"
mysql -uroot $DB -e "UPDATE app_checklist SET day = day - INTERVAL 1 DAY"
expect "$(sel b.jpg)" FACE_MISMATCH "another face is stopped once"
expect "$(sel b.jpg -F accept=1)" '"selfie_match":"unverified"' "then allowed as unverified"
expect "$(grep -c sendemail "$STATE")" 0 "no alert after one failure"
mysql -uroot $DB -e "UPDATE app_checklist SET day = day - INTERVAL 1 DAY ORDER BY day"
sel b.jpg -F accept=1 >/dev/null
expect "$(grep -o 'not verified twice' "$STATE" | wc -l)" 1 "alert after 2 unverified in a row"
sel b.jpg -F accept=1 >/dev/null
expect "$(grep -o 'not verified twice' "$STATE" | wc -l)" 1 "retake the same day does not alert again"
: > "$ALOG"
expect "$(sel a.jpg)" '"selfie_match":"ok"' "same face matches the reference later"
expect "$(calls)" 1 "stops paying once matched"
expect "$(get /face/check)" '"aws":"ok"' "AWS key check"
echo "<?php return ['early_access_phones' => ['8637554387'], 'storage_dir' => '$STORE', 'legacy_api' => 'http://127.0.0.1:$LPORT/', 'driver_docs_dir' => '$DOCS'];" > "$CFG"
expect "$(sel b.jpg)" '"selfie_match":"unchecked"' "AWS not set up: saved unchecked, never blocks"
expect "$(get /face/check)" '"aws":"not_set_up"' "AWS key check says not set up"

# Item 8a: fuel log + the office's daily_vehicle_mileage
mysql -uroot $DB -e "DELETE FROM app_odometer; DELETE FROM app_checklist; DELETE FROM daily_vehicle_mileage WHERE record_date = CURDATE()"
fuel() { form /fuel -F photo=@$IMG/a.jpg -F source=ocr "$@"; }
dvm() { mysql -uroot -N $DB -e "SELECT CONCAT_WS('|', final_km, diesel_litres, total_amount, per_litre_rate, updated_by) FROM daily_vehicle_mileage WHERE record_date = CURDATE()"; }
expect "$(fuel -F litres=33.47 -F rate=89.62 -F amount=3000 -F odometer=52300)" '"litres":33.47' "fuel saved"
expect "$(dvm)" "" "vendor car: the office table is not touched"
mysql -uroot $DB -e "UPDATE car_details SET owner_id = 136"
F=$(fuel -F litres=10 -F rate=90 -F amount=950)
expect "$F" '"flag":"math"' "litres x rate far from the amount: saved with a flag"
expect "$F" '"month":{"litres":43.47,"amount":3950,"count":2}' "month totals"
expect "$(dvm)" "52300.00|43.47|3950.00|90.87|captain-app" "company car: day totals + reading in the office table"
expect "$(fuel -F litres=0 -F rate=90 -F amount=0)" INVALID_INPUT "impossible numbers refused"
expect "$(fuel -F litres=5 -F rate=90 -F amount=450 -F odometer=abc)" INVALID_INPUT "bad odometer refused"
expect "$(form /odometer -F kind=start -F reading=52310 -F source=ocr -F photo=@$IMG/a.jpg)" '"odometer_start"' "start reading"
expect "$(form /odometer -F kind=end -F reading=52460 -F source=ocr -F photo=@$IMG/a.jpg)" '"odometer_end"' "end reading"
expect "$(dvm)" "52460.00|43.47|3950.00|90.87|captain-app" "end reading becomes the day's final km"
fuel -F litres=5 -F rate=90 -F amount=450 >/dev/null; fuel -F litres=5 -F rate=90 -F amount=450 >/dev/null; fuel -F litres=5 -F rate=90 -F amount=450 >/dev/null
expect "$(fuel -F litres=5 -F rate=90 -F amount=450)" TOO_MANY_FILLS "5 fill-ups a day"
expect "$(get /fuel)" '"count":5' "fuel list"

# Item 8c: safety limits (OSM via a fake Overpass, kept 30 days) + alert log
OPORT=8095; php -S 127.0.0.1:$OPORT "$HERE/tests/fake_overpass.php" >/dev/null 2>&1 & OPID=$!; sleep 1
echo "<?php return ['early_access_phones' => ['8637554387'], 'storage_dir' => '$STORE', 'overpass_url' => 'http://127.0.0.1:$OPORT/',
  'speed_zones' => [['name' => 'MG Marg', 'lat' => 27.3289, 'lng' => 88.6122, 'radius_m' => 200, 'limit' => 20]]];" > "$CFG"
L=$(get /safety/limits)
expect "$L" '"points":\[\[27.33,88.61,40\],\[27.3309,88.61,40\],\[27.3318,88.61,40\],\[27.33225,88.61,40\]\]' "a point every 100 m; 10 km/h and mph roads skipped"
expect "$L" '"zones":\[{"name":"MG Marg","lat":27.3289,"lng":88.6122,"radius_m":200,"limit":20}\]' "corrections from config"
expect "$L" '"defaults":{"hill":40,"plain":60,"over_by":5' "default limits"
expect "$L" '"hill_areas":\[\[26.8,87.95,27.15,88.45\]' "hill areas"
expect "$L" '"osm_date":"2026-12-04T06:50:27Z"' "OSM data date"
kill $OPID; sleep 0.3
expect "$(get /safety/limits)" '27.3318,88.61,40' "kept copy used when Overpass is down"
expect "$(curl -s -X POST $U/safety/event -H "$A" -d '{"kind":"nap"}')" INVALID_INPUT "unknown alert refused"
expect "$(curl -s -X POST $U/safety/event -H "$A" -d '{"kind":"speeding","speed":58.4,"limit":40,"lat":27.33,"lng":88.61,"at":"2026-01-01T00:00:00Z"}')" '"saved":true' "alert saved"
AT=$(date -u -d '-2 hours' +%Y-%m-%dT%H:%M:%SZ); WANT=$(TZ=Asia/Kolkata date -d '-2 hours' '+%Y-%m-%d %H:%M')
expect "$(curl -s -X POST $U/safety/event -H "$A" -d "{\"kind\":\"long_drive\",\"minutes\":245,\"at\":\"$AT\"}")" '"saved":true' "long drive saved"
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT_WS('|', kind, speed, speed_limit, minutes) FROM app_safety_events ORDER BY id")" 'speeding|58.4|40.0' "speeding stored"
expect "$(mysql -uroot -N $DB -e "SELECT happened_at FROM app_safety_events WHERE kind='long_drive'")" "$WANT" "offline alert keeps when it happened (UTC from the phone -> IST)"
expect "$(mysql -uroot -N $DB -e "SELECT happened_at > NOW() - INTERVAL 1 DAY FROM app_safety_events WHERE kind='speeding'")" 1 "unbelievable time replaced by now"

# Car GPS (WheelsEye): the minute job, speeding / long drive from the car, phone far from the car, meter vs GPS km
WPORT=8094; WE=$(mktemp); trap 'rm -f "$WE"' RETURN 2>/dev/null || true
FAKE_WE_FILE="$WE" php -S 127.0.0.1:$WPORT "$HERE/tests/fake_wheelseye.php" >/dev/null 2>&1 & WPID=$!; sleep 1
echo "<?php return ['early_access_phones' => ['8637554387'], 'storage_dir' => '$STORE', 'overpass_url' => 'http://127.0.0.1:1/',
  'wheelseye_url' => 'http://127.0.0.1:$WPORT/currentLoc'];" > "$CFG"
we() { python3 -c "import json,sys,time; n=int(time.time()); print(json.dumps([{'vehicleNumber':v[0],'latitude':v[1],'longitude':v[2],'speed':v[3],'ignition':True,'dttimeInEpoch':n-v[4]} for v in json.loads(sys.argv[1])]))" "$1" > "$WE"; }
job() { APP_API_CONFIG="$CFG" php "$HERE/bin/car_gps.php"; }
gpsrow() { mysql -uroot -N $DB -e "SELECT CONCAT_WS('|', driver_id, km, over_count, speeding_count, last_speed) FROM app_car_gps_day WHERE car_number='SK01P1234'"; }
mysql -uroot $DB -e "DELETE FROM app_safety_events"
we '[["SK 01 P 1234", 27.3400, 88.6200, 50, 120], ["WB76B0000", 26.70, 88.42, 30, 3000]]'
expect "$(job)" '"cars":1' "job: our car read, a 50-min-old reading skipped"
expect "$(gpsrow)" '|0.00|1|0|50.0' "first reading over the hill limit (40+5): not speeding yet"
we '[["SK01P1234", 27.3445, 88.6200, 52, 60]]'; job >/dev/null
expect "$(gpsrow)" '|0.50|2|1|52.0' "second reading in a row over: speeding logged; ~500 m added"
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT_WS('|', source, kind, speed, speed_limit, car_number) FROM app_safety_events")" 'car|speeding|52.0|40.0|SK01P1234' "car speeding event"
expect "$(job)" '"cars":0' "same reading again: nothing to do"
expect "$(get /checklist/today)" '"car_alerts":{"speeding":1,"long_drive":0}' "Home shows today's car GPS alerts"
expect "$(get /checklist/today)" '"car_gps":{"km":0.5,"last_at":' "today's car GPS km on the checklist"
mysql -uroot $DB -e "UPDATE app_car_gps_day SET drive_start = NOW() - INTERVAL 245 MINUTE, last_moving = NOW() - INTERVAL 2 MINUTE"
we '[["SK01P1234", 27.3450, 88.6200, 30, 30]]'; job >/dev/null
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT_WS('|', kind, ROUND(minutes)) FROM app_safety_events WHERE kind='long_drive'")" 'long_drive|24' "4 h without a break logged"
mysql -uroot $DB -e "DELETE FROM app_safety_events WHERE kind='long_drive'; UPDATE app_car_gps_day SET drive_start = NOW() - INTERVAL 245 MINUTE, last_moving = NOW() - INTERVAL 20 MINUTE, long_drive_at = NULL, last_at = NOW() - INTERVAL 5 MINUTE"
we '[["SK01P1234", 27.3460, 88.6200, 30, 20]]'; job >/dev/null
expect "$(mysql -uroot -N $DB -e "SELECT COUNT(*) FROM app_safety_events WHERE kind='long_drive'")" 0 "a 15-min stop resets the driving clock"
# phone far from the car (car reading is fresh)
mysql -uroot $DB -e "DELETE FROM app_odometer; DELETE FROM app_checklist"
expect "$(form /checklist/vehicle -F "items=$ITEMS" -F front=@$IMG/a.jpg -F back=@$IMG/a.jpg -F left=@$IMG/a.jpg -F right=@$IMG/a.jpg -F lat=27.3460 -F lng=88.6200)" '"vehicle":true' "vehicle check at the car"
expect "$(mysql -uroot -N $DB -e "SELECT IFNULL(far_from_car,'-') FROM app_checklist")" '-' "at the car: no flag"
form /checklist/vehicle -F "items=$ITEMS" -F front=@$IMG/a.jpg -F back=@$IMG/a.jpg -F left=@$IMG/a.jpg -F right=@$IMG/a.jpg -F lat=27.40 -F lng=88.62 >/dev/null
expect "$(mysql -uroot -N $DB -e "SELECT far_from_car FROM app_checklist")" 'vehicle 6[0-9][0-9][0-9]m' "6 km away: allowed but flagged"
expect "$(form /odometer -F kind=start -F reading=52500 -F source=ocr -F photo=@$IMG/a.jpg -F lat=27.40 -F lng=88.62)" '"flag":"far_6' "start reading far from the car flagged"
mysql -uroot $DB -e "UPDATE app_car_gps_day SET km = 60"
expect "$(form /odometer -F kind=end -F reading=52600 -F source=ocr -F photo=@$IMG/a.jpg)" '"flag":"gps_60km"' "meter 100 km vs GPS 60 km: flagged"
kill $WPID
echo "checklist http test: all checks passed"
