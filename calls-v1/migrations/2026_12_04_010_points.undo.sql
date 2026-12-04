-- Undo of 2026_12_04_010_points.sql (run on wizzride_wizzrnb5_dbtest).
ALTER TABLE app_fuel DROP COLUMN IF EXISTS km_per_litre, DROP COLUMN IF EXISTS fill_litres, DROP COLUMN IF EXISTS fill_km,
  DROP COLUMN IF EXISTS car_type, DROP COLUMN IF EXISTS full_tank;
DROP TABLE IF EXISTS app_badges;
