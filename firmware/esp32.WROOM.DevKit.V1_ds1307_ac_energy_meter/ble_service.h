#pragma once

#include <Arduino.h>

namespace ble_service {

void begin();

// Called periodically (e.g. 1 Hz) so the service can refresh dynamic values
// like the Device Info JSON, drive the data-stream pump, and update SharedState
// with current connection status.
void tick();

// True if the radio is currently streaming notifications (informational).
bool is_streaming();

// True while a client (the app) is currently connected over BLE. Used to hold
// back a radio rest or the nightly reboot during an app session.
bool is_connected();

// True if BLE is in a healthy state: either advertising or a client is
// currently connected. The stuck-BLE watchdog in the connectivity task
// reboots the chip if this stays false for too long.
bool is_alive();

// Stop / restart BLE advertising around a radio rest (STUCK_WIFI_OFF_SEC).
// Normal syncs do not touch BLE. pause_advertising() only stops advertising; an
// already-connected client link is left untouched, and resume_advertising() is
// a no-op while a client is connected (NimBLE re-advertises on disconnect).
// Both are safe no-ops before begin().
void pause_advertising();
void resume_advertising();

}  // namespace ble_service
