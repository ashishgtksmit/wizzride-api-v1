-- In-app calls: when each phone last checked in on a call, so a connected call whose other phone went silent
-- (lost network, app killed, end request lost) is ended by the server. Run on wizzride_wizzrnb5_dbtest.
-- Undo: 2026_12_11_013_call_heartbeat.undo.sql
ALTER TABLE app_calls
  ADD COLUMN driver_seen_at DATETIME NULL AFTER duration_s,
  ADD COLUMN customer_seen_at DATETIME NULL AFTER driver_seen_at;
