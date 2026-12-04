-- Item 8c+: car GPS (WheelsEye). Run on wizzride_wizzrnb5_dbtest, AFTER 008_safety.sql.
-- One row per car per day (no track history), plus where an alert came from and "phone far from the car" flags.
-- Only new tables/columns. Undo: 2026_12_04_009_car_gps.undo.sql
CREATE TABLE IF NOT EXISTS app_car_gps_day (
  car_number       VARCHAR(20) NOT NULL COMMENT 'plate without spaces, e.g. SK01Z1141',
  day              DATE NOT NULL,
  driver_id        INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'from car_details; 0 = no active driver',
  km               DECIMAL(8,2) NOT NULL DEFAULT 0 COMMENT 'GPS km today (straight lines between readings: under-counts hairpins)',
  last_lat         DECIMAL(9,6) NULL,
  last_lng         DECIMAL(9,6) NULL,
  last_at          DATETIME NULL,
  last_speed       DECIMAL(5,1) NULL,
  ignition         TINYINT(1) NOT NULL DEFAULT 0,
  drive_start      DATETIME NULL COMMENT 'start of driving since the last 15-min break',
  last_moving      DATETIME NULL,
  over_count       TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'readings in a row over the limit',
  last_speeding    DATETIME NULL,
  speeding_count   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  long_drive_at    DATETIME NULL,
  long_drive_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at       DATETIME NOT NULL,
  PRIMARY KEY (car_number, day),
  KEY gps_driver (driver_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE app_safety_events
  ADD COLUMN IF NOT EXISTS source VARCHAR(10) NOT NULL DEFAULT 'phone' COMMENT 'phone | car',
  ADD COLUMN IF NOT EXISTS car_number VARCHAR(20) NULL;

ALTER TABLE app_checklist
  ADD COLUMN IF NOT EXISTS far_from_car VARCHAR(60) NULL COMMENT 'e.g. selfie 850m, vehicle 1200m: phone far from the car (flag only)';
