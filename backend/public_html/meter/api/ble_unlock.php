<?php
// POST /api/ble_unlock.php { device_id, pin }
// PUBLIC (no auth). Checks a meter's BLE access PIN for the Android app, so a
// technician can open a registered meter without a cloud login.
//
// Only answers right or wrong; the PIN itself, the owner and the readings are
// never returned. Tries are limited per meter (AUTH_FAIL_* in _db.php): once
// over the limit even the right PIN is refused until the window ends, otherwise
// guessing could simply continue.

declare(strict_types=1);
require_once __DIR__ . '/_db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$body = $_POST;
if (!$body) $body = json_body();
$device_id = $body['device_id'] ?? '';
$pin       = $body['pin'] ?? '';

// Mirror the firmware/claim device_id charset; reject anything else.
if (!is_string($device_id) || !preg_match('/^[A-Za-z0-9_\-:.]{1,32}$/D', $device_id)) {
    json_response(400, ['ok' => false, 'error' => 'bad_device_id']);
}
// Anything but six digits cannot be a PIN (see admin_devices.php set_pin), so
// it is simply wrong and need not use up a try.
if (!is_string($pin) || !preg_match('/^[0-9]{6}$/D', $pin)) {
    json_response(200, ['ok' => true, 'unlocked' => false]);
}

$st = db()->prepare('SELECT device_id, ble_pin FROM ed_energy_devices WHERE device_id = ?');
$st->execute([$device_id]);
$dev = $st->fetch();
if (!$dev) {
    json_response(200, ['ok' => true, 'unlocked' => false]);
}

// Count the try BEFORE looking at the PIN, so parallel guesses cannot slip past
// the limit; a right PIN clears the count again. Keyed on the stored id, not the
// typed one: the column ignores case, so "METER-x" is the same meter.
$key   = 'pin:' . $dev['device_id'];
$tries = count_auth_fail($key);
if ($tries === null) {
    json_response(503, ['ok' => false, 'error' => 'try_later']);
}
if ($tries['fails'] > AUTH_FAIL_MAX) {
    header('Retry-After: ' . $tries['wait_sec']);
    json_response(429, ['ok' => false, 'error' => 'too_many_attempts',
                        'retry_after_sec' => $tries['wait_sec']]);
}

$unlocked = hash_equals((string)($dev['ble_pin'] ?? ''), $pin);
if ($unlocked) {
    db()->prepare('DELETE FROM ed_auth_fail WHERE ip = ?')->execute([$key]);
}
json_response(200, ['ok' => true, 'unlocked' => $unlocked]);
