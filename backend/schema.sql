-- AC Energy Meter — schema for the SHARED WorkPulse database.
--
-- All meter tables are prefixed `ed_` so they live alongside the WorkPulse
-- tables in one database (e.g. gtvpheud_workpulse). Each meter is linked to a
-- WorkPulse store via ed_energy_devices.location -> locations.location_id, so
-- the WorkPulse app can show energy data per location while ac.aromen.biz
-- keeps posting readings and rendering its own graphs from the same tables.
--
-- REQUIRES the WorkPulse `locations` table to already exist (for the FK).
-- Idempotent: CREATE TABLE IF NOT EXISTS. Run in phpMyAdmin (SQL tab) or
--   mysql -u <user> -p <workpulse_db> < schema.sql
-- Charset: utf8mb4. Engine: InnoDB (for FK + transactions).

SET NAMES utf8mb4;

-- ---------------- ed_users ----------------
-- Meter-app admin/dashboard login. Separate from WorkPulse's own identity.
CREATE TABLE IF NOT EXISTS ed_users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username        VARCHAR(32)  NOT NULL UNIQUE,
  password_hash   VARCHAR(255) NOT NULL,
  email           VARCHAR(128) NULL,
  is_admin        TINYINT(1)   NOT NULL DEFAULT 0,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at   TIMESTAMP    NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_energy_devices ----------------
-- Auto-registered the first time an ingest POST arrives. `location` binds the
-- meter to a WorkPulse store (locations.location_id); owner_user_id is set by
-- an admin via the meter admin panel.
CREATE TABLE IF NOT EXISTS ed_energy_devices (
  device_id       VARCHAR(32)  PRIMARY KEY,
  friendly_name   VARCHAR(64)  NOT NULL,
  location        INT          NULL,          -- FK -> locations.location_id
  installed_at    DATE         NULL,
  -- Old meter's last reading (kWh) at install. Added to the dashboard Today &
  -- Period totals so the figures continue from the meter this device replaced.
  -- (Legacy column name; it no longer represents a kW capacity.)
  capacity_kw     DECIMAL(12,2) NULL,
  notes           TEXT         NULL,
  owner_user_id   INT UNSIGNED NULL,
  -- App-side BLE access PIN. Stamped with the fixed default below at
  -- registration so an installer can open a new meter from the app right away;
  -- an admin changes it per device afterwards (see DEFAULT_BLE_PIN in
  -- api/_db.php). The firmware never sees it — the Android app caches
  -- authorised PINs at login and gates BLE access locally.
  ble_pin         VARCHAR(12)  NULL DEFAULT '112233',
  first_seen_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_owner    (owner_user_id),
  KEY idx_location (location),
  CONSTRAINT fk_ed_dev_owner    FOREIGN KEY (owner_user_id) REFERENCES ed_users(id)      ON DELETE SET NULL,
  CONSTRAINT fk_ed_dev_location FOREIGN KEY (location)      REFERENCES locations(location_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_device_meta ----------------
CREATE TABLE IF NOT EXISTS ed_device_meta (
  device_id        VARCHAR(32)  PRIMARY KEY,
  fw_version       VARCHAR(16)  NULL,
  last_sync_at     TIMESTAMP    NULL,
  last_seq         BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_boot_id     INT UNSIGNED  NOT NULL DEFAULT 0,
  total_readings   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  log_interval_sec INT UNSIGNED  NOT NULL DEFAULT 900,
  -- How many PZEM meters this unit reports (1 for the single-meter builds, 2
  -- for the dual-PZEM WROOM build). Lets the dashboard lay out per-channel
  -- views without inferring it from whichever channels happen to have data.
  channel_count    TINYINT UNSIGNED NOT NULL DEFAULT 1,
  -- How many relays the unit has (one per meter on the dual build). The cloud
  -- uses this to decide how many per-channel relay schedules to push back.
  relay_count      TINYINT UNSIGNED NOT NULL DEFAULT 1,
  -- Last relay state the device reported on an ingest POST (live indicator).
  relay_on          TINYINT(1)  NULL,
  relay_mode        VARCHAR(8)  NULL,   -- 'auto' | 'on' | 'off'
  relay_reported_at TIMESTAMP   NULL,
  -- Latest DS1307 drift (signed sec, + = RTC fast) and when it was measured.
  rtc_drift_sec     INT         NULL,
  rtc_drift_at      DATETIME    NULL,
  -- Latest connected-AP Wi-Fi signal strength reported on ingest (dBm, signed).
  wifi_rssi         SMALLINT    NULL,
  -- Latest CR2032 RTC-backup coin-cell voltage reported on ingest (millivolts).
  coincell_mv       SMALLINT UNSIGNED NULL,
  -- ---- Server-pushed maintenance config (firmware >= Group C) --------------
  -- NULL means "not managed for this device": ingest.php then pushes the
  -- fleet-wide DEFAULT_* value from api/_db.php. Set a value here to override
  -- one device. The firmware caches whatever it receives in NVS, so a push
  -- survives a Wi-Fi outage, and validates it before applying — an
  -- out-of-range value is ignored device-side rather than clamped.
  -- Nightly reboot window, device local time: start inclusive, end exclusive.
  nightly_reboot_enable     TINYINT(1)       NULL,
  nightly_reboot_start_hour TINYINT UNSIGNED NULL,
  nightly_reboot_end_hour   TINYINT UNSIGNED NULL,
  -- No longer used: the timed radio rest was removed. Kept so existing
  -- databases need no migration.
  radio_rest_interval_sec   INT UNSIGNED     NULL,
  radio_rest_duration_sec   SMALLINT UNSIGNED NULL,
  FOREIGN KEY (device_id) REFERENCES ed_energy_devices(device_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_rtc_drift_log ----------------
-- One row per hourly NTP sync: how far the DS1307 had drifted from true time.
CREATE TABLE IF NOT EXISTS ed_rtc_drift_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id   VARCHAR(32) NOT NULL,
  measured_at DATETIME    NOT NULL,   -- NTP time at the sync
  drift_sec   INT         NOT NULL,   -- signed; + = RTC ahead of true time
  rssi_dbm    SMALLINT    NULL,       -- connected-AP Wi-Fi RSSI at this sample
  coincell_mv SMALLINT UNSIGNED NULL, -- CR2032 RTC-backup coin-cell mV at this sample
  received_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dev_measured (device_id, measured_at),
  KEY idx_dev_time (device_id, measured_at),
  FOREIGN KEY (device_id) REFERENCES ed_energy_devices(device_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_energy_readings ----------------
-- (device_id, seq) UNIQUE makes duplicate POSTs (firmware retry) a no-op.
CREATE TABLE IF NOT EXISTS ed_energy_readings (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id       VARCHAR(32)   NOT NULL,
  seq             BIGINT UNSIGNED NOT NULL,
  -- 1-based PZEM channel. A dual-PZEM device reports both meters under one
  -- device_id: rows from a single sampling instant share `seq` and differ only
  -- by `channel`. Single-meter firmware omits it and the server stores 1.
  channel         TINYINT UNSIGNED NOT NULL DEFAULT 1,
  wall_time       DATETIME       NOT NULL,
  time_confidence ENUM('exact','approx') NOT NULL DEFAULT 'exact',
  boot_id         INT UNSIGNED   NOT NULL,
  sec_since_boot  INT UNSIGNED   NOT NULL,
  voltage         DECIMAL(6,2)   NOT NULL,
  current_a       DECIMAL(8,3)   NOT NULL,
  power_w         DECIMAL(10,2)  NOT NULL,
  energy_wh       DECIMAL(14,2)  NOT NULL,
  -- Continuous per-(device, channel) counter: only moves forward by energy
  -- actually used, across register wraps, energy resets and module swaps.
  -- All energy figures are computed from it. See energy_delta_wh() in _db.php.
  energy_cum_wh   DECIMAL(16,2)  NULL,
  power_factor    DECIMAL(4,3)   NOT NULL,
  frequency_hz    DECIMAL(5,2)   NULL,
  ingested_at     TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- (device_id, seq, channel) is what makes a duplicate POST a no-op AND lets
  -- the two channels of one sampling instant coexist. Keying on (device_id,
  -- seq) alone would make channel 2 collide with channel 1 and be dropped.
  UNIQUE KEY uq_device_seq_ch  (device_id, seq, channel),
  KEY idx_device_time          (device_id, wall_time),
  KEY idx_device_ch_time       (device_id, channel, wall_time),
  KEY idx_device_ch_seq        (device_id, channel, seq),
  KEY idx_device_date_energy   (device_id, wall_time, energy_wh),
  FOREIGN KEY (device_id) REFERENCES ed_energy_devices(device_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_ingest_log ----------------
-- Lightweight audit of every POST attempt. Trim manually if it grows.
CREATE TABLE IF NOT EXISTS ed_ingest_log (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id       VARCHAR(32)  NULL,
  received_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  rows_in_payload INT          NULL,
  rows_inserted   INT          NULL,
  status          VARCHAR(32)  NOT NULL,
  client_ip       VARCHAR(45)  NULL,
  notes           TEXT         NULL,
  KEY idx_device_time (device_id, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_device_relay_state ----------------
-- Last-reported live state of EACH relay, refreshed on every ingest POST and
-- used by the dashboard/admin indicators. Kept separate from
-- ed_device_relay_schedule because a relay reports state whether or not anyone
-- has configured a schedule for it — storing state on the schedule row would
-- either lose it or fabricate empty schedule rows.
CREATE TABLE IF NOT EXISTS ed_device_relay_state (
  device_id   VARCHAR(32)      NOT NULL,
  channel     TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- 1-based relay/PZEM channel
  relay_on    TINYINT(1)       NULL,                 -- true = energized = AC cut
  relay_mode  VARCHAR(8)       NULL,                 -- 'auto' | 'on' | 'off'
  version     INT UNSIGNED     NOT NULL DEFAULT 0,   -- schedule version the relay is running
  reported_at TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP
                               ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (device_id, channel),
  FOREIGN KEY (device_id) REFERENCES ed_energy_devices(device_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_device_relay_schedule ----------------
-- Per-device relay config for the off-hours AC cutoff. The firmware fetches
-- this in every ingest.php response and drives the relay accordingly.
CREATE TABLE IF NOT EXISTS ed_device_relay_schedule (
  device_id     VARCHAR(32)     NOT NULL,
  -- 1-based relay/PZEM channel. A dual-PZEM unit has one relay per meter, each
  -- with its OWN open-hours window and cutoff knobs, so the config is keyed per
  -- channel rather than per device.
  channel       TINYINT UNSIGNED NOT NULL DEFAULT 1,
  -- AC-ALLOWED open hours as a JSON array of windows:
  --   [{days:[0..6], on:"HH:MM", off:"HH:MM"}, ...]
  -- days: 0=Sun, 1=Mon, ..., 6=Sat. The AC is powered inside these windows;
  -- the relay energizes to CUT the AC outside them. Empty array = AC always
  -- allowed (relay never cuts).
  schedule_json TEXT            NOT NULL DEFAULT ('[]'),
  -- Compressor "is-running" watt threshold. Below it the compressor is off, so
  -- cutting is safe; the firmware waits for wattage to drop below this before
  -- opening the relay (never hard-cuts a running compressor).
  compressor_watts INT UNSIGNED NOT NULL DEFAULT 800,
  -- Minutes after off-hours begin to wait for the compressor to cycle off
  -- before cutting anyway (hard-cut deadline).
  grace_min     INT UNSIGNED    NOT NULL DEFAULT 60,
  -- Monotonic version. Bumped on every update. Firmware uses it to detect
  -- whether the config has changed since the last poll.
  version       INT UNSIGNED    NOT NULL DEFAULT 1,
  updated_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP
                                ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (device_id, channel),
  FOREIGN KEY (device_id) REFERENCES ed_energy_devices(device_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- ed_device_diag_log ----------------
-- One row per upload from WROOM firmware 2.5.0+: memory, restart reason, fault
-- counters and RTC status. Kept 90 days (DIAG_KEEP_DAYS in api/_db.php).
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

-- ---------------- ed_auth_fail ----------------
-- Uploads refused for a wrong key, per IP address (AUTH_FAIL_* in api/_db.php).
CREATE TABLE IF NOT EXISTS ed_auth_fail (
  ip            VARCHAR(45)   NOT NULL PRIMARY KEY,
  window_start  DATETIME      NOT NULL,              -- first refusal of this window
  fails         INT UNSIGNED  NOT NULL DEFAULT 0,    -- refusals in this window
  last_mac      VARCHAR(12)   NOT NULL DEFAULT ''    -- MAC the latest one claimed
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- First admin user ----------------
-- Do NOT create the admin user via schema.sql — bcrypt hashes need to be
-- generated with PHP's password_hash() on the host. After running this
-- schema, visit
--   https://<your-domain>/bootstrap.php
-- in a browser. It runs ONLY if no admin user exists (in ed_users); you'll set
-- the initial admin username and password from there, then the script refuses
-- to do anything on subsequent visits.
