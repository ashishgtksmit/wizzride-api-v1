-- Undo 005.
ALTER TABLE app_checklist DROP COLUMN selfie_embedding, DROP COLUMN selfie_score, DROP COLUMN selfie_match;
DROP TABLE IF EXISTS app_face;
