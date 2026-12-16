#!/usr/bin/env bash
# Item 9: the weekly digest — against a throwaway MariaDB database (never production).
#   bash captain-v1/tests/digest_test.sh /path/to/schema.sql
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; ROOT="$(dirname "$HERE")"; SCHEMA="${1:?pass the structure dump}"
DB=wizzride_wizzrnb5_dbtest; LPORT=8095; CFG=$(mktemp --suffix=.php); STATE=$(mktemp); STORE=$(mktemp -d)
fail() { echo "FAIL: $*"; exit 1; }
expect() { echo "$1" | grep -q -- "$2" || fail "$3"; }
reject() { echo "$1" | grep -q -- "$2" && fail "$3"; return 0; }
MON=$(TZ=Asia/Kolkata date -d "$(( $(TZ=Asia/Kolkata date +%u) - 1 )) days ago" +%F)   # this week's Monday

mysql -uroot -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB; CREATE USER IF NOT EXISTS 't'@'localhost' IDENTIFIED BY 't'; GRANT ALL ON $DB.* TO 't'@'localhost';"
for t in driver_details car_details rating_comment_details; do
  awk "/CREATE TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
  awk "/ALTER TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
done
for m in 2026_12_03_001_auth 2026_12_03_004_checklist 2026_12_03_005_face 2026_12_04_006_wall 2026_12_04_007_fuel 2026_12_04_008_safety 2026_12_04_009_car_gps 2026_12_04_010_points 2026_12_04_011_training 2026_12_16_014_board_no_ticket 2026_12_16_015_late_pickups; do
  mysql -uroot $DB < "$ROOT/calls-v1/migrations/$m.sql"
done
mysql -uroot $DB -e "
  CREATE TABLE pdf_details (PNR varchar(30), PASSENGER_NAME varchar(200), TRAVEL_DATE varchar(10), DRIVER_CONTACT varchar(20), PASSENGER_NUMBER varchar(20));
  INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES ('ASHISH','MITTAL','8637554387','ACTIVE'), ('TENZIN','BHUTIA','9800000011','ACTIVE'), ('NOT','INAPP','9800000099','ACTIVE');
  SET @a = (SELECT driver_id FROM driver_details WHERE driver_contact='8637554387'); SET @b = (SELECT driver_id FROM driver_details WHERE driver_contact='9800000011');
  SET @c = (SELECT driver_id FROM driver_details WHERE driver_contact='9800000099');
  INSERT INTO app_checklist (driver_id, day, selfie_at, vehicle_at, selfie_match) VALUES (@a, '$MON', NOW(), NOW(), 'unverified');
  INSERT INTO app_checklist (driver_id, day, skip_reason, skipped_at) VALUES (@b, '$MON', 'camera', NOW());
  INSERT INTO app_odometer (driver_id, day, kind, reading, source, flag, created_at) VALUES (@a,'$MON','start',1000,'ocr',NULL,NOW()), (@a,'$MON','end',1120,'ocr',NULL,NOW()),
    (@b,'$MON','start',5000,'manual','jump_3000km',NOW());
  INSERT INTO app_fuel (driver_id, car_number, day, litres, rate, amount, photo_path, source, flag, created_at) VALUES (@a,'SK01P1234','$MON',40,95.5,5000,'x','ocr','math',NOW());
  INSERT INTO app_safety_events (driver_id, kind, happened_at, speed, speed_limit, created_at, source) VALUES
    (@a,'speeding','$MON 09:00:00',58,40,NOW(),'phone'), (@a,'speeding','$MON 10:00:00',60,40,NOW(),'phone'), (@a,'long_drive','$MON 13:00:00',NULL,NULL,NOW(),'phone'),
    (@c,'speeding','$MON 09:00:00',90,40,NOW(),'phone'), (@a,'speeding','$MON 09:00:00' - INTERVAL 8 DAY,70,40,NOW(),'phone');
  INSERT INTO app_safety_events (driver_id, kind, happened_at, lat, lng, created_at, source) VALUES (@b,'sos_breakdown','$MON 18:30:00',27.33,88.61,NOW(),'phone');
  INSERT INTO app_training (driver_id, module, attempts, last_attempt_at, last_score, passed_at) VALUES
    (@a,'hill_driving',1,NOW(),100,NOW()), (@a,'weather_night',1,NOW(),100,NOW()), (@a,'emergencies',1,NOW(),100,NOW()), (@a,'fatigue_phone',1,NOW(),100,NOW()),
    (@b,'hill_driving',2,NOW(),40,NULL);
  INSERT INTO app_late_pickups (day, pnr, driver_id, trip_type, pickup_at, alerted_at, minutes_late, boarded_at) VALUES
    ('$MON','L1',@a,'wizzshare','$MON 14:00:00','$MON 14:15:00',15,'$MON 14:40:00'), ('$MON','L2',@a,'wizzblack','$MON 09:00:00','$MON 09:16:00',16,NULL);
  INSERT INTO app_wall_posts (driver_id, kind, text, status, created_at) VALUES (@a,'post','hello','live',NOW()), (@b,'alert','landslide','hidden',NOW());
  INSERT INTO app_wall_reports (post_id, driver_id, created_at) SELECT id, @a, NOW() FROM app_wall_posts WHERE kind='alert';"
printf '<?php\n$mysqli_dbtest = new mysqli("localhost", "t", "t", "%s");\n' $DB > "$ROOT/dbcon.php"
echo "<?php return ['early_access_phones' => ['8637554387', '9800000011'], 'storage_dir' => '$STORE', 'points_start' => '2026-01-01',
  'legacy_api' => 'http://127.0.0.1:$LPORT/', 'digest_email' => 'lead@example.com', 'flags' => ['training_required' => true]];" > "$CFG"
FAKE_LEGACY_STATE="$STATE" php -S 127.0.0.1:$LPORT "$HERE/tests/fake_legacy.php" >/dev/null 2>&1 & LPID=$!
trap 'kill $LPID 2>/dev/null; rm -rf "$CFG" "$STATE" "$STORE" "$ROOT/dbcon.php"' EXIT
for i in $(seq 50); do curl -s -o /dev/null http://127.0.0.1:$LPORT/ && break; sleep 0.1; done

H=$(APP_API_CONFIG="$CFG" php "$HERE/bin/digest.php" --print)
expect "$H" '2 driver(s) in the app' "only drivers in the app are counted"
expect "$H" '1. Needs a look (4)' "4 things to look at"
expect "$H" 'Selfie did not match' "unverified selfie listed"
expect "$H" 'Odometer start 5000 km: jump 3000km' "odometer flag listed"
expect "$H" 'Fuel receipt 40 L × ₹95.5 = ₹5000: math' "fuel flag listed"
expect "$H" 'Used the weekly camera pass' "camera pass listed"
expect "$H" '2. Safety: 2 speeding, 1 no-break, 1 SOS' "this week's alerts only (last week's speeding left out)"
reject "$H" 'Not Inapp' "drivers outside the app are left out of safety"
expect "$H" 'BREAKDOWN <a href="https://maps.google.com/?q=27.33,88.61">map</a>' "SOS with its map link"
expect "$H" 'one module a day before boarding' "training_required is on"
expect "$H" 'Ashish Mittal <small>(ID [0-9]*)</small></td><td>2</td><td>40 min' "late pickups per captain, longest wait until boarded"
expect "$H" 'Tenzin Bhutia <small>(ID [0-9]*)</small></td><td>Hill driving' "B's unfinished safety modules"
reject "$H" 'Ashish Mittal <small>(ID [0-9]*)</small></td><td>Hill' "A passed all four"
expect "$H" '<td>hill_driving</td><td>2</td><td>40%</td>' "B's failed quiz"
expect "$H" '2 driver(s) used the app on 2 driver-day(s), 120 km driven. Checklist done on 100% of those days' "usage (B's camera pass + start reading counts as done)"
expect "$H" 'Wall: 2 post(s) (1 road alert(s)), 1 report(s), 1 waiting for your decision, 0 removed.' "Wall numbers"

OUT=$(APP_API_CONFIG="$CFG" php "$HERE/bin/digest.php")
expect "$OUT" '"subject":"Captain app weekly digest' "sent"
grep -q '"page":"sendemail"' "$STATE" || fail "sent through the old email page"
grep -q 'lead@example.com' "$STATE" || fail "to config digest_email"
echo "digest_test: all passed"
