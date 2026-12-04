-- Item 7: the new captains' Wall (starts fresh; the old Wall_Posts table is left as it is).
-- Run on wizzride_wizzrnb5_dbtest. Only new tables. Undo: 2026_12_04_006_wall.undo.sql
CREATE TABLE IF NOT EXISTS app_wall_posts (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  driver_id   INT UNSIGNED NOT NULL COMMENT '0 = Wizzride HQ',
  kind        VARCHAR(10) NOT NULL COMMENT 'post | alert (road alert, expires) | hq',
  text        VARCHAR(500) NOT NULL,
  pinned      TINYINT(1) NOT NULL DEFAULT 0,
  status      VARCHAR(10) NOT NULL DEFAULT 'live' COMMENT 'live | hidden (2 reports, waiting for a decision) | removed',
  created_at  DATETIME NOT NULL,
  expires_at  DATETIME NULL,
  PRIMARY KEY (id),
  KEY wall_feed (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_wall_likes (
  post_id    INT UNSIGNED NOT NULL,
  driver_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (post_id, driver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_wall_reports (
  post_id     INT UNSIGNED NOT NULL,
  driver_id   INT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (post_id, driver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO app_wall_posts (driver_id, kind, text, pinned, created_at)
SELECT 0, 'hq', 'Welcome to the new Captains'' Wall! Share road alerts, tips and good news with every Wizzride captain. Be kind, be safe.', 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM app_wall_posts WHERE kind = 'hq');
