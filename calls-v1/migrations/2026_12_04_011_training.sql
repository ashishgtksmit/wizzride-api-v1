-- Item 8e: training progress per driver and module. Run on wizzride_wizzrnb5_dbtest. Only a new table.
-- Undo: 2026_12_04_011_training.undo.sql
CREATE TABLE IF NOT EXISTS app_training (
  driver_id       INT UNSIGNED NOT NULL,
  module          VARCHAR(30) NOT NULL COMMENT 'id in captain-v1/content/training.php',
  video_pct       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  video_done_at   DATETIME NULL COMMENT 'reached 90% (unlocks the quiz)',
  attempts        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_attempt_at DATETIME NULL,
  last_score      TINYINT UNSIGNED NULL COMMENT 'percent',
  passed_at       DATETIME NULL COMMENT 'latest pass (a refresher pass replaces it)',
  first_try       TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the latest pass was the first try (+20 points, else +10)',
  refresh_due_at  DATETIME NULL COMMENT 'refresher given; done again when passed_at is later',
  refresh_reason  VARCHAR(40) NULL COMMENT 'speeding | low_ratings',
  PRIMARY KEY (driver_id, module)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
