-- Item 5: daily start checklist (selfie + vehicle check) and odometer readings for the new driver app.
-- New tables only; nothing old is changed. Undo: 2026_12_03_004_checklist.undo.sql
-- Photos are files under captain-v1/storage/ (not web-reachable); only their paths are stored here.

CREATE TABLE IF NOT EXISTS app_checklist (
  driver_id      INT UNSIGNED NOT NULL,
  day            DATE NOT NULL,
  car_number     VARCHAR(20) NULL,
  selfie_path    VARCHAR(255) NULL,
  selfie_at      DATETIME NULL,
  vehicle_photos TEXT NULL COMMENT 'JSON {front,back,left,right: path}',
  vehicle_items  TEXT NULL COMMENT 'JSON {item: true|false}',
  vehicle_at     DATETIME NULL,
  skip_reason    VARCHAR(40) NULL COMMENT 'camera = the 1-a-week camera pass',
  skipped_at     DATETIME NULL,
  PRIMARY KEY (driver_id, day),
  KEY idx_skip (driver_id, skipped_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_odometer (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  driver_id   INT UNSIGNED NOT NULL,
  day         DATE NOT NULL,
  kind        VARCHAR(5) NOT NULL COMMENT 'start | end',
  car_number  VARCHAR(20) NULL,
  reading     INT UNSIGNED NOT NULL COMMENT 'km',
  photo_path  VARCHAR(255) NULL,
  source      VARCHAR(10) NOT NULL COMMENT 'ocr = read by the phone, manual = typed',
  ocr_text    VARCHAR(100) NULL,
  lat         DECIMAL(10,7) NULL,
  lng         DECIMAL(10,7) NULL,
  flag        VARCHAR(60) NULL COMMENT 'set when the reading looks wrong; never blocks the driver',
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_driver_day_kind (driver_id, day, kind),
  KEY idx_car (car_number, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
