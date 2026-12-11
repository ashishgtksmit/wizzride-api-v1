-- Undo of 2026_12_11_013_call_heartbeat.sql (run on wizzride_wizzrnb5_dbtest).
ALTER TABLE app_calls DROP COLUMN customer_seen_at, DROP COLUMN driver_seen_at;
