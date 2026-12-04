-- Undo of 2026_12_04_009_car_gps.sql (run on wizzride_wizzrnb5_dbtest).
ALTER TABLE app_checklist DROP COLUMN IF EXISTS far_from_car;
ALTER TABLE app_safety_events DROP COLUMN IF EXISTS car_number, DROP COLUMN IF EXISTS source;
DROP TABLE IF EXISTS app_car_gps_day;
