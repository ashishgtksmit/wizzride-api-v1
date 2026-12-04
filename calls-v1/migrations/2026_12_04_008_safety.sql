-- Item 8c: safety alerts the phone raised (speeding, 4 h without a break), for the weekly digest.
-- Run on wizzride_wizzrnb5_dbtest. Only a new table. Undo: 2026_12_04_008_safety.undo.sql
CREATE TABLE IF NOT EXISTS app_safety_events (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  driver_id    INT UNSIGNED NOT NULL,
  kind         VARCHAR(20) NOT NULL COMMENT 'speeding | long_drive',
  happened_at  DATETIME NOT NULL COMMENT 'when the phone saw it (may arrive later when offline)',
  speed        DECIMAL(5,1) NULL COMMENT 'km/h',
  speed_limit  DECIMAL(5,1) NULL COMMENT 'km/h',
  lat          DECIMAL(9,6) NULL,
  lng          DECIMAL(9,6) NULL,
  minutes      DECIMAL(6,1) NULL COMMENT 'long_drive: minutes driven without a break',
  created_at   DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY safety_driver (driver_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
