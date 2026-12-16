-- Late pickup alarm (16 Dec): riders still waiting 15+ min after their pickup time, alerted to the team once.
-- Run on wizzride_wizzrnb5_dbtest. Only a new table. Undo: 2026_12_16_015_late_pickups.undo.sql
CREATE TABLE IF NOT EXISTS app_late_pickups (
  day          DATE NOT NULL,
  pnr          VARCHAR(30) NOT NULL,
  driver_id    INT UNSIGNED NOT NULL,
  trip_type    VARCHAR(20) NOT NULL COMMENT 'wizzshare | wizzblack',
  pickup_at    DATETIME NOT NULL COMMENT 'booked pickup time',
  alerted_at   DATETIME NOT NULL COMMENT 'team emailed',
  minutes_late SMALLINT UNSIGNED NOT NULL COMMENT 'at the alert',
  boarded_at   DATETIME NULL COMMENT 'when the captain finally boarded the rider',
  PRIMARY KEY (day, pnr),
  KEY idx_driver (driver_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
