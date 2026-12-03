-- Undo for migration 001. Removes only the two new tables (everyone using the new app is logged out).
DROP TABLE IF EXISTS app_sessions;
DROP TABLE IF EXISTS app_otp;
