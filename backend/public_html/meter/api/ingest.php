<?php
// Device-facing ingest endpoint. Accepts two auth modes:
//   1. Signed upload: X-Device-Mac + X-Device-Sign, made with the shared
//      DEVICE_TOKEN key (see signed_device_mac()). WROOM firmware 2.6.0+. Older
//      firmware sends the key itself in X-Device-Token.
//   2. Cookie session + X-CSRF header. The Android app uses this when
//      relaying rows it pulled off a device over BLE, so the phone never
//      needs to know the global device token.
// Idempotent on (device_id, seq).

declare(strict_types=1);
require_once __DIR__ . '/_db.php';

// Same floor the firmware applies to its own clock (2023-11-14): anything
// earlier is an unset RTC, not a real sample time.
const MIN_PLAUSIBLE_EPOCH = 1700000000;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

// Try the device key first (firmware path); fall back to session+CSRF (app
// relay path). Either is sufficient; rejecting only if both fail.
$signed_mac      = signed_device_mac();
$device_token_ok = $signed_mac !== null
    || (ALLOW_PLAIN_DEVICE_TOKEN
        && hash_equals(DEVICE_TOKEN, (string)($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '')));
$session_user    = $device_token_ok ? null : current_user();
if (!$device_token_ok) {
    if (!$session_user) {
        refuse_device(401, 'unauthorized');
    }
    // CSRF token must match for state-changing session-authenticated calls.
    $sent_csrf = $_SERVER['HTTP_X_CSRF'] ?? '';
    if (!hash_equals($_SESSION['csrf'] ?? '', $sent_csrf)) {
        json_response(403, ['ok' => false, 'error' => 'bad_csrf']);
    }
}

$body = json_body();
if (!$body) {
    log_ingest(null, 0, 0, 'invalid_json', 'empty or unparseable body');
    json_response(400, ['ok' => false, 'error' => 'invalid_json']);
}

$device_id   = (string)($body['device_id']  ?? '');
$fw_version  = (string)($body['fw_version'] ?? '');
$sync_wall   = (string)($body['sync_wall_time'] ?? '');
$current_bid = (int)   ($body['current_boot_id'] ?? 0);
$current_up  = (int)   ($body['current_boot_uptime_sec'] ?? 0);
$boot_hist   =          $body['boot_history']  ?? [];
$readings    =          $body['readings']      ?? [];
// How many PZEM channels this unit reports (dual-PZEM firmware sends 2).
// Absent on single-meter firmware, which is exactly 1.
$channel_count = (int)($body['channel_count'] ?? 1);
if ($channel_count < 1) $channel_count = 1;
// How many relays the unit has (one per meter on the dual build). Tells the
// cloud how many per-channel relay schedules are worth pushing back.
$relay_count = (int)($body['relay_count'] ?? 1);
if ($relay_count < 1) $relay_count = 1;

// Device-reported relay state (optional) for the live admin indicator.
$relay_on    = array_key_exists('relay_on', $body) ? (int)(bool)$body['relay_on'] : null;
$relay_mode  = (string)($body['relay_mode'] ?? '');
$relay_mode  = in_array($relay_mode, ['auto', 'on', 'off'], true) ? $relay_mode : null;

// Device-reported hourly DS1307 drift (optional): signed seconds measured at
// the last NTP sync, plus the NTP epoch of that measurement (dedup key).
$rtc_drift_sec   = array_key_exists('rtc_drift_sec', $body) ? (int)$body['rtc_drift_sec'] : null;
$rtc_drift_epoch = (int)($body['rtc_drift_epoch'] ?? 0);

// Device-reported connected-AP Wi-Fi signal strength (optional), dBm (signed).
$wifi_rssi = array_key_exists('wifi_rssi', $body) ? (int)$body['wifi_rssi'] : null;

// Device-reported CR2032 coin-cell (RTC backup) voltage (optional), millivolts.
$coincell_mv = array_key_exists('coincell_mv', $body) ? (int)$body['coincell_mv'] : null;
if ($coincell_mv !== null && $coincell_mv < 0) $coincell_mv = null;

if ($device_id === '' || $current_bid <= 0) {
    log_ingest($device_id, 0, 0, 'missing_fields', null);
    json_response(400, ['ok' => false, 'error' => 'missing_fields']);
}
// Same shape claim_device.php enforces. Without it an over-long id was
// silently truncated by the INSERT IGNORE below, then made the next insert fail
// with an uncaught "data too long" (500).
if (!preg_match('/^[A-Za-z0-9_\-:.]{1,32}$/', $device_id)) {
    log_ingest(substr($device_id, 0, 32), 0, 0, 'bad_device_id', null);
    json_response(400, ['ok' => false, 'error' => 'bad_device_id']);
}

// A signed upload may only write to its own device: the id is "meter-" plus the
// last three bytes of the MAC (firmware identity.cpp).
if ($signed_mac !== null && $device_id !== 'meter-' . substr($signed_mac, 6)) {
    log_ingest($device_id, count($readings), 0, 'mac_mismatch', 'mac=' . $signed_mac);
    refuse_device(403, 'mac_mismatch');
}

$pdo = db();

// Session-authed ingest is allowed only for devices the user already owns
// or for unowned devices (first-time provisioning). Token-authed ingest
// (the firmware path) skips this check because the shared DEVICE_TOKEN
// implies physical possession.
if (!$device_token_ok && $session_user) {
    $st = $pdo->prepare('SELECT owner_user_id FROM ed_energy_devices WHERE device_id = ?');
    $st->execute([$device_id]);
    $owner = $st->fetchColumn();
    if ($owner !== false && $owner !== null && (int)$owner !== (int)$session_user['id']) {
        log_ingest($device_id, count($readings), 0, 'forbidden_owner', null);
        json_response(403, ['ok' => false, 'error' => 'device_owned_by_other_user']);
    }
}

// Auto-register the device. owner_user_id stays NULL until an admin binds it.
// New rows get the default BLE access PIN (see default_ble_pin()), so an
// installer can open a freshly flashed meter from the app without waiting for
// someone to read a random PIN out of the admin UI. INSERT IGNORE leaves an
// existing device's PIN untouched, so this never overwrites a PIN an admin has
// already changed. Guarded so a DB without the ble_pin column (pre migration
// 004) still ingests.
try {
    $pdo->prepare(
        'INSERT IGNORE INTO ed_energy_devices (device_id, friendly_name, ble_pin) VALUES (?, ?, ?)'
    )->execute([$device_id, $device_id, default_ble_pin()]);
} catch (Throwable $e) {
    $pdo->prepare(
        'INSERT IGNORE INTO ed_energy_devices (device_id, friendly_name) VALUES (?, ?)'
    )->execute([$device_id, $device_id]);
}

// Guarded so a DB without migration 010 (no channel_count column) still
// ingests normally — same pattern as the relay/RTC columns below.
try {
    $pdo->prepare(
        'INSERT INTO ed_device_meta (device_id, fw_version, channel_count, relay_count, last_sync_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE fw_version = VALUES(fw_version),
                                 channel_count = VALUES(channel_count),
                                 relay_count = VALUES(relay_count),
                                 last_sync_at = NOW()'
    )->execute([$device_id, $fw_version, $channel_count, $relay_count]);
} catch (Throwable $e) {
    $pdo->prepare(
        'INSERT INTO ed_device_meta (device_id, fw_version, last_sync_at)
         VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE fw_version = VALUES(fw_version), last_sync_at = NOW()'
    )->execute([$device_id, $fw_version]);
}

// Best-effort: record the device-reported relay state for the live admin
// indicator. Guarded so a DB that hasn't run migration 003 (relay_* columns)
// still ingests readings normally.
if ($relay_on !== null || $relay_mode !== null) {
    try {
        $pdo->prepare(
            'UPDATE ed_device_meta
                SET relay_on = ?, relay_mode = ?, relay_reported_at = NOW()
              WHERE device_id = ?'
        )->execute([$relay_on, $relay_mode, $device_id]);
    } catch (Throwable $e) {
        // relay_* columns not present yet — ignore.
    }
}

// Per-relay live state. Multi-relay firmware sends a `relays` array; the flat
// relay_* fields above only ever carry relay 1, so without this relays 2 and 3
// would be invisible to the dashboard. Single-relay firmware omits the array,
// in which case we synthesise a channel-1 entry from the flat fields so every
// device populates this table uniformly.
$relays_reported = $body['relays'] ?? null;
if (!is_array($relays_reported) || !$relays_reported) {
    $relays_reported = ($relay_on !== null || $relay_mode !== null)
        ? [['ch' => 1, 'on' => $relay_on, 'mode' => $relay_mode]]
        : [];
}
if ($relays_reported) {
    // Guarded so a DB without migration 012 still ingests readings normally.
    try {
        $rst = $pdo->prepare(
            'INSERT INTO ed_device_relay_state (device_id, channel, relay_on, relay_mode, version, reported_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE relay_on    = VALUES(relay_on),
                                     relay_mode  = VALUES(relay_mode),
                                     version     = VALUES(version),
                                     reported_at = NOW()'
        );
        foreach ($relays_reported as $rr) {
            if (!is_array($rr)) continue;
            $rch = (int)($rr['ch'] ?? 1);
            if ($rch < 1) $rch = 1;
            $ron = array_key_exists('on', $rr) && $rr['on'] !== null ? (int)(bool)$rr['on'] : null;
            $rmd = isset($rr['mode']) ? (string)$rr['mode'] : null;
            $rvr = (int)($rr['version'] ?? 0);
            $rst->execute([$device_id, $rch, $ron, $rmd, $rvr]);
        }
    } catch (Throwable $e) {
        // ed_device_relay_state not present yet — ignore.
    }
}

// Log the hourly RTC drift. INSERT IGNORE dedups the same measurement resent on
// every 2-minute POST; the latest is cached on device_meta for the admin list.
// Guarded so a DB without migration 006 still ingests readings normally.
if ($rtc_drift_sec !== null && $rtc_drift_epoch > 0) {
    $measured_at = date('Y-m-d H:i:s', $rtc_drift_epoch);
    try {
        $pdo->prepare(
            'INSERT IGNORE INTO ed_rtc_drift_log (device_id, measured_at, drift_sec)
             VALUES (?, ?, ?)'
        )->execute([$device_id, $measured_at, $rtc_drift_sec]);
        $pdo->prepare(
            'UPDATE ed_device_meta SET rtc_drift_sec = ?, rtc_drift_at = ? WHERE device_id = ?'
        )->execute([$rtc_drift_sec, $measured_at, $device_id]);
    } catch (Throwable $e) {
        // ed_rtc_drift_log / rtc_drift_* columns not present yet — ignore.
    }
}

// Cache the latest Wi-Fi RSSI (dBm) for the admin list, and tag the current
// hourly drift sample with it. Separate guarded blocks so a DB without
// migration 008 (wifi_rssi / rssi_dbm columns) still logs drift and ingests.
if ($wifi_rssi !== null) {
    try {
        $pdo->prepare('UPDATE ed_device_meta SET wifi_rssi = ? WHERE device_id = ?')
            ->execute([$wifi_rssi, $device_id]);
    } catch (Throwable $e) {
        // wifi_rssi column not present yet — ignore.
    }
    if ($rtc_drift_sec !== null && $rtc_drift_epoch > 0) {
        try {
            $pdo->prepare(
                'UPDATE ed_rtc_drift_log SET rssi_dbm = ?
                  WHERE device_id = ? AND measured_at = ?'
            )->execute([$wifi_rssi, $device_id, date('Y-m-d H:i:s', $rtc_drift_epoch)]);
        } catch (Throwable $e) {
            // rssi_dbm column not present yet — ignore.
        }
    }
}

// Cache the latest coin-cell voltage (mV) for the admin list, and tag the
// current hourly drift sample with it. Separate guarded blocks so a DB without
// migration 009 (coincell_mv columns) still logs drift, RSSI, and ingests.
if ($coincell_mv !== null) {
    try {
        $pdo->prepare('UPDATE ed_device_meta SET coincell_mv = ? WHERE device_id = ?')
            ->execute([$coincell_mv, $device_id]);
    } catch (Throwable $e) {
        // coincell_mv column not present yet — ignore.
    }
    if ($rtc_drift_sec !== null && $rtc_drift_epoch > 0) {
        try {
            $pdo->prepare(
                'UPDATE ed_rtc_drift_log SET coincell_mv = ?
                  WHERE device_id = ? AND measured_at = ?'
            )->execute([$coincell_mv, $device_id, date('Y-m-d H:i:s', $rtc_drift_epoch)]);
        } catch (Throwable $e) {
            // coincell_mv column not present yet — ignore.
        }
    }
}

// ---------- Reconstruct wall times via the boot-chain algorithm ----------
// boot_start_offset_sec[B] = seconds before sync_wall_time at which boot B began
$offsets = [$current_bid => (float)$current_up];
$prev    = (float)$current_up;
// boot_history is ordered oldest-first; walk newest-first to chain backwards.
$hist_by_bid = [];
foreach ($boot_hist as $h) {
    $bid = (int)($h['boot_id'] ?? 0);
    $dur = (int)($h['duration_sec'] ?? 0);
    if ($bid > 0) $hist_by_bid[$bid] = $dur;
}
// Walk from (current_bid - 1) downwards through hist_by_bid keys present.
$keys = array_keys($hist_by_bid);
rsort($keys);
foreach ($keys as $bid) {
    if ($bid >= $current_bid) continue;
    $prev += (float)$hist_by_bid[$bid];
    $offsets[$bid] = $prev;
}

$sync_epoch = parse_iso8601_to_epoch($sync_wall);
if ($sync_epoch === null) {
    // Server-side fallback: use NOW(). Mark all rows from this batch as approx.
    $sync_epoch = time();
}

$inserted  = 0;
$max_seq   = 0;
// Readings dropped as physically impossible, by reason (see reading_implausible()).
$skipped   = [];
$collision = null;   // [seq, channel] of the first seq collision, if any
$pdo->beginTransaction();
try {
    // Looks up the row already stored under a key this POST collided with, to
    // tell a harmless resend (same row, firmware retry or BLE + Wi-Fi both
    // delivering it) from a seq COLLISION: a different reading under a reused
    // seq. That happens when a device loses its counter (full flash erase, or
    // a replacement board on the same device ID) and starts again at seq 1.
    $dup = $pdo->prepare(
        'SELECT boot_id, sec_since_boot, energy_wh FROM ed_energy_readings
          WHERE device_id = ? AND seq = ? AND channel = ?'
    );
    // The channel's previous reading by seq, for the continuous counter (see
    // energy_delta_wh() in _db.php). Rows inserted earlier in this batch are
    // visible here: same connection, same transaction. Served by
    // idx_device_ch_seq.
    $pred = $pdo->prepare(
        'SELECT energy_wh, energy_cum_wh, wall_time FROM ed_energy_readings
          WHERE device_id = ? AND channel = ? AND seq < ?
          ORDER BY seq DESC LIMIT 1'
    );
    $ins = $pdo->prepare(
        'INSERT INTO ed_energy_readings
           (device_id, seq, channel, wall_time, time_confidence, boot_id, sec_since_boot,
            voltage, current_a, power_w, energy_wh, energy_cum_wh, power_factor, frequency_hz)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE id = id'
    );
    foreach ($readings as $r) {
        $seq = (int)($r['seq'] ?? 0);
        $bid = (int)($r['boot_id'] ?? 0);
        $sec = (int)($r['sec'] ?? 0);
        // Multi-PZEM devices tag each reading with a 1-based channel; rows from
        // one sampling instant share `seq` and differ only by `ch`. Single-meter
        // firmware omits it, so default to channel 1.
        $ch  = (int)($r['ch'] ?? 1);
        if ($ch < 1) $ch = 1;
        // Device wall-clock time of the sample (UTC epoch), sent by firmware
        // that stamps rows from its DS1307/NTP clock; absent or 0 when the
        // clock was unknown at sampling time. Ignored unless plausible.
        $t   = (int)($r['t'] ?? 0);
        $t_ok = $t >= MIN_PLAUSIBLE_EPOCH && $t <= time() + 86400;
        if ($seq <= 0 || $bid <= 0) continue;

        // Impossible readings (garbage off a noisy PZEM link) are not stored,
        // but their seq is still acknowledged so the device drops them from its
        // buffer instead of re-sending them on every sync.
        $why = reading_implausible($r);
        if ($why !== null) {
            $skipped[$why] = ($skipped[$why] ?? 0) + 1;
            if ($seq > $max_seq) $max_seq = $seq;
            continue;
        }

        if ($bid === $current_bid && isset($offsets[$bid])) {
            // Current boot: uptime is continuous up to sync_wall_time, so the
            // chain is exact and immune to any error in the device clock.
            $wt_epoch = $sync_epoch - (int)round($offsets[$bid]) + $sec;
            $conf     = 'exact';
        } elseif ($t_ok) {
            // Earlier boot: the chain only adds up uptimes, so it cannot see how
            // long the unit sat powered off between boots and would place these
            // rows late by the length of the outage. The device clock can.
            $wt_epoch = $t;
            $conf     = 'exact';
        } elseif (isset($offsets[$bid])) {
            // Earlier boot from older firmware, or sampled before the clock was
            // known: fall back to the chain estimate.
            $wt_epoch = $sync_epoch - (int)round($offsets[$bid]) + $sec;
            $conf     = 'approx';
        } else {
            continue;
        }
        $wt_str = date('Y-m-d H:i:s', $wt_epoch);

        // Continuous counter: the previous reading's value plus the energy used
        // since it. The first reading of a channel starts at its raw value.
        $wh = round((float)($r['Wh'] ?? 0), 2);
        $pred->execute([$device_id, $ch, $seq]);
        $p = $pred->fetch();
        if ($p) {
            $dt  = $wt_epoch - (int)strtotime($p['wall_time']);
            $cum = (float)$p['energy_cum_wh'] + energy_delta_wh((float)$p['energy_wh'], $wh, $dt);
        } else {
            $cum = $wh;
        }

        $ins->execute([
            $device_id,
            $seq,
            $ch,
            $wt_str,
            $conf,
            $bid,
            $sec,
            (float)($r['V']  ?? 0),
            (float)($r['I']  ?? 0),
            (float)($r['P']  ?? 0),
            $wh,
            round($cum, 2),
            (float)($r['PF'] ?? 0),
            isset($r['Hz']) ? (float)$r['Hz'] : null,
        ]);
        if ($ins->rowCount() > 0) {
            $inserted++;
        } else {
            $dup->execute([$device_id, $seq, $ch]);
            $old = $dup->fetch();
            if ($old && ((int)$old['boot_id'] !== $bid ||
                         (int)$old['sec_since_boot'] !== $sec ||
                         abs((float)$old['energy_wh'] - $wh) > 1.0)) {
                $collision = [$seq, $ch];
                break;
            }
        }
        if ($seq > $max_seq) $max_seq = $seq;
    }

    if ($collision !== null) {
        // Insert nothing from this batch: the device renumbers ALL its buffered
        // rows above seq_floor and resends them, so anything kept from this
        // attempt would be stored twice under two different seqs.
        $pdo->rollBack();
        $fl = $pdo->prepare('SELECT COALESCE(MAX(seq), 0) FROM ed_energy_readings WHERE device_id = ?');
        $fl->execute([$device_id]);
        $seq_floor = (int)$fl->fetchColumn();
        log_ingest($device_id, count($readings), 0, 'seq_collision',
                   "seq={$collision[0]} ch={$collision[1]} floor={$seq_floor}");
        // 409, not 200: the firmware treats a 200 as an ack and truncates.
        json_response(409, ['ok' => false, 'error' => 'seq_collision', 'seq_floor' => $seq_floor]);
    }

    $pdo->prepare(
        'UPDATE ed_device_meta
            SET last_seq        = GREATEST(last_seq, ?),
                last_boot_id    = ?,
                total_readings  = total_readings + ?
          WHERE device_id = ?'
    )->execute([$max_seq, $current_bid, $inserted, $device_id]);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    log_ingest($device_id, count($readings), 0, 'db_error', $e->getMessage());
    json_response(500, ['ok' => false, 'error' => 'server_error']);
}

// e.g. "skipped 3 implausible (voltage 2, frequency 1)"
$skip_note = null;
if ($skipped) {
    $parts = [];
    foreach ($skipped as $why => $n) $parts[] = "$why $n";
    $skip_note = 'skipped ' . array_sum($skipped) . ' implausible (' . implode(', ', $parts) . ')';
}
log_ingest($device_id, count($readings), $inserted, 'ok', $skip_note);

// Optional diagnostics (WROOM firmware 2.5.0+). After the commit and guarded, so
// neither a bad value nor a DB without migration 016 can cost a reading.
if (is_array($body['diag'] ?? null)) {
    try {
        store_device_diag($pdo, $device_id, $current_bid, $current_up, $fw_version, $wifi_rssi, $body['diag']);
    } catch (Throwable $e) {
        // ed_device_diag_log not present yet — ignore.
    }
}

// Effective log_interval_sec: device override -> global default -> 0 (= omit field)
$st = $pdo->prepare('SELECT log_interval_sec FROM ed_device_meta WHERE device_id = ?');
$st->execute([$device_id]);
$dev_interval = (int)($st->fetchColumn() ?: 0);
$effective_interval = $dev_interval > 0 ? $dev_interval : DEFAULT_LOG_INTERVAL_SEC;

$resp = [
    'ok'              => true,
    'acked_up_to_seq' => $max_seq > 0 ? $max_seq : (int)($body['readings'] ? 0 : 0),
    'server_time'     => date('c'),
];
if ($effective_interval > 0) {
    $resp['log_interval_sec'] = $effective_interval;
}

// Server-pushed maintenance config: nightly reboot window and periodic radio
// rest. Per-device overrides from ed_device_meta where set, fleet defaults
// (api/_db.php) otherwise. The firmware caches these in NVS and re-validates
// them, and treats an ABSENT key as "leave the cached value alone" — so on a DB
// without migration 014 this adds nothing and devices keep running on their
// compile-time defaults rather than being reset.
foreach (maintenance_config_for_response(device_maintenance_config($pdo, $device_id)) as $k => $v) {
    $resp[$k] = $v;
}

// Attach the relay config (if any) as relay_channels[], one entry per relay
// row: schedule = AC-allowed open hours; compressor_watts / grace_min tune the
// compressor-aware cutoff; the firmware uses `version` to skip reapplying when
// nothing has changed. Single-relay firmware reads the ch 1 entry. The
// compressor columns are selected in a guarded query so a DB that hasn't run
// migration 005 still serves the schedule.
$srows = [];
try {
    $st = $pdo->prepare(
        'SELECT channel, schedule_json, version, compressor_watts, grace_min
           FROM ed_device_relay_schedule WHERE device_id = ? ORDER BY channel'
    );
    $st->execute([$device_id]);
    $srows = $st->fetchAll();
} catch (Throwable $e) {
    // DB without migration 011 (no channel column) and/or 005 (no compressor
    // columns): fall back to the single per-device row, treated as channel 1.
    try {
        $st = $pdo->prepare(
            'SELECT schedule_json, version, compressor_watts, grace_min
               FROM ed_device_relay_schedule WHERE device_id = ?'
        );
        $st->execute([$device_id]);
        $srows = $st->fetchAll();
    } catch (Throwable $e2) {
        $st = $pdo->prepare(
            'SELECT schedule_json, version FROM ed_device_relay_schedule WHERE device_id = ?'
        );
        $st->execute([$device_id]);
        $srows = $st->fetchAll();
    }
}

if ($srows) {
    $channels = [];
    foreach ($srows as $srow) {
        $entry = [
            'ch'       => isset($srow['channel']) ? (int)$srow['channel'] : 1,
            'version'  => (int)$srow['version'],
            'schedule' => json_decode($srow['schedule_json'], true) ?: [],
        ];
        if (isset($srow['compressor_watts'])) {
            $entry['compressor_watts'] = (int)$srow['compressor_watts'];
        }
        if (isset($srow['grace_min'])) {
            $entry['grace_min'] = (int)$srow['grace_min'];
        }
        $channels[] = $entry;
    }
    $resp['relay_channels'] = $channels;
}

json_response(200, $resp);


/* ---------- helpers ---------- */
function parse_iso8601_to_epoch(string $s): ?int {
    if ($s === '') return null;
    try { return (new DateTimeImmutable($s))->getTimestamp(); }
    catch (Throwable $e) { return null; }
}

function log_ingest(?string $dev, int $in_count, int $inserted, string $status, ?string $notes): void {
    try {
        db()->prepare(
            'INSERT INTO ed_ingest_log (device_id, rows_in_payload, rows_inserted, status, client_ip, notes)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$dev, $in_count, $inserted, $status, client_ip(), $notes]);
    } catch (Throwable $e) { /* best-effort */ }
}
