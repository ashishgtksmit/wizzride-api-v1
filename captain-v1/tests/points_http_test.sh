#!/usr/bin/env bash
# Item 8d: points, streak, badges, leaderboard, mileage — against a throwaway MariaDB database (never production).
#   bash captain-v1/tests/points_http_test.sh /path/to/schema.sql
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; ROOT="$(dirname "$HERE")"; SCHEMA="${1:?pass the structure dump}"
DB=wizzride_wizzrnb5_dbtest; PORT=8093; STORE=$(mktemp -d); CFG=$(mktemp --suffix=.php); IMG=$(mktemp -d)
TA=$(printf 'c%.0s' $(seq 64)); TB=$(printf 'd%.0s' $(seq 64))
fail() { echo "FAIL: $*"; exit 1; }
expect() { echo "$1" | grep -q -- "$2" || fail "$3 — got: $1"; }
d() { TZ=Asia/Kolkata date -d "$1 days" +%F; }   # d -3 = three days ago
mdy() { TZ=Asia/Kolkata date -d "$1 days" +%m/%d/%Y; }

mysql -uroot -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB; CREATE USER IF NOT EXISTS 't'@'localhost' IDENTIFIED BY 't'; GRANT ALL ON $DB.* TO 't'@'localhost';"
for t in driver_details car_details daily_vehicle_mileage rating_comment_details; do
  awk "/CREATE TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
  awk "/ALTER TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB
done
for m in 2026_12_03_001_auth 2026_12_03_004_checklist 2026_12_03_005_face 2026_12_04_006_wall 2026_12_04_007_fuel 2026_12_04_008_safety 2026_12_04_009_car_gps 2026_12_04_010_points 2026_12_04_011_training; do
  mysql -uroot $DB < "$ROOT/calls-v1/migrations/$m.sql"
done
mysql -uroot $DB -e "
  INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES ('ASHISH','MITTAL','8637554387','ACTIVE'), ('TENZIN','BHUTIA','9800000011','ACTIVE'), ('NOT','INAPP','9800000099','ACTIVE');
  SET @a = (SELECT driver_id FROM driver_details WHERE driver_contact='8637554387'); SET @b = (SELECT driver_id FROM driver_details WHERE driver_contact='9800000011');
  INSERT INTO car_details (car_id, car_type, rate, car_number, R_ID, driver_id, owner_id, image_path, STATUS) VALUES (1,'Innova',0,'sk01p1234',1,@a,1,'','ACTIVE'), (2,'Innova',0,'wb01x0001',1,@b,1,'','ACTIVE');
  INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at) VALUES
    (SHA2('$TA',256),'driver',@a,'A',NOW(),NOW(),NOW()+INTERVAL 1 DAY), (SHA2('$TB',256),'driver',@b,'B',NOW(),NOW(),NOW()+INTERVAL 1 DAY);
  -- A today: checklist + meter 1000 -> 1100, but one speeding seen by the phone (car not in WheelsEye)
  INSERT INTO app_checklist (driver_id, day, selfie_at, vehicle_at) VALUES (@a, CURDATE(), NOW(), NOW());
  INSERT INTO app_odometer (driver_id, day, kind, car_number, reading, source, created_at) VALUES (@a, CURDATE(),'start','SK01P1234',1000,'ocr',NOW()), (@a, CURDATE(),'end','SK01P1234',1100,'ocr',NOW());
  INSERT INTO app_safety_events (driver_id, kind, happened_at, speed, speed_limit, created_at, source) VALUES (@a,'speeding',NOW(),58,40,NOW(),'phone');
  -- A's last full tank 35 days ago at 500 km; the Innova fleet: 5 fills at 10 km/l
  INSERT INTO app_fuel (driver_id, car_number, car_type, day, litres, rate, amount, odometer, photo_path, source, full_tank, created_at)
    VALUES (@a,'SK01P1234','Innova',CURDATE() - INTERVAL 35 DAY,40,90,3600,500,'x','ocr',1,NOW() - INTERVAL 35 DAY);
  INSERT INTO app_fuel (driver_id, car_number, car_type, day, litres, rate, amount, photo_path, source, full_tank, fill_km, fill_litres, km_per_litre, created_at)
    SELECT @b,'WB01X0001','Innova',CURDATE() - INTERVAL 40 DAY,10,90,900,'x','ocr',1,100,10,10.00,NOW() - INTERVAL 40 DAY FROM (SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5) n;"
# B: 8 safe days in a row before today (meter 100 km each), a speeding car-GPS day 10 days ago, nothing today
for i in $(seq 1 8); do mysql -uroot $DB -e "SET @b = (SELECT driver_id FROM driver_details WHERE driver_contact='9800000011');
  INSERT INTO app_checklist (driver_id, day, selfie_at, vehicle_at) VALUES (@b, '$(d -$i)', NOW(), NOW());
  INSERT INTO app_odometer (driver_id, day, kind, car_number, reading, source, created_at) VALUES (@b,'$(d -$i)','start','WB01X0001',$((i*1000)),'ocr',NOW()), (@b,'$(d -$i)','end','WB01X0001',$((i*1000+100)),'ocr',NOW());"; done
mysql -uroot $DB -e "SET @b = (SELECT driver_id FROM driver_details WHERE driver_contact='9800000011');
  INSERT INTO app_checklist (driver_id, day, selfie_at, vehicle_at) VALUES (@b, '$(d -10)', NOW(), NOW());
  INSERT INTO app_odometer (driver_id, day, kind, car_number, reading, source, created_at) VALUES (@b,'$(d -10)','start','WB01X0001',1,'ocr',NOW());
  INSERT INTO app_car_gps_day (car_number, day, driver_id, km, updated_at) VALUES ('WB01X0001','$(d -10)',@b,50,NOW());
  INSERT INTO app_safety_events (driver_id, kind, happened_at, speed, speed_limit, created_at, source) VALUES (@b,'speeding','$(d -10) 10:00:00',70,40,NOW(),'car'), (@b,'speeding','$(d -10) 11:00:00',70,40,NOW(),'phone');
  CREATE TABLE pdf_details (PNR varchar(30), PASSENGER_NAME varchar(200), TRAVEL_DATE varchar(10), DRIVER_CONTACT varchar(20), PASSENGER_NUMBER varchar(20));
  INSERT INTO pdf_details VALUES ('P1','A','$(mdy 0)','8637554387',''),('P2','B','$(mdy 0)','8637554387',''),('P3','C','$(mdy 0)','8637554387',''),('P4','D','$(mdy -60)','8637554387','');
  INSERT INTO rating_comment_details VALUES (1,'P1','5','5','5','5','5','5',''),(2,'P2','4','4','4','4','4','4',''),(3,'P3','2','2','2','2','2','2',''),(4,'P4','5','5','5','5','5','5','');"
printf '<?php\n$mysqli_dbtest = new mysqli("localhost", "t", "t", "%s");\n' $DB > "$ROOT/dbcon.php"
echo "<?php return ['early_access_phones' => ['8637554387', '9800000011'], 'storage_dir' => '$STORE', 'points_start' => '$(d -30)', 'overpass_url' => 'http://127.0.0.1:1/'];" > "$CFG"
python3 -c "
from PIL import Image
Image.new('RGB',(64,48),(200,30,30)).save('$IMG/a.jpg')"
APP_API_CONFIG="$CFG" php -d opcache.revalidate_freq=0 -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
trap 'kill $PID 2>/dev/null; rm -rf "$STORE" "$CFG" "$IMG" "$ROOT/dbcon.php"' EXIT
for i in $(seq 50); do curl -s -o /dev/null http://127.0.0.1:$PORT/health && break; sleep 0.1; done
U=http://127.0.0.1:$PORT
get() { curl -s "$U$1" -H "Authorization: Bearer $2"; }

# A fills a full tank at 1100 km: (1100 - 500) / 50 = 12 km/l; the Innova average becomes (500 + 600) / (50 + 50) = 11
F=$(curl -s -X POST $U/fuel -H "Authorization: Bearer $TA" -F photo=@$IMG/a.jpg -F litres=50 -F rate=90 -F amount=4500 -F odometer=1100 -F source=ocr -F full_tank=1)
expect "$F" '"km_per_litre":12' "fill-to-fill mileage"
P=$(get /points $TA)
expect "$P" '"parts":{"checklist":10,"clean":0,"ratings":1,"fuel":2,"mileage":10,"training":0,"speeding":-5,"long_drive":0}' "A's week: checklist, no clean day (speeding), 5+4-2 stars, receipt, mileage >= model average"
expect "$P" '"points":18' "A's total"
expect "$P" '"streak":0' "speeding today breaks A's streak"
expect "$P" '"mileage":{"car":"SK01P1234","car_type":"Innova","today_km":100,"last_fill":12,"month":12,"model_avg":11}' "mileage card"
expect "$P" '"drivers":2' "leaderboard: only drivers in the app"
expect "$P" '"name":"Tenzin B."' "names as on the Wall"
expect "$(mysql -uroot -N $DB -e "SELECT COUNT(*) FROM app_badges WHERE badge='top3'")" 1 "last week's Top 3 given once (only B had points)"
expect "$(mysql -uroot -N $DB -e "SELECT text FROM app_wall_posts WHERE kind='hq'")" 'Tenzin B. earned the "Top 3 of the week" badge' "big badges announced on the Wall"
Q=$(get /points $TB)
expect "$Q" '"streak":8' "B: 8 safe days; today off doesn't break it; the speeding day 10 days ago does"
expect "$Q" '"badge":"first_week"' "B: 7+ checklists"
expect "$Q" '"badge":"on_a_roll"' "B: 7-day streak"
expect "$(mysql -uroot -N $DB -e "SELECT COUNT(*) FROM app_badges WHERE badge='top3'")" 1 "Top 3 not given twice"
get /points $TB >/dev/null
expect "$(mysql -uroot -N $DB -e "SELECT COUNT(*) FROM app_wall_posts WHERE kind='hq'")" 2 "small badges are not announced, nothing twice (welcome post + Top 3)"
# part fill, then a full tank: litres of both count
curl -s -X POST $U/fuel -H "Authorization: Bearer $TA" -F photo=@$IMG/a.jpg -F litres=10 -F rate=90 -F amount=900 -F odometer=1150 -F full_tank=0 >/dev/null
F=$(curl -s -X POST $U/fuel -H "Authorization: Bearer $TA" -F photo=@$IMG/a.jpg -F litres=20 -F rate=90 -F amount=1800 -F odometer=1400 -F full_tank=1)
expect "$F" '"km_per_litre":10' "(1400 - 1100) / (10 + 20) = 10 km/l"
F=$(curl -s -X POST $U/fuel -H "Authorization: Bearer $TA" -F photo=@$IMG/a.jpg -F litres=2 -F rate=90 -F amount=180 -F odometer=1500 -F full_tank=1)
expect "$F" '"flag":"kmpl_50' "impossible mileage flagged, not counted"

# Item 8e: training — video unlocks the quiz, 80% passes, 10-min wait, points, refreshers, boarding block flag
post() { curl -s -X POST "$U$1" -H "Authorization: Bearer $TA" -H 'Content-Type: application/json' -d "$2"; }
T=$(get /training $TA)
expect "$T" '"due":6,"blocking":false' "6 modules due; not blocking while the flag is off"
expect "$T" '"id":"hill_driving","safety":true' "modules listed"
echo "$T" | grep -q '"answer"' && fail "answers must never reach the app"
expect "$(post /training/quiz '{"module":"hill_driving","answers":[1,2,0,1,2,2,2]}')" VIDEO_FIRST "quiz locked until the video is watched"
expect "$(post /training/video '{"module":"hill_driving","pct":50}')" '"video_pct":50,"video_done":false' "50% watched"
expect "$(post /training/video '{"module":"hill_driving","pct":95}')" '"video_pct":95,"video_done":true' "90%+ unlocks the quiz"
expect "$(post /training/video '{"module":"hill_driving","pct":10}')" '"video_pct":95' "progress never goes back"
Q=$(post /training/quiz '{"module":"hill_driving","answers":[0,0,0,0,0,0,0]}')
expect "$Q" '"passed":false' "wrong answers fail"
expect "$Q" '"results":\[false,false,true,false,false,false,false\]' "each answer marked"
expect "$(post /training/quiz '{"module":"hill_driving","answers":[1,2,0,1,2,2,2]}')" VIDEO_FIRST "a fail means watching the video again"
expect "$(get /training $TA)" '"id":"hill_driving".*"video_pct":0,"video_done":false' "video progress reset after the fail"
post /training/video '{"module":"hill_driving","pct":100}' >/dev/null
expect "$(post /training/quiz '{"module":"hill_driving","answers":[1,2,0,1,2,2,0]}')" '"score":86,"passed":true,.*"points":10' "6 of 7 = 86%: pass on the second try, +10"
post /training/video '{"module":"fatigue_phone","pct":100}' >/dev/null
expect "$(post /training/quiz '{"module":"fatigue_phone","answers":[1,1,2,2,1,1]}')" '"passed":true,.*"points":20' "first-try pass +20"
expect "$(get /points $TA)" '"training":30' "training points in the week"
expect "$(get /training $TA)" '"due":4' "4 modules left"
echo "<?php return ['early_access_phones' => ['8637554387', '9800000011'], 'storage_dir' => '$STORE', 'points_start' => '$(d -30)', 'overpass_url' => 'http://127.0.0.1:1/', 'flags' => ['training_required' => true]];" > "$CFG"
expect "$(get /checklist/today $TA)" '"training":{"due":4,"blocking":false,"today_done":true}' "flag on: a module passed today, boarding open"
mysql -uroot $DB -e "UPDATE app_training SET passed_at = passed_at - INTERVAL 1 DAY"
expect "$(get /checklist/today $TA)" '"training":{"due":4,"blocking":true,"today_done":false}' "next day: one more module before boarding"
mysql -uroot $DB -e "SET @a = (SELECT driver_id FROM driver_details WHERE driver_contact='8637554387');
  INSERT INTO app_safety_events (driver_id, kind, happened_at, created_at, source) VALUES (@a,'speeding',NOW() - INTERVAL 3 DAY,NOW(),'car'),(@a,'speeding',NOW() - INTERVAL 5 DAY,NOW(),'car');
  UPDATE app_training SET passed_at = NOW() - INTERVAL 40 DAY WHERE module IN ('hill_driving','fatigue_phone');
  INSERT INTO app_training (driver_id, module, passed_at) VALUES (@a,'weather_night',NOW()),(@a,'emergencies',NOW())"
T=$(get /training $TA)
expect "$T" '"id":"hill_driving".*"status":"refresher","refresh_reason":"speeding","video_pct":0,"video_done":false' "3 speeding alerts in 30 days: hill driving refresher, video again"
expect "$T" '"due":4' "refreshers count as due (2 refreshers + 2 not started)"
expect "$(get /checklist/today $TA)" '"blocking":false' "refreshers remind, never block (both modules were passed before)"
echo "points http test: all checks passed"
