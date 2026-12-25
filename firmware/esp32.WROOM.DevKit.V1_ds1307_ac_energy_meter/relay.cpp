#include "relay.h"
#include "config.h"
#include "time_source.h"
#include "log_serial.h"

#include <ArduinoJson.h>
#include <Preferences.h>
#include <time.h>
#include <driver/gpio.h>
#include <esp_attr.h>
#include <esp_system.h>
#include <freertos/FreeRTOS.h>
#include <freertos/semphr.h>

namespace relay {

// Guards the schedule String(s). apply() replaces a schedule from the
// connectivity task while loop() parses it in tick(); reassigning an Arduino
// String frees its old buffer, so an unguarded reader could parse freed memory.
// Readers take a private copy under the lock and parse that.
static SemaphoreHandle_t s_sched_mtx = nullptr;
static inline void sched_lock()   { if (s_sched_mtx) xSemaphoreTake(s_sched_mtx, portMAX_DELAY); }
static inline void sched_unlock() { if (s_sched_mtx) xSemaphoreGive(s_sched_mtx); }

// Cached config. Parsed lazily on tick(); we keep the raw schedule string in
// NVS so cutoff survives reboots even before the first sync.
static String   s_schedule_json    = "[]";
static uint32_t s_version          = 0;
static uint32_t s_compressor_watts = RELAY_COMPRESSOR_WATTS_DEFAULT;
static uint32_t s_grace_min        = RELAY_GRACE_MIN_DEFAULT;

static bool s_state       = false;   // true = energized (AC cut)
static bool s_initialised = false;
static Mode s_mode        = Mode::AUTO;  // RAM-only manual override

// Latest PZEM wattage, fed at 1 Hz by the sampler.
static float s_latest_power_w = 0.0f;
static bool  s_power_valid    = false;

// Cutoff state machine (per off-hours period).
//   ALLOWED     - inside open hours: de-energized (AC on).
//   MONITORING  - off hours: de-energized while the compressor is still running
//                 (wattage >= threshold) so we never open under load. Cuts the
//                 moment wattage drops below the threshold, or at the grace
//                 deadline at the latest (hard-cut a still-running AC).
//   CUT_LATCHED - relay energized (AC cut) and latched for the rest of the
//                 off-hours period (PZEM now reads ~0, must not re-open).
enum class SmState : uint8_t { ALLOWED, MONITORING, CUT_LATCHED };
static SmState  s_sm            = SmState::ALLOWED;
static uint64_t s_offhours_us   = 0;   // monotonic-us when off hours began

// CUT_SAVED while the schedule has the relay cut and latched. RTC memory keeps
// its contents through a restart but not a power cut, and costs no flash wear.
static constexpr uint32_t CUT_SAVED = 0xAC0FF1CEu;
RTC_NOINIT_ATTR static uint32_t s_saved_cut;

// Was the relay cut and latched when the chip restarted? Only trusted if the
// power stayed on; after power-up this memory holds random bits.
static bool cut_before_restart() {
  switch (esp_reset_reason()) {
    case ESP_RST_SW:
    case ESP_RST_PANIC:
    case ESP_RST_INT_WDT:
    case ESP_RST_TASK_WDT:
    case ESP_RST_WDT:
      return s_saved_cut == CUT_SAVED;
    default:
      return false;
  }
}

static inline void write_pin(bool on) {
#if RELAY_ACTIVE_HIGH
  digitalWrite(PIN_RELAY, on ? HIGH : LOW);
#else
  digitalWrite(PIN_RELAY, on ? LOW : HIGH);
#endif
  s_state = on;
}

static inline uint32_t clamp_u32(uint32_t v, uint32_t lo, uint32_t hi) {
  return v < lo ? lo : (v > hi ? hi : v);
}

static const char *sm_str(SmState s) {
  switch (s) {
    case SmState::MONITORING:  return "monitoring";
    case SmState::CUT_LATCHED: return "cut";
    default:                   return "allowed";
  }
}

void begin() {
  if (!s_sched_mtx) s_sched_mtx = xSemaphoreCreateMutex();
  const bool was_cut = cut_before_restart();
  pinMode(PIN_RELAY, OUTPUT);
  write_pin(was_cut);   // otherwise fail-safe: de-energized = AC on at boot
  gpio_hold_dis((gpio_num_t)PIN_RELAY);   // set by hold_for_restart()

  Preferences p;
  p.begin("relay", true);  // read-only first
  s_schedule_json    = p.getString("sched", "[]");
  s_version          = p.getUInt("ver",   0);
  s_compressor_watts = clamp_u32(p.getUInt("cw", RELAY_COMPRESSOR_WATTS_DEFAULT),
                                 RELAY_COMPRESSOR_WATTS_MIN, RELAY_COMPRESSOR_WATTS_MAX);
  s_grace_min        = clamp_u32(p.getUInt("gm", RELAY_GRACE_MIN_DEFAULT),
                                 RELAY_GRACE_MIN_MIN, RELAY_GRACE_MIN_MAX);
  p.end();
  // The first tick() still checks the schedule and clock, and restores the AC if
  // it is open hours, the schedule is empty or the time is unknown.
  s_sm          = was_cut ? SmState::CUT_LATCHED : SmState::ALLOWED;
  s_initialised = true;
  if (was_cut) LOG_PRINTLN("[relay] was cut before the restart — staying cut");
  LOG_PRINTF("[relay] boot v=%u cw=%uW grace=%umin sched=%s\n",
                (unsigned)s_version, (unsigned)s_compressor_watts,
                (unsigned)s_grace_min, s_schedule_json.c_str());
}

void hold_for_restart() {
  if (s_saved_cut == CUT_SAVED) gpio_hold_en((gpio_num_t)PIN_RELAY);
}

void release() {
  write_pin(false);
  s_sm        = SmState::ALLOWED;
  s_saved_cut = 0;
}

void update_power(float watts, bool valid) {
  s_latest_power_w = watts;
  s_power_valid    = valid;
}

void apply(uint32_t version, const String &schedule_json_array,
           uint32_t compressor_watts, uint32_t grace_min) {
  String   new_sched = schedule_json_array.length() ? schedule_json_array : "[]";
  uint32_t new_cw    = compressor_watts
                         ? clamp_u32(compressor_watts, RELAY_COMPRESSOR_WATTS_MIN,
                                     RELAY_COMPRESSOR_WATTS_MAX)
                         : s_compressor_watts;   // 0 = leave unchanged
  uint32_t new_gm    = grace_min
                         ? clamp_u32(grace_min, RELAY_GRACE_MIN_MIN, RELAY_GRACE_MIN_MAX)
                         : s_grace_min;

  // Skip if nothing changed.
  sched_lock();
  if (version == s_version && new_sched == s_schedule_json &&
      new_cw == s_compressor_watts && new_gm == s_grace_min) {
    sched_unlock();
    return;
  }

  s_schedule_json    = new_sched;
  s_version          = version;
  s_compressor_watts = new_cw;
  s_grace_min        = new_gm;
  sched_unlock();

  Preferences p;
  p.begin("relay", false);
  p.putString("sched", new_sched);
  p.putUInt("ver", s_version);
  p.putUInt("cw",  s_compressor_watts);
  p.putUInt("gm",  s_grace_min);
  p.end();
  LOG_PRINTF("[relay] config updated v=%u cw=%uW grace=%umin: %s\n",
                (unsigned)s_version, (unsigned)s_compressor_watts,
                (unsigned)s_grace_min, new_sched.c_str());
  // The next loop() tick (<=50 ms) re-evaluates and drives the GPIO. We do NOT
  // call tick() here: apply() runs in the connectivity task, and tick() (the
  // stateful cutoff machine) is driven solely by loop() so its state is never
  // mutated from two tasks at once. We also deliberately do not reset the
  // machine, so a latched CUT stays cut rather than briefly re-powering the AC
  // when a config is pushed mid-night.
}

uint32_t version() { return s_version; }
bool     is_on()   { return s_state; }
Mode     mode()    { return s_mode; }

const char *mode_str() {
  switch (s_mode) {
    case Mode::FORCE_ON:  return "on";
    case Mode::FORCE_OFF: return "off";
    default:              return "auto";
  }
}

void set_mode(Mode m) {
  if (m == s_mode) return;
  s_mode = m;
  LOG_PRINTF("[relay] mode -> %s\n", mode_str());
  // The next loop() tick (<=50 ms) applies it; tick() is driven only by loop()
  // so the cutoff state machine is never mutated from the BLE-callback task.
}

String status_json() {
  // Always an ARRAY, even though this build has a single relay: the companion
  // app renders one on/off/auto control per entry, so a 1-relay and a 2-relay
  // device differ only in how many entries arrive — no per-build parsing.
  // Live state only, matching the multi-relay builds byte for byte so the app
  // parses one format. Kept small because this rides a BLE NOTIFY, which
  // truncates at MTU-3 rather than fragmenting.
  StaticJsonDocument<224> doc;
  JsonArray arr = doc.createNestedArray("relays");
  JsonObject o = arr.createNestedObject();
  o["ch"]        = 1;
  o["mode"]      = mode_str();
  o["energized"] = s_state;          // true = AC cut
  o["latest_w"]  = s_power_valid ? (int)(s_latest_power_w + 0.5f) : -1;
  String out;
  serializeJson(doc, out);
  return out;
}

// Parse "HH:MM" into minutes-of-day (0..1439). Returns -1 on malformed.
static int parse_hm(const char *s) {
  if (!s || strlen(s) != 5 || s[2] != ':') return -1;
  int h = (s[0] - '0') * 10 + (s[1] - '0');
  int m = (s[3] - '0') * 10 + (s[4] - '0');
  if (h < 0 || h > 23 || m < 0 || m > 59) return -1;
  return h * 60 + m;
}

// True if `dow` (0..6) is listed in the window's days array.
static bool day_in(JsonArray days, int dow) {
  for (JsonVariant d : days) {
    if (d.as<int>() == dow) return true;
  }
  return false;
}

// True if the cached schedule has at least one usable window. An empty
// schedule means "unconfigured" -> AC always allowed (fail-safe, never cut).
static bool schedule_configured() {
  if (!s_initialised) return false;
  sched_lock();
  bool configured = s_schedule_json.length() > 2;
  sched_unlock();
  return configured;
}

// Returns whether AC is ALLOWED (open hours) at (dow, minute) given the cached
// schedule. dow: 0..6 (Sun..Sat). minute: minute-of-day 0..1439.
//
// Window semantics: allowed at `on`, ends at `off`, on the selected weekdays.
//   - Same-day window (on < off): allowed [on, off) on each selected day.
//   - Overnight window (off < on): runs past midnight into the NEXT day (e.g.
//     open 09:00 close 02:00 with Mon selected => allowed Mon 09:00 through
//     Tue 02:00). The selected days are the START days.
// Multiple windows OR together.
static bool ac_allowed(int dow, int minute) {
  sched_lock();
  String sched = s_schedule_json;
  sched_unlock();
  StaticJsonDocument<2048> doc;
  if (deserializeJson(doc, sched)) {
    // Unparseable (corrupt, or too many windows for the buffer): treat as
    // allowed, the same fail-safe as an unconfigured relay. Returning false
    // here used to read as "off hours" and cut the AC all day.
    static bool logged = false;
    if (!logged) { LOG_PRINTLN("[relay] schedule unparseable — failing safe (AC allowed)"); logged = true; }
    return true;
  }
  JsonArray arr = doc.as<JsonArray>();
  if (arr.isNull() || arr.size() == 0) return false;

  int prev = (dow + 6) % 7;  // yesterday, for overnight tails
  for (JsonObject w : arr) {
    JsonArray days = w["days"].as<JsonArray>();
    int on  = parse_hm(w["on"]  | (const char *)nullptr);
    int off = parse_hm(w["off"] | (const char *)nullptr);
    if (on < 0 || off < 0 || on == off) continue;

    if (on < off) {
      if (day_in(days, dow) && minute >= on && minute < off) return true;
    } else {
      if (day_in(days, dow)  && minute >= on)  return true;  // evening, start day
      if (day_in(days, prev) && minute <  off) return true;  // morning, next day
    }
  }
  return false;
}

// Energize the relay to cut AC and latch for the rest of off-hours.
static void cut_and_latch(const char *why) {
  if (!s_state) {
    write_pin(true);
    LOG_PRINTF("[relay] CUT (%s)\n", why);
  }
  s_sm = SmState::CUT_LATCHED;
}

// De-energize (restore AC) and go to ALLOWED.
static void restore_and_allow() {
  if (s_state) {
    write_pin(false);
    LOG_PRINTLN("[relay] restore AC (open hours)");
  }
  s_sm = SmState::ALLOWED;
}

static void run_schedule() {

  // Manual override from the app takes precedence over the schedule and needs
  // no wall clock. FORCE_ON = energize (cut), FORCE_OFF = de-energize (AC on).
  if (s_mode == Mode::FORCE_ON || s_mode == Mode::FORCE_OFF) {
    bool want = (s_mode == Mode::FORCE_ON);
    if (want != s_state) {
      write_pin(want);
      LOG_PRINTF("[relay] %s (manual override)\n", want ? "CUT" : "AC on");
    }
    return;
  }

  // Unconfigured device, or wall clock not yet known: fail-safe AC on.
  time_t now = time(nullptr);
  if (!schedule_configured() || now < 1700000000) {
    if (s_state) write_pin(false);
    s_sm = SmState::ALLOWED;
    return;
  }

  struct tm lt;
  localtime_r(&now, &lt);
  int dow    = lt.tm_wday;                   // 0=Sun..6=Sat
  int minute = lt.tm_hour * 60 + lt.tm_min;

  if (ac_allowed(dow, minute)) {
    // Inside open hours — make sure the AC is powered.
    if (s_sm != SmState::ALLOWED || s_state) restore_and_allow();
    return;
  }

  // ---- Off hours ----
  uint64_t now_us = time_source::monotonic_us();
  if (s_sm == SmState::ALLOWED) {
    // Just crossed into off hours: start the grace clock and begin monitoring.
    s_offhours_us = now_us;
    s_sm          = SmState::MONITORING;
    LOG_PRINTF("[relay] off-hours begin %02d:%02d — monitoring (cw=%uW grace=%umin)\n",
                  lt.tm_hour, lt.tm_min, (unsigned)s_compressor_watts,
                  (unsigned)s_grace_min);
  }

  bool grace_elapsed = (now_us - s_offhours_us) >=
                       (uint64_t)s_grace_min * 60ULL * 1000000ULL;
  // Compressor is idle only when a FRESH reading is below the threshold. An
  // invalid/stale reading counts as "still running" so we never hard-cut a
  // possibly-loaded compressor before the grace deadline.
  bool idle = s_power_valid && s_latest_power_w < (float)s_compressor_watts;

  switch (s_sm) {
    case SmState::MONITORING:
      if (idle) {
        cut_and_latch("power below threshold");  // compressor off — safe to cut now
      } else if (grace_elapsed) {
        cut_and_latch("grace deadline");         // still drawing — hard-cut at deadline
      }
      break;

    case SmState::CUT_LATCHED:
      if (!s_state) write_pin(true);   // hold cut (defensive)
      break;

    default:
      break;   // stay de-energized until open hours resume
  }
}

void tick() {
  if (!s_initialised) return;
  run_schedule();
  s_saved_cut = (s_mode == Mode::AUTO && s_sm == SmState::CUT_LATCHED && s_state)
                    ? CUT_SAVED : 0;
}

}  // namespace relay
