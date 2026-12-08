-- In-app calling (stage 2): devices to ring, the call log, saved call audio. Run on wizzride_wizzrnb5_dbtest.
-- New tables, plus app_sessions.user_id widened so a customer (user_id = 10-digit phone) fits.
-- Undo: 2026_12_08_012_calls.undo.sql
ALTER TABLE app_sessions MODIFY user_id BIGINT UNSIGNED NOT NULL COMMENT 'driver: driver_details.driver_id; customer: 10-digit phone';

CREATE TABLE IF NOT EXISTS app_call_devices (
  user_type   ENUM('driver','customer') NOT NULL,
  user_id     BIGINT UNSIGNED NOT NULL,
  platform    ENUM('android','ios') NOT NULL,
  fcm_token   VARCHAR(255) NULL,
  voip_token  VARCHAR(200) NULL COMMENT 'iOS PushKit token (rings CallKit)',
  updated_at  DATETIME NOT NULL,
  PRIMARY KEY (user_type, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_calls (
  id             CHAR(32) NOT NULL,
  pnr            VARCHAR(30) NOT NULL,
  driver_id      INT UNSIGNED NOT NULL,
  customer_phone CHAR(10) NOT NULL,
  caller         ENUM('driver','customer') NOT NULL,
  caller_name    VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'shown on the ringing screen (no phone numbers)',
  via            ENUM('app','exotel') NOT NULL DEFAULT 'app',
  state          ENUM('ringing','answered','ended','missed','declined','cancelled','failed') NOT NULL,
  offer_sdp      MEDIUMTEXT NULL,
  answer_sdp     MEDIUMTEXT NULL,
  created_at     DATETIME NOT NULL,
  answered_at    DATETIME NULL,
  ended_at       DATETIME NULL,
  end_reason     VARCHAR(40) NULL,
  duration_s     INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_pnr (pnr),
  KEY idx_driver (driver_id, created_at),
  KEY idx_customer (customer_phone, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_call_audio (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  call_id     CHAR(32) NOT NULL,
  side        ENUM('driver','customer') NOT NULL COMMENT 'whose microphone',
  path        VARCHAR(255) NOT NULL COMMENT 'under the private storage dir, AES-256-GCM encrypted',
  bytes       INT UNSIGNED NOT NULL,
  seconds     INT UNSIGNED NULL,
  uploaded_at DATETIME NOT NULL,
  expires_at  DATETIME NOT NULL COMMENT 'file deleted after this (7 days)',
  flagged     VARCHAR(30) NULL COMMENT 'complaint | sos | low_rating | sample: keep for transcription',
  transcript  MEDIUMTEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_call_side (call_id, side),
  KEY idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
