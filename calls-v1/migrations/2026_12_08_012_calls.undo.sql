-- Undo of 2026_12_08_012_calls.sql (run on wizzride_wizzrnb5_dbtest).
-- Delete saved audio files first: <storage_dir>/call_audio/ (the table only lists them).
DROP TABLE IF EXISTS app_call_audio;
DROP TABLE IF EXISTS app_calls;
DROP TABLE IF EXISTS app_call_devices;
DELETE FROM app_sessions WHERE user_type = 'customer';
ALTER TABLE app_sessions MODIFY user_id INT UNSIGNED NOT NULL;
