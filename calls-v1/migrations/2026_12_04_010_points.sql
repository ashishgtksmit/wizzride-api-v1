-- Item 8d: badges, and fill-to-fill mileage on fuel entries. Run on wizzride_wizzrnb5_dbtest, AFTER 007_fuel.sql.
-- Points themselves are worked out from existing tables (nothing stored). Only new table/columns.
-- Undo: 2026_12_04_010_points.undo.sql
CREATE TABLE IF NOT EXISTS app_badges (
  driver_id  INT UNSIGNED NOT NULL,
  badge      VARCHAR(30) NOT NULL COMMENT 'first_week | on_a_roll | iron_streak | safe_hands | crowd_favourite | fuel_keeper | road_guardian | top3',
  period     VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'top3: the Monday of that week; others empty (earned once)',
  earned_at  DATETIME NOT NULL,
  PRIMARY KEY (driver_id, badge, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE app_fuel
  ADD COLUMN IF NOT EXISTS full_tank TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS car_type VARCHAR(40) NULL COMMENT 'car model, for the model average',
  ADD COLUMN IF NOT EXISTS fill_km DECIMAL(8,1) NULL COMMENT 'meter km since the last full tank',
  ADD COLUMN IF NOT EXISTS fill_litres DECIMAL(8,2) NULL COMMENT 'litres put in since the last full tank, this fill included',
  ADD COLUMN IF NOT EXISTS km_per_litre DECIMAL(5,2) NULL;
