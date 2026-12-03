-- calls-v1 · migration 001 · login (OTP + sessions)
-- Run in phpMyAdmin on wizzride_wizzrnb5_dbtest. Additive only: creates two new tables.
-- Take a database backup first. Undo: 2026_12_03_001_auth.undo.sql

-- Server-side OTPs for the new apps. Separate from the old otp_store on purpose
-- (the old signup/otpcall page returns codes from otp_store to the caller).
CREATE TABLE IF NOT EXISTS app_otp (
  phone        VARCHAR(10)       NOT NULL,
  code_hash    VARCHAR(255)      NOT NULL,                -- password_hash of the code; '' once used
  expires_at   DATETIME          NOT NULL,
  attempts     TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  last_sent_at DATETIME          NOT NULL,
  day          DATE              NOT NULL,
  sent_today   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Login tokens (only a SHA-256 of each token is stored).
CREATE TABLE IF NOT EXISTS app_sessions (
  token_hash   CHAR(64)     NOT NULL,
  user_type    VARCHAR(16)  NOT NULL,                     -- 'driver' (customers later)
  user_id      INT UNSIGNED NOT NULL,                     -- driver_details.driver_id
  device_id    VARCHAR(64)  NOT NULL,
  created_at   DATETIME     NOT NULL,
  last_used_at DATETIME     NOT NULL,
  expires_at   DATETIME     NOT NULL,
  revoked_at   DATETIME     NULL,
  PRIMARY KEY (token_hash),
  KEY idx_user (user_type, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
