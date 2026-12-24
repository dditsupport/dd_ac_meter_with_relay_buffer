#include "pzem.h"
#include "config.h"
#include "time_source.h"

#include <PZEM004Tv30.h>
#include <math.h>
#include "log_serial.h"

namespace pzem {

static PZEM004Tv30 *s_pzem = nullptr;
static uint8_t s_fail_streak = 0;
static uint64_t s_low_v_start_us = 0;
static bool s_low_v_active = false;

// ---------- UART hygiene / recovery (see PZEM_REOPEN_* in config.h) ----------
// Consecutive read() calls that returned false (no reply, bad CRC, or rejected
// by the plausibility gate), and when Serial2 was last reopened (0 = never).
static uint8_t  s_bad_streak     = 0;
static uint32_t s_last_reopen_ms = 0;

// Since boot. Written only by the sampling task, read by the connectivity task;
// 32-bit loads and stores are atomic on the ESP32.
static volatile uint32_t s_cnt_fails   = 0;
static volatile uint32_t s_cnt_rejects = 0;
static volatile uint32_t s_cnt_reopens = 0;
Counters counters() { return { s_cnt_fails, s_cnt_rejects, s_cnt_reopens }; }

// Empty Serial2's receive buffer so the library's next reply starts on a frame
// boundary. Capped so a line that keeps babbling can't hold the task here.
static int drain_rx() {
  int n = 0;
  while (Serial2.available() > 0 && n < 256) {
    Serial2.read();
    ++n;
  }
  return n;
}

// Count one read() outcome; after PZEM_REOPEN_AFTER_FAILS bad ones in a row,
// close and reopen the UART (rate-limited). The library holds a Stream* to the
// same Serial2 object, so reopening it needs no new PZEM004Tv30.
static void note_read_result(bool ok) {
  if (ok) {
    s_bad_streak = 0;
    return;
  }
  s_cnt_fails = s_cnt_fails + 1;
  if (s_bad_streak < 255) s_bad_streak++;
  if (s_bad_streak < PZEM_REOPEN_AFTER_FAILS) return;
  uint32_t now = millis();
  if (s_last_reopen_ms != 0 && now - s_last_reopen_ms < PZEM_REOPEN_MIN_GAP_MS) return;
  unsigned streak = s_bad_streak;
  Serial2.end();
  delay(20);
  Serial2.begin(PZEM_BAUD, SERIAL_8N1, PIN_PZEM_RX, PIN_PZEM_TX);
  int dropped = drain_rx();
  s_cnt_reopens = s_cnt_reopens + 1;
  LOG_PRINTF("[pzem] %u bad reads in a row: reopened Serial2 (dropped %d stray bytes)\n",
             streak, dropped);
  s_last_reopen_ms = now ? now : 1;
  s_bad_streak = 0;
}

// ---------- Plausibility gate (see PZEM_* limits in config.h) ----------
// Last ACCEPTED energy reading, for the rate-of-rise check, and a candidate
// for a jump that has to repeat PZEM_JUMP_CONFIRM_READS times to be believed.
static bool     s_e_have      = false;
static float    s_e_last_wh   = 0.0f;
static uint64_t s_e_last_us   = 0;
static float    s_e_cand_wh   = 0.0f;
static uint8_t  s_e_cand_n    = 0;
// Serial log is rate-limited: a bad link can reject every sample.
static uint32_t s_reject_logged_ms = 0;
static uint32_t s_reject_suppressed = 0;

static void log_reject(const char *why, float v, float i, float p, float e_wh,
                       float pf, float f) {
  s_cnt_rejects = s_cnt_rejects + 1;
  uint32_t now = millis();
  if (s_reject_logged_ms != 0 && now - s_reject_logged_ms < 60000UL) {
    s_reject_suppressed++;
    return;
  }
  LOG_PRINTF("[pzem] implausible reading rejected (%s): V=%.1f I=%.3f P=%.1f "
             "Wh=%.0f PF=%.2f Hz=%.1f [+%u more in the last minute]\n",
             why, v, i, p, e_wh, pf, f, (unsigned)s_reject_suppressed);
  s_reject_logged_ms = now ? now : 1;
  s_reject_suppressed = 0;
}

// Range checks on one reading. nullptr = plausible, else a short reason.
static const char *range_reason(float v, float i, float p, float e_wh,
                                float pf, float f) {
  if (v < 0.0f || v > PZEM_V_MAX)               return "voltage";
  if (i < 0.0f || i > PZEM_I_MAX_A)             return "current";
  if (p < 0.0f || p > PZEM_P_MAX_W)             return "power";
  // Real power can never exceed apparent power. 5 % + 2 W covers the PZEM's
  // rounding (0.1 V, 1 mA, 0.1 W) at small loads.
  if (p > v * i * 1.05f + 2.0f)                 return "power > V*I";
  if (pf < 0.0f || pf > 1.001f)                 return "power factor";
  if (e_wh < 0.0f || e_wh > PZEM_E_MAX_WH)      return "energy range";
  // Frequency is only meaningful with mains present.
  if (v >= SENSOR_LOW_V_THRESHOLD && (f < PZEM_HZ_MIN || f > PZEM_HZ_MAX))
                                                return "frequency";
  return nullptr;
}

// Rate-of-rise check on the energy counter. Accepting updates the reference.
static const char *energy_reason(float e_wh, uint64_t now_us) {
  if (s_e_have && e_wh > s_e_last_wh) {
    float dt_h = (float)((now_us - s_e_last_us) / 1000ULL) / 3600000.0f;
    float allow_wh = PZEM_P_MAX_W * dt_h + 50.0f;
    if (e_wh - s_e_last_wh > allow_wh) {
      if (s_e_cand_n > 0 && fabsf(e_wh - s_e_cand_wh) <= 1000.0f) {
        s_e_cand_n++;
      } else {
        s_e_cand_wh = e_wh;
        s_e_cand_n  = 1;
      }
      if (s_e_cand_n < PZEM_JUMP_CONFIRM_READS) return "energy jump";
      // Repeated often enough: a real swap to a used meter. Fall through.
    }
  }
  s_e_cand_n  = 0;
  s_e_have    = true;
  s_e_last_wh = e_wh;
  s_e_last_us = now_us;
  return nullptr;
}

void begin() {
  // PZEM-004T-v30 (mandulaj) takes (HardwareSerial&, rxPin, txPin) and runs
  // Serial2.begin() internally — no need for an external begin() call.
  // rxPin = ESP32's RX (GPIO 16, connected to PZEM TX);
  // txPin = ESP32's TX (GPIO 17, connected to PZEM RX).
  s_pzem = new PZEM004Tv30(Serial2, PIN_PZEM_RX, PIN_PZEM_TX);
}

static bool read_once(PzemSample &out);

bool read(PzemSample &out) {
  if (!s_pzem) return false;
  bool ok = read_once(out);
  note_read_result(ok);
  return ok;
}

static bool read_once(PzemSample &out) {
  // Retry a missed Modbus transaction a couple times before failing. Each
  // s_pzem->voltage() call refreshes all registers in one transaction, so the
  // inter-try delay (longer than the library's value cache) makes the retry a
  // genuinely fresh read rather than the same cached NaN.
  for (int attempt = 0; attempt < PZEM_READ_ATTEMPTS; ++attempt) {
    if (attempt > 0) delay(PZEM_READ_RETRY_MS);
    // voltage() is the call that sends the request (the other getters read
    // its cached frame), so clear any stray bytes right before it.
    drain_rx();
    float v = s_pzem->voltage();
    float i = s_pzem->current();
    float p = s_pzem->power();
    float e = s_pzem->energy();
    float pf = s_pzem->pf();
    float f = s_pzem->frequency();
    // NaN = the library's "no valid reply"; inf can come from a garbled frame.
    // Either way nothing usable: retry like a missed transaction. (isnan()
    // alone let an infinite frequency through whenever V < 50, since Hz is
    // only range-checked with mains present, and the logged "inf" row could
    // then not be parsed or uploaded.)
    if (!isfinite(v) || !isfinite(i) || !isfinite(p) || !isfinite(e) ||
        !isfinite(pf) || !isfinite(f)) {
      continue;
    }
    float e_wh = e * 1000.0f;  // library returns kWh
    // Garbage off a noisy link: retry like a missed transaction.
    if (const char *why = range_reason(v, i, p, e_wh, pf, f)) {
      log_reject(why, v, i, p, e_wh, pf, f);
      continue;
    }
    // A counter jump is judged once per sample (not per retry), so it takes
    // PZEM_JUMP_CONFIRM_READS separate samples to accept a genuine swap.
    if (const char *why = energy_reason(e_wh, time_source::monotonic_us())) {
      log_reject(why, v, i, p, e_wh, pf, f);
      return false;
    }
    out.voltage = v;
    out.current = i;
    out.power = p;
    out.energy_wh = e_wh;
    out.pf = pf;
    out.frequency = f;
    return true;
  }
  return false;
}

PzemStatus classify(bool ok, const PzemSample &sample) {
  if (!ok) {
    if (s_fail_streak < 255) s_fail_streak++;
    if (s_fail_streak >= PZEM_FAIL_THRESHOLD) return PZEM_STALE;
    // Below threshold, hold previous classification by returning PZEM_OK
    // (caller keeps last-known sample on screen).
    return PZEM_OK;
  }
  s_fail_streak = 0;

  // Voltage-based sensor-fault detection (distinguish broken vs night).
  uint64_t now = time_source::monotonic_us();
  if (sample.voltage < SENSOR_LOW_V_THRESHOLD) {
    if (!s_low_v_active) {
      s_low_v_active = true;
      s_low_v_start_us = now;
    }
    uint64_t dur_us = now - s_low_v_start_us;
    if (dur_us >= (uint64_t)SENSOR_FAULT_WINDOW_SEC * 1000000ULL) {
      return PZEM_SENSOR_FAULT;
    }
  } else {
    s_low_v_active = false;
  }
  return PZEM_OK;
}

bool reset_energy() {
  if (!s_pzem) return false;
  // The reset is a single Modbus command that misses on a flaky bus just like a
  // read, so retry it a few times before giving up.
  for (int attempt = 0; attempt < PZEM_READ_ATTEMPTS; ++attempt) {
    if (attempt > 0) delay(PZEM_READ_RETRY_MS);
    drain_rx();   // same reply-alignment problem as read()
    if (s_pzem->resetEnergy()) return true;
  }
  return false;
}

static volatile bool s_reset_requested = false;
void request_reset() { s_reset_requested = true; }
bool consume_reset_request() {
  if (!s_reset_requested) return false;
  s_reset_requested = false;
  return true;
}

}  // namespace pzem
