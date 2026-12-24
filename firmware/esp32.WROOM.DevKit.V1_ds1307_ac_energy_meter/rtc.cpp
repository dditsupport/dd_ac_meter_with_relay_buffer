#include "rtc.h"
#include "config.h"
#include "time_source.h"

#include <Wire.h>
#include <RTClib.h>
#include "log_serial.h"

namespace rtc {

static RTC_DS1307 s_rtc;
static bool s_available = false;
static bool s_lost_power_at_boot = false;
static bool s_lost_time_at_boot  = false;   // sticky for the whole boot

static constexpr uint8_t DS1307_ADDR = 0x68;
// More than this far from a known-good clock is a wrong time, not drift.
static constexpr long    BAD_TIME_SEC = 300;

// Does the chip answer right now? RTClib's now()/adjust() ignore I2C errors, so
// without this a missing DS1307 looks like a working one.
static bool present() {
  Wire.beginTransmission(DS1307_ADDR);
  return Wire.endTransmission() == 0;
}

bool begin() {
  Wire.begin(PIN_I2C_SDA, PIN_I2C_SCL, I2C_FREQ_HZ);
  if (!s_rtc.begin()) {
    LOG_PRINTLN("[rtc] DS1307 not found on I2C");
    s_available = false;
    return false;
  }
  // Print the raw time the DS1307 is holding right now, whether or not its
  // oscillator is running — so the boot console always shows what the chip
  // reads once it's on the bus (a live time when wired/battery-backed, or the
  // 2000-01-01 default after a power loss). This is separate from the
  // "[boot] RTC time" line, which is only logged when the time is trustworthy.
  {
    DateTime now = s_rtc.now();
    LOG_PRINTF("[rtc] DS1307 time: %04u-%02u-%02u %02u:%02u:%02u (epoch=%lu, %s)\n",
               now.year(), now.month(), now.day(),
               now.hour(), now.minute(), now.second(),
               (unsigned long)now.unixtime(),
               s_rtc.isrunning() ? "running" : "stopped");
  }
  // The DS1307 halts its oscillator (CH bit set) whenever it loses power with
  // no backup battery. isRunning() reflects that bit, so a stopped clock means
  // the retained time is meaningless until we resync.
  s_lost_power_at_boot = !s_rtc.isrunning();
  s_lost_time_at_boot  = s_lost_power_at_boot;
  if (s_lost_power_at_boot) {
    LOG_PRINTLN("[rtc] DS1307 oscillator stopped; time unknown until NTP/BLE sync");
    s_available = false;  // present, but time not trustworthy
    return false;
  }
  s_available = true;
  return true;
}

bool available() { return s_available; }
bool lost_power() { return s_lost_power_at_boot; }
bool lost_time_at_boot() { return s_lost_time_at_boot; }

const char *status() {
  if (!present())         return "not_found";
  if (!s_rtc.isrunning()) return "stopped";
  DateTime now = s_rtc.now();
  if (!now.isValid() || now.unixtime() < 1700000000UL) return "bad_time";
  if (time_source::wall_clock_known()) {
    long diff = (long)now.unixtime() - (long)time(nullptr);
    if (diff < 0) diff = -diff;
    if (diff > BAD_TIME_SEC) return "bad_time";
  }
  return "ok";
}

time_t read_epoch() {
  if (!s_available) return 0;
  if (!present()) {        // was there at boot, gone now: loose wire
    s_available = false;
    return 0;
  }
  DateTime now = s_rtc.now();
  if (!now.isValid()) return 0;
  return now.unixtime();
}

bool write_epoch(time_t epoch) {
  if (epoch < 1700000000) return false;
  // adjust() cannot report a failure. Without this check a board with no RTC
  // was marked "available" by its first time sync.
  if (!present()) {
    s_available = false;
    return false;
  }
  DateTime dt((uint32_t)epoch);
  s_rtc.adjust(dt);
  // RTClib's adjust() clears the CH (clock-halt) bit, restarting the
  // oscillator if it had stopped after a power loss.
  s_available = true;
  s_lost_power_at_boot = false;
  return true;
}

}  // namespace rtc
