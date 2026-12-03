-- calls-v1 / captain-v1 · migration 001 · run in phpMyAdmin on wizzride_wizzrnb5_dbtest
-- Additive only: creates one new table. Take a database backup first.
-- Undo: 2026_12_03_001_app_test_entities.undo.sql
--
-- Marks rows in the OLD tables (drivers, cars, routes, trips, customers) as test data,
-- so new screens and reports can leave them out without touching the old tables.

CREATE TABLE IF NOT EXISTS app_test_entities (
  entity_type VARCHAR(32)  NOT NULL COMMENT 'driver | car | route | trip | customer',
  entity_id   VARCHAR(64)  NOT NULL COMMENT 'the id in the old table',
  note        VARCHAR(255) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
