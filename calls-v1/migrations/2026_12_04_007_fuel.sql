-- Item 8a: fuel log. Every receipt the driver photographs; the day's totals also go into the existing
-- daily_vehicle_mileage (company cars only, like the office screen). Run on wizzride_wizzrnb5_dbtest.
-- Only a new table. Undo: 2026_12_04_007_fuel.undo.sql
CREATE TABLE IF NOT EXISTS app_fuel (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  driver_id   INT UNSIGNED NOT NULL,
  car_number  VARCHAR(20) NOT NULL,
  day         DATE NOT NULL,
  litres      DECIMAL(8,2) NOT NULL,
  rate        DECIMAL(8,2) NOT NULL,
  amount      DECIMAL(10,2) NOT NULL,
  odometer    INT UNSIGNED NULL,
  photo_path  VARCHAR(255) NOT NULL,
  source      VARCHAR(10) NOT NULL COMMENT 'ocr | manual',
  ocr_text    TEXT NULL,
  flag        VARCHAR(40) NULL COMMENT 'set when the numbers look odd; the team sees it in the digest',
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY fuel_car_day (car_number, day),
  KEY fuel_driver (driver_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
