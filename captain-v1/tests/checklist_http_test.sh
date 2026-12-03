#!/usr/bin/env bash
# Start checklist + odometer test against a throwaway MySQL/MariaDB database (never production).
#   bash captain-v1/tests/checklist_http_test.sh /path/to/schema.sql
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; ROOT="$(dirname "$HERE")"; SCHEMA="${1:?pass the structure dump}"
DB=wizzride_wizzrnb5_dbtest; PORT=8096
TOK=$(printf 'b%.0s' $(seq 64)); CFG=$(mktemp --suffix=.php); STORE=$(mktemp -d); IMG=$(mktemp -d)
LPORT=8097; STATE=$(mktemp); echo '{"rows":{}}' > "$STATE"
fail() { echo "FAIL: $*"; exit 1; }

mysql -uroot -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB; CREATE USER IF NOT EXISTS 't'@'localhost' IDENTIFIED BY 't'; GRANT ALL ON $DB.* TO 't'@'localhost';"
for t in driver_details car_details daily_vehicle_mileage; do
  awk "/CREATE TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
  awk "/ALTER TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
done
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_001_auth.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_004_checklist.sql"
mysql -uroot $DB < "$ROOT/calls-v1/migrations/2026_12_03_005_face.sql"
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
APP_API_CONFIG="$CFG" php -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
trap 'kill $PID $LPID 2>/dev/null; rm -rf "$CFG" "$STORE" "$IMG" "$STATE" "$ROOT/dbcon.php"' EXIT; sleep 1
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

# Face match (5b). FA/FB are the same face (cosine 0.99), FC another face (cosine 0 with FA).
FA=$(python3 -c "print([1.0]*64+[0.0]*64)"); FB=$(python3 -c "print([1.0]*63+[0.8]+[0.1]*64)"); FC=$(python3 -c "print([0.0]*64+[1.0]*64)")
mysql -uroot $DB -e "DELETE FROM app_checklist; DELETE FROM app_odometer;
  UPDATE driver_details SET driver_photo='https://www.wizzride.com/app/api/driverDocs/p.png', driver_license='https://evil.example/l.png'"
S=$(get /checklist/today)
expect "$S" 'face_refs":\["https:' "profile photo offered for the first-selfie check"
expect "$(echo "$S" | grep -c evil)" 0 "links outside our driver docs are never offered"
sel() { form /checklist/selfie -F faces=1 -F photo=@$IMG/a.jpg "$@"; }
expect "$(sel -F "embedding=$FC" -F "ref_embeddings=[$FA]")" FACE_MISMATCH "first selfie must match the profile photo"
expect "$(sel -F "embedding=[1,2]" -F "ref_embeddings=[$FA]")" '"selfie_match":"unchecked"' "a broken embedding is saved unchecked, never blocks"
S=$(sel -F "embedding=$FB" -F "ref_embeddings=[$FA]")
expect "$S" '"selfie_match":"new"' "matching first selfie becomes the reference"
expect "$S" '"face_refs":\[\]' "no profile photos needed once enrolled"
expect "$(mysql -uroot -N $DB -e "SELECT CONCAT(source,':',score) FROM app_face")" "profile:0.9" "reference stored with its profile score"
mysql -uroot $DB -e "UPDATE app_checklist SET day = day - INTERVAL 1 DAY"
expect "$(sel -F "embedding=$FC")" FACE_MISMATCH "another face is stopped once"
expect "$(sel -F "embedding=$FC" -F accept=1)" '"selfie_match":"unverified"' "then allowed as unverified"
expect "$(grep -c sendemail "$STATE")" 0 "no alert after one failure"
mysql -uroot $DB -e "UPDATE app_checklist SET day = day - INTERVAL 1 DAY ORDER BY day"
sel -F "embedding=$FC" -F accept=1 >/dev/null
expect "$(grep -o 'not verified twice' "$STATE" | wc -l)" 1 "alert after 2 unverified in a row"
sel -F "embedding=$FC" -F accept=1 >/dev/null
expect "$(grep -o 'not verified twice' "$STATE" | wc -l)" 1 "retake the same day does not alert again"
expect "$(sel -F "embedding=$FA")" '"selfie_match":"ok"' "same face matches the reference later"
expect "$(mysql -uroot -N $DB -e "SELECT COUNT(*) FROM app_checklist WHERE selfie_embedding IS NOT NULL")" 2 "only matched selfies keep their embedding"
echo "checklist http test: all checks passed"
