-- Undo 004. Deletes the checklist and odometer records (photos stay in captain-v1/storage until deleted by hand).
DROP TABLE IF EXISTS app_odometer;
DROP TABLE IF EXISTS app_checklist;
