-- Migration 017: limit unauthorized uploads.
--
-- Counts uploads refused for a wrong key, per IP address. After 10 in 15 minutes
-- the server answers 429 until the window ends (AUTH_FAIL_* in api/_db.php).
-- Correctly signed uploads are never limited.
--
-- Until this has run, wrong keys are still refused, just without the limit.
--
-- Idempotent. Run in phpMyAdmin (SQL tab) or
--   mysql -u <user> -p <db> < this.sql

CREATE TABLE IF NOT EXISTS ed_auth_fail (
  ip            VARCHAR(45)   NOT NULL PRIMARY KEY,
  window_start  DATETIME      NOT NULL,              -- first refusal of this window
  fails         INT UNSIGNED  NOT NULL DEFAULT 0,    -- refusals in this window
  last_mac      VARCHAR(12)   NOT NULL DEFAULT ''    -- MAC the latest one claimed
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
