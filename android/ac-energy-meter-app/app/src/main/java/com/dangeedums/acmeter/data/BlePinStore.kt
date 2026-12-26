package com.dangeedums.acmeter.data

import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import kotlinx.coroutines.flow.first
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json

/**
 * Caches per-device BLE access PINs: those downloaded at cloud login, and those
 * typed on this phone and accepted by the server. The BLE access gate falls back
 * to this map when the server can't be reached. Cleared on logout.
 *
 * Keyed by canonical device_id (e.g. "meter-475b78"); value is the PIN string.
 */
class BlePinStore(private val store: DataStore<Preferences>) {

    private val key = stringPreferencesKey("ble_pins_json")
    private val json = Json { ignoreUnknownKeys = true }

    private suspend fun read(): Map<String, String> =
        store.data.first()[key]
            ?.let { runCatching { json.decodeFromString<Map<String, String>>(it) }.getOrNull() }
            ?: emptyMap()

    /** Replace the whole map (called after a fresh device list is fetched). */
    suspend fun setAll(pins: Map<String, String>) {
        store.edit { it[key] = json.encodeToString(pins) }
    }

    /** PIN for a device_id, or null if unknown / not authorised. */
    suspend fun get(deviceId: String): String? = read()[deviceId.lowercase()]

    /** Remember a PIN the server just accepted. */
    suspend fun put(deviceId: String, pin: String) {
        setAll(read() + (deviceId.lowercase() to pin))
    }

    /** Forget a PIN the server no longer accepts. */
    suspend fun remove(deviceId: String) {
        setAll(read() - deviceId.lowercase())
    }

    suspend fun clear() {
        store.edit { it.remove(key) }
    }
}
