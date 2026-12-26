<?php
// Shared bootstrap: DB connection, session, auth helpers, JSON responses.
// Included by every endpoint and page.

declare(strict_types=1);

// Target: PHP 8.4+. The codebase uses:
//   - Random\Randomizer       (PHP 8.2+)
//   - JSON_THROW_ON_ERROR     (PHP 7.3+)
//   - readonly + strict types (PHP 8.2+ readonly classes)
//   - match expressions, str_*_with, named args (PHP 8.0+)
//   - never / ?type / ?:    everywhere
// Soft-fail on older PHP so the cause is obvious rather than a cryptic
// syntax error somewhere deep in an admin page.
if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    header('Content-Type: text/plain');
    exit("AC Energy Meter backend requires PHP 8.2+; this host runs " . PHP_VERSION . ".\n");
}

// Locate secrets.php. Preferred location is outside the document root so the
// file is unreachable over HTTP even if the web server's deny-rules are removed.
//
// Layout note: the app is served from the ac.aromen.biz subdomain, whose
// document root IS the app folder (e.g. /home/<cpaneluser>/ac.aromen.biz), so
// this file sits at <docroot>/api/. That is one level shallower than the old
// public_html/meter/api/, hence dirname(__DIR__, 2) — not 3 — to reach the
// cPanel home directory.
(function (): void {
    $candidates = array_filter([
        getenv('METER_SECRETS_PATH') ?: null,
        // /home/<cpaneluser>/meter_secrets/secrets.php — fully outside any docroot.
        dirname(__DIR__, 2) . '/meter_secrets/secrets.php',
        // /home/<cpaneluser>/_config/secrets.php — sibling of the docroot, also
        // outside it. This is where `_config/` lands when deployed as documented.
        __DIR__ . '/../../_config/secrets.php',
        // <docroot>/_config/secrets.php — last resort if _config/ was uploaded
        // INSIDE the docroot; only safe while _config/.htaccess is honoured.
        __DIR__ . '/../_config/secrets.php',
    ]);
    foreach ($candidates as $p) {
        if (is_file($p)) { require_once $p; return; }
    }
    http_response_code(500);
    header('Content-Type: text/plain');
    exit("AC Energy Meter: secrets.php not found. Tried: " . implode(', ', $candidates) . "\n");
})();

// APP_TIMEZONE drives BOTH PHP's default zone and MySQL's session zone, so
// PHP-written wall-clock values and server-generated NOW()/CURRENT_TIMESTAMP
// columns agree. Default to IST if an older secrets.php predates this setting.
if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', 'Asia/Kolkata');
}
date_default_timezone_set(APP_TIMEZONE);

/**
 * APP_TIMEZONE as a fixed "+HH:MM" / "-HH:MM" UTC offset. MySQL's session
 * time zone is set from this numeric offset, which works even on shared hosts
 * that don't load the named-time-zone tables. (IST = +05:30, and has no DST.)
 */
function app_tz_offset(): string {
    $sec  = (new DateTimeZone(APP_TIMEZONE))
                ->getOffset(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $sign = $sec < 0 ? '-' : '+';
    $sec  = abs($sec);
    return sprintf('%s%02d:%02d', $sign, intdiv($sec, 3600), intdiv($sec % 3600, 60));
}

// The BLE access PIN a device is stamped with when it first registers —
// whether it auto-registers on its first ingest POST or is claimed from the
// app. Deliberately a FIXED, known value rather than a random one: an
// installer commissioning a meter in the field needs to open it over BLE
// before anyone has looked it up in the admin UI, and a per-device random PIN
// made that a two-person job.
//
// The trade-off is real: until an admin changes it, every new device answers
// to the same PIN, so this is a convenience gate and not a security boundary.
// BLE_PRESHARED_KEY in the firmware is what actually authenticates a
// connection; this PIN only gates the app's own device list. Change a device's
// PIN from the admin UI (Set, or the ↻ to randomise) once it is installed.
//
// Overridable from secrets.php if a deployment wants a different default.
if (!defined('DEFAULT_BLE_PIN')) {
    define('DEFAULT_BLE_PIN', '112233');
}

/**
 * The BLE access PIN a newly registered device starts with.
 *
 * Falls back to the built-in default if secrets.php overrode DEFAULT_BLE_PIN
 * with something that isn't six digits — the Android app's PIN field is
 * digits-only, so a malformed default would lock the owner out of their own
 * meter with no way to type the PIN that would open it.
 */
function default_ble_pin(): string {
    $pin = (string)DEFAULT_BLE_PIN;
    return preg_match('/^[0-9]{6}$/', $pin) === 1 ? $pin : '112233';
}

/**
 * Generate a RANDOM 6-digit BLE access PIN (zero-padded), e.g. "048213".
 *
 * Only used by the admin UI's regenerate (↻) action — registration uses
 * default_ble_pin() instead.
 */
function gen_ble_pin(): string {
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/* ---------- Server-pushed maintenance config ----------
 * Attached to every ingest response and cached in NVS by the firmware, so a
 * fleet's reboot window can be moved without reflashing. A device row in
 * ed_device_meta overrides these; NULL there means "not managed for this
 * device" and the fleet default below applies.
 *
 * The firmware re-validates everything it receives (storage::set_nightly_reboot
 * rejects rather than clamps, keeping the previous value), so these are the
 * fleet policy, not a trusted control channel.
 *
 * Each is overridable from secrets.php.
 */
// Nightly reboot: once per local calendar day, at a MAC-derived minute inside
// the window so a fleet returns staggered instead of stampeding the endpoint.
// Hours are device LOCAL time; start inclusive, end exclusive.
if (!defined('DEFAULT_NIGHTLY_REBOOT_ENABLE'))     define('DEFAULT_NIGHTLY_REBOOT_ENABLE', 1);
if (!defined('DEFAULT_NIGHTLY_REBOOT_START_HOUR')) define('DEFAULT_NIGHTLY_REBOOT_START_HOUR', 4);
if (!defined('DEFAULT_NIGHTLY_REBOOT_END_HOUR'))   define('DEFAULT_NIGHTLY_REBOOT_END_HOUR', 5);

/** Bounds accepted for a maintenance value, server-side. Mirrors the firmware's
 *  own validation so the admin UI rejects a bad value before it is stored,
 *  rather than storing something every device will silently ignore. */
function maintenance_value_ok(string $key, int $v): bool {
    return match ($key) {
        'nightly_reboot_enable'     => $v === 0 || $v === 1,
        'nightly_reboot_start_hour' => $v >= 0 && $v <= 23,
        'nightly_reboot_end_hour'   => $v >= 1 && $v <= 24,
        default                     => false,
    };
}

/**
 * The maintenance config to push to one device: its ed_device_meta overrides
 * where set, the fleet defaults everywhere else.
 *
 * Returns an empty array if the columns do not exist yet (migration 014 not
 * applied). An absent key leaves the firmware's cached value alone, so an
 * un-migrated DB simply pushes nothing rather than resetting devices to the
 * defaults — which is why this degrades silently instead of throwing.
 */
function device_maintenance_config(PDO $pdo, string $device_id): array {
    $keys = [
        'nightly_reboot_enable'     => DEFAULT_NIGHTLY_REBOOT_ENABLE,
        'nightly_reboot_start_hour' => DEFAULT_NIGHTLY_REBOOT_START_HOUR,
        'nightly_reboot_end_hour'   => DEFAULT_NIGHTLY_REBOOT_END_HOUR,
    ];
    try {
        $st = $pdo->prepare(
            'SELECT ' . implode(', ', array_keys($keys)) .
            '  FROM ed_device_meta WHERE device_id = ?'
        );
        $st->execute([$device_id]);
        $row = $st->fetch() ?: [];
    } catch (Throwable $e) {
        return [];   // pre-migration DB: push nothing
    }
    $out = [];
    foreach ($keys as $k => $fleet_default) {
        // NULL / missing row => not managed for this device => fleet default.
        $v = (isset($row[$k]) && $row[$k] !== null) ? (int)$row[$k] : (int)$fleet_default;
        if (maintenance_value_ok($k, $v)) $out[$k] = $v;
    }
    // A window the firmware would reject outright is worse than not sending
    // one: it would log the rejection every sync. Drop the pair if it is not a
    // non-empty span inside a single local day.
    if (isset($out['nightly_reboot_start_hour'], $out['nightly_reboot_end_hour']) &&
        $out['nightly_reboot_end_hour'] <= $out['nightly_reboot_start_hour']) {
        unset($out['nightly_reboot_start_hour'], $out['nightly_reboot_end_hour']);
    }
    // enable is meaningless to push without a window to go with it.
    if (!isset($out['nightly_reboot_start_hour'])) unset($out['nightly_reboot_enable']);
    return $out;
}

/** JSON-encodable form: enable is a bool on the wire, the rest are ints. */
function maintenance_config_for_response(array $cfg): array {
    if (isset($cfg['nightly_reboot_enable'])) {
        $cfg['nightly_reboot_enable'] = (bool)$cfg['nightly_reboot_enable'];
    }
    return $cfg;
}

/* ---------- Device diagnostics (migration 016) ---------- */
// How long ed_device_diag_log rows are kept. ingest.php prunes as it inserts.
const DIAG_KEEP_DAYS = 90;
// Uploads that clear a backlog arrive seconds apart; within one boot, keep at
// most one diagnostics row per this many seconds.
const DIAG_MIN_GAP_SEC = 60;

/**
 * Store the `diag` object of one upload. Everything in it is optional and comes
 * from the device, so each field is range-checked; a payload without sane heap
 * figures is ignored as garbled. The caller wraps this in try/catch: telemetry
 * must never fail a sync.
 */
function store_device_diag(PDO $pdo, string $device_id, int $boot_id, int $uptime,
                           string $fw, ?int $rssi, array $d): bool {
    $num = static function (string $k, int $max) use ($d): int {
        $v = $d[$k] ?? 0;
        return is_int($v) || is_float($v) ? (int)max(0, min($max, $v)) : 0;
    };
    $word = static function (string $k, int $len) use ($d): string {
        $v = $d[$k] ?? '';
        return is_string($v) && preg_match('/^[a-z_]{1,' . $len . '}$/', $v) ? $v : '';
    };
    $free    = $num('heap_free', PHP_INT_MAX);
    $largest = $num('heap_largest', PHP_INT_MAX);
    // An ESP32 has about 300 KB of heap, and one block cannot exceed the total.
    if ($free <= 0 || $free > 524288 || $largest > $free) return false;

    $now = time();
    $st = $pdo->prepare(
        'SELECT 1 FROM ed_device_diag_log
          WHERE device_id = ? AND sampled_at > ? AND boot_id = ? LIMIT 1'
    );
    $st->execute([$device_id, date('Y-m-d H:i:s', $now - DIAG_MIN_GAP_SEC), $boot_id]);
    if ($st->fetchColumn()) return false;

    $u32 = 4294967295;
    $pdo->prepare(
        'INSERT INTO ed_device_diag_log
           (device_id, sampled_at, boot_id, uptime_sec, fw_version, rssi_dbm,
            heap_free, heap_largest, heap_min, reset_reason,
            pzem_fail, pzem_reject, pzem_reopen, wifi_fail, wifi_reason, post_fail,
            rtc_status, rtc_lost)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $device_id, date('Y-m-d H:i:s', $now), $boot_id, max(0, $uptime), substr($fw, 0, 32), $rssi,
        $free, $largest, $num('heap_min', 524288), $word('reset', 16),
        $num('pzem_fail', $u32), $num('pzem_reject', $u32), $num('pzem_reopen', $u32),
        $num('wifi_fail', $u32), $num('wifi_reason', 65535), $num('post_fail', $u32),
        $word('rtc', 12), $num('rtc_lost', 1),
    ]);

    // Small bounded delete, so one upload never pays for a long clean-up.
    $pdo->prepare('DELETE FROM ed_device_diag_log WHERE device_id = ? AND sampled_at < ? LIMIT 500')
        ->execute([$device_id, date('Y-m-d H:i:s', $now - DIAG_KEEP_DAYS * 86400)]);
    return true;
}

// A reading that took longer than this to arrive was waiting for a connection.
// The device tries Wi-Fi every 2 minutes, so shorter waits are normal.
const ONLINE_LATE_SEC = 600;

/**
 * Online / offline / silent periods since $since, oldest first, as
 * [start epoch, end epoch, 'on' | 'off' | 'none'].
 *
 * A device cannot report that it is offline, so this is worked out afterwards:
 * a reading stored much later than it was taken means the device was running but
 * could not reach the server (Wi-Fi, internet or server down). 'none' means no
 * readings at all: powered off, or offline right now and not yet caught up.
 * Edges are accurate to about one logging interval.
 */
function device_online_periods(PDO $pdo, string $device_id, int $since, int $now): array {
    $from = date('Y-m-d H:i:s', $since);
    $on = $off = [];
    // 'approx' rows are left out: their time is an estimate, so is their delay.
    $st = $pdo->prepare(
        "SELECT DISTINCT wall_time, ingested_at FROM ed_energy_readings
          WHERE device_id = ? AND wall_time >= ? AND time_confidence = 'exact'"
    );
    $st->execute([$device_id, $from]);
    while ($r = $st->fetch()) {
        $taken  = strtotime($r['wall_time']);
        $stored = strtotime($r['ingested_at']);
        if ($stored - $taken > ONLINE_LATE_SEC) $off[$taken] = true;
        else                                    $on[$taken]  = true;
        $on[$stored] = true;
    }
    $st = $pdo->prepare('SELECT sampled_at FROM ed_device_diag_log WHERE device_id = ? AND sampled_at >= ?');
    $st->execute([$device_id, $from]);
    while ($r = $st->fetch()) $on[strtotime($r['sampled_at'])] = true;

    $ev = [];
    foreach ($off as $t => $_) if ($t <= $now) $ev[$t] = 'off';
    foreach ($on  as $t => $_) if ($t <= $now) $ev[$t] = 'on';   // contact wins a tie
    if (!$ev) return [];
    ksort($ev);

    $st = $pdo->prepare('SELECT log_interval_sec FROM ed_device_meta WHERE device_id = ?');
    $st->execute([$device_id]);
    $gap = (int)max(900, 2.5 * ((int)$st->fetchColumn() ?: 900));

    // Each event's state holds until the next event, unless the silence is too long.
    $out = [];
    $add = static function (int $a, int $b, string $state) use (&$out): void {
        if ($b <= $a) return;
        $n = count($out) - 1;
        if ($n >= 0 && $out[$n][2] === $state && $out[$n][1] === $a) $out[$n][1] = $b;
        else $out[] = [$a, $b, $state];
    };
    $prev = null;
    foreach ($ev as $t => $state) {
        if ($prev !== null) $add($prev, $t, $t - $prev > $gap ? 'none' : $ev[$prev]);
        $prev = $t;
    }
    $add($prev, $now, $now - $prev > $gap ? 'none' : $ev[$prev]);
    return $out;
}

/* ---------- Continuous energy counter ----------
 * The PZEM's own Wh register is not continuous: it wraps to 0 past 9999.99 kWh,
 * drops to ~0 on an energy reset (BOOT long-press / app), and jumps to whatever
 * a replacement module holds when one is swapped in. Every reading therefore
 * also stores energy_cum_wh, a per-(device, channel) counter that only ever
 * moves forward by the energy actually used, and every energy figure is
 * computed from it. Migration 015 applies the same rules to stored rows in SQL
 * — keep the two in step.
 */
// The PZEM-004T energy register wraps back to 0 after 9999.99 kWh.
const PZEM_WH_ROLLOVER = 9999990.0;
// Highest draw a PZEM-004T (100 A, 260 V max) can measure. A counter step that
// would need more than this over the time since the previous reading cannot be
// real consumption: a replacement module that already had energy on it.
const MAX_PLAUSIBLE_W = 26000.0;
// Floor for the gap used in that check, so two readings seconds apart still
// leave room for a legitimate step.
const MIN_PLAUSIBLE_GAP_SEC = 300;

/**
 * Energy (Wh) used between two consecutive raw PZEM readings of one channel,
 * $dt_sec apart. Normal step: the difference. Wrap past the register ceiling:
 * the span across it. Drop to a lower value (energy reset, or a fresh module
 * fitted) or an implausible jump (a used module fitted): 0, and counting
 * resumes from the new value — only the energy between the last old and first
 * new reading is lost.
 */
function energy_delta_wh(float $prev_wh, float $cur_wh, int $dt_sec): float {
    $limit = MAX_PLAUSIBLE_W * max($dt_sec, MIN_PLAUSIBLE_GAP_SEC) / 3600.0;
    if ($cur_wh >= $prev_wh) {
        $d = $cur_wh - $prev_wh;
    } elseif ($prev_wh >= PZEM_WH_ROLLOVER * 0.99) {
        $d = (PZEM_WH_ROLLOVER - $prev_wh) + $cur_wh;
    } else {
        return 0.0;
    }
    return $d > $limit ? 0.0 : $d;
}

/**
 * Why a reading is physically impossible for a PZEM-004T-100A, or null when it
 * is plausible. A noisy UART link has delivered values like 6,170 V, 1.3 MW,
 * PF 9.999 and 243 Hz; stored as real rows they draw power spikes and fake
 * counter resets. Firmware 2.3.0 and later already drop
 * these on the device; this also protects older firmware. Same limits as the
 * firmware's PZEM_* constants in config.h — keep them in step.
 */
function reading_implausible(array $r): ?string {
    $v  = (float)($r['V']  ?? 0);
    $i  = (float)($r['I']  ?? 0);
    $p  = (float)($r['P']  ?? 0);
    $wh = (float)($r['Wh'] ?? 0);
    $pf = (float)($r['PF'] ?? 0);
    if ($v < 0 || $v > 300.0)                  return 'voltage';
    if ($i < 0 || $i > 100.0)                  return 'current';
    if ($p < 0 || $p > 23000.0)                return 'power';
    // Real power can never exceed apparent power (5 % + 2 W for rounding).
    if ($p > $v * $i * 1.05 + 2.0)             return 'power_gt_vi';
    if ($pf < 0 || $pf > 1.001)                return 'power_factor';
    if ($wh < 0 || $wh > PZEM_WH_ROLLOVER)     return 'energy';
    // Frequency only means something with mains present; older firmware may
    // omit it.
    if (isset($r['Hz']) && $v >= 50.0) {
        $hz = (float)$r['Hz'];
        if ($hz < 45.0 || $hz > 65.0)          return 'frequency';
    }
    return null;
}

/* ---------- PDO singleton ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // Pin the DB session clock to APP_TIMEZONE so NOW()/CURRENT_TIMESTAMP
    // columns (last_sync_at, ingested_at, received_at, relay updated_at, …)
    // are stored/read in IST, consistent with the wall_time PHP writes.
    $pdo->exec("SET time_zone = '" . app_tz_offset() . "'");
    return $pdo;
}

/* ---------- JSON helpers ---------- */
function json_response(int $code, array $data): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function json_body(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return [];
    try {
        $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return [];
    }
    return is_array($doc) ? $doc : [];
}

/* ---------- Device auth ---------- */
// Refused uploads allowed per IP address in one window; after that, 429.
const AUTH_FAIL_MAX        = 10;
const AUTH_FAIL_WINDOW_SEC = 900;

/**
 * MAC of a correctly signed upload (12 lowercase hex digits), or null.
 * X-Device-Sign = hex HMAC-SHA256(DEVICE_TOKEN, X-Device-Mac + "\n" + raw body).
 * The MAC is public, so it only says WHICH device; the key proves it.
 */
function signed_device_mac(): ?string {
    $mac  = (string)($_SERVER['HTTP_X_DEVICE_MAC']  ?? '');
    $sign = (string)($_SERVER['HTTP_X_DEVICE_SIGN'] ?? '');
    if (!preg_match('/^[0-9a-f]{12}$/D', $mac) || $sign === '') return null;
    $want = hash_hmac('sha256', $mac . "\n" . (string)file_get_contents('php://input'), DEVICE_TOKEN);
    return hash_equals($want, $sign) ? $mac : null;
}

/**
 * Refuse an unauthorized upload: count it against the sender's IP and answer
 * $code, or 429 once the IP is over the limit. Never called for a valid upload,
 * so one wrongly set-up meter cannot block the others behind the same router.
 */
function refuse_device(int $code, string $error): never {
    $r = count_auth_fail(client_ip(), (string)($_SERVER['HTTP_X_DEVICE_MAC'] ?? ''));
    if ($r && $r['fails'] > AUTH_FAIL_MAX) {
        header('Retry-After: ' . $r['wait_sec']);
        json_response(429, ['ok' => false, 'error' => 'too_many_attempts']);
    }
    json_response($code, ['ok' => false, 'error' => $error]);
}

/**
 * Count one try under $key in ed_auth_fail: a client IP for refused uploads,
 * "pin:<device_id>" for BLE PIN tries. Returns the tries in the current window
 * and the seconds until it ends, or null if they could not be stored (DB
 * without migration 017).
 */
function count_auth_fail(string $key, string $mac = ''): ?array {
    try {
        $pdo = db();
        $pdo->prepare(
            'INSERT INTO ed_auth_fail (ip, window_start, fails, last_mac) VALUES (?, NOW(), 1, ?)
             ON DUPLICATE KEY UPDATE
               fails        = IF(window_start < NOW() - INTERVAL ' . AUTH_FAIL_WINDOW_SEC . ' SECOND, 1, fails + 1),
               window_start = IF(fails = 1, NOW(), window_start),
               last_mac     = VALUES(last_mac)'
        )->execute([$key, substr((string)preg_replace('/[^0-9a-f]/', '', $mac), 0, 12)]);
        $st = $pdo->prepare(
            'SELECT fails, ' . AUTH_FAIL_WINDOW_SEC . ' - TIMESTAMPDIFF(SECOND, window_start, NOW()) AS wait_sec
               FROM ed_auth_fail WHERE ip = ?'
        );
        $st->execute([$key]);
        $r = $st->fetch();
        $pdo->exec('DELETE FROM ed_auth_fail WHERE window_start < NOW() - INTERVAL 30 DAY LIMIT 100');
    } catch (Throwable $e) {
        return null;
    }
    return $r ? ['fails' => (int)$r['fails'], 'wait_sec' => max(1, (int)$r['wait_sec'])] : null;
}

/* ---------- Browser sessions ---------- */
function start_user_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;

    // Keep the server-side session data alive as long as the login cookie.
    // PHP's default session.gc_maxlifetime is only ~24 minutes, so without this
    // the session file is garbage-collected long before the SESSION_LIFETIME
    // cookie expires — the user is silently logged out ~24 min after their last
    // request and lands on the login screen every time they reopen the app,
    // even though the app still holds a valid cookie.
    ini_set('session.gc_maxlifetime', (string)SESSION_LIFETIME);

    // Best-effort: keep our session files in an app-private directory outside
    // the document root (next to meter_secrets/), so the shared host's own
    // system-wide /tmp GC cron — which uses its maxlifetime, not ours — can't
    // reap them early. Falls back to the default save path if we can't create
    // or write it. NB: changing the save path logs everyone out once, since the
    // old session files no longer resolve.
    $sess_dir = dirname(__DIR__, 2) . '/meter_sessions';
    if ((is_dir($sess_dir) || @mkdir($sess_dir, 0700, true)) && is_writable($sess_dir)) {
        session_save_path($sess_dir);
    }

    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('meter_sess');
    session_start();

    // Sliding idle timeout: only drop the session after a full SESSION_LIFETIME
    // of genuine inactivity.
    if (isset($_SESSION['last_activity']) &&
        time() - $_SESSION['last_activity'] > SESSION_LIFETIME) {
        session_unset();
        session_destroy();
    } elseif (!empty($_SESSION['user_id']) && !headers_sent()) {
        // Slide the cookie forward on each authenticated request. PHP does not
        // resend the session cookie on its own, so it would otherwise keep its
        // original login-time expiry and lapse SESSION_LIFETIME after login no
        // matter how actively the app is used. Re-issuing it keeps a user who
        // keeps opening the app logged in indefinitely.
        setcookie(session_name(), session_id(), [
            'expires'  => time() + SESSION_LIFETIME,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    $_SESSION['last_activity'] = time();
}

function current_user(): ?array {
    start_user_session();
    if (empty($_SESSION['user_id'])) return null;
    $st = db()->prepare('SELECT id, username, email, is_admin FROM ed_users WHERE id = ?');
    $st->execute([$_SESSION['user_id']]);
    $u = $st->fetch();
    return $u ?: null;
}

function require_login(): array {
    $u = current_user();
    if (!$u) {
        if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
            json_response(401, ['ok' => false, 'error' => 'login_required']);
        }
        header('Location: /dashboard/login.php');
        exit;
    }
    return $u;
}

function require_admin(): array {
    $u = require_login();
    if (empty($u['is_admin'])) {
        json_response(403, ['ok' => false, 'error' => 'admin_only']);
    }
    return $u;
}

function login_user(int $user_id): void {
    start_user_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user_id;
    $_SESSION['last_activity'] = time();
    db()->prepare('UPDATE ed_users SET last_login_at = NOW() WHERE id = ?')
        ->execute([$user_id]);
}

function logout_user(): void {
    start_user_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/* ---------- CSRF ---------- */
function csrf_token(): string {
    start_user_session();
    if (empty($_SESSION['csrf'])) {
        // Random\Randomizer (PHP 8.2+) over bare random_bytes — same security,
        // explicit about which engine and reusable across the request.
        static $rand = null;
        $rand ??= new Random\Randomizer();
        $_SESSION['csrf'] = bin2hex($rand->getBytes(16));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): void {
    start_user_session();
    $sent = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '';
    if (!hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        json_response(403, ['ok' => false, 'error' => 'bad_csrf']);
    }
}

/* ---------- Convenience ---------- */
function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---------- Device access control ---------- */
// Returns the list of device_ids the user is allowed to query.
// Admins see all devices; others only their owned ones.
function visible_device_ids(array $user): array {
    if (!empty($user['is_admin'])) {
        $st = db()->query('SELECT device_id FROM ed_energy_devices ORDER BY device_id');
    } else {
        $st = db()->prepare('SELECT device_id FROM ed_energy_devices WHERE owner_user_id = ?');
        $st->execute([$user['id']]);
    }
    return array_column($st->fetchAll(), 'device_id');
}

function user_can_see_device(array $user, string $device_id): bool {
    if (!empty($user['is_admin'])) return true;
    $st = db()->prepare('SELECT 1 FROM ed_energy_devices WHERE device_id = ? AND owner_user_id = ?');
    $st->execute([$device_id, $user['id']]);
    return (bool)$st->fetchColumn();
}
