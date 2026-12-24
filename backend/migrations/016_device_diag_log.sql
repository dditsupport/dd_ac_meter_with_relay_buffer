-- Migration 016: remote troubleshooting log.
--
-- WROOM firmware 2.5.0 and later sends a small `diag` object with every upload:
-- free memory, why it last restarted, fault counters and the RTC status. One
-- row per upload is stored here and shown in Admin > Devices > Diagnostics.
-- ingest.php deletes a device's rows older than DIAG_KEEP_DAYS (90) as new ones
-- arrive, so no cron job is needed.
--
-- Until this has run, uploads work normally and the diagnostics are ignored.
--
-- Idempotent. Run in phpMyAdmin (SQL tab) or
--   mysql -u <user> -p <db> < this.sql

CREATE TABLE IF NOT EXISTS ed_device_diag_log (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id     VARCHAR(32)       NOT NULL,
  sampled_at    DATETIME          NOT NULL,             -- server time of the upload
  boot_id       INT UNSIGNED      NOT NULL DEFAULT 0,
  uptime_sec    INT UNSIGNED      NOT NULL DEFAULT 0,
  fw_version    VARCHAR(32)       NOT NULL DEFAULT '',
  rssi_dbm      SMALLINT          NULL,
  heap_free     INT UNSIGNED      NOT NULL,             -- bytes
  heap_largest  INT UNSIGNED      NOT NULL,             -- biggest single free block
  heap_min      INT UNSIGNED      NOT NULL,             -- lowest free since boot
  reset_reason  VARCHAR(16)       NOT NULL DEFAULT '',  -- why this boot happened
  -- Counters since boot.
  pzem_fail     INT UNSIGNED      NOT NULL DEFAULT 0,
  pzem_reject   INT UNSIGNED      NOT NULL DEFAULT 0,
  pzem_reopen   INT UNSIGNED      NOT NULL DEFAULT 0,
  wifi_fail     INT UNSIGNED      NOT NULL DEFAULT 0,
  wifi_reason   SMALLINT UNSIGNED NOT NULL DEFAULT 0,   -- last disconnect code
  post_fail     INT UNSIGNED      NOT NULL DEFAULT 0,
  rtc_status    VARCHAR(12)       NOT NULL DEFAULT '',  -- ok / not_found / stopped / bad_time
  rtc_lost      TINYINT(1)        NOT NULL DEFAULT 0,   -- 1 = clock had stopped at this boot
  KEY idx_dev_time (device_id, sampled_at),
  FOREIGN KEY (device_id) REFERENCES ed_energy_devices(device_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
