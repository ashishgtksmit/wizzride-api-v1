# Deploying calls-v1 and captain-v1

Claude prepares everything locally in `ashish_codes/app/api/`. Ashish only runs the SQL files and uploads the
files listed below (SFTP, into `public_html/app/api/`, same folder structure). Nothing in the old API is edited.

## Upload 1 — items 1 + 2 (foundation + driver login)

**SQL** — phpMyAdmin → `wizzride_wizzrnb5_dbtest` → Export a backup first → then SQL tab, run in this order:

1. `calls-v1/migrations/2026_12_03_001_auth.sql` — creates tables `app_otp`, `app_sessions`
2. `calls-v1/migrations/2026_12_03_002_early_access_driver.sql` — adds driver 8637554387 if missing

(Undo files sit next to each one.)

**Files to upload**

    calls-v1/.htaccess
    calls-v1/index.php
    calls-v1/src/Core.php
    calls-v1/src/Auth.php
    calls-v1/config/local.production.php     ← already filled in (Exotel keys, early access)
    captain-v1/.htaccess
    captain-v1/index.php

Don't upload `tests/`, `docs/`, `migrations/`, `.gitignore` or `config/local.example.php`.

After uploading, tell Claude. Claude runs the checks (health pages, OTP to 8637554387, login).

## Upload 2 — item 4 (trips + passengers)

**SQL** — none.

**Files to upload**

    calls-v1/src/Auth.php                    ← logout fix (if not uploaded yet)
    calls-v1/config/local.production.php     ← now has the ExoPhone for masked calls
    captain-v1/index.php
    captain-v1/src/Trips.php

Don't upload `captain-v1/tests/`.

## Upload 3 — item 4b (WizzBlack + sightseeing trips) and the ExoPhone

**SQL** — none.

**Files to upload**

    calls-v1/src/Core.php
    calls-v1/config/local.production.php     ← now has the ExoPhone 08069451660
    captain-v1/src/Trips.php

## Upload 4 — item 5 (start checklist + odometer)

**SQL** (take a DB backup first)

    calls-v1/migrations/2026_12_03_004_checklist.sql      (undo: 2026_12_03_004_checklist.undo.sql)

**Files to upload**

    captain-v1/index.php
    captain-v1/src/Trips.php
    captain-v1/src/Checklist.php
    captain-v1/storage/.htaccess        ← new folder; photos are saved here (the server needs write access)

## Local tests (Claude)

    php calls-v1/tests/run.php
    bash calls-v1/tests/auth_http_test.sh <structure dump .sql>   # throwaway local MariaDB only
    bash captain-v1/tests/trips_http_test.sh <structure dump .sql>  # fake old API, throwaway DB
    bash captain-v1/tests/checklist_http_test.sh <structure dump .sql>

## Upload 5 — selfie face match (item 5b)

Do Upload 4 first if it is not done yet. Take a DB backup, then:

1. SQL: `calls-v1/migrations/2026_12_03_005_face.sql` (undo: `2026_12_03_005_face.undo.sql`)
2. File: `captain-v1/src/Checklist.php`

Run the SQL **before** uploading the file (the new code reads `app_face`).
Optional config (`local.production.php`): `'face_threshold' => 0.40`, `'face_alert_email' => '...'`.

## Upload 6 — view-only test login (no SQL)

Lets Ashish open a real driver's app (Kumar B, 9679611640) with the OTP sent to 8637554387.
That login can only look: board, drop, no-show, call, selfie, vehicle check and odometer answer VIEW_ONLY.
Files: `calls-v1/src/Auth.php`, `calls-v1/config/local.production.php`, `captain-v1/index.php`.
Remove the number from `view_only_logins` in the config to switch it off.

## Upload 7 — selfie compared by AWS Rekognition (no SQL)

Files: `captain-v1/index.php`, `captain-v1/src/Aws.php` (new), `captain-v1/src/Checklist.php`,
`calls-v1/config/local.production.php` (after the AWS keys are added to its `aws` section).
Until the keys are there, selfies are saved as "unchecked" (the driver is never blocked).
Config: `aws` => ['key', 'secret', 'region' => 'ap-south-1']; `face_similarity` (default 90, 0–100).
Check after upload: `GET /face/check` (logged in) → `{"aws":"ok"}` means AWS accepts the key.

## Upload 9 — profile, documents, ratings, leave, SOS (item 6, no SQL)

Files: `captain-v1/index.php`, `captain-v1/src/Profile.php` (new).
Endpoints: `GET /me`, `GET /me/ratings`, `GET /leave`, `POST /leave` (through the old `applydriverleave` page),
`POST /sos` (urgent email via the old `sendemail` page to customersupport@ + cc attentionmail@, with a map link).

## Upload 10 — the Wall (item 7)

1. SQL on `wizzride_wizzrnb5_dbtest`: `calls-v1/migrations/2026_12_04_006_wall.sql` (undo: `2026_12_04_006_wall.undo.sql`). Run it before the files.
2. Files: `captain-v1/index.php`, `captain-v1/src/Wall.php` (new), `calls-v1/config/local.production.php` (now has `wall_secret` + `wall_moderator_email`).

## Upload 11 — short decimals + emergency contact fix (no SQL)

Files: `calls-v1/src/Core.php` (ratings print as 4.7, not 4.7000000000000002), `captain-v1/src/Profile.php`.

## Upload 12 — fuel log + daily mileage (item 8a)

1. SQL on `wizzride_wizzrnb5_dbtest`: `calls-v1/migrations/2026_12_04_007_fuel.sql` (undo: `2026_12_04_007_fuel.undo.sql`). Run it before the files.
2. Files: `captain-v1/index.php`, `captain-v1/src/Fuel.php` (new), `captain-v1/src/Checklist.php`.
3. Fills also update `daily_vehicle_mileage` for owner 136 cars (config `mileage_owner_id`), like the old app.

## Upload 13 + 14 — safety alerts + car GPS (WheelsEye) (item 8c) — do them together

1. SQL on `wizzride_wizzrnb5_dbtest`, in this order: `calls-v1/migrations/2026_12_04_008_safety.sql`, then `2026_12_04_009_car_gps.sql`
   (undo in reverse: `009_car_gps.undo.sql`, then `008_safety.undo.sql`). Run them before the files.
2. Files: `captain-v1/index.php`, `captain-v1/src/Safety.php` (new), `captain-v1/src/Gps.php` (new), `captain-v1/src/Checklist.php`,
   `captain-v1/bin/car_gps.php` (new folder `bin`), `calls-v1/config/local.production.php` (now has `wheelseye_url`).
3. cPanel → Cron Jobs → Common Settings "Once Per Minute (* * * * *)", Command:
   `/opt/cpanel/ea-php84/root/usr/bin/php /home/wizzride/public_html/app/api/captain-v1/bin/car_gps.php >/dev/null 2>&1`
   (if cPanel says that php path doesn't exist, use `/usr/local/bin/php` instead).
4. The first `GET /safety/limits` (or the first cron run) fetches OpenStreetMap speed limits from Overpass (up to 2 min) and keeps
   them in `captain-v1/storage/osm_speed_limits_v2.json` for 30 days.
5. Optional config (`calls-v1/config/local.production.php`): `speed_zones` = [['name' => 'MG Marg', 'lat' => 27.3289, 'lng' => 88.6122,
   'radius_m' => 200, 'limit' => 20]] to correct a limit; `hill_areas` = [[south, west, north, east], ...]; `speed_default_hill` (40),
   `speed_default_plain` (60), `speed_over_by` (5), `drive_hours` (4), `break_minutes` (15), `far_from_car_m` (300), `gps_km_tolerance` (0.25).

## Upload 15 — points, streak, badges, leaderboard, mileage (item 8d)

1. SQL on `wizzride_wizzrnb5_dbtest`: `calls-v1/migrations/2026_12_04_010_points.sql` (undo: `2026_12_04_010_points.undo.sql`). Run it before the files.
2. Files: `captain-v1/index.php`, `captain-v1/src/Points.php` (new), `captain-v1/src/Fuel.php`.
3. On launch day set `points_start` (e.g. `'2027-01-15'`) in `calls-v1/config/local.production.php` so everyone starts at 0; until then it counts from 2026-12-04 (test accounts only).

## Upload 16 — training (item 8e)

1. SQL on `wizzride_wizzrnb5_dbtest`: `calls-v1/migrations/2026_12_04_011_training.sql` (undo: `2026_12_04_011_training.undo.sql`). Run it before the files.
2. Files: `captain-v1/index.php`, `captain-v1/src/Training.php` (new), `captain-v1/content/training.php` (new folder `content`), `captain-v1/src/Points.php`, `captain-v1/src/Trips.php`, `captain-v1/src/Checklist.php`.
3. Videos (later, after the scripts are approved): upload to `app/api/captain-media/training/` (e.g. `hill_driving_en.mp4`); config `training_video_base` defaults to `https://www.wizzride.com/app/api/captain-media/training`.
4. Keep `flags.training_required` off (default) until all safety videos are live; then set `'flags' => [..., 'training_required' => true]` so unpassed safety modules block boarding.
