-- Item 5b: face match for the daily selfie. The phone turns each face into a list of 128 numbers
-- (an "embedding"); the server compares them. Only new tables/columns; undo: 2026_12_03_005_face.undo.sql

-- The driver's reference face: the first selfie that matched the profile/licence photo
-- (source = profile), or the first selfie when no usable profile photo exists (source = self).
CREATE TABLE IF NOT EXISTS app_face (
  driver_id   INT UNSIGNED NOT NULL,
  embedding   TEXT NOT NULL COMMENT 'JSON array of numbers',
  photo_path  VARCHAR(255) NOT NULL COMMENT 'the selfie it came from, under captain-v1/storage',
  source      VARCHAR(10) NOT NULL COMMENT 'profile | self',
  score       DECIMAL(5,3) NULL COMMENT 'match with the profile/licence photo',
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (driver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE app_checklist
  ADD COLUMN selfie_embedding TEXT NULL COMMENT 'JSON; kept only for matched selfies (the last 5 help later checks)',
  ADD COLUMN selfie_score DECIMAL(5,3) NULL COMMENT 'best match, -1..1',
  ADD COLUMN selfie_match VARCHAR(10) NULL COMMENT 'ok | new | unverified | unchecked';
