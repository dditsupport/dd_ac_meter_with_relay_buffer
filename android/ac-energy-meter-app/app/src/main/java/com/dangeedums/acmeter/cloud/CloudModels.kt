package com.dangeedums.acmeter.cloud

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/* ---------- login.php ---------- */

@Serializable
data class LoginRequest(val username: String, val password: String)

@Serializable
data class LoginResponse(
    val ok: Boolean,
    val username: String? = null,
    val is_admin: Boolean = false,
    val csrf: String? = null,
    val error: String? = null,
)

/* ---------- csrf.php ---------- */

@Serializable
data class CsrfResponse(val ok: Boolean, val csrf: String? = null, val error: String? = null)

/* ---------- claim_device.php ---------- */

@Serializable
data class ClaimDeviceResponse(
    val ok: Boolean,
    val device_id: String? = null,
    val friendly_name: String? = null,
    val created: Boolean = false,
    val owner_user_id: Int? = null,
    val error: String? = null,
)

/* ---------- devices.php ---------- */

@Serializable
data class DevicesResponse(
    val ok: Boolean,
    val devices: List<CloudDevice> = emptyList(),
    val error: String? = null,
)

@Serializable
data class CloudDevice(
    val device_id: String,
    val friendly_name: String,
    /** Location foreign-key id as returned by the backend (e.g. 21). The
     *  server sends this as a number; the human-readable name is in
     *  [location_name]. Was previously typed String?, which crashed the whole
     *  devices response with "Expected quotation mark, but had '2'". */
    val location: Int? = null,
    val location_name: String? = null,
    val capacity_kw: Double? = null,
    val owner_user_id: Int? = null,
    val owner_username: String? = null,
    val fw_version: String? = null,
    val last_sync_at: String? = null,
    val last_seq: Long? = null,
    val last_boot_id: Int? = null,
    val total_readings: Long? = null,
    val log_interval_sec: Int? = null,
    /** How many PZEM meters / relays the unit reports. Defaults to 1 so a
     *  pre-migration server (which omits them) behaves as single-meter. */
    val channel_count: Int = 1,
    val relay_count: Int = 1,
    /** BLE access PIN for this device. Cached locally to gate BLE access. */
    val ble_pin: String? = null,
)

/* ---------- ble_registered.php ---------- */

@Serializable
data class BleRegisteredResponse(
    val ok: Boolean,
    val registered: Boolean = false,
    val error: String? = null,
)

/* ---------- ble_unlock.php ---------- */

@Serializable
data class BleUnlockResponse(
    val ok: Boolean,
    val unlocked: Boolean = false,
    val error: String? = null,
    /** With error "too_many_attempts": seconds until the next try is allowed. */
    val retry_after_sec: Int = 0,
)

/* ---------- readings.php ---------- */

@Serializable
data class ReadingsResponse(
    val ok: Boolean,
    val device_id: String? = null,
    val friendly_name: String? = null,
    val capacity_kw: Double? = null,
    val from: String? = null,
    val to: String? = null,
    val aggregate: String? = null,
    /** Which meter these points belong to (1-based). */
    val channel: Int = 1,
    /** The window's start->end meter difference. Summing the bucket kWh drops
     *  the energy used between one bucket's last reading and the next's first. */
    val total_kwh: Double? = null,
    val points: List<ReadingPoint> = emptyList(),
    val error: String? = null,
)

/**
 * One union model that handles both raw and bucketed points. Fields are
 * mutually exclusive: raw rows carry V/I/P/Wh/PF/Hz; bucketed rows carry
 * kwh/P_avg/P_peak/V_avg/samples.
 */
@Serializable
data class ReadingPoint(
    val t: String,
    val t_end: String? = null,
    // raw
    val V: Double? = null,
    val I: Double? = null,
    val P: Double? = null,
    val Wh: Double? = null,
    val PF: Double? = null,
    val Hz: Double? = null,
    val conf: String? = null,
    // bucketed
    val kwh: Double? = null,
    val P_avg: Double? = null,
    val P_peak: Double? = null,
    val V_avg: Double? = null,
    val samples: Int? = null,
    val approx: Boolean? = null,
)

/* ---------- ingest.php (used by BLE relay) ---------- */

@Serializable
data class IngestPayload(
    val device_id: String,
    val fw_version: String,
    val sync_wall_time: String,
    val current_boot_id: Int,
    val current_boot_uptime_sec: Long,
    val boot_history: List<IngestBoot>,
    val readings: List<IngestReading>,
)

@Serializable
data class IngestBoot(val boot_id: Int, val duration_sec: Int)

@Serializable
data class IngestReading(
    val seq: Long,
    val boot_id: Int,
    val sec: Long,
    val V: Double,
    val I: Double,
    val P: Double,
    val Wh: Double,
    val PF: Double,
    val Hz: Double? = null,
    /** 1-based PZEM channel (stream field 10). */
    val ch: Int = 1,
    /** Device wall-clock time of the sample (UTC epoch seconds, stream field
     *  11); null when the meter's clock was unknown. The server uses it to
     *  timestamp rows from before a reboot or power cut. */
    val t: Long? = null,
)

@Serializable
data class IngestResponse(
    val ok: Boolean,
    val acked_up_to_seq: Long = 0,
    val server_time: String? = null,
    val log_interval_sec: Int? = null,
    val error: String? = null,
    /** Set with error = "seq_collision": the server's highest seq for this
     *  device. The meter renumbers its buffer above it before resending. */
    val seq_floor: Long = 0,
)
