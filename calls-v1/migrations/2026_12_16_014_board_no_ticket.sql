-- Captain app: riders boarded without a ticket scan (QR missing or not scanning). The team is emailed at once,
-- and the weekly digest lists them. Run on wizzride_wizzrnb5_dbtest. Undo: 2026_12_16_014_board_no_ticket.undo.sql
CREATE TABLE IF NOT EXISTS app_board_no_ticket (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  driver_id   INT UNSIGNED NOT NULL,
  pnr         VARCHAR(30) NOT NULL,
  trip_type   VARCHAR(20) NOT NULL,
  reason      VARCHAR(20) NOT NULL COMMENT 'phone_dead | qr_fails | no_ticket | other',
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
