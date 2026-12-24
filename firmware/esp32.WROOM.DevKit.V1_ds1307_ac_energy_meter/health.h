#pragma once

#include <Arduino.h>

namespace health {

void begin();

// Register the calling task with the Task WDT.
void register_task();

// Feed the WDT for the current task.
void feed();

// Called early in setup. Returns true if the boot-loop guard tripped.
// When true, the firmware should skip Wi-Fi scanning and only run BLE
// diagnostic mode until the user power-cycles cleanly.
bool boot_loop_tripped();

// Restart on purpose, remembering why. The chip itself only reports "software
// restart", so the cause ("nightly", "heap", ...) is saved in NVS and picked up
// by begin() on the next boot. Does not return.
void restart(const char *cause);

// Why this boot happened: "power_on", "brownout", "panic", "task_wdt",
// "int_wdt", ... or the cause given to restart(). Sent with every upload so a
// remote unit can be diagnosed without a serial cable.
const char *reset_reason();

}  // namespace health
