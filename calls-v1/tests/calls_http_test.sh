#!/usr/bin/env bash
# In-app calling API test against a throwaway MySQL/MariaDB database (never production). No real push, SMS or Exotel.
#   bash calls-v1/tests/calls_http_test.sh /path/to/schema.sql
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; ROOT="$(dirname "$HERE")"; SCHEMA="${1:?pass the structure dump}"
DB=wizzride_wizzrnb5_dbtest; FB=wizzride_wizzrnb5_fullbooking; PORT=8096
TOK=$(printf 'd%.0s' $(seq 64)); VTOK=$(printf 'e%.0s' $(seq 64)); BTOK=$(printf 'b%.0s' $(seq 64)); SMS=$(mktemp); PUSH=$(mktemp); CALLS=$(mktemp); CFG=$(mktemp --suffix=.php); KEYS=$(mktemp -d); STORE=$(mktemp -d)
fail() { echo "FAIL: $*"; exit 1; }

mysql -uroot -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB; DROP DATABASE IF EXISTS $FB; CREATE DATABASE $FB;
  CREATE USER IF NOT EXISTS 't'@'localhost' IDENTIFIED BY 't'; GRANT ALL ON $DB.* TO 't'@'localhost'; GRANT ALL ON $FB.* TO 't'@'localhost';"
for t in driver_details pdf_details user_details; do awk "/CREATE TABLE \`$t\`/,/;\$/" "$SCHEMA" | mysql -uroot $DB; done
awk '/ALTER TABLE `driver_details`/,/;$/' "$SCHEMA" | mysql -uroot $DB
mysql -uroot $DB < "$HERE/migrations/2026_12_03_001_auth.sql"
mysql -uroot $DB < "$HERE/migrations/2026_12_08_012_calls.sql"
mysql -uroot $DB < "$HERE/migrations/2026_12_11_013_call_heartbeat.sql"
D=$(TZ=Asia/Kolkata date +%m/%d/%Y); NOW10=$(TZ=Asia/Kolkata date -d '-10 min' '+%I:%M %p'); LATER=$(TZ=Asia/Kolkata date -d '+3 hour' '+%I:%M %p'); YDAY=$(TZ=Asia/Kolkata date -d '-1 day' +%m/%d/%Y)
mysql -uroot $DB -e "SET SESSION sql_mode='';
  INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status) VALUES ('ASHISH','MITTAL','8637554387','ACTIVE'), ('OTHER','DRIVER','9876543210','ACTIVE');
  INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
    SELECT SHA2('$TOK',256), 'driver', driver_id, 'A', NOW(), NOW(), NOW() + INTERVAL 1 DAY FROM driver_details WHERE driver_contact='8637554387';
  INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
    SELECT SHA2('$VTOK',256), 'driver', driver_id, 'V', NOW(), NOW(), NOW() + INTERVAL 1 DAY FROM driver_details WHERE driver_contact='9876543210';
  INSERT INTO pdf_details (PNR, DEPARTURE_TIME, DRIVER_NAME, DRIVER_CONTACT, PASSENGER_NAME, TRAVEL_DATE, PASSENGER_NUMBER, PASSENGER_ALT_NUMBER, status) VALUES
   ('WS1','$NOW10','ASHISH','8637554387','SONAM LEPCHA','$D','9800000001','9800000002',NULL),
   ('WS2','$LATER','ASHISH','8637554387','LATER ONE','$D','9800000001','',NULL),
   ('WS3','$NOW10','ASHISH','8637554387','NO APP','$D','9800000005','',NULL),
   ('WS4','$NOW10','OTHER','9876543210','OTHER TRIP','$D','9800000001','',NULL),
   ('WS5','$NOW10','ASHISH','8637554387','CANCELLED','$D','9800000001','','CANCELLED'),
   ('WS6','$NOW10','ASHISH','8637554387','OLD TRIP','$YDAY','9800000001','',NULL);
  UPDATE pdf_details SET dropStatusTimestamp = NOW() - INTERVAL 1 DAY WHERE PNR='WS6';
  UPDATE pdf_details SET APPID = 9800000003 WHERE PNR='WS1';
  INSERT INTO user_details (user_ID, user_contact, user_password) VALUES (1, '+919800000001', 'Secret#1');
  INSERT INTO app_sessions (token_hash, user_type, user_id, device_id, created_at, last_used_at, expires_at)
    VALUES (SHA2('$BTOK',256), 'customer', 9800000003, 'B', NOW(), NOW(), NOW() + INTERVAL 1 DAY);"
mysql -uroot $FB -e "CREATE TABLE booking_details (PNR varchar(20), TRAVEL_DATE varchar(20), DEPARTURE_TIME varchar(20), PASSENGER_NAME varchar(100), PASSENGER_NUMBER varchar(20),
  PASSENGER_ALT_NUMBER varchar(20), STATUS varchar(30), drivernumber varchar(20), dropTime varchar(30), APPID bigint);
  INSERT INTO booking_details VALUES ('F1','$(TZ=Asia/Kolkata date +%F)','$NOW10','KARMA','9800000009','+91 98000 00001','ACTIVE','+91 86375 54387',NULL,NULL);"
printf '<?php\n$mysqli_dbtest = new mysqli("localhost", "t", "t", "%s");\n' $DB > "$ROOT/dbcon.php"
printf '<?php\n$c = new mysqli("localhost", "t", "t", "%s");\n' $FB > "$ROOT/dbconfb.php"
echo "<?php return ['early_access_phones' => ['8637554387'], 'early_access_customer_phones' => ['9800000001','9800000003','9800000005'], 'storage_dir' => '$STORE',
  'exotel' => ['caller_id' => 'x'], 'view_only_logins' => ['9876543210' => '8637554387']];" > "$CFG"

APP_API_CONFIG="$CFG" APP_API_SMS_LOG="$SMS" APP_API_PUSH_LOG="$PUSH" APP_API_CALL_LOG="$CALLS" APP_API_KEY_DIR="$KEYS" \
  php -S 127.0.0.1:$PORT -t "$HERE" "$HERE/index.php" >/dev/null 2>&1 & PID=$!
trap 'kill $PID 2>/dev/null; rm -rf "$SMS" "$PUSH" "$CALLS" "$CFG" "$KEYS" "$STORE" "$ROOT/dbcon.php" "$ROOT/dbconfb.php"' EXIT; sleep 1
U=http://127.0.0.1:$PORT
post() { curl -s -X POST "$U$1" -H 'Content-Type: application/json' -d "$2" ${3:+-H "Authorization: Bearer $3"}; }
get() { curl -s "$U$1" ${2:+-H "Authorization: Bearer $2"}; }
expect() { echo "$1" | grep -q -- "$2" || fail "$3 — got: $1"; }
field() { echo "$1" | sed -E "s/.*\"$2\":\"([^\"]*)\".*/\1/"; }
q() { mysql -uroot -N $DB -e "$1"; }

# customer login (server-checked OTP)
expect "$(post /auth/customer/otp '{"phone":"9800000002"}')" NOT_YET_AVAILABLE "customer outside the test group"
expect "$(post /auth/customer/otp '{"phone":"9800000001"}')" '"success":true' "customer OTP sent"
CODE=$(grep -o '^9800000001 [0-9]\{6\}' "$SMS" | tail -1 | cut -d' ' -f2); [ -n "$CODE" ] || fail "customer SMS"
expect "$(post /auth/customer/verify '{"phone":"9800000001","otp":"111111","device_id":"c"}')" WRONG_OTP "wrong customer OTP"
CT=$(field "$(post /auth/customer/verify "{\"phone\":\"9800000001\",\"otp\":\"$CODE\",\"device_id\":\"c\"}")" token)
[ ${#CT} -eq 64 ] || fail "customer token"
expect "$(q "SELECT user_id FROM app_sessions WHERE user_type='customer'")" 9800000001 "10-digit phone fits user_id"
expect "$(get /auth/me "$CT")" UNAUTHENTICATED "customer token is not a driver token"

# customer login with the old app's password (no OTP)
expect "$(post /auth/customer/password '{"phone":"9800000002","password":"x","device_id":"p"}')" NOT_YET_AVAILABLE "password login: only test numbers"
expect "$(post /auth/customer/password '{"phone":"9800000001","password":"secret#1","device_id":"p"}')" WRONG_LOGIN "password is case-sensitive, like the old login"
PT=$(field "$(post /auth/customer/password '{"phone":"9800000001","password":"Secret#1","device_id":"p"}')" token)
[ ${#PT} -eq 64 ] || fail "password login token"
q "UPDATE app_otp SET attempts = 10, day = CURDATE() WHERE phone = '9800000001'"
expect "$(post /auth/customer/password '{"phone":"9800000001","password":"Secret#1","device_id":"p"}')" TOO_MANY_ATTEMPTS "10 wrong tries a day"
q "UPDATE app_otp SET attempts = 0 WHERE phone = '9800000001'"
CT=$(field "$(post /auth/customer/password '{"phone":"9800000001","password":"Secret#1","device_id":"c"}')" token) # this phone's session from here on

# devices + ICE
expect "$(post /calls/device '{"platform":"pc","fcm_token":"x"}' "$CT")" INVALID_INPUT "bad platform"
expect "$(post /calls/device '{"platform":"ios","voip_token":"abc","fcm_token":"f"}' "$CT")" registered "customer phone registered"
expect "$(post /calls/device '{"platform":"android","fcm_token":"drv"}' "$TOK")" registered "driver phone registered"
expect "$(get /calls/ice "$CT")" 'stun:stun.cloudflare.com' "STUN without TURN key"
expect "$(get /calls/ice)" UNAUTHENTICATED "ICE needs login"

# view-only test logins can look but never ring, answer or register a phone
expect "$(get /calls/ice "$VTOK")" 'stun:' "view-only gets ICE"
expect "$(post /calls/device '{"platform":"android","fcm_token":"v"}' "$VTOK")" VIEW_ONLY "view-only can't register a phone"
expect "$(post /calls/start '{"pnr":"WS4","sdp":"o"}' "$VTOK")" VIEW_ONLY "view-only can't call"
expect "$(post /calls/fallback '{"pnr":"WS4"}' "$VTOK")" VIEW_ONLY "view-only can't Exotel"

# window and ownership
expect "$(post /calls/start '{"pnr":"WS2","sdp":"o"}' "$TOK")" TOO_EARLY "before 90 min"
expect "$(post /calls/start '{"pnr":"WS5","sdp":"o"}' "$TOK")" NO_TRIP "cancelled booking"
expect "$(post /calls/start '{"pnr":"WS6","sdp":"o"}' "$TOK")" TRIP_OVER "30 min after drop"
expect "$(post /calls/start '{"pnr":"WS4","sdp":"o"}' "$TOK")" NOT_YOUR_TRIP "driver: someone else's trip"
expect "$(post /calls/start '{"pnr":"WS3","sdp":"o"}' "$CT")" NOT_YOUR_TRIP "customer: someone else's booking"
expect "$(post /calls/start '{"pnr":"WS1"}' "$TOK")" INVALID_INPUT "offer required"

# driver calls customer, answered, audio, hang up
R=$(post /calls/start '{"pnr":"WS1","sdp":"OFFER-1"}' "$TOK"); expect "$R" call_id "driver starts a call"; ID=$(field "$R" call_id)
expect "$(cat "$PUSH")" "customer 9800000001 incoming_call $ID" "customer phone rings"
expect "$(get /calls/$ID "$TOK")" '"reached":false' "caller: other phone not reached yet"
ACK=$(APP_API_CONFIG="$CFG" APP_API_KEY_DIR="$KEYS" php -r "require '$HERE/src/Core.php'; require '$HERE/src/Calls.php'; echo app_call_ring_key('$ID');")
expect "$(post /calls/$ID/ringing '{"ack":"wrong"}')" NOT_FOUND "ring ack needs the key from the push"
expect "$(post /calls/$ID/ringing "{\"ack\":\"$ACK\"}")" '"state":"ringing"' "callee phone acks the ring (no login)"
expect "$(get /calls/$ID "$TOK")" '"reached":true' "caller: other phone is ringing"
R=$(get /calls/$ID "$CT"); expect "$R" 'OFFER-1' "callee gets the offer"; expect "$R" '"caller_name":"Captain Ashish"' "name, no number"
echo "$R" | grep -q 98000 && fail "phone number leaked"
expect "$(get /calls/$ID "$TOK")" '"state":"ringing"' "caller sees ringing"
expect "$(post /calls/$ID/answer '{"sdp":"x"}' "$TOK")" INVALID_INPUT "caller can't answer"
expect "$(post /calls/$ID/answer '{"sdp":"ANSWER-1"}' "$CT")" answered "callee answers"
expect "$(get /calls/$ID "$TOK")" 'ANSWER-1' "caller gets the answer"
printf 'PLAIN-AUDIO-MARKER' > "$STORE/a.m4a"
expect "$(curl -s -X POST "$U/calls/$ID/audio" -H "Authorization: Bearer $CT" -F audio=@"$STORE/a.m4a" -F seconds=12)" '"keep_days":7' "audio saved"
F=$(q "SELECT path FROM app_call_audio WHERE call_id='$ID' AND side='customer'"); [ -f "$STORE/$F" ] || fail "audio file on disk"
grep -q PLAIN-AUDIO-MARKER "$STORE/$F" && fail "audio stored in plain"
expect "$(APP_API_CONFIG="$CFG" APP_API_KEY_DIR="$KEYS" php -r "require '$HERE/src/Core.php'; require '$HERE/src/Calls.php'; echo app_call_audio_decrypt('$F');")" PLAIN-AUDIO-MARKER "audio decrypts"
expect "$(post /calls/$ID/end '{"reason":"hangup"}' "$TOK")" '"state":"ended"' "hang up"
expect "$(tail -1 "$PUSH")" "customer 9800000001 call_ended $ID" "other phone told"
expect "$(post /calls/$ID/end '{}' "$CT")" '"state":"ended"' "ending twice is fine"
expect "$(q "SELECT duration_s IS NOT NULL FROM app_calls WHERE id='$ID'")" 1 "duration logged"

# customer calls captain (WizzBlack booking, alt number), nobody answers → missed
R=$(post /calls/start '{"pnr":"F1","sdp":"OFFER-2"}' "$CT"); expect "$R" call_id "customer calls (WizzBlack)"; ID2=$(field "$R" call_id)
DID=$(q "SELECT driver_id FROM driver_details WHERE driver_contact='8637554387'")
expect "$(tail -1 "$PUSH")" "driver $DID incoming_call $ID2" "captain phone rings"
expect "$(get /calls/$ID2 "$TOK")" '"caller_name":"Karma"' "captain sees passenger name"
q "UPDATE app_calls SET created_at = NOW() - INTERVAL 60 SECOND WHERE id='$ID2'"
expect "$(get /calls/$ID2 "$CT")" '"state":"missed"' "unanswered → missed"
expect "$(post /calls/$ID2/answer '{"sdp":"late"}' "$TOK")" CALL_OVER "can't answer a missed call"
expect "$(curl -s -X POST "$U/calls/$ID2/audio" -H "Authorization: Bearer $CT" -F audio=@"$STORE/a.m4a")" NOT_ANSWERED "no audio for unanswered call"

# the person who booked (not travelling) can call the captain; the captain can try the alternate number or the booker
R=$(post /calls/start '{"pnr":"WS1","sdp":"OFFER-B"}' "$BTOK"); expect "$R" call_id "booker calls the captain"; IDB=$(field "$R" call_id)
expect "$(get /calls/$IDB "$TOK")" '"caller_name":"Booked for Sonam Lepcha"' "captain sees it is the booker"
post /calls/$IDB/end '{}' "$BTOK" >/dev/null
expect "$(post /calls/start '{"pnr":"WS1","sdp":"o","to":"boss"}' "$TOK")" INVALID_INPUT "unknown number to call"
expect "$(post /calls/start '{"pnr":"WS3","sdp":"o","to":"alt"}' "$TOK")" NO_NUMBER "no alternate number"
R=$(post /calls/start '{"pnr":"WS1","sdp":"OFFER-M"}' "$TOK"); IDM=$(field "$R" call_id)
q "UPDATE app_calls SET created_at = NOW() - INTERVAL 60 SECOND WHERE id='$IDM'"
expect "$(get /calls/$IDM "$TOK")" '"can_try":\["alt","booker"\]' "after no answer the captain can try alt + booker"
expect "$(get /calls/$IDM "$CT")" '"state":"missed"' "traveller sees missed"
echo "$(get /calls/$IDM "$CT")" | grep -q can_try && fail "only the captain gets other numbers"
expect "$(post /calls/start '{"pnr":"WS1","sdp":"o","to":"alt"}' "$TOK")" CALLEE_OFFLINE "alternate number has no app"
expect "$(post /calls/fallback '{"pnr":"WS1","to":"alt"}' "$TOK")" '"calling":true' "Exotel to the alternate number"
expect "$(tail -1 "$CALLS")" "8637554387 9800000002" "Exotel rang the alternate number"
expect "$(post /calls/device '{"platform":"android","fcm_token":"bk"}' "$BTOK")" registered "booker phone registered"
R=$(post /calls/start '{"pnr":"WS1","sdp":"o","to":"booker"}' "$TOK"); expect "$R" call_id "captain calls the booker"
expect "$(tail -1 "$PUSH")" "customer 9800000003 incoming_call $(field "$R" call_id)" "booker's phone rings"
post /calls/$(field "$R" call_id)/end '{}' "$TOK" >/dev/null

# a connected call whose other phone went silent (end request lost) is ended by the server
R=$(post /calls/start '{"pnr":"WS1","sdp":"o"}' "$TOK"); IDH=$(field "$R" call_id)
post /calls/$IDH/answer '{"sdp":"a"}' "$CT" >/dev/null
expect "$(get /calls/$IDH "$TOK")" '"state":"answered"' "both phones checking in: call stays up"
q "UPDATE app_calls SET customer_seen_at = NOW() - INTERVAL 30 SECOND WHERE id='$IDH'"
expect "$(get /calls/$IDH "$TOK")" '"state":"failed"' "customer silent 30 s: captain's next check ends the call"
expect "$(q "SELECT end_reason FROM app_calls WHERE id='$IDH'")" lost "logged as lost"

# decline, offline, fallback, strangers
ID3=$(field "$(post /calls/start '{"pnr":"WS1","sdp":"o"}' "$TOK")" call_id)
expect "$(post /calls/$ID3/end '{}' "$CT")" '"state":"declined"' "callee declines"
expect "$(post /calls/start '{"pnr":"WS3","sdp":"o"}' "$TOK")" CALLEE_OFFLINE "passenger without the app"
expect "$(q "SELECT state FROM app_calls WHERE pnr='WS3'")" failed "offline call logged"
expect "$(post /calls/fallback '{"pnr":"WS3"}' "$TOK")" '"calling":true' "Exotel fallback"
expect "$(cat "$CALLS")" "8637554387 9800000005" "Exotel rings captain then passenger"
expect "$(get /calls/0123456789abcdef0123456789abcdef "$CT")" NOT_FOUND "unknown call"
q "INSERT INTO app_calls (id, pnr, driver_id, customer_phone, caller, state, created_at) VALUES ('ffffffffffffffffffffffffffffffff','WS4',999,'9800000007','driver','answered',NOW())"
expect "$(get /calls/ffffffffffffffffffffffffffffffff "$CT")" NOT_FOUND "someone else's call"

# 7-day deletion
q "UPDATE app_call_audio SET expires_at = NOW() - INTERVAL 1 MINUTE"
get /calls/$ID "$CT" >/dev/null
[ -f "$STORE/$F" ] && fail "expired audio file deleted"
expect "$(q 'SELECT COUNT(*) FROM app_call_audio')" 0 "expired audio row deleted"

expect "$(post /auth/logout '{}' "$CT")" logged_out "customer logout"
expect "$(q "SELECT COUNT(*) FROM app_call_devices WHERE user_type='customer' AND user_id=9800000001")" 0 "logout stops this phone ringing"
mysql -uroot $DB < "$HERE/migrations/2026_12_11_013_call_heartbeat.undo.sql"
mysql -uroot $DB < "$HERE/migrations/2026_12_08_012_calls.undo.sql"
expect "$(q "SHOW TABLES LIKE 'app_call%'" | wc -l)" 0 "undo removes call tables"
expect "$(q "SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='app_sessions' AND COLUMN_NAME='user_id'")" int "undo restores user_id"
echo "calls http test: all checks passed"
