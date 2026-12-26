package com.dangeedums.acmeter.ui

import android.app.Application
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.viewmodel.initializer
import androidx.lifecycle.viewmodel.viewModelFactory
import androidx.lifecycle.viewModelScope
import com.dangeedums.acmeter.AcMeterApp
import com.dangeedums.acmeter.BuildConfig
import com.dangeedums.acmeter.ble.DeviceInfoBle
import com.dangeedums.acmeter.ble.MeterGatt
import com.dangeedums.acmeter.ble.peripheralForAddress
import com.dangeedums.acmeter.cloud.CloudClient
import com.dangeedums.acmeter.cloud.CloudSignIn
import com.dangeedums.acmeter.cloud.IngestBoot
import com.dangeedums.acmeter.cloud.IngestPayload
import com.dangeedums.acmeter.cloud.IngestReading
import com.dangeedums.acmeter.data.BlePinStore
import com.dangeedums.acmeter.data.BleUnlockRegistry
import com.dangeedums.acmeter.data.CloudSessionStore
import com.juul.kable.NotConnectedException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.catch
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.launchIn
import kotlinx.coroutines.flow.onEach
import kotlinx.coroutines.flow.takeWhile
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeout
import java.time.OffsetDateTime
import java.time.format.DateTimeFormatter

enum class ConnState  { Idle, Connecting, Connected, Disconnected, Failed }
enum class SyncStage  { Idle, Reading, Forwarding, Acking, Done, Failed }
enum class ClaimStage { Idle, Submitting, Done, Conflict, Failed }

/**
 * BLE access gate (PIN set on the server). Until the device is [Unlocked], the
 * detail screen does not connect over BLE.
 *   Checking  - deciding whether a PIN is needed
 *   NeedPin    - registered: ask for its PIN (no cloud login needed)
 *   Denied     - can't connect / can't verify
 *   AuthFailed - the BLE HMAC handshake (preshared key) was rejected
 *   Unlocked   - open (unregistered) or PIN accepted -> connect proceeds
 */
enum class AccessState { Checking, NeedPin, Denied, AuthFailed, Unlocked }

data class DeviceDetailUi(
    val connState: ConnState = ConnState.Idle,
    val info: DeviceInfoBle? = null,
    val wifi: com.dangeedums.acmeter.ble.WifiStatus? = null,
    // One entry per relay the firmware reports (1 on single-relay builds, 2 on
    // the dual-PZEM build). The UI renders a control set per entry.
    val relays: List<com.dangeedums.acmeter.ble.RelayState> = emptyList(),
    val error: String? = null,
    val notice: String? = null,
    val syncStage: SyncStage = SyncStage.Idle,
    val syncRows: Int = 0,
    val syncMessage: String = "",
    val claimStage: ClaimStage = ClaimStage.Idle,
    val claimMessage: String = "",
    val access: AccessState = AccessState.Checking,
    val accessMessage: String = "",
    /** Why the last PIN was not accepted, or null. */
    val pinError: String? = null,
    val pinChecking: Boolean = false,
)

class DeviceDetailViewModel(
    application: Application,
    private val address: String,
    private val cloud: CloudClient,
    private val session: CloudSessionStore,
    private val blePinStore: BlePinStore,
    private val unlockRegistry: BleUnlockRegistry,
    private val deviceStore: com.dangeedums.acmeter.data.DeviceStore,
    /** Renews an expired cloud session (saved "Remember me" sign-in) before an upload. */
    private val signIn: CloudSignIn,
) : AndroidViewModel(application) {

    private val peripheral = peripheralForAddress(address)
    val gatt = MeterGatt(peripheral)

    private val _ui = MutableStateFlow(DeviceDetailUi())
    val ui: StateFlow<DeviceDetailUi> = _ui.asStateFlow()

    // The canonical device_id, read from the device's Device Info after a brief
    // connect. The BLE advertising name is unreliable on Android 12+ (the
    // scanner finds meters by service UUID and may synthesize a placeholder
    // name), so we never gate on the name — only on this device-reported id.
    private var pendingId: String? = null
    private var pendingInfo: DeviceInfoBle? = null

    init {
        connect()
    }

    /** Re-run the access gate (used by the lock screen's Retry). */
    fun runAccessGate() = connect()

    /**
     * Connect, read the real device_id from Device Info, then gate BEFORE
     * exposing anything. The brief connect leaks nothing (the data stream is
     * pull-only); if the gate fails we disconnect immediately. See [AccessState].
     */
    fun connect() {
        if (_ui.value.connState == ConnState.Connecting) return
        _ui.value = _ui.value.copy(
            access = AccessState.Checking, accessMessage = "", pinError = null,
            pinChecking = false,
            connState = ConnState.Connecting, error = null,
        )
        viewModelScope.launch {
            val info = try {
                withTimeout(20_000) { gatt.connect() }
                // Prove we hold the shared BLE key before anything else is
                // usable. The key never crosses BLE (HMAC challenge/response);
                // generic tools like nRF Connect can't get past this.
                if (!gatt.authenticate(BuildConfig.BLE_PSK)) {
                    runCatching { gatt.disconnect() }
                    _ui.value = _ui.value.copy(
                        connState = ConnState.Failed,
                        access = AccessState.AuthFailed,
                        accessMessage = "This app couldn't authenticate to the meter. " +
                            "Make sure the app and firmware are both up to date.",
                    )
                    return@launch
                }
                gatt.readDeviceInfo()
            } catch (t: Throwable) {
                _ui.value = _ui.value.copy(
                    connState = ConnState.Failed,
                    access = AccessState.Denied,
                    accessMessage = "Couldn't connect to the device. Move closer and retry.",
                )
                return@launch
            }

            val id = info.deviceId.trim().lowercase()
            pendingId = id
            pendingInfo = info
            _ui.value = _ui.value.copy(connState = ConnState.Connected)

            when {
                unlockRegistry.isUnlocked(id) -> proceedUnlocked(id, info)
                blePinStore.get(id) != null ->
                    _ui.value = _ui.value.copy(access = AccessState.NeedPin)
                else -> {
                    val registered = runCatching { cloud.bleRegistered(id) }.getOrNull()
                    when {
                        registered == null || !registered.ok ->
                            lockAndDisconnect(AccessState.Denied,
                                "Couldn't verify this device. Check your connection and retry.")
                        !registered.registered ->
                            proceedUnlocked(id, info)   // unregistered -> open (provisioning)
                        else ->
                            _ui.value = _ui.value.copy(access = AccessState.NeedPin)
                    }
                }
            }
        }
    }

    /**
     * Check a typed PIN with the server, so a PIN the admin changed takes effect
     * at once. Without a usable answer (no internet, server error) fall back to
     * the PIN this phone already knows, if any.
     */
    fun submitPin(entered: String) {
        val id   = pendingId ?: return
        val info = pendingInfo ?: return
        if (_ui.value.pinChecking) return
        val pin = entered.trim()
        _ui.value = _ui.value.copy(pinChecking = true, pinError = null)
        viewModelScope.launch {
            val resp = runCatching { cloud.bleUnlock(id, pin) }.getOrNull()
            val known = blePinStore.get(id)
            when {
                resp?.ok == true && resp.unlocked -> {
                    runCatching { blePinStore.put(id, pin) }
                    proceedUnlocked(id, info)
                }
                resp?.ok == true -> {
                    // Forget a saved PIN only if it is the one just refused.
                    if (known == pin) runCatching { blePinStore.remove(id) }
                    pinRefused("Incorrect PIN. Try again.")
                }
                resp?.error == "too_many_attempts" ->
                    pinRefused("Too many tries. Wait ${(resp.retry_after_sec + 59) / 60} min, then try again.")
                known == null ->
                    pinRefused("Can't check the PIN right now. The first time on this phone needs " +
                        "internet. Check your connection and try again.")
                known == pin -> proceedUnlocked(id, info)
                else -> pinRefused("Incorrect PIN. Try again.")
            }
        }
    }

    private fun pinRefused(message: String) {
        _ui.value = _ui.value.copy(pinError = message, pinChecking = false)
    }

    /** Gate passed: surface device info and start the normal live observers. */
    private suspend fun proceedUnlocked(id: String, info: DeviceInfoBle) {
        unlockRegistry.unlock(id)
        _ui.value = _ui.value.copy(
            access = AccessState.Unlocked, connState = ConnState.Connected,
            info = info, pinError = null, pinChecking = false, error = null,
        )
        // Cache the canonical device_id (and cloud friendly name, if signed in)
        // onto the saved-device entry so "My devices" can show the friendly name
        // instead of the MAC-derived placeholder. Best-effort, non-blocking.
        persistDeviceMeta(id)
        // Set wall time from the phone — best-effort, helps the device if its
        // RTC is missing/dead.
        runCatching { gatt.setWallTime(nowIso()) }
        runCatching { gatt.readWifiStatus() }.getOrNull()?.let {
            _ui.value = _ui.value.copy(wifi = it)
        }
        gatt.observeWifiStatus()
            .onEach { _ui.value = _ui.value.copy(wifi = it) }
            .catch { /* connection ended; ignore */ }
            .launchIn(viewModelScope)
        runCatching { gatt.readRelays() }.getOrNull()?.takeIf { it.isNotEmpty() }?.let {
            _ui.value = _ui.value.copy(relays = it)
        }
        gatt.observeRelays()
            .onEach { if (it.isNotEmpty()) _ui.value = _ui.value.copy(relays = it) }
            .catch { /* connection ended; ignore */ }
            .launchIn(viewModelScope)
    }

    /** Cache the canonical device_id and (when signed into the Cloud tab) the
     *  cloud friendly name onto the saved-device entry, so "My devices" shows
     *  the friendly name. Best-effort. */
    private fun persistDeviceMeta(id: String) {
        viewModelScope.launch {
            val friendly = runCatching {
                if (session.isLoggedIn())
                    cloud.devices().devices
                        .firstOrNull { it.device_id.equals(id, ignoreCase = true) }
                        ?.friendly_name
                        ?.takeIf { it.isNotBlank() }
                else null
            }.getOrNull()
            runCatching { deviceStore.updateMeta(address, id, friendly) }
        }
    }

    private fun lockAndDisconnect(state: AccessState, message: String) {
        _ui.value = _ui.value.copy(access = state, accessMessage = message,
                                    connState = ConnState.Disconnected)
        viewModelScope.launch { runCatching { gatt.disconnect() } }
    }

    fun disconnect() {
        viewModelScope.launch {
            runCatching { gatt.disconnect() }
            _ui.value = _ui.value.copy(connState = ConnState.Disconnected)
        }
    }

    fun refreshInfo() {
        viewModelScope.launch { readInfoNow() }
    }

    /**
     * Set what the APPLIANCE on channel [ch] should do: "on" (powered),
     * "off" (cut) or "auto" (follow the schedule).
     *
     * The relay is wired fail-safe NC, so appliance and relay are inverted:
     * appliance ON needs the coil DE-energized (relay mode "off") and vice
     * versa. The inversion lives here so the UI can speak plain appliance
     * terms and only one place has to know about the wiring.
     */
    fun setApplianceMode(ch: Int, applianceMode: String) {
        val relayMode = when (applianceMode) {
            "on"  -> "off"   // appliance powered  = relay de-energized
            "off" -> "on"    // appliance cut      = relay energized
            else  -> "auto"
        }
        viewModelScope.launch {
            runCatching { gatt.writeRelayMode(ch, relayMode) }
                .onFailure { _ui.value = _ui.value.copy(error = "relay $ch: ${it.message}") }
            // The firmware notifies on change, but read back too in case the
            // notification was missed (e.g. mode unchanged).
            kotlinx.coroutines.delay(250)
            runCatching { gatt.readRelays() }.getOrNull()?.takeIf { it.isNotEmpty() }?.let {
                _ui.value = _ui.value.copy(relays = it)
            }
        }
    }

    /** Zero the PZEM cumulative energy register over BLE (destructive; the
     *  firmware defers the actual reset to its sampling task, which retries the
     *  Modbus command). Verify by re-reading the meter total and reporting
     *  success/failure to the UI. */
    fun resetEnergy() {
        viewModelScope.launch {
            _ui.value = _ui.value.copy(notice = null, error = null)
            val before = _ui.value.info?.totalKwh
            val sent = runCatching { gatt.resetEnergy() }.isSuccess
            if (!sent) {
                _ui.value = _ui.value.copy(error = "Reset failed — couldn't reach the device")
                return@launch
            }
            kotlinx.coroutines.delay(1800)   // let the device perform the (retried) reset
            readInfoNow()
            val after = _ui.value.info?.totalKwh
            val ok = after != null &&
                (after < 0.02 || (before != null && after < before - 0.005))
            _ui.value = if (ok) {
                _ui.value.copy(notice = "Energy meter reset to 0 ✓", error = null)
            } else {
                _ui.value.copy(error = "Reset didn't take — bus busy, try again")
            }
        }
    }

    /** Factory-reset the device over BLE (destructive): the firmware wipes NVS
     *  + buffered readings and reboots into a fresh, unprovisioned state. The
     *  device disconnects as it reboots, so we only confirm the command was sent
     *  and tell the user to re-provision. */
    fun factoryReset() {
        viewModelScope.launch {
            _ui.value = _ui.value.copy(notice = null, error = null)
            val sent = runCatching { gatt.factoryReset() }.isSuccess
            _ui.value = if (sent) {
                _ui.value.copy(
                    notice = "Factory reset sent — the device is wiping its data and " +
                        "restarting as a fresh device. It will disconnect now; re-scan " +
                        "and set up Wi-Fi again to use it.",
                    error = null,
                )
            } else {
                _ui.value.copy(error = "Factory reset failed — couldn't reach the device")
            }
        }
    }

    /** Suspending device-info read so callers can await it (e.g. after a sync). */
    private suspend fun readInfoNow() {
        runCatching { gatt.readDeviceInfo() }
            .onSuccess { _ui.value = _ui.value.copy(info = it, error = null) }
            .onFailure { _ui.value = _ui.value.copy(error = "read info: ${it.message}") }
        // Best-effort Wi-Fi status so the Device Info card can show
        // connected / disconnected without the user opening Configure Wi-Fi.
        runCatching { gatt.readWifiStatus() }.getOrNull()?.let {
            _ui.value = _ui.value.copy(wifi = it)
        }
    }

    /**
     * BLE-relay sync: pull every buffered row off the device, build the
     * ingest payload, POST it to MilesWeb, then ACK the highest seq back
     * to the device so it truncates /log.csv.
     */
    fun syncNow(afterRebase: Boolean = false) {
        viewModelScope.launch {
            try {
                _ui.value = _ui.value.copy(syncStage = SyncStage.Reading, syncRows = 0,
                                            syncMessage = "Subscribing to data stream…")
                val info  = gatt.readDeviceInfo()
                // Uptime is read now but sync_wall_time is stamped after the
                // stream, which can take most of a minute; carry the uptime
                // forward by the elapsed time so current-boot rows aren't late.
                val infoReadAt = System.nanoTime()
                val boots = gatt.readBootHistory()

                // Accumulate stream until "END\n" arrives.
                val acc = StringBuilder()
                withTimeout(60_000) {
                    gatt.observeDataStream().takeWhile { chunk ->
                        acc.append(chunk)
                        !chunk.contains("END\n") && !chunk.endsWith("END")
                    }.collect { /* accumulating */ }
                }

                val rows = parseCsvChunks(acc.toString())
                _ui.value = _ui.value.copy(syncRows = rows.size,
                                            syncStage = SyncStage.Forwarding,
                                            syncMessage = "Forwarding ${rows.size} row(s)…")

                if (rows.isEmpty()) {
                    _ui.value = _ui.value.copy(syncStage = SyncStage.Done,
                                                syncMessage = "Nothing to sync.")
                    return@launch
                }

                val s = session.settings.first()
                // Relayed rows upload with the signed-in session (no device token
                // on the phone). Make sure it is alive — renewing it with the
                // saved sign-in if the server expired it — before the POST, so a
                // sync after a long idle doesn't fail with "sign in first".
                if (s.deviceToken.isBlank()) {
                    when (signIn.ensureSignedIn()) {
                        CloudSignIn.Status.SignedIn -> Unit
                        CloudSignIn.Status.NeedsSignIn -> {
                            _ui.value = _ui.value.copy(syncStage = SyncStage.Failed,
                                syncMessage = "Cloud session expired. Sign in on the Cloud tab " +
                                    "(tick Remember me), then sync again. Nothing was removed from the meter.")
                            return@launch
                        }
                        CloudSignIn.Status.Unreachable -> {
                            _ui.value = _ui.value.copy(syncStage = SyncStage.Failed,
                                syncMessage = "Can't reach the server. Check the phone's internet " +
                                    "and sync again. Nothing was removed from the meter.")
                            return@launch
                        }
                    }
                }
                val payload = IngestPayload(
                    device_id              = info.deviceId,
                    fw_version             = info.fw,
                    sync_wall_time         = nowIso(),
                    current_boot_id        = info.currentBootId,
                    current_boot_uptime_sec= info.uptimeSec +
                        (System.nanoTime() - infoReadAt) / 1_000_000_000L,
                    boot_history           = boots.map { IngestBoot(it.bootId, it.durationSec) },
                    readings               = rows,
                )
                var resp = cloud.ingest(s.deviceToken, payload)
                // Session died between the check above and the POST (or the CSRF
                // token went stale): renew once and upload again. Safe to repeat —
                // nothing was stored, and the meter is only ACKed after success.
                if (!resp.ok && s.deviceToken.isBlank() && CloudSignIn.isSessionError(resp.error) &&
                    signIn.renew() == CloudSignIn.Status.SignedIn) {
                    resp = cloud.ingest(s.deviceToken, payload)
                }

                // The server already holds different readings under some of these
                // seqs (the meter's counter restarted, e.g. after a full flash
                // erase) and stored none of this upload. Have the meter renumber
                // above the server's highest seq, then upload again — once.
                if (!resp.ok && resp.error == "seq_collision" && resp.seq_floor > 0 && !afterRebase) {
                    _ui.value = _ui.value.copy(syncMessage = "Renumbering readings on the meter…")
                    gatt.writeSeqRebase(resp.seq_floor)
                    kotlinx.coroutines.delay(1500)   // let the firmware rewrite its log
                    syncNow(afterRebase = true)
                    return@launch
                }

                if (!resp.ok) {
                    val msg = when (resp.error) {
                        "unauthorized"               -> "Sign in on the Cloud tab first, then try again."
                        "bad_csrf"                   -> "Session expired. Sign out & in on the Cloud tab, then retry."
                        "device_owned_by_other_user" -> "This device is bound to a different user. Ask an admin to re-bind it."
                        "missing_fields", "invalid_json" -> "Sync payload was rejected by the server (${resp.error})."
                        "seq_collision"              -> "Meter reading numbers still clash with the server's after renumbering. Sync again."
                        null                          -> "Server rejected the upload."
                        else                          -> "Server: ${resp.error}"
                    }
                    _ui.value = _ui.value.copy(syncStage = SyncStage.Failed, syncMessage = msg)
                    return@launch
                }

                _ui.value = _ui.value.copy(syncStage = SyncStage.Acking,
                                            syncMessage = "Acking seq ${resp.acked_up_to_seq}…")
                val acked = if (resp.acked_up_to_seq > 0) resp.acked_up_to_seq
                            else rows.maxOf { it.seq }
                gatt.writeSyncAck(acked)
                // Give the firmware a moment to process the ACK: truncate
                // /log.csv and recompute unsynced_count. Reading device info
                // immediately would race and still report the old count.
                kotlinx.coroutines.delay(1200)
                readInfoNow()
                _ui.value = _ui.value.copy(syncStage = SyncStage.Done,
                                            syncMessage = "Synced ${rows.size} row(s).")
            } catch (t: NotConnectedException) {
                _ui.value = _ui.value.copy(syncStage = SyncStage.Failed,
                                            syncMessage = "Connection lost.",
                                            connState = ConnState.Disconnected)
            } catch (t: Throwable) {
                _ui.value = _ui.value.copy(syncStage = SyncStage.Failed,
                                            syncMessage = t.message ?: "sync failed")
            }
        }
    }

    /**
     * Register/claim this device with the cloud server under the currently-
     * logged-in user. Requires the user to have already signed in on the
     * Cloud tab (otherwise the server returns 401 / no CSRF token).
     */
    fun claimToCloud(friendlyName: String, location: String?, capacityKw: Double?) {
        val deviceId = _ui.value.info?.deviceId
        if (deviceId.isNullOrBlank()) {
            _ui.value = _ui.value.copy(
                claimStage = ClaimStage.Failed,
                claimMessage = "Read device info first.",
            )
            return
        }
        // No CSRF check here — claimDevice() lazy-refreshes the token if the
        // session cookie is still alive. If the session is genuinely dead the
        // server will respond 401 and we surface that as a friendly message
        // in the onSuccess block below.
        _ui.value = _ui.value.copy(
            claimStage = ClaimStage.Submitting,
            claimMessage = "Registering $deviceId…",
        )
        viewModelScope.launch {
            runCatching {
                cloud.claimDevice(
                    deviceId     = deviceId,
                    friendlyName = friendlyName.ifBlank { deviceId },
                    location     = location?.ifBlank { null },
                    capacityKw   = capacityKw,
                )
            }.onSuccess { resp ->
                _ui.value = when {
                    resp.ok -> _ui.value.copy(
                        claimStage = ClaimStage.Done,
                        claimMessage = if (resp.created) "Registered & bound to your account."
                                       else "Updated & bound to your account.",
                    )
                    resp.error == "owned_by_other_user" -> _ui.value.copy(
                        claimStage = ClaimStage.Conflict,
                        claimMessage = "This device is owned by another user. Ask an admin to re-bind it.",
                    )
                    resp.error == "login_required" || resp.error == "unauthorized" ->
                        _ui.value.copy(
                            claimStage = ClaimStage.Failed,
                            claimMessage = "Sign in on the Cloud tab first, then try again.",
                        )
                    resp.error == "bad_csrf" ->
                        _ui.value.copy(
                            claimStage = ClaimStage.Failed,
                            claimMessage = "Session expired. Sign out & in on the Cloud tab, then retry.",
                        )
                    else -> _ui.value.copy(
                        claimStage = ClaimStage.Failed,
                        claimMessage = resp.error ?: "claim failed",
                    )
                }
                // A device the user just registered is theirs — keep it unlocked
                // for this session and refresh the cached PIN map so it stays
                // unlockable next time.
                if (resp.ok) {
                    pendingId?.let { unlockRegistry.unlock(it) }
                    runCatching { cloud.devices() }.getOrNull()?.takeIf { it.ok }?.let { dr ->
                        val pins = dr.devices.mapNotNull { d ->
                            d.ble_pin?.takeIf { p -> p.isNotBlank() }?.let { d.device_id.lowercase() to it }
                        }.toMap()
                        runCatching { blePinStore.setAll(pins) }
                    }
                }
            }.onFailure {
                _ui.value = _ui.value.copy(
                    claimStage = ClaimStage.Failed,
                    claimMessage = it.message ?: "network error",
                )
            }
        }
    }

    fun resetClaimState() {
        _ui.value = _ui.value.copy(claimStage = ClaimStage.Idle, claimMessage = "")
    }

    private fun parseCsvChunks(text: String): List<IngestReading> {
        val out = ArrayList<IngestReading>()
        text.lineSequence().forEach { line ->
            val trimmed = line.trim()
            if (trimmed.isEmpty() || trimmed == "END") return@forEach
            // seq,boot_id,sec,V,I,P,Wh,PF,Hz,ch,epoch (every firmware build)
            val parts = trimmed.split(',')
            if (parts.size != 11) return@forEach
            runCatching {
                out += IngestReading(
                    seq     = parts[0].toLong(),
                    boot_id = parts[1].toInt(),
                    sec     = parts[2].toLong(),
                    V  = parts[3].toDouble(),
                    I  = parts[4].toDouble(),
                    P  = parts[5].toDouble(),
                    Wh = parts[6].toDouble(),
                    PF = parts[7].toDouble(),
                    Hz = parts[8].toDouble(),
                    ch = parts[9].toInt(),
                    // 0 means the meter's clock was unknown when it sampled.
                    t = parts[10].toLong().takeIf { it > 0 },
                )
            }
        }
        return out
    }

    private fun nowIso(): String =
        OffsetDateTime.now().format(DateTimeFormatter.ISO_OFFSET_DATE_TIME)

    override fun onCleared() {
        super.onCleared()
        viewModelScope.launch { runCatching { gatt.disconnect() } }
    }

    companion object {
        fun factory(application: Application, address: String) = viewModelFactory {
            initializer {
                val app = application as AcMeterApp
                DeviceDetailViewModel(
                    application, address,
                    app.cloudClient, app.cloudSessionStore,
                    app.blePinStore, app.bleUnlockRegistry,
                    app.deviceStore,
                    app.cloudSignIn,
                )
            }
        }
    }
}
